<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use HetznerDnsapiProxy\Auth;
use HetznerDnsapiProxy\ClientIp;
use HetznerDnsapiProxy\Config;
use HetznerDnsapiProxy\DnsService;
use HetznerDnsapiProxy\Handler\AcmeDnsHandler;
use HetznerDnsapiProxy\Handler\DirectAdminHandler;
use HetznerDnsapiProxy\Handler\HttpReqHandler;
use HetznerDnsapiProxy\Handler\NicUpdateHandler;
use HetznerDnsapiProxy\Handler\PlainHandler;
use HetznerDnsapiProxy\Logger;
use HetznerDnsapiProxy\RateLimiter;
use HetznerDnsapiProxy\Router;
use HetznerDnsapiProxy\Sanitize;
use HetznerDnsapiProxy\TokenBucket;
use LKDev\HetznerCloud\HetznerAPIClient;

// Restrict permissions on files we create (logs, lock files).
umask(0077);

// HTTPS only; PHP's built-in server (local development) has no TLS.
// Refuse instead of redirecting, so a client configured with http:// fails
// visibly instead of sending its credentials in plain text on every request.
$https = ($_SERVER['HTTPS'] ?? '') === 'on';
if (!$https && PHP_SAPI !== 'cli-server') {
    http_response_code(403);
    echo 'HTTPS required';
    exit;
}

// Security headers
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Content-Security-Policy: default-src \'none\'');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
if ($https) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

try {
    $config = Config::load(__DIR__ . '/../config/config.php');
} catch (\Throwable $e) {
    error_log('Config error: ' . $e->getMessage());
    http_response_code(500);
    exit;
}

$clientIp = ClientIp::fromServer($config->clientIpHeader, $config->trustedProxies);

$log = new Logger(__DIR__ . '/../data/app.log', $clientIp);
$hetzner = new HetznerAPIClient($config->token);
$dns = new DnsService($hetzner, $config);
$auth = new Auth($config);
$tokenBucket = new TokenBucket(
    __DIR__ . '/../data/token_bucket.json',
    $config->rateLimitRps,
    $config->rateLimitBurst,
    $config->rateLimitIdleSeconds,
);
$rateLimiter = new RateLimiter(
    __DIR__ . '/../data/rate_limit.json',
    $config->lockoutMaxAttempts,
    $config->lockoutDurationSeconds,
    $config->lockoutWindowSeconds,
);

$router = new Router();
$active = array_flip($config->endpoints);

// Each route's own throttle response, so the front controller does not have to
// re-encode which endpoint speaks which protocol.
/** @var array<string, callable> $rateLimited */
$rateLimited = [];

if (isset($active['plain'])) {
    $plain = new PlainHandler($auth, $dns, $log, $rateLimiter, $clientIp);
    $router->get('/plain/update', [$plain, 'handle']);
    $rateLimited['/plain/update'] = [$plain, 'rejectRateLimited'];
}
if (isset($active['nic'])) {
    $nic = new NicUpdateHandler($auth, $dns, $log, $rateLimiter, $clientIp);
    $router->get('/nic/update', [$nic, 'handle']);
    $rateLimited['/nic/update'] = [$nic, 'rejectRateLimited'];
}
if (isset($active['acmedns'])) {
    $acme = new AcmeDnsHandler($auth, $dns, $log, $rateLimiter, $clientIp);
    $router->post('/acmedns/update', [$acme, 'handle']);
    $rateLimited['/acmedns/update'] = [$acme, 'rejectRateLimited'];
}
if (isset($active['httpreq'])) {
    $httpreq = new HttpReqHandler($auth, $dns, $log, $rateLimiter, $clientIp);
    $router->post('/httpreq/present', [$httpreq, 'handlePresent']);
    $router->post('/httpreq/cleanup', [$httpreq, 'handleCleanup']);
    $rateLimited['/httpreq/present'] = [$httpreq, 'rejectRateLimited'];
    $rateLimited['/httpreq/cleanup'] = [$httpreq, 'rejectRateLimited'];
}
if (isset($active['directadmin'])) {
    $da = new DirectAdminHandler($auth, $dns, $log, $rateLimiter, $clientIp);
    $router->get('/directadmin/CMD_API_SHOW_DOMAINS', [$da, 'showDomains']);
    $router->get('/directadmin/CMD_API_DNS_CONTROL', [$da, 'dnsControl']);
    $router->get('/directadmin/CMD_API_DOMAIN_POINTER', [$da, 'domainPointer']);
    $rateLimited['/directadmin/CMD_API_SHOW_DOMAINS'] = [$da, 'rejectRateLimited'];
    $rateLimited['/directadmin/CMD_API_DNS_CONTROL'] = [$da, 'rejectRateLimited'];
    $rateLimited['/directadmin/CMD_API_DOMAIN_POINTER'] = [$da, 'rejectRateLimited'];
}

$path = parse_url(Sanitize::asString($_SERVER['REQUEST_URI'] ?? null), PHP_URL_PATH) ?: '/';
if (!$tokenBucket->allow($clientIp)) {
    $log->info('rate limit exceeded for ' . $clientIp);
    if (isset($rateLimited[$path])) {
        ($rateLimited[$path])();
    } else {
        http_response_code(429);
        header('Retry-After: 60');
    }
    exit;
}
$router->dispatch(Sanitize::asString($_SERVER['REQUEST_METHOD'] ?? null), $path);
