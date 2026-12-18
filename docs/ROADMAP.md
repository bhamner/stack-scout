# Stack Scout — MVP development roadmap

**Target:** v0.1.0 local CLI  
**Approach:** test-driven, small vertical slices; ship only working features  
**Dependencies:** [PRODUCT.md](PRODUCT.md) and [ARCHITECTURE.md](ARCHITECTURE.md)

The milestones are ordered implementation gates, not commitments to a fixed release date. A reasonable initial planning window is 4–8 weeks of part-time development plus real-world validation, subject to provider data availability. Do not build hosting, a dashboard or an MCP server during the MVP.

## Milestone 0 — Bootstrap the project

**Goal:** Start from an empty private repository with a clean, installable CLI skeleton.

**Status:** Approved.

- [x] Inspect repository state; preserve the specification files and any existing work.
- [x] Initialize Composer package `bhamner/stack-scout` with PSR-4 autoload, PHP 8.3+ and executable `bin/stack-scout`.
- [x] Verify compatible Symfony Console, Pest, PHPStan and Pint constraints; add other libraries only as needed.
- [x] Set up strict typing, command application wiring, version/help, README and gitignore.
- [x] Configure Composer scripts `test`, `analyse`, `lint`, `check`.
- [x] Create a small offline smoke/feature test for executable behavior.
- [x] Add GitHub Actions to install dependencies, validate Composer metadata, run tests, static analysis and style checks on minimum plus another compatible supported PHP version.

**Acceptance gate**

- Clean install on PHP 8.3 meets selected package constraints.
- `php bin/stack-scout --help` and `--version` work.
- Tests, analysis and style checks pass; no required credentials, infrastructure or live requests in tests.
- No advertised commands that are placeholders posing as working.

## Milestone A — Execution engine and normalized output

**Goal:** Prove the main differentiator with a synthetic provider before external integrations.

**Status:** The execution engine is complete. `init`, `check`, and `status` work. `init` enables the Composer audit provider when a Composer manifest is present and the npm audit provider when an npm manifest is present. Model providers are not implemented.

- [x] Validated schema-versioned configuration and `init`. Detect project files; no auto-overwrite.
- [x] Domain value objects: CheckDefinition, CheckContext, CheckResult, Finding, CheckRecord, Report and Severity.
- [x] Injected clock, provider registry, execution policy and content fingerprints; explicit applicability/coverage.
- [x] Filesystem result store with per-check locks, atomic writes, schema validation and stale/partial-result handling.
- [x] Implement check, status, force, selection, offline, quiet, JSON and CI policy semantics from the architecture.
- [x] Fake/synthetic provider in tests; use independent invocations to prove cache persists.
- [x] Standardized report output including unknown severity, incomplete coverage, timestamps and stable IDs.
- [x] Test exit-code precedence, malformed config, absent cache, failed providers and path safety.

**Acceptance gate — run these scenarios with fake clock/process/HTTP**

| Scenario | Expected outcome |
|---|---|
| First invocation on an applicable check | Provider executes and results are written. |
| Second invocation with identical config/files before expiry | No provider/network/scanner execution; prior findings returned. |
| Known critical remains unresolved | Cached result still returns exit 1. |
| Relevant lock/config file changes before expiry | Fingerprint invalidated and provider runs. |
| Interval expires exactly | One new refresh is due. |
| --force | Selected applicable provider runs even when cached or inside cooldown; trust/offline rules remain. |
| status, including an expired-cache scenario | Reads only; no provider, network or process calls and no cache writes. |
| Refresh fails, prior result exists | Prior findings preserved and marked stale; incomplete coverage reported. |
| Partial response omits old critical | Old critical not silently resolved. |
| Failed fingerprint is checked repeatedly | Short retry cooldown avoids repeated network requests. |
| Unknown schema/corrupt cache | Diagnostic/cache miss or explicit fatal error; never a clean pass. |
| Concurrent non-forced check | Refresh performed once for same due check; state remains valid. |
| Offline | No network-dependent provider or external command starts. |
| CI incomplete without blocker | Exit 2. |
| Config error | Exit 3 before provider work. |

Benchmark 10 warm cached checks across separate CLI invocations. Aim for under 500 ms median on the developer's workstation, with zero provider calls; document actual p95 and environment. Optimize only observed bottlenecks.

Measured on Darwin arm64 with PHP 8.3.9: 11 separate processes, each running 10 warm cached synthetic checks. Median 63 ms, p95 69 ms, zero provider calls. Process startup is included. No cache optimization was required.

## Milestone B — Native package security providers

**Goal:** Replace the founder's existing Snyk-page criticals script with reliable structured-source adapters.

### B1. Composer

Supported Composer versions are `>=2.4.1 <2.12.0`, confirmed against Composer 2.4.1 and Composer 2.11.4. The audit command is `composer --no-interaction --no-plugins --no-scripts --no-ansi --working-dir=<project> audit --locked --format=json`, with `--no-dev` when development dependencies are excluded. The process sets `COMPOSER` to that project's `composer.json`, so an inherited `COMPOSER` value cannot select a different manifest or lockfile. Composer 2.4.1 JSON contains `advisories` and uses the affected-package count as the exit code. Composer 2.4.0 writes a PHP 8.4 deprecation to stdout ahead of that JSON, so it is not supported. Composer 2.11.4 JSON adds `abandoned`, `ignored-advisories`, and `unreachable-repositories`, and uses exit `1` for findings and failing audit policy. A usable `advisories` document is a completed scan. Missing JSON, a disabled audit policy, or an unreachable advisory source is not a clean result. Direct-only filtering uses `composer.json` so older Composer releases do not need `--direct`. `COMPOSER_POLICY` and `COMPOSER_AUDIT_ABANDONED` are cache inputs. Authentication material is not stored.

- [x] Confirm current supported audit command, output JSON, severity availability, access/terms and exit semantics.
- [x] Create fixtures for supported Composer versions and result variants.
- [x] Resolve exact lockfile versions and manifest direct/dev scope; exclude PHP/platform pseudo-packages.
- [x] Run native read-only audit with plugins and scripts disabled.
- [x] Normalize advisories and abandoned packages; distinguish valid findings exits from operational failure.
- [x] Preserve unknown severity, source IDs/links and ignore/coverage limitations.
- [x] Implement compatible upgrade suggestions only when structured evidence allows a defensible recommendation.

### B2. npm

Confirmed against npm 10.9.9 and rechecked on npm 11.4.2. npm 11 may warn that `--production` and `--dev` are deprecated; those flags still set the omit list. The audit command is `npm --ignore-scripts audit --json --package-lock-only --include=prod --include=dev --include=optional --include=peer --production=false --no-also`. When development dependencies are excluded it is `--omit=dev --include=prod --include=optional --include=peer --production=true --dev=false --no-also`. `NODE_ENV` and the npm configuration variables that change omit, include, production, workspace, or global mode are removed from the npm process. npm audit report version 2 is the supported JSON shape. Lockfile versions 2 and 3 are supported, including `npm-shrinkwrap.json` when it is present. npm sends locked package names and versions to the configured registry. A non-zero exit with an `auditReportVersion` 2 document is a completed scan. Missing JSON, an unsupported report or lockfile version, a network failure, a registry that does not return advisories, or an `.npmrc` `workspace` filter is not a clean result. String `via` entries are dependency-chain remediation on the underlying advisory, not additional findings. `scope: direct` does not promote a transitive advisory because a direct dependency lists it in `via`. A compatible upgrade is reported only when every resolved parent constraint, including peers, is a comparable version range and allows the release. Registry configuration is part of the cache key; authentication tokens are not stored. Direct-only filtering and development-dependency exclusion use the lockfile, so the report does not depend on `node_modules`.

- [x] Confirm supported npm version and audit JSON shape, lockfile versions, registry payload and command safety.
- [x] Resolve exact versions from supported lockfile (including scoped and multiple installed versions); never use declared range as a concrete version.
- [x] Normalize direct/transitive and dev/prod scope; handle missing tool/lock/unsupported workspace explicitly.
- [x] Test multiple advisories, nested dependencies, fix recommendations and unsupported or malformed output.
- [x] Verify both providers operate without modifying project manifests or lockfiles.

**Acceptance gate**

- Separate Composer-only, npm-only and combined projects work.
- An authorized project can select direct-only criticals to approximate the existing workflow, or full scope to include transitive dependencies.
- Fixture coverage includes clean, critical, unknown severity, abandoned, unsupported lockfile, timeout, network failure, malformed JSON, scanner findings exit code, and compatible/incompatible fix candidates.
- No Snyk login, paid subscription, mandatory third-party service or public HTML scraping.
- Document differences from Snyk data; compare known advisories on authorized real projects. If the primary adapter cannot establish severity or coverage sufficiently for the critical-only use case, evaluate structured enrichment such as OSV with license/coverage checks. Do not claim parity with Snyk.

## Milestone C — AI model lifecycle

**Goal:** Report potential AI integrations from manifests, identify models from recognized environment variables, and read model lifecycle metadata from official provider APIs. Do not depend on Since.dev or another commercial lifecycle platform.

Official provider APIs are the primary source. Manifest discovery does not require credentials. A recognized package is evidence of a potential integration, not proof that a provider or model is used. Default model variables are `OPENAI_MODEL`, `ANTHROPIC_MODEL`, and `GEMINI_MODEL`. A project may add other names and more than one model per provider. No lifecycle request is sent until a model id is identified. A detected package without a model id produces a nonblocking configuration warning. The integration registry and the lifecycle catalog are separate caches. A downloaded registry refreshes every seven days. Lifecycle metadata refreshes every 24 hours. Source-code discovery is a later mechanism and runs before that warning once it exists.

### C2. AI integration discovery

- [x] Keep a centralized package registry for OpenAI, Anthropic, and Gemini, including official SDKs, established community SDKs, and the multi-provider packages Laravel AI SDK, Prism, and Vercel AI SDK.
- [x] Read Composer `require` and `require-dev`, and npm `dependencies`, `devDependencies`, and `optionalDependencies`.
- [x] Support Composer-only, npm-only, and mixed projects. Skip projects with no recognized package and no explicit provider.
- [x] Deduplicate providers. Distinguish provider-specific packages from multi-provider packages.
- [x] Reuse manifest fingerprints so a manifest change refreshes the cached check.
- [x] Read default and configured model variables from the process environment and the local `.env` file. A model change refreshes the cached check. Do not persist the file or unrelated values.
- [x] When a model id is found, monitor that model. When none is found, show one nonblocking UNCONFIGURED warning per provider, with the package, the recommended variable, and an example placeholder. Do not edit `.env` or application source.
- [x] Keep missing credentials and missing lifecycle metadata distinct from the configuration warning. Do not call a provider that has no identified model. Do not treat every provider of a multi-provider package as used.
- [x] Ship the package registry as versioned JSON, with a strict schema, bundled defaults, and additive project packages and model variables. Do not let a project package replace a bundled entry.
- [x] Update that registry from the fixed GitHub raw URL, with a shared user cache, conditional requests, validation before replacement, atomic writes, and offline fallback to the bundled file. A cached check does not fetch it. A changed registry invalidates discovery.

### C3. Official lifecycle API

- [x] Define a provider-independent source contract and normalized lifecycle observation.
- [x] Implement the OpenAI adapter as `GET https://api.openai.com/v1/models`. Do not call inference endpoints.
- [x] Preserve model id, platform id, owner, status, shutdown date, date precision, and source. A missing model is not retired. A missing shutdown date is not proof the model is active.
- [x] Accept explicit `env:VARIABLE_NAME` credential references. Do not store or display the secret.
- [x] Distinguish missing credentials, authentication failure, network or timeout failure, a malformed document, incomplete pages, and a successful list.
- [x] Leave Anthropic, Gemini, and an optional disabled-by-default Since.dev fallback unimplemented.
- [x] Cache each provider's lifecycle catalog in the project for 24 hours, with source attribution, a retrieval time, and a credential hash. A failed refresh keeps the last catalog and does not mark those models active. A missing catalog is not proof that a model is active.
- [x] Emit an OpenAI retirement finding for a matched model that is deprecated or has a shutdown date. Recalculate severity and days remaining from cached metadata. Keep confirmed, tentative, and earliest dates distinct. Do not infer retirement from absence or active status from a missing date.

**Acceptance gate**

- Composer-only, npm-only, mixed, and non-AI projects behave as specified, with no source scan and no application bootstrap.
- A warm cached success does not call a provider or the registry. A manifest change re-runs the check. A lifecycle catalog younger than 24 hours is reused.
- Fixture coverage includes a valid OpenAI list, shutdown boundaries, passed and tentative dates, missing shutdown dates, missing credentials, credential changes, authentication and network failures, a stale catalog, a malformed body, and credential redaction.
- The report shows detected integrations. An identified model with an announced shutdown or an explicit deprecated status produces a retirement finding. A package with no model id shows an UNCONFIGURED warning. A missing model and a missing date do not invent a retirement.
- Anthropic and Gemini packages are recognized. Their lifecycle APIs are not called.

## Milestone D — Bring your own checks

**Goal:** Let a developer replace ad hoc orchestration scripts with the same engine.

- [ ] Implement trusted custom-command adapter using argv, subprocess deadline, bounded output and explicit runtime opt-in.
- [ ] Document JSON output contract with a tiny example script and sample disabled config.
- [ ] Validate required fields; centrally normalize findings, ID, freshness and gate policy.
- [ ] Test nonzero exit, invalid payload, timeout, malicious/escaping paths, no opt-in, offline and cached reuse.
- [ ] Document that trusted commands can run arbitrary code and must not be invoked from unreviewed repository configuration or untrusted PRs.

**Acceptance gate**

- User adds a supported command without editing the core CLI; findings behave identically to built-in adapters.
- Provider selection, intervals, file invalidation, severity and quiet/JSON outputs work.
- No shell expansion or automatic execution of untrusted commands.

## Milestone E — Dogfood and release

**Goal:** Prove usefulness before polishing the public release.

### E1. Personal validation

- [ ] Install via local checkout or Composer path repository; run in at least two authorized representative projects.
- [ ] Replace at least one existing criticals workflow, including last-run date handling.
- [ ] Configure a real model used by an authorized personal project and verify lifecycle results with provider documentation.
- [ ] Integrate a single invocation into Cursor instructions or local test routine; avoid repeated --force.
- [ ] Run with warm cache, fresh cache, changed lockfile, network outage and CI mode.
- [ ] Record results in a local validation log: initial setup minutes, time per fresh/warm run, network requests, unexpected alerts, missed known issues, outstanding findings and manual steps saved.
- [ ] Adjust defaults only with evidence from use.

### E2. Documentation and public release

- [ ] README: purpose, install/use, sample output, current provider coverage, configuration, security/privacy, troubleshooting and CI/Cursor examples.
- [x] Adopt the MIT license.
- [ ] Add a contributor guide and a provider example.
- [ ] Evaluate package naming, legal/third-party notice requirements and source permissions.
- [ ] Ensure no proprietary work scripts/data, credentials, dependency inventories, personal project paths or caches exist in git history or fixtures.
- [ ] Confirm composer constraints/bin executable work from a clean checkout and Composer global install.
- [ ] Run complete automated quality gate; no placeholder providers or stale fixture data represented as live.
- [ ] Tag v0.1.0, publish to Packagist and introduce to community after owner approves release.

**Release measures (targets, not forecasts):**

| Metric | Initial target |
|---|---|
| Required hosting cost | $0 |
| Warm execution | Under 500 ms median; zero provider calls |
| Incorrect clean results in known error fixtures | Zero |
| Personal scripts replaced | At least 1 |
| Authorized projects used | At least 2 |
| External testers invited | 5–10 |
| Recurring use | Collect actual usage feedback, no imposed growth claims |

Do not use downloads or stars alone as success criteria. The most important signal is repeat voluntary usage and whether developers stop maintaining equivalent scripts.

## Beyond MVP — prioritize only after feedback

| Candidate | Trigger to consider |
|---|---|
| PHP/Laravel/Node lifecycle | Repeated demand for runtime support checks |
| Anthropic/Gemini lifecycle adapters | OpenAI adapter remains reliable and the official list schemas are verified |
| Source-code model discovery | Manifest and environment discovery are in use, and a project still needs a warning because no model variable is set. Run source discovery before the warning |
| Since.dev fallback | A project needs a supplement for fields official APIs do not return; stays off unless enabled |
| Snyk CLI/API adapter | Existing customers request it and access/latency is acceptable |
| PHPStan/Larastan or SARIF import | Users already run these and want one findings view |
| Native Laravel checks | Users request specific high-value Enlightn-style checks |
| MCP interface | A measurable benefit over CLI + JSON in real AI workflows |
| Parallel providers, monorepos, Windows | User feedback or measured bottlenecks |
| Hosted continuous monitoring | Repeat external adoption and evidence customers would pay to monitor inactive projects |
| Redis Streams, dashboard, billing | Separate approved SaaS project only |

## Work discipline

For each task, write or update tests first, implement the smallest meaningful change, run Composer quality scripts, update docs, report failures honestly and commit only if the owner asks. Stop at the milestone gate for owner review before expanding scope. If an architectural change is required, update the specifications with its rationale rather than leaving Cursor to silently invent incompatible behavior.
