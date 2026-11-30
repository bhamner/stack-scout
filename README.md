# Stack Scout

Stack Scout is a local-first application health check CLI. It is meant to run the checks that are due and report a concise, actionable result, without a Laravel application, database, account, or hosted service.

Health checks do not run yet. Milestone 0 is complete: the executable prints help and its version. Milestone A has started with the domain model, configuration validation, and an offline synthetic provider used by tests. `init`, `check`, and `status` are not available yet. Do not treat a successful `--help` or `--version` run as a health result.

The package is not published on Packagist.

## Requirements

- PHP 8.3 or newer
- Composer 2

Verified locally with PHP 8.3 and PHP 8.4. Continuous integration runs the same two versions. The PHP minimum stays 8.3.

Runtime dependencies:

- `symfony/console` ^7.4. Symfony Console 8 requires PHP 8.4.
- `symfony/yaml` ^7.4, to parse project configuration. Symfony YAML 8 requires PHP 8.4.

Development dependencies:

- `pestphp/pest` ^4.7. Pest 5 requires PHP 8.4.
- `phpstan/phpstan` ^2.1
- `laravel/pint` ^1.32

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

Milestone 0 is complete. The current Milestone A slice validates configuration and defines normalized results. There is no execution engine, result store, or live provider. The synthetic provider exists for tests and is not a scanner.

## Documents

- [Product requirements](docs/PRODUCT.md)
- [Technical architecture](docs/ARCHITECTURE.md)
- [MVP roadmap](docs/ROADMAP.md)

## License

[MIT](LICENSE). Copyright (c) 2026 Brian Hamner.
