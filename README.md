# MyHealth

## Runtime and upgrade checks

The application targets PHP 8.5, FrankenPHP 1.14.0, Symfony 8.2 and API Platform 5.0.
The Dockerfile pins the base image tag and digest so CI and deployment use the reviewed runtime.
Dependabot can propose tag and digest updates; validate them with the checks below.
PHP 8.6 requires a separate compatibility review of the migration tools and PHP extensions.

API Platform 5.0 removes the unused, abandoned `doctrine/common` dependency required by
the 4.x components, so the normal Composer audit can pass without exceptions or ignored findings.
Production and disposable tests target PostgreSQL 19. The existing PostgreSQL 16
production data requires the [verified maintenance procedure](docs/postgres19.md)
before the first deployment; changing the Compose image alone does not migrate it.

Run the checks in a disposable environment, independent of the development and production databases:

```sh
docker compose -p myhealth-runtime-check -f compose.test.yaml up -d --build --wait
docker compose -p myhealth-runtime-check -f compose.test.yaml exec php composer check
docker compose -p myhealth-runtime-check -f compose.test.yaml exec php composer audit
docker compose -p myhealth-runtime-check -f compose.test.yaml exec php php bin/console doctrine:schema:validate
docker compose -p myhealth-runtime-check -f compose.test.yaml exec php composer test
docker compose -p myhealth-runtime-check -f compose.test.yaml down -v
```

The PHPUnit API suite resets application tables and rate limiter counters before every test.
It requires `APP_ENV=test` and `TEST_DATABASE_RESET=1`, supplied only by `compose.test.yaml`.
Run a single scenario with `composer test -- --filter testConcurrentRefreshConsumesTokenOnce`.
The tests use real HTTP requests to FrankenPHP, including concurrent requests. The test database lives in memory
and is discarded when its container is removed. `TEST_SUBNET` overrides the test network's
default `10.253.123.0/24` subnet if it conflicts with an existing network.
The test environment uses its own vendor/cache volumes and does not load local dotenv files.

For subsequent upgrades, change one runtime or dependency version at a time, then run
`composer rector`, review its diff, run `composer cs:fix` and repeat the checks above.
Rector applies PHP migration rules and Symfony rules selected from the installed dependencies;
PHP-CS-Fixer applies Symfony style and PHP 8.5 migration rules.
Historical database migrations retain their SQL; PHP runtime upgrades do not require new SQL migrations.

## Authentication and sessions

API routes require authentication by default, including the API entrypoint and
documentation. Only `POST /api/login`, `POST /api/register`, `POST /api/token/refresh`
and `GET`/`HEAD /api/health` are public, as listed in `config/packages/security.yaml`.
Add any new public endpoint explicitly before the default authenticated rule.

Missing or invalid bearer tokens return HTTP 401 with an `application/problem+json` body,
a `WWW-Authenticate: Bearer` challenge and `Cache-Control: no-store, private`.

Login and registration return `token`, `expiresAt`, `refreshToken`, `refreshExpiresAt`.
Dates use RFC 3339. The `token` field remains the access token for compatibility.
Send it as `Authorization: Bearer ...` to ordinary API endpoints. Each login creates
an independent device session. Both tokens contain 32 random bytes; the database
stores only their SHA-256 hashes.

Access tokens last 15 minutes (`ACCESS_TOKEN_TTL=900`). Refresh tokens expire after
90 days without renewal (`REFRESH_TOKEN_TTL=7776000`). These settings are PHP process
environment variables, measured in seconds. Every successful refresh starts a new
90-day inactivity window, allowing active mobile users to stay signed in without a
monthly password prompt. There is no additional absolute session lifetime.

Renew tokens without a password or an Authorization header:

```http
POST /api/token/refresh
Content-Type: application/ld+json
Accept: application/ld+json

{"refreshToken":"<current refresh token>"}
```

A 200 response contains the same four token fields as login. Renewal replaces both
tokens and retains the device session ID and creation date. The previous access token
stops working immediately. A refresh token cannot authenticate ordinary API requests,
and an access token cannot renew a session. Token responses use `Cache-Control: no-store`.

Refresh tokens are single-use. Used hashes remain associated with the session so
replaying any earlier refresh token revokes the whole session, including its latest
access and refresh tokens. Other device sessions remain active. Rotation runs in a
database transaction with row locks, serialized with password changes. Revocation on
replay is committed before the API returns 401.

The mobile client must:

- Store the refresh token in platform secure storage (Keychain on iOS or storage protected by Android Keystore); never store the password for automatic login.
- Use one shared refresh operation for parallel requests. Exclude login, registration and refresh from automatic 401 retries.
- Atomically replace the saved pair after renewal, then retry waiting API requests once with the new access token.
- Return to login if refresh returns 401. Malformed refresh input returns 422; throttling returns 429 with `Retry-After`.
- Avoid blindly retrying a used refresh token. If a successful rotation response is lost and the new token cannot be recovered, a new login is required under this strict replay policy.

Authenticated session endpoints (plain JSON):

- `GET /api/sessions`: list your active device sessions with `id`, `createdAt`, `expiresAt` (access deadline), `refreshExpiresAt` (inactivity deadline). Sessions remain listed while refresh is possible, even if the access token expired.
- `DELETE /api/sessions/{id}`: revoke one of your sessions; returns 204 (404 for a session you do not own).
- `DELETE /api/sessions`: revoke all your sessions, including the current one; returns 204.

Changing the password through `PATCH /api/user/edit` revokes all sessions in the same
database transaction, blocking both access and refresh. The client must discard its
pair and log in again after success. Profile edits without a password retain sessions.
`ApiTokenHandler` checks access expiration and session validity on every request.

Migration `Version20261121080000` removes legacy plaintext tokens and requires existing
clients to log in again. Migration `Version20261121090000` adds refresh expiration and
rotation history. Sessions created before the refresh migration retain their existing
access deadline but cannot gain refresh credentials without a new login. Rolling back
the refresh migration drops refresh credentials; rolling back the earlier migration
restores an empty legacy token column, never the old plaintext credentials.

The custom login processor consumes limits before checking credentials: 5 attempts per
IP + case-folded email and 50 per IP in 15 minutes. Registration permits 5 attempts per
IP per hour; refresh permits 60 per IP per minute. Successful attempts and rejected
credentials count too. Limits use Symfony Rate Limiter sliding windows and return 429
with `Retry-After`. They are set in `config/packages/rate_limiter.yaml`; client IPs use
Symfony's trusted proxy configuration. The default limiter cache and `flock` locks share
state between workers on one application instance. Clearing the limiter cache or
replacing the container resets these counters; multiple application instances require
a shared cache and lock backend.

The PHPUnit suite covers simultaneous sessions, hashed storage, expiration,
rotation, replay (including parallel refresh requests), session ownership/revocation,
password changes, rate limits, collection pagination and user isolation.
Tests prepare their own data and can run individually or in random order.
`composer check` runs static quality checks; `composer test` runs the API suite
against the disposable stack described above.

Implementation references: [Symfony access token handlers](https://symfony.com/doc/current/security/access_token.html),
[Symfony Rate Limiter](https://symfony.com/doc/current/rate_limiter.html), and
[RFC 9700 refresh token protection](https://www.rfc-editor.org/rfc/rfc9700.html#section-4.14).

## Measurement timestamps

`datetime` in heart/weight parameters and `performedAt` in exercise sessions are
UTC RFC 3339 timestamps, for example `2026-12-04T22:58:33+00:00`. POST responses and
collection responses use the same format. Clients must parse the offset and convert
the instant to the device timezone before formatting both the time and the date.
For example, this instant is `05.12.2026 03:58:33` in `Asia/Yekaterinburg`.

This replaces the ambiguous `YYYY-MM-DD HH:mm:ss` response format in the existing
fields. Clients using string splitting or a timezone-free date parser must update.
Stored measurement values remain UTC; no database migration or extra field is needed.

## Deployment

See [Forgejo CI and production deployment](docs/deployment.md) for required merge checks,
the shared job queue, server setup and the manual deployment button.

See [Dependabot recommendations from GitHub](docs/dependabot.md) for activation,
coverage limits and importing updates into Forgejo.

## Symfony Docker template

A [Docker](https://www.docker.com/)-based installer and runtime for the [Symfony](https://symfony.com) web framework,
with [FrankenPHP](https://frankenphp.dev) and [Caddy](https://caddyserver.com/) inside!

![CI](https://github.com/dunglas/symfony-docker/workflows/CI/badge.svg)

## Getting Started

1. If not already done, [install Docker Compose](https://docs.docker.com/compose/install/) (v2.10+)
2. Run `docker compose build --pull --no-cache` to build fresh images
3. Run `docker compose up --wait` to set up and start a fresh Symfony project
4. Open `https://localhost` in your favorite web browser and [accept the auto-generated TLS certificate](https://stackoverflow.com/a/15076602/1352334)
5. Run `docker compose down --remove-orphans` to stop the Docker containers.

## Features

- Production, development and CI ready
- Just 1 service by default
- Blazing-fast performance thanks to [the worker mode of FrankenPHP](https://frankenphp.dev/docs/worker/)
- [Installation of extra Docker Compose services](docs/extra-services.md) with Symfony Flex
- Automatic HTTPS (in dev and prod)
- HTTP/3 and [Early Hints](https://symfony.com/blog/new-in-symfony-6-3-early-hints) support
- Real-time messaging thanks to a built-in [Mercure hub](https://symfony.com/doc/current/mercure.html)
- [Vulcain](https://vulcain.rocks) support
- Native [XDebug](docs/xdebug.md) integration
- Super-readable configuration

**Enjoy!**

## Docs

1. [Options available](docs/options.md)
2. [Using Symfony Docker with an existing project](docs/existing-project.md)
3. [Support for extra services](docs/extra-services.md)
4. [Deploying in production](docs/production.md)
5. [Debugging with Xdebug](docs/xdebug.md)
6. [TLS Certificates](docs/tls.md)
7. [Using MySQL instead of PostgreSQL](docs/mysql.md)
8. [Using Alpine Linux instead of Debian](docs/alpine.md)
9. [Using a Makefile](docs/makefile.md)
10. [Updating the template](docs/updating.md)
11. [Troubleshooting](docs/troubleshooting.md)

## License

Symfony Docker is available under the MIT License.

## Credits

Created by [Kévin Dunglas](https://dunglas.dev), co-maintained by [Maxime Helias](https://twitter.com/maxhelias) and sponsored by [Les-Tilleuls.coop](https://les-tilleuls.coop).
