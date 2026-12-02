# Stack Scout

Stack Scout is a local-first application health check CLI. It is meant to run the checks that are due and report a concise, actionable result, without a Laravel application, database, account, or hosted service.

`init` writes `stack-scout.yaml` without enabling a provider that is not implemented. `check` runs the due checks and `status` reads the cache. This build has no Composer, npm, or model provider, so an initialized project reports that no checks are configured. A successful run is not a vulnerability scan.

Add `.stack-scout/` to `.gitignore`. `init` prints that reminder and does not edit the ignore file for you.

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
php bin/stack-scout init --project=/path/to/project
php bin/stack-scout check --project=/path/to/project
php bin/stack-scout status --project=/path/to/project
composer test
composer analyse
composer lint
composer check
```

`composer check` runs the test, static analysis, and formatting scripts. Tests are offline and do not call external services.

## Status

Milestone 0 and the Milestone A execution engine are complete. Results are stored under `.stack-scout/`. The synthetic provider exists for tests and is not a scanner. Live package and model providers are the next milestone.

## Documents

- [Product requirements](docs/PRODUCT.md)
- [Technical architecture](docs/ARCHITECTURE.md)
- [MVP roadmap](docs/ROADMAP.md)

## License

[MIT](LICENSE). Copyright (c) 2026 Brian Hamner.
