# Instructions

- Always sign off git commits with `-s` (e.g. `git commit -s -m "..."`)
- Use plain ASCII characters only - no em dashes, smart quotes, smileys, or other Unicode punctuation. Prefer single dashes (`-`) over em dashes.
- Prefer conciseness and brevity in code comments, commit messages, and prose as long as it does not sacrifice clarity or context.
- Keep it minimal: no features, options or abstractions nobody asked for.

# Project

PHP DNS API proxy for Hetzner Cloud DNS, compatible with [hetzner-dnsapi-proxy](https://github.com/0xFelix/hetzner-dnsapi-proxy) endpoints. Designed for deployment on shared webhosting.

## Stack

- PHP >= 8.5 (Composer platform pinned to 8.5, the lowest supported)
- `lkdevelopment/hetzner-cloud-php-sdk` v3 for Hetzner Cloud API
- `jeremykendall/php-domain-parser` v6 for FQDN splitting
- PHPUnit 13 for testing
- PHPStan (level max) and php-cs-fixer

## Layout

- `src/` - Application code (PSR-4 namespace `HetznerDnsapiProxy\`)
- `src/Handler/` - Endpoint handlers (Plain, NicUpdate, AcmeDns, HttpReq,
  DirectAdmin). All are wired in `public/index.php`; each is gated on its
  name being listed in the `endpoints` config option.
- `bin/` - Maintenance scripts (public suffix list download)
- `tests/Unit/` - Unit tests (no network calls)
- `tests/Integration/` - Integration tests with mock DNS service
- `public/` - Web root (index.php entry point, .htaccess)
- `.htaccess` (root) - only used when the document root is the project
  root; rewrites into `public/` and blocks the rest
- `Makefile` - test, config check, build and deploy
- `config/config.php` - Runtime config (gitignored, see `config/config.example.php`)
- `data/` - Downloaded public suffix list (auto-fetched by composer),
  plus runtime state files (app.log, token_bucket.json, rate_limit.json).
  Protected by `data/.htaccess` (`Require all denied`).

## Commands

- `make test` - Install dependencies and the public suffix list if needed,
  then `composer lint` (php-cs-fixer, PHPStan) and `composer test` (PHPUnit)
- `make config` - Validate `config/config.php`
- `make publish REMOTE=<rclone remote>:<path>` - Validate config, test,
  build and deploy (`REMOTE` can also be set in the ignored `deploy.env`)
- `composer fmt` - Apply code style fixes
- `composer audit` - Check dependencies for security advisories
- `vendor/bin/phpunit --testsuite Unit` - Run unit tests only
- `vendor/bin/phpunit --testsuite Integration` - Run integration tests only
- `php -S localhost:8080 -t public/` - Start dev server

Always run `make test` before submitting changes.
PHPStan runs at level `max`; do not lower it or add a baseline.

The public suffix list is fetched by composer's install hook. It is skipped
when the local copy is under 30 days old, and a failed download does not fail
the install when a copy already exists. Force a refresh with
`composer update-psl-force`.

## Security headers

`public/index.php` refuses plain HTTP with 403 and sends all security headers
(CSP, X-Frame-Options, nosniff, Referrer-Policy, Cache-Control, HSTS).
`.htaccess` files only do rewrites and access denial.

## Request handling

Handlers share the `Handler\AuthenticatesRequests` trait, which owns the
lockout check, credential extraction, authentication and failure accounting.
A handler overrides `extractCredentials()` (acme-dns uses API-key headers) or
`rejectUnauthenticated()` (DynDNS2 adds `badauth`) where it differs, and
supplies `rejectRateLimited()`, which the front controller also calls for the
global token-bucket rejection so both paths cannot drift.

Read superglobals through `Sanitize::asString()`, never directly: PHP decodes
`?hostname[]=x` into an array, and handing that to a string-typed validator
raises a TypeError.

All log output goes through `Logger`, which escapes control characters so one
entry stays on one line.

## Rate limiting and lockout

Per-client-IP token-bucket rate limiting (`TokenBucket`) and auth-failure
lockout (`RateLimiter`) are always enabled, keyed by `IpUtil::limitKey()`
(IPv6: per /64). Rejected requests are not logged. Both store state via `JsonStore`,
which holds `flock(LOCK_EX)` across the whole read-modify-write and **fails
closed** if the state file cannot be opened. Configuration is in `config/config.php`
(see `config/config.example.php` for available options and defaults).

`JsonStore` never unlinks its file; an empty map is a 0-byte file. Deleting it
ends the lock's protection, because a process that opened the path before the
unlink and takes the lock after it operates on an orphaned inode while a
newcomer locks a fresh one. Entries are narrowed on read, so a corrupt state
file degrades instead of crashing, and the map is capped at
`JsonStore::MAX_ENTRIES`.

## Client IP resolution

`ClientIp::fromServer()` returns `REMOTE_ADDR` by default. If
`client_ip_header` is configured, the forwarded header is only honored
when `REMOTE_ADDR` is listed in `trusted_proxies` - otherwise it is
ignored so clients cannot spoof the header to bypass rate limiting or
lockout. The resolved IP is passed to handlers and the logger.
