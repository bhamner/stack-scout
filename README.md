# Stack Scout

Stack Scout is a local-first application health check CLI. It runs the checks that are due and reports a concise, actionable result, without a Laravel application, database, account, or hosted service.

`init` writes `stack-scout.yaml`. When `composer.json` or `composer.lock` is present, it enables `security.composer`. When `package.json`, `package-lock.json`, or `npm-shrinkwrap.json` is present, it enables `security.npm`. Each check runs a read-only audit and caches the result for 24 hours. Model checks are not implemented, so they are not enabled. A successful run is not a guarantee that the application is secure.

Add `.stack-scout/` to `.gitignore`. `init` prints that reminder and does not edit the ignore file for you. `init` does not overwrite an existing `stack-scout.yaml`.

The package is not published on Packagist.

## Requirements

- PHP 8.3 or newer
- Composer 2.4 or newer on `PATH` for the Composer audit check. Verified with Composer 2.4 and Composer 2.11.
- npm 8 or newer on `PATH` for the npm audit check. Verified with npm 10.9.9.

Verified locally with PHP 8.3 and PHP 8.4. Continuous integration runs the same two versions. The PHP minimum stays 8.3.

Runtime dependencies:

- `symfony/console` ^7.4. Symfony Console 8 requires PHP 8.4.
- `symfony/yaml` ^7.4, to parse project configuration. Symfony YAML 8 requires PHP 8.4.
- `composer/semver` ^3.4, to compare versions when an advisory names a fixed release.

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

## Composer audit

`init` adds this check when it finds `composer.json` or `composer.lock`:

```yaml
checks:
  security.composer:
    provider: composer-audit
    enabled: true
    interval: 1d
    timeout: 30s
    invalidate_on:
      - composer.json
      - composer.lock
    options:
      scope: all
      include_dev: true
```

`1d` is 24 hours. `scope: direct` reports only packages named in `require` and `require-dev`. `include_dev: false` omits packages that are only in `packages-dev` and passes `--no-dev` to Composer.

If `stack-scout.yaml` already exists, add that block yourself. `init` will not overwrite it. Then run:

```sh
stack-scout check --project=/path/to/project
stack-scout status --project=/path/to/project
```

The check runs:

```text
composer --no-interaction --no-plugins --no-scripts --no-ansi audit --locked --format=json
```

It does not install or update dependencies, and it does not run Composer plugins or scripts. Composer sends locked package names and versions to the repositories configured for the project, normally `repo.packagist.org`.

Composer 2.4 returns advisories as JSON and uses the affected-package count as its exit code. Composer 2.11 returns `0` when the audit is clean and `1` when findings or abandoned packages fail its policy. A non-zero exit with a JSON `advisories` object is a completed scan. A non-zero exit without that JSON is a scanner failure, not a clean result.

Severity is taken from Composer when it is `low`, `medium`, `high`, or `critical`. Any other or missing severity stays `unknown`. Abandoned packages are reported separately from vulnerabilities. A fixed version is recommended only when the advisory names a stable release that is outside every affected range for that package, is a newer release in the same compatibility line, and satisfies the root or parent constraints. Otherwise the report keeps the advisory link and says a compatible fix was not verified.

Ignored advisories that Composer returns are still shown. If Composer is configured to ignore advisories but does not list them, or if an advisory source is unreachable, or if vulnerability auditing is disabled with `config.policy` or `COMPOSER_POLICY`, coverage is incomplete. `status` reads the cache and does not run Composer.

## npm audit

`init` adds this check when it finds `package.json`, `package-lock.json`, or `npm-shrinkwrap.json`:

```yaml
checks:
  security.npm:
    provider: npm-audit
    enabled: true
    interval: 1d
    timeout: 30s
    invalidate_on:
      - package.json
      - package-lock.json
      - npm-shrinkwrap.json
    options:
      scope: all
      include_dev: true
```

`1d` is 24 hours. `scope: direct` reports packages declared by the root project and by workspace packages recorded in the lockfile. `include_dev: false` omits packages the lockfile marks as development dependencies and passes `--omit=dev` to npm.

If `stack-scout.yaml` already exists, add that block yourself. `init` will not overwrite it. A project that already has `security.composer` can keep that block and add `security.npm` beside it. Then run:

```sh
stack-scout check --project=/path/to/project
stack-scout status --project=/path/to/project
```

The check runs:

```text
npm --ignore-scripts audit --json --package-lock-only
```

It does not install or update dependencies, and it does not run `npm audit fix` or package lifecycle scripts. When both lockfiles exist, npm and Stack Scout read `npm-shrinkwrap.json`. npm sends locked package names and versions to the registry configured for the project, normally `registry.npmjs.org`, through the bulk advisory endpoint. If that endpoint is unavailable, npm may send a dependency tree to its legacy quick-audit endpoint.

npm 8 and newer return audit report version 2. npm exits `1` when findings meet its audit level. A non-zero exit with that JSON document is a completed scan. A non-zero exit without it, including a network failure or a registry that does not support audit, is a scanner failure, not a clean result. Lockfile versions other than 2 and 3 are unsupported. A vulnerability npm reports for a package path that is not in the lockfile makes coverage incomplete. The declared version range is never used as an installed version.

Severity is taken from npm when it is `info`, `low`, `moderate`, `high`, or `critical`. `moderate` is reported as `medium`. Any other or missing severity stays `unknown`, with npm's original text preserved. Deprecated packages are read from the lockfile `deprecated` field and reported separately from vulnerabilities. A fixed version is recommended only when npm names a stable release for that package, the release is not a breaking major upgrade, it is outside every affected range for that package, it is a newer release in the same compatibility line, and it satisfies the root or parent constraints. A breaking upgrade is shown as evidence and is not the preferred release. Otherwise the report keeps the advisory link and says a compatible fix was not verified.

This is not a Snyk scan. Advisories come from the npm registry's copy of the GitHub Advisory Database. `status` reads the cache and does not run npm. Composer and npm keep separate cache records. Changing one lockfile does not refresh the other check.

## Status

Milestone 0, the execution engine, the Composer audit provider, and the npm audit provider are complete. Model providers are not implemented.

## Documents

- [Product requirements](docs/PRODUCT.md)
- [Technical architecture](docs/ARCHITECTURE.md)
- [MVP roadmap](docs/ROADMAP.md)

## License

[MIT](LICENSE). Copyright (c) 2026 Brian Hamner.
