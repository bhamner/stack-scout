# Stack Scout

Stack Scout is a local-first application health check CLI. It runs the checks that are due and reports a concise, actionable result, without a Laravel application, database, account, or hosted service.

**Collect comprehensively. Report selectively.** Scans normalize every finding; human output respects `policy.report_on`, groups advisories by package, and keeps JSON complete for tooling.

`init` writes `stack-scout.yaml`. When `composer.json` or `composer.lock` is present, it enables `security.composer`. When `package.json`, `package-lock.json`, or `npm-shrinkwrap.json` is present, it enables `security.npm`. When `composer.json` or `package.json` is present, it enables `lifecycle.models`. A configuration written before that check existed still runs it: Stack Scout supplies the default unless `lifecycle.models` is already present, including when it is set to `enabled: false`. Each check caches a complete result for 24 hours. A successful security run is not a guarantee that the application is secure, and local AI discovery is not provider verification.

Add `.stack-scout/` to `.gitignore`. `init` prints that reminder and does not edit the ignore file for you. `init` does not overwrite an existing `stack-scout.yaml`.

The package is not published on Packagist.

## Requirements

- PHP 8.3 or newer
- Composer `>=2.4.1 <2.12.0` on `PATH` for the Composer audit check. Verified with Composer 2.4.1 and Composer 2.11.4.
- npm 8 or newer on `PATH` for the npm audit check. Verified with npm 10.9.9.

Verified locally with PHP 8.3 and PHP 8.4. Continuous integration runs the same two versions. The PHP minimum stays 8.3.

Runtime dependencies:

- `symfony/console` ^7.4. Symfony Console 8 requires PHP 8.4.
- `symfony/yaml` ^7.4, to parse project configuration. Symfony YAML 8 requires PHP 8.4.
- `symfony/http-client` ^7.4, to call an official model-list endpoint when an AI lifecycle check is due.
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

## Output

`check` and `status` share the same renderers. Exit codes come from `policy.fail_on` and incomplete-coverage rules; they do not change with output mode.

| Mode | Flag | Use |
|------|------|-----|
| Default | _(none)_ | Grouped packages, severity counts, upgrade hints, check health, one-line summary |
| Quiet | `-q` / `--quiet` | Actionable findings and coverage failures only; ideal for agents and CI logs |
| Verbose | `-v` | Per-advisory detail, remediation, and safe diagnostics (`-vv` for more Symfony verbosity) |
| Transitive | `--transitive` | Presentation only: list vulnerable transitive packages under the direct dependency that introduces them |
| JSON | `--format=json` | Full structured report; no ANSI; not combinable with quiet |

### Before and after (illustrative)

**Default — after** (`report_on: critical`):

```text
STACK SCOUT
────────────────────────────────────────────────────────────

✓ Composer scan                                Cached · 35m ago
✓ npm scan                                     Cached · 35m ago

REQUIRES ATTENTION

[COMPOSER] laravel/framework                         CRITICAL
  Installed: 13.25.0
  Critical fix candidate: 13.27.0
  1 critical · 10 unknown · 29 lower severity

────────────────────────────────────────────────────────────

UNCLASSIFIED SEVERITY

[COMPOSER] aws/aws-sdk-php                           1 unknown

────────────────────────────────────────────────────────────

1 blocking finding                                     EXIT 1
35 lower-severity advisories omitted
2 cached checks · 0 scans executed
Use --transitive or --verbose for details.
```

**Default — before** (same project, one line per vulnerable package, no direct rollup):

```text
critical  lodash@4.17.20  critical×1  security.npm
critical  minimist@1.2.0  high×1  security.npm
critical  example/http-client@1.2.0  critical×1  security.composer
  …
```

**`--transitive` — after** (excerpt):

```text
[NPM] critical
  my-app
  @2.0.0
  critical×1 high×2
  ↳ critical
    lodash
    @4.17.20
    critical×1
  ↳ high
    minimist
    @1.2.0
    high×1
```

**Quiet — after** (clean):

```text
OK — no reportable findings at critical+
```

**Quiet — after** (actionable):

```text
[COMPOSER] example/http-client                         CRITICAL
  Installed: 1.2.0
  Critical fix candidate: 1.2.3
  CVE-2024-1  https://github.com/advisories/GHSA-xxxx

1 blocking finding  ·  EXIT 1
```

**Verbose — after** (excerpt):

```text
STACK SCOUT
────────────────────────────────────────────────

[COMPOSER] critical
  example/http-client
  @1.2.0
  critical×1 high×1
  security.composer
  upgrade → 1.2.3 (compatible on this package)
  security.composer:CVE-2024-1:example/http-client:1.2.0
  advisory CVE-2024-1
  https://github.com/advisories/GHSA-xxxx
  advisory fix 1.2.3, 2.0.0
  preferred 1.2.3
```

Terminal presentation uses Symfony Console styles only: bold uppercase STACK SCOUT branding, muted uppercase section headings, colored ecosystem prefixes (cyan NPM, purple Composer), bold package names, and background badges for critical/high/medium severities only. Scan status, counts, and footers stay muted; fix candidates use a muted label with a green version. Output follows `--ansi`, `--no-ansi`, and `NO_COLOR`, with plain-text fallbacks when decoration is off. Quiet and JSON modes stay free of ANSI.

**JSON — unchanged contract** (all findings, including below `report_on`):

```json
{
  "findings": [
    { "id": "security.composer:CVE-2024-1:example/http-client:1.2.0", "severity": "critical" },
    { "id": "security.composer:CVE-2024-2:example/http-client:1.2.0", "severity": "high" }
  ],
  "policy": { "fail_on": "critical", "exit_code": 1 }
}
```

Lower-severity advisories omitted from default text appear in the summary line (`N advisories below critical`) and in JSON. Use `-v` to list them in the terminal.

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
composer --no-interaction --no-plugins --no-scripts --no-ansi --working-dir=<project> audit --locked --format=json
```

It does not install or update dependencies, and it does not run Composer plugins or scripts. Composer sends locked package names and versions to the repositories configured for the project, normally `repo.packagist.org`.

Stack Scout sets `COMPOSER` to the project's `composer.json` for that process. An inherited `COMPOSER` value cannot point the audit at a different manifest or lockfile. The files Composer reads are the `composer.json` and `composer.lock` that are fingerprinted. `COMPOSER_POLICY` and `COMPOSER_AUDIT_ABANDONED` are part of the cache key. `COMPOSER_AUTH` and `auth.json` are left available to Composer and are not written to the cache. A policy value that is not one of the known modes is not stored; it invalidates the cache once, as an unrecognized value, rather than as the raw text.

Composer 2.4.1 returns advisories as JSON and uses the affected-package count as its exit code. Composer 2.11.4 returns `0` when the audit is clean and `1` when findings or abandoned packages fail its policy. Composer 2.4.0 writes a PHP 8.4 deprecation to stdout ahead of the JSON, so it is outside this range. A non-zero exit with a JSON `advisories` object is a completed scan. A non-zero exit without that JSON is a scanner failure, not a clean result.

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

`1d` is 24 hours. `scope: direct` reports an advisory only when the locked package named by that advisory is a direct dependency of the root project or of a workspace package recorded in the lockfile. A direct dependency that is affected only because it depends on a vulnerable package does not become its own finding, and that transitive advisory is omitted. Use `scope: all` to see it. `include_dev: false` omits packages the lockfile marks as development dependencies.

If `stack-scout.yaml` already exists, add that block yourself. `init` will not overwrite it. A project that already has `security.composer` can keep that block and add `security.npm` beside it. Then run:

```sh
stack-scout check --project=/path/to/project
stack-scout status --project=/path/to/project
```

The check runs:

```text
npm --ignore-scripts audit --json --package-lock-only --include=prod --include=dev --include=optional --include=peer --production=false --no-also
```

When development dependencies are excluded, the command uses `--omit=dev --include=prod --include=optional --include=peer --production=true --dev=false --no-also` instead. Those flags are the coverage contract. npm 11 still accepts them and may warn that `--production` and `--dev` are deprecated. That warning is not an audit failure. `NODE_ENV`, `npm_config_omit`, `npm_config_include`, `npm_config_production`, `npm_config_only`, `npm_config_dev`, `npm_config_optional`, `npm_config_also`, `npm_config_workspace`, and `npm_config_global` are removed from the npm process so inherited configuration cannot silently drop requested dependency types or limit the audit to one workspace. A project, user, or global `.npmrc` that sets `workspace` still filters npm's audit; Stack Scout reports that coverage as incomplete.

It does not install or update dependencies, and it does not run `npm audit fix` or package lifecycle scripts. When both lockfiles exist, npm and Stack Scout read `npm-shrinkwrap.json`. npm sends locked package names and versions to the registry configured for the project, normally `registry.npmjs.org`, through the bulk advisory endpoint. If that endpoint is unavailable, npm may send a dependency tree to its legacy quick-audit endpoint.

Project `.npmrc`, the user `.npmrc`, the global `.npmrc` next to the `npm` executable, and `npm_config_*registry` environment variables are part of the cache key. Authentication tokens, passwords, and userinfo in registry URLs are removed before that key is calculated and are not written to the cache. Changing only a token does not refresh a cached result. A default global `.npmrc` is included when it is the `etc/npmrc` file beside the `npm` found on `PATH`.

npm 8 and newer return audit report version 2. npm exits `1` when findings meet its audit level. A non-zero exit with that JSON document is a completed scan. A non-zero exit without it, including a network failure or a registry that does not support audit, is a scanner failure, not a clean result. Lockfile versions other than 2 and 3 are unsupported. A vulnerability npm reports for a package path that is not in the lockfile makes coverage incomplete. The declared version range is never used as an installed version.

Severity is taken from npm when it is `info`, `low`, `moderate`, `high`, or `critical`. `moderate` is reported as `medium`. Any other or missing severity stays `unknown`, with npm's original text preserved. Deprecated packages are read from the lockfile `deprecated` field and reported separately from vulnerabilities. A string in npm's `via` list names another package in the dependency chain. It is recorded on that package's advisory as chain remediation, including an upgrade npm reports for the dependent package. It does not create a second finding for the same advisory.

A fixed version is recommended only when npm names a stable release for that package, the release is not a breaking major upgrade, it is outside every affected range for that package, it is a newer release in the same compatibility line, and every parent that resolves to the installed copy has a comparable version constraint that the release satisfies. Hoisted and shared copies must satisfy every such parent, including peer requirements recorded in the lockfile. A git, file, link, or workspace requirement means the constraints are not established, so the upgrade is not called compatible. A breaking upgrade is shown as evidence and is not the preferred release. Otherwise the report keeps the advisory link and says a compatible fix was not verified.

This is not a Snyk scan. Advisories come from the npm registry's copy of the GitHub Advisory Database. `status` reads the cache and does not run npm. Composer and npm keep separate cache records. Changing one lockfile does not refresh the other check.

## AI model lifecycle

`init` adds this check when `composer.json` or `package.json` exists. It does not wait for a recognized SDK, and it does not write a credential. If an older `stack-scout.yaml` has no `lifecycle.models` entry, `check` and `status` run the default anyway. They do not rewrite the file. Set `enabled: false` on that check to turn it off.

The scan line stays next to the Composer and npm lines. `No AI SDK` means manifest discovery finished and did not contact a provider. `Unconfigured` means an SDK is present and no model id was found. `Checked` means a model was compared with provider lifecycle data. `Credentials missing`, `Unavailable`, `Cached`, and `Disabled` are separate. A green check is used only after lifecycle metadata was checked. The AI INTEGRATIONS section stays visible when discovery finds nothing actionable.

```yaml
checks:
  lifecycle.models:
    provider: model-lifecycle
    enabled: true
    interval: 1d
    timeout: 15s
    invalidate_on:
      - composer.json
      - package.json
    options:
      credentials:
        openai: env:OPENAI_API_KEY
```

`1d` is 24 hours. Discovery reads Composer `require` and `require-dev`, and npm `dependencies`, `devDependencies`, and `optionalDependencies`. A recognized package is evidence of a potential integration. It is not proof that a provider or model is used. When no model id is found, the report lists those packages and says that model usage has not been established.

Provider-specific packages for OpenAI, Anthropic, and Gemini select that provider for model discovery. Multi-provider packages (`laravel/ai`, `prism-php/prism`, and the npm package `ai`) do not by themselves mean every supported provider is used. `options.providers` can name `openai`, `anthropic`, or `gemini` when no package is present.

After the packages are known, Stack Scout reads model variables. The defaults are `OPENAI_MODEL`, `ANTHROPIC_MODEL`, and `GEMINI_MODEL`. A process value wins over the same name in the project's `.env` file. Only those names, or names you configure, are read. The file is not executed and is not saved into the cache.

```yaml
options:
  models:
    openai:
      - env:OPENAI_MODEL
      - env:OPENAI_MINI_MODEL
  credentials:
    openai: env:OPENAI_API_KEY
```

Omit `models` to use the registry's default variable for each detected provider. Names under `models` are added to those defaults. A value may contain one model id or several separated by commas. An empty value is treated as missing.

`options.packages` can add a project package. It cannot replace a package already in the registry. `options.registry_refresh` defaults to `7d`.

The recognized packages and model variables are a versioned JSON document shipped with Stack Scout. `registry update` downloads a newer compatible document from the Stack Scout repository. The bundled file is used offline and whenever a download is missing or rejected. Downloaded copies are stored for the user, so projects share them. `registry list` and `registry status` show the source, version, and last successful refresh. `registry reset` returns to the bundled file. A check reuses a download until it is older than the refresh interval, and a cached check does not contact the registry.

When a model id is found, the check monitors that model. When a detected provider has no model id, the report shows the package, the provider, and `UNCONFIGURED`. It explains that lifecycle monitoring is not currently possible, shows the recommended variable with a placeholder such as `OPENAI_MODEL=gpt-4o`, and tells you to reference that variable in the application's AI configuration. Stack Scout does not edit `.env` or source files. The warning is informational and does not fail a critical gate. Duplicate packages for one provider produce one warning. No lifecycle request is sent until a model id is identified.

A matched OpenAI model with an announced shutdown date is reported as `[OPENAI]`, with the model id, the severity, the date, the days remaining, and the variable that named it. A confirmed date within 7 days, or a confirmed date that has already passed, is critical. Within 30 days is high, within 90 is medium, and later is low. `options.thresholds` can change those three day counts. A tentative date is one step less severe. An earliest-possible date is not treated as a deadline. A model the provider explicitly marks deprecated, with no date, is medium. A model with no shutdown information is informational. A replacement is shown only when the provider supplies one. The OpenAI list does not, so those findings do not recommend a replacement. Days remaining and severity are recalculated from the cached catalog, so a warm check advances the countdown without calling OpenAI again. A passed scheduled date is not described as a confirmed retirement while the model is still listed.

The OpenAI adapter is `GET https://api.openai.com/v1/models`. It lists models and keeps the entries that match the identified ids. It does not run inference, and it does not follow redirects. Anthropic and Gemini packages are recognized. Their lifecycle APIs are not called yet. A model absent from the list is not recorded as retired. A missing `shutdown_date` is not proof that the model is active. A missing credential or missing lifecycle metadata is reported separately from the configuration warning.

The credential value must be `env:VARIABLE_NAME`. The variable name is yours. An empty, missing, or unusable value is reported as missing and no request is sent. The secret is read at runtime and is not written to the cache, the report, or the log. The check fingerprint stores a hash of the secret, so replacing the credential refreshes the check and does not reuse the previous account's catalog. Keys such as `token`, `password`, and `api_key` are still rejected. The key `credentials` is the map of credential references.

A successful result is cached for 24 hours. Changing `composer.json`, `package.json`, an identified model id, the credential, or the effective registry refreshes it. Changing an unrelated `.env` value does not. The OpenAI catalog itself is cached in the project for 24 hours. A later check reuses it and does not call OpenAI again while it is fresh. The countdown still updates from that catalog. If a refresh fails, the last catalog stays in use, the report says it is stale, and the failure is reported. That catalog is not proof that a model is active. Authentication, network, timeout, and malformed responses with no stored catalog stay unavailable and keep the last complete snapshot. `--offline` does not call a provider or download a registry.

## Status

Milestone 0, the execution engine, the Composer audit provider, the npm audit provider, AI package discovery, the updateable integration registry, model-variable discovery, the OpenAI model-list adapter, and OpenAI retirement findings are complete. Anthropic and Gemini lifecycle adapters, source-code model discovery, and the optional Since.dev fallback are not implemented.

## Documents

- [Product requirements](docs/PRODUCT.md)
- [Technical architecture](docs/ARCHITECTURE.md)
- [MVP roadmap](docs/ROADMAP.md)

## License

[MIT](LICENSE). Copyright (c) 2026 Brian Hamner.
