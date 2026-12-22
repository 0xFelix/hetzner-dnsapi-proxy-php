# hetzner-dnsapi-proxy-php

PHP DNS API proxy for Hetzner Cloud DNS. Compatible with
[hetzner-dnsapi-proxy](https://github.com/0xFelix/hetzner-dnsapi-proxy)
endpoints. Designed for deployment on shared webhosting with Apache and
mod_rewrite.

## Endpoints

| Method | Path | Auth | Protocol |
|--------|------|------|----------|
| GET | `/plain/update` | Basic Auth | Custom |
| GET | `/nic/update` | Basic Auth | DynDNS2 |
| POST | `/acmedns/update` | `X-Api-User` / `X-Api-Key` | acme-dns |
| POST | `/httpreq/present`, `/httpreq/cleanup` | Basic Auth | lego httpreq |
| GET | `/directadmin/CMD_API_*` | Basic Auth | DirectAdmin |

Endpoints are selectively enabled via the `endpoints` config option. Only
enable what you actually use.

## Requirements

- Webspace: PHP >= 8.5, Apache with mod_rewrite
- Locally: PHP >= 8.5, Composer, make, rclone (for deploying)

## Setup

```sh
git clone https://github.com/0xFelix/hetzner-dnsapi-proxy-php.git
cd hetzner-dnsapi-proxy-php
make test   # installs dependencies and the public suffix list, runs all checks
```

## Configuration

Copy the sample config and edit it:

```sh
cp config/config.example.php config/config.php
```

### API token

Set `token` to your Hetzner Cloud API token. Treat this as a secret - it
grants full DNS control over your Hetzner Cloud project.

### Passwords

Passwords are stored as plaintext in `config/config.php`. Since the file also contains
the Hetzner API token, it must be kept secret regardless - see the security
checklist below.

### Endpoint selection

By default all endpoints are enabled. To restrict:

```php
'endpoints' => ['plain'],
```

Only enable the endpoints you actually use. Fewer endpoints means less attack
surface.

### Hostnames

Hostname matching is case-insensitive, so `Www.Example.com` and
`WWW.EXAMPLE.COM` both resolve against a configured `*.example.com`. Domains
in `config/config.php` are lowercased the same way.

Hostnames with empty labels are rejected, which includes a trailing dot
(`www.example.com.`) and doubled dots (`www..example.com`).

### Rate limiting and auth-failure lockout

Both features are always enabled and work per client IP (per /64 network for
IPv6). Rejected requests are not logged; a new lockout is.

**Token-bucket rate limiting** throttles all requests. Excess requests get
HTTP 429 with a `Retry-After` header; `/nic/update` answers HTTP 200 with the
DynDNS2 `abuse` token instead, like the Go project. A locked-out client gets
the same response.

| Option | Default | Description |
|--------|---------|-------------|
| `rate_limit_rps` | `5.0` | Tokens refilled per second |
| `rate_limit_burst` | `10` | Maximum burst size |
| `rate_limit_idle_seconds` | `600` | Seconds before idle bucket is removed |

**Auth-failure lockout** locks out a client IP after repeated auth failures.
A successful auth does not clear the counter; failures expire after the window.

| Option | Default | Description |
|--------|---------|-------------|
| `lockout_max_attempts` | `10` | Failures before lockout |
| `lockout_duration_seconds` | `3600` | Lockout duration |
| `lockout_window_seconds` | `900` | Window for counting failures |

### Reverse proxy / forwarded client IP

If requests reach the proxy via a CDN or shared-hosting front-end, set
`trusted_proxies` to the IP(s) of the front-end and `client_ip_header` to
the header they use. The forwarded header is only honored when
`REMOTE_ADDR` is in `trusted_proxies`; otherwise it is ignored so clients
cannot spoof it to bypass rate limiting or lockout.

```php
'trusted_proxies' => ['203.0.113.10'],
'client_ip_header' => 'X-Forwarded-For',
```

### Example config

```php
<?php

return [
    'token' => 'your-hetzner-cloud-api-token',
    'record_ttl' => 60,
    'endpoints' => ['plain'],
    'users' => [
        [
            'username' => 'alice',
            'password' => 'alices-password',
            'domains' => ['example.com', '*.example.com'],
        ],
    ],
];
```

## Deployment

### Security checklist

Before deploying, verify:

- [ ] `config/config.php` uses a real API token (not the placeholder)
- [ ] Only needed endpoints are enabled
- [ ] `config/config.php` is not committed to version control
- [ ] The webserver does not serve `config/config.php` directly (the `.htaccess`
      files handle this for Apache)
- [ ] The webserver does not serve `data/` (`data/.htaccess` denies it; the
      directory holds the request log, rate-limit buckets and lockout counters)

### Deploy via rclone

Set up an rclone remote for your webspace once (`rclone config`, e.g. SFTP),
then:

```sh
make publish REMOTE=myhost:/home/user/dnsapi
```

To avoid typing it each time, put `REMOTE=myhost:/home/user/dnsapi` into a
file `deploy.env` (ignored by git).

`make publish`:

1. stops if `config/config.php` is missing or invalid (e.g. still has the
   placeholder token); `make config` runs this check alone,
2. runs all tests and stops if any fail,
3. builds `build/` with the runtime files, the config, the public suffix list
   and production dependencies only,
4. syncs `build/` to the remote with `rclone sync`.

Your local `config/config.php` is the source of truth: edit it and run
`make publish`. Remote files that are not in `build/` are deleted, except
the runtime state in `data/` (log, rate limit and lockout files).

**Upgrading from a version with `config.php` in the project root:** move it
to `config/config.php` before deploying. The deploy removes the old file
from the server.

Without rclone, run `make build` and upload `build/` with any tool, never
deleting the files in `data/` on the server.

### Webserver setup

**Document root points to `public/` (preferred):**
Point your domain's document root directly to the `public/` directory.

**Document root points to the project root:**
The root `.htaccess` rewrites all requests into `public/` and blocks the
other directories. The downside: config, vendor and `data/` are then inside
the web root and protected only by `.htaccess`. If it ever stops being
applied (other hoster, nginx, `AllowOverride None`), `data/app.log` and the
rate limit files become downloadable. `config/config.php` is executed, not
shown.

**CGI/FastCGI (common on shared hosting):**
The `public/.htaccess` includes `CGIPassAuth On` to pass Basic Auth headers
through to PHP. This is required on most shared hosting where PHP runs as
CGI/FastCGI.

### Post-deployment verification

Test with curl (adjust URL and credentials):

```sh
# Plain update
curl -u alice:yourpassword "https://dns.example.com/plain/update?hostname=test.example.com&ip=1.2.3.4"

# DynDNS2 update
curl -u alice:yourpassword "https://dns.example.com/nic/update?hostname=test.example.com&myip=1.2.3.4"
```

Expected responses:
- `200` with no body (plain) or `good 1.2.3.4` (nic/update) on success
- `400` on malformed input
- `401` on auth failure
- `403` on domain permission failure
- `429` when throttled or locked out (`/nic/update`: `200` with `abuse`)

`data/app.log` records each request. It rotates to `app.log.1` at 5 MB.

## Development

```sh
make test     # installs dependencies, checks code style, runs PHPStan and PHPUnit
make config   # validates config/config.php
composer fmt  # applies code style fixes
php -S localhost:8080 -t public/
```

A devcontainer (`.devcontainer/`) and CI (`.github/workflows/ci.yml`, PHP 8.5
and 8.6) run the same `make test`; CI also runs `composer audit`.

The public suffix list in `data/` is fetched by composer's install hook. It is
skipped when the local copy is under 30 days old, and a failed download does
not fail the install when a copy already exists. Force a refresh with
`composer update-psl-force`.

## License

MIT
