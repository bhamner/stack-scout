# Stack Scout

Stack Scout is a local-first application health check CLI. It is meant to run the checks that are due and report a concise, actionable result, without a Laravel application, database, account, or hosted service.

Health checks do not exist yet. This repository is the Milestone 0 scaffold: an installable Symfony Console application with help and version output. `init`, `check`, and `status` are later milestones. Do not treat a successful `--help` or `--version` run as a health result.

The package is not published on Packagist.

## Requirements

- PHP 8.3 or newer
- Composer 2

Verified locally with PHP 8.3 and PHP 8.4. Continuous integration runs the same two versions.

Runtime dependencies for this milestone:

- `symfony/console` ^7.4, because Symfony Console 8 requires PHP 8.4
- `pestphp/pest` ^4.7, because Pest 5 requires PHP 8.4
- `phpstan/phpstan` ^2.1
- `laravel/pint` ^1.32

The PHP minimum stays 8.3.

## Development

```sh
composer install
php bin/stack-scout --help
php bin/stack-scout --version
composer test
composer analyse
composer lint
composer check
```

`composer check` runs the test, static analysis, and formatting scripts. Tests are offline and do not call external services.

## Status

Milestone 0 only. There is no configuration loader, execution engine, result store, or provider.

## Documents

- [Product requirements](docs/PRODUCT.md)
- [Technical architecture](docs/ARCHITECTURE.md)
- [MVP roadmap](docs/ROADMAP.md)

## License

[MIT](LICENSE). Copyright (c) 2026 Brian Hamner.
