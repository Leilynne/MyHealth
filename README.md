# MyHealth

## Runtime and upgrade checks

The application targets PHP 8.5, FrankenPHP 1.13.6 and Symfony 8.1.
The Dockerfile pins the base image tag and digest so CI and deployment use the reviewed runtime.
Dependabot can propose tag and digest updates; validate them with the checks below.
PHP 8.6 is not enabled until an official FrankenPHP image and the migration tooling support it.

Run the checks in a disposable environment, independent of the development and production databases:

```sh
docker compose -p myhealth-runtime-check -f compose.test.yaml up -d --build --wait
docker compose -p myhealth-runtime-check -f compose.test.yaml exec php composer check
docker compose -p myhealth-runtime-check -f compose.test.yaml exec php composer audit
docker compose -p myhealth-runtime-check -f compose.test.yaml exec php php bin/console doctrine:schema:validate
docker compose -p myhealth-runtime-check -f compose.test.yaml exec php php tests/runtime-smoke.php
docker compose -p myhealth-runtime-check -f compose.test.yaml down -v
```

The smoke check creates test users and weight records. The test database lives in memory
and is discarded when its container is removed. `TEST_SUBNET` overrides the test network's
default `10.253.123.0/24` subnet if it conflicts with an existing network.
The test environment uses its own vendor/cache volumes and does not load local dotenv files.

For subsequent upgrades, change one runtime or dependency version at a time, then run
`composer rector`, review its diff, run `composer cs:fix` and repeat the checks above.
Rector applies PHP migration rules and Symfony rules selected from the installed dependencies;
PHP-CS-Fixer applies Symfony style and PHP 8.5 migration rules.
Historical database migrations retain their SQL; PHP runtime upgrades do not require new SQL migrations.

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
