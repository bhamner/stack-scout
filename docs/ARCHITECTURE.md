# Stack Scout — Technical architecture specification

**Status:** Proposed v0.1 design; implement incrementally  
**Executable:** `stack-scout` | **Namespace:** `StackScout\` | **Package:** `bhamner/stack-scout` (provisional vendor)

## 1. Architectural decisions

- PHP 8.3+ standalone Composer library/executable; no Laravel dependency, boot, service container or ORM.
- Symfony Console for CLI, Symfony YAML for safe configuration parsing, Symfony Process for external commands, Symfony HttpClient where HTTP is needed. Add dependencies only as each milestone requires them.
- Pest for tests, PHPStan for static analysis, Pint for style, Composer scripts and GitHub Actions. Use compatible supported dependency versions; verify against the selected minimum PHP version and current package metadata instead of guessing constraints.
- Explicit wiring via a small composition root. Interfaces only at useful boundaries; immutable value objects for normalized findings and check results. Strict types; dependency injection via constructors.
- JSON filesystem storage scoped to one project, no SQLite/Redis/database required.
- Synchronous bounded checks, sequential by default. Optimize IO inside an adapter where appropriate; defer concurrency across checks until measured need.
- No application-wide network access, accounts, cloud dependencies, inference, auto-update or arbitrary source scanning.

### Component flow

```mermaid
flowchart TD
    CLI[Symfony Console commands] --> Load[Project discovery and config validation]
    Load --> Engine[Check runner]
    Engine --> Due[Execution policy and input fingerprint]
    Due -->|Reusable| Cache[Project-local result store]
    Due -->|Due and allowed| Registry[Provider registry]
    Registry --> Composer[Composer audit adapter]
    Registry --> Npm[npm audit adapter]
    Registry --> Models[Model lifecycle adapter]
    Registry --> Custom[Explicit custom command adapter]
    Composer --> Normalize[Normalized result]
    Npm --> Normalize
    Models --> Normalize
    Custom --> Normalize
    Normalize --> Cache
    Cache --> Report[Aggregation and risk policy]
    Report --> Format[Console, quiet, JSON and exit codes]
```

A provider reports observations, not exit/gate policies. The engine decides whether to invoke it, stores results, and aggregates them. Presentation must not perform network work.

## 2. Proposed repository layout

```text
stack-scout/
├── bin/stack-scout
├── src/
│   ├── Application.php
│   ├── Console/
│   ├── Configuration/
│   ├── Contracts/
│   ├── Engine/
│   ├── Findings/
│   ├── Storage/
│   ├── Output/
│   └── Providers/
│       ├── Composer/
│       ├── Npm/
│       ├── Lifecycle/
│       └── Custom/
├── tests/
│   ├── Unit/
│   ├── Feature/
│   └── Fixtures/
├── docs/
│   ├── PRODUCT.md
│   ├── ARCHITECTURE.md
│   └── ROADMAP.md
├── .github/workflows/ci.yml
├── composer.json
├── phpunit.xml
├── phpstan.neon
├── pint.json
├── .gitignore
├── LICENSE
└── README.md
```

Create directories as needed. A local `reference/` directory may hold the original script on a development machine. It is gitignored and stays out of the published repository, along with credentials, private dependency inventories, and project identifiers. Keep real project data out of fixtures.

## 3. CLI contract

| Command | Behavior |
|---|---|
| `init` | Detect supported manifests, propose config and cache ignore rule. Refuse to overwrite existing config. No remote calls. |
| `check` | Resolve current config, evaluate execution policies, run due allowed checks, report all selected applicable current/cached findings. |
| `check --force` | Bypass TTL, fingerprint reuse and retry cooldown for selected applicable checks, but not disabled checks, offline restrictions or command trust restrictions. |
| `check --only=security.composer` | Select exact configured check ID; repeat --only for multiple IDs. Unknown IDs are usage errors. |
| `check --offline` | No network; reuse valid records or run explicitly classified local-safe native checks. Do not launch external commands in MVP offline mode; they cannot reliably be prevented from making network requests. |
| `check --allow-custom` | Permit explicitly enabled trusted custom commands; does not override offline or schedule policy. |
| `check --ci` | Noninteractive mode; defaults to strict incomplete-coverage failure. Never prompt or auto-remediate. |
| `check --quiet` | Actionable findings and necessary coverage/errors summary only. |
| `check --format=json` | Exactly one JSON document on stdout; diagnostic progress goes to stderr. |
| `status` | Read cache, re-evaluate freshness and current fingerprints; no provider invocation, HTTP, scanner processes or result writes. |
| `status --format=json` | Same status semantics, machine-readable. |

Defaults: operate on current working directory; optional `--project=/absolute/or/relative/path` resolved to a canonical directory. Nonrecursive root detection; do not traverse parent projects implicitly. Require valid project configuration except for init/help/version. JSON and quiet cannot be combined. `status` supports selection, output and CI policy options, but not force/offline (it is inherently offline). Config or invalid options must not trigger provider execution.

### Exit codes (shared by check/status)

| Code | Meaning |
|---:|---|
| 0 | No blocking findings and no coverage failure under selected policy. Warnings or explicitly allowed incomplete coverage may still exist. |
| 1 | At least one blocking finding, including retained last-known findings where relevant. |
| 2 | Applicable check coverage is incomplete and current policy requires completeness. |
| 3 | Invalid usage/configuration or fatal engine/storage error; check cannot be trusted. |

Precedence: 3 > 1 > 2 > 0. JSON still contains individual check outcomes so consumers need not infer everything from the exit code. Default interactive incomplete policy is warn; CI defaults to fail (explicit config override permitted). If a last-known finding concerns a changed resource, label it as unverified historical evidence and conservatively gate until successfully refreshed; never present it as a proven finding in the new version.

## 4. Configuration contract

Project root: `stack-scout.yaml`. Schema version 1. All inputs are project-relative; no secrets in YAML. Reject invalid types, unknown keys, unsafe YAML object/tag construction, duplicate check IDs, invalid schedules and paths escaping the root. An absent config is an actionable usage error.

```yaml
version: 1
policy:
  report_on: critical
  fail_on: critical
  incomplete: warn
  ci_incomplete: fail

checks:
  security.composer:
    provider: composer-audit
    enabled: true
    interval: 24h
    timeout: 30s
    invalidate_on: [composer.json, composer.lock]
    options:
      scope: all
      include_dev: true

  security.npm:
    provider: npm-audit
    enabled: true
    interval: 24h
    timeout: 30s
    invalidate_on: [package.json, package-lock.json, npm-shrinkwrap.json]
    options:
      scope: all
      include_dev: true

  lifecycle.models:
    provider: model-lifecycle
    enabled: true
    interval: 24h
    timeout: 15s
    options:
      warn_before_days: 90
      models:
        - provider: openai
          endpoint: public-api
          model: example-model-id  # illustrative; replace with actual ID

  custom.project:
    provider: custom-command
    enabled: false
    interval: 7d
    timeout: 10s
    invalidate_on: [scripts/project-health.php]
    options:
      argv: [php, scripts/project-health.php]
```

Example is a full illustrative config; initialize only detected/checkable integrations and omit the model provider until a real model is declared. `scope`: all or direct; `include_dev`: boolean. If a provider cannot establish a requested scope reliably it reports incomplete coverage instead of quietly narrowing it. Custom commands start disabled. Provider-specific options are validated by that adapter. `interval`: positive integer and unit s/m/h/d, or string `always` or `manual`. Numeric intervals are elapsed duration, not wall-clock time. First execution occurs automatically unless manual; manual checks do not count toward required coverage until explicitly forced and are reported skipped otherwise.

Inputs declared by a provider are mandatory fingerprint inputs and cannot be disabled by config; `invalidate_on` adds literal relative file paths. Missing paths are fingerprinted with a missing sentinel. Provider configuration and scope are also part of the fingerprint. Check ID identifies a configured instance; provider ID identifies its adapter.

Inapplicable: relevant ecosystem is absent (neither manifest nor lock) or check explicitly disabled. Partial ecosystem: manifest without required lockfile, unsupported lockfile or missing tool = incomplete/unavailable, not inapplicable. For manual policy, show any cached result as historical until a forced refresh; manual checks are excluded from required coverage when not requested, but existing findings remain visible and can gate. For always policy, status shows last-known results as stale because a refresh is required on every check invocation.

## 5. Domain model and boundaries

The precise PHP signatures may evolve during Milestone A, but the following responsibilities and behavior are required.

```php
interface CheckProvider
{
    public function id(): string;
    public function applicability(CheckContext $context): Applicability;
    /** @return list<string> Project-relative input paths */
    public function inputs(CheckContext $context): array;
    public function run(CheckContext $context): CheckResult;
}

interface ResultStore
{
    public function load(string $checkId): ?CheckRecord;
    public function save(string $checkId, CheckRecord $record): void;
}

interface Clock
{
    public function now(): DateTimeImmutable;
}
```

- `CheckContext`: canonical project root, validated check definition, fixed clock, timeout/deadline, offline decision and provider options; inject process/HTTP clients into providers.
- `CheckResult`: execution completeness (complete/partial/unavailable), list of normalized observations, coverage metadata, nonsecret diagnostic codes, source metadata. Empty findings are valid only for complete coverage.
- `CheckRecord`: latest successful complete snapshot and latest attempt (including partial results/error), input fingerprint, provider revision, observed timestamp and retry-after. Partial results do not erase unresolved last-known complete findings.
- `Finding`: stable ID derived from provider/category/advisory or rule and normalized resource identity (not severity/message/time); affected version lives separately. For a dependency present in multiple versions, include a stable version/location discriminator sufficient to prevent collisions. Use source advisory IDs or CVE/GHSA aliases if available; do not deduplicate unrelated issues. Cross-provider deduplication is deferred.
- `Severity`: unknown, info, low, medium, high, critical. Unknown is not sortable as low. Keep source severity and score/vector when provided; no invented CVSS or mapping from unvalidated text.
- `Category`: vulnerability, abandoned_dependency, model_lifecycle, custom (extendable schema). A finding includes resource type, name, ecosystem/provider, version/model/scope where known, title, evidence, source and optional remediation/deadline.
- `Report`: immutable assembled view with schema version, check states, findings including freshness, coverage summary and policy result.

A normalized finding example (all identifiers/versions fictional):

```json
{
  "id": "security.composer:EXAMPLE-001:example/http-client:1.2.0",
  "check_id": "security.composer",
  "category": "vulnerability",
  "severity": "critical",
  "resource": {
    "type": "package",
    "ecosystem": "composer",
    "name": "example/http-client",
    "version": "1.2.0",
    "direct": true,
    "dev": false
  },
  "title": "Example vulnerable dependency",
  "evidence": { "advisory_id": "EXAMPLE-001", "aliases": [] },
  "source": { "name": "example-source", "url": null },
  "remediation": {
    "summary": "Review the affected range; use a verified fixed release.",
    "fixed_versions": ["1.2.3"],
    "preferred_version": "1.2.3"
  },
  "first_seen_at": "2026-01-01T12:00:00Z",
  "observed_at": "2026-01-01T12:00:00Z",
  "deadline": null,
  "freshness": "fresh"
}
```

First-seen is retained for stable ID across successful runs. Finding resolution is inferred only after a complete successful result for comparable coverage; an omission in a partial response is not a resolution. v0.1 does not need a historical incident database. Keep optional fields null/empty rather than fabricating values. For package instances whose version is the only stable discriminator, a version change may create a new ID; document this as a v0.1 limitation.

## 6. Execution and caching

### Per-check algorithm

1. Validate config; resolve check and determine applicability via local inspection.
2. Compute fingerprint from schema/tool/provider revision, normalized behavior-affecting provider config, non-secret provider factors, canonical project identity and content hashes of mandatory/additional files. Policy-only changes (e.g. report threshold) re-evaluate without requiring rescan. Use deterministic encoding, sorted paths/maps. Cache namespace includes project identity; never reuse records across unrelated projects. Credentials and authentication tokens are not fingerprint inputs and are not stored.
3. Read and validate record. A record is reusable only when a complete result exists, fingerprint matches, provider revision/schema matches, time is nonfuture and a numeric TTL is unexpired. `always` refreshes each check invocation; `manual` runs only with force.
4. On `status`, stop before any network or process attempt and assemble cached/missing coverage.
5. On `check`, reuse a valid eligible result unless forced/always. On expired/missing/invalid results, refresh if allowed. Offline or cooldown restriction results in incomplete coverage if no eligible result exists.
6. Take a per-check advisory lock, re-read record and re-evaluate due state. Use bounded lock wait; concurrent non-forced runs must not duplicate an already completed refresh. A force invocation may intentionally refresh again. Use exclusive lock for safe writes.
7. Execute with explicit deadline, bounded retries (at most one retry for transient idempotent HTTP failures, respecting overall deadline and Retry-After), no retry for invalid config/credentials. Validate response/schema and normalize. Isolate errors per check and continue others.
8. On complete success replace the result and update success/attempt times and fingerprint. On partial/unavailable preserve the last complete snapshot and save the attempt separately. Reconcile trustworthy partial findings into report without deleting old ones. Failure cooldown default 5 minutes for the same failed fingerprint; force or changed inputs bypasses cooldown. Respect longer safe Retry-After within documented bounds. A cooldown cannot make old results fresh.
9. Assemble all selected checks and findings; evaluate policy after merging, then format and return exit code.

Execution scheduling and freshness are independent from policy: time expiry never automatically removes unresolved findings. Cache reports must display old observations as stale/unverified, not as newly found or as a clean pass. When a failed forced refresh has an otherwise unexpired prior snapshot, mark the refresh unavailable and surface last-known findings; do not silently mask the failed attempt.

### State definitions

Separate the last execution outcome from report freshness:

| Report state | Meaning |
|---|---|
| fresh | Check completed successfully this invocation with adequate coverage. |
| cached | Complete result reused with matching fingerprint within TTL; no execution. |
| stale | A prior complete result exists but is outside TTL, mismatched or superseded by failure/partial attempt. |
| unavailable | No trustworthy complete current result; details indicate missing tool, network, parse error, partial coverage, lock contention, etc. |
| not_checked | Applicable but no previous attempt; status cannot assert health. |
| skipped | Disabled, inapplicable or manual not requested, with explicit reason. |

An old fingerprint is always labeled unverified for current inputs. Results from a failed/partial attempt may appear with provenance even if the overall check is unavailable. Report coverage flags determine CI gates, not a generic health score. Compute future retirement proximity from dates at display time so deadlines advance correctly even when the record is cached.

### Filesystem

```text
<project>/.stack-scout/
    cache/v1/<sha256-of-check-id>.json
    locks/<sha256-of-check-id>.lock
```

Gitignore the directory; do not commit findings. Use schema validation, temp file in same directory + atomic rename, restrictive permissions where supported, bounded file size and sanitized errors. Do not follow cache symlinks or write outside project cache directory. Bad/corrupt/unsupported cache is a miss with diagnostic, never a clean bill of health. Status is read-only. Cache read/write or lock errors must be explicit; fail on fatal unsafe storage configuration. Use a test clock, not sleeps; handle wall-clock reversal and exact TTL boundaries.

## 7. Provider implementations

### 7.1 Composer

Prefer the native structured `composer audit --locked --format=json --no-interaction --no-plugins --no-scripts` invocation (confirm exact supported syntax/exit semantics against target Composer versions). Run read-only in target root; never update/install packages. Force `COMPOSER` to the project's `composer.json` and pass `--working-dir` so the audited files are the fingerprinted manifest and lockfile. Use composer.json + composer.lock to establish actual dependency versions and direct/dev scope; recognize platform requirements rather than treating them as advisory packages. Track abandoned package reports separately. Honor/document detected upstream audit ignore policies: output affected by ignores may be intentionally policy-limited and should not claim exhaustive coverage. Include non-secret audit-policy environment values in the fingerprint. Do not persist credentials.

Composer advisories may lack severity/fixed version information or present schema differences across supported versions. Preserve unknowns, stable advisory IDs and links. A scanner nonzero status caused by reported findings is not a transport failure; verify usable JSON and documented exit code. Unexpected schema/exit status is unavailable. Provide an explicit optional structured enrichment strategy only if needed and legally permitted (e.g. OSV), not a hard dependency.

### 7.2 npm

Use supported npm audit JSON on a lockfile, e.g. `npm audit --json` (verify supported version and options); do not invoke `npm install`, `npm audit fix` or lifecycle scripts. Pass explicit include and omit flags and clear inherited `NODE_ENV` and npm configuration variables that would reduce that coverage. Support package-lock v2/v3 and npm-shrinkwrap where validated; resolve actual version and package locations from the lockfile. Do not strip a range operator to invent an installed version. Handle scoped names, nested/multiple versions, dev-only classification and direct versus transitive dependencies. Preserve string `via` references as dependency-chain remediation without duplicating the underlying advisory. Do not claim a compatible upgrade for a hoisted or shared install unless every resolved parent constraint is established. Advisory/range overlap and affected nodes come from supported schema; avoid assigning a vulnerability to the wrong version. Unsupported workspace/lock schema, an npm workspace filter, or ambiguous resolution is incomplete. Registry may receive dependency inventory. Fingerprint non-secret registry configuration and `.npmrc` contents. Do not persist credentials. Document exact transmitted data, configured registries, minimum supported npm version, ignore/omit behavior and read-only verification.

### 7.3 Model lifecycle

This is lifecycle intelligence, not checking whether an API call happens to return a model. Start with explicit `provider + endpoint/scope + model ID` declarations; no model inference, no credentials and no source grep in MVP.

- Normalize authoritative notices into `model_id`, scope, state (deprecated/retired/available only when supported by affirmative evidence/unknown), announced date, retirement date, date precision (exact/date-only/earliest/unknown), replacement(s), source URL and fetched/verified time.
- Separate fetch/parsing behind a lifecycle source contract; only enable supported live sources after verifying source access/terms, fixture shape and reliable coverage. Prefer an official structured feed if available; otherwise a narrowly validated documented parser or permitted checked-in snapshot with expiry. A static fixture is test data, never a live monitoring substitute.
- Start with official OpenAI deprecation notices. Additional Anthropic/Gemini adapters deferred until their independent endpoint-specific schedules have been validated.
- A missing notice is not evidence that a model is still supported; if affirmative catalog/coverage evidence is absent, report unknown with explicit limitation. Unknown model/scope, source structure change, failed fetch or expired snapshot must not report a clean result. Date-only deadlines are evaluated consistently in UTC; document provider timezones when stated. Never invent dates, replacement or alias transitions.
- Suggested severity: retired or firmly scheduled date reached = critical; confirmed retirement within 30 days = high; within configured warning window (default 90 days) = medium; announced retirement beyond window or date unknown = info or medium (unknown date requires action). Earliest-possible date is a planning warning, not proof of retirement; unknown coverage is separately incomplete.
- Upcoming deadlines/unknown coverage are visible in human output even with critical-only report policy; retirement guidance links directly to the notice. Do not claim different cloud/reseller deployments follow the same schedule.
- Apply time-derived severity during report assembly, not solely when fetching. A cached known retirement cannot remain low forever.

### 7.4 Custom commands

Read only explicitly configured, trusted executable argv lists; no shell interpolation, automatic plugin discovery, download or eval. Before running custom commands require a runtime opt-in `--allow-custom` on check (including CI), in addition to enabled config. Without opt-in an enabled custom check is skipped with incomplete coverage. No shared/untrusted repository config may silently execute commands. Document that native scanners also operate on repo-supplied files; review config before running in privileged environments.

Require stdout to be a versioned adapter result object: `{"schema_version":1,"findings":[...]}`, with the field shape above (engine supplies check ID/timestamps and validates required category/severity/resource/title/ID). Contract: process exit 0 = valid completed result (may contain findings), nonzero = unavailable; gate is applied centrally. Set explicit cwd, timeout, bounded stdout/stderr, environment allowlist where feasible, redact credentials and do not log raw payload. Capture no unrelated project files; refuse path escapes for relative script paths. Custom checks can do arbitrary work when intentionally trusted; no assertion of sandboxing. In offline mode do not invoke arbitrary custom/external commands (the MVP does not sandbox network). A custom command may be declared manual and forced by a trusted operator. Do not run in untrusted PR CI.

### Source-data and distribution gate

Before implementing live adapters, verify current CLI/JSON contracts, data-source permissions, request size, limits, licenses and required attribution. Do not assume public HTML or free APIs permit commercial redistribution. OSV aggregates different upstream licenses; review relevant sources, not only the API itself.

Primary technical references (verify when implementing):
- Composer commands: https://getcomposer.org/doc/03-cli.md
- Composer config: https://getcomposer.org/doc/06-config.md
- npm audit: https://docs.npmjs.com/cli/audit/
- npm lockfiles: https://docs.npmjs.com/cli/configuring-npm/package-lock-json/
- OSV API and data terms: https://google.github.io/osv.dev/api/ and https://google.github.io/osv.dev/data/
- OpenAI deprecations: https://developers.openai.com/api/docs/deprecations

If a source cannot reliably supply required data, record the limitation, leave the live provider unavailable/disabled and stop before claiming that milestone complete. Do not substitute brittle Snyk HTML scraping or fabricated data. Snyk CLI/API remains optional future integration subject to licensing, API access and performance evaluation.

### Remediation

Prefer a verified fixed version compatible with the existing major version and manifest constraints, if it addresses all relevant known advisories. Check ecosystem-specific version semantics using suitable established libraries or upstream structured recommendations. Do not implement a simplistic dot-number comparator. If multiple vulnerable ranges, prerelease, unverified version compatibility or missing fixed data prevent a safe recommendation, return advisory links, candidates and an explicit uncertainty; never assert safety or perform an automatic upgrade. Include direct/transitive relationship and update-parent guidance when known.

## 8. Output and policy

JSON report shape (fields illustrated, not actual output):

```json
{
  "schema_version": 1,
  "generated_at": "2026-01-01T12:00:00Z",
  "checks": [
    {
      "id": "security.composer",
      "state": "cached",
      "coverage_complete": true,
      "last_attempt_at": "2026-01-01T08:00:00Z",
      "last_success_at": "2026-01-01T08:00:00Z",
      "next_due_at": "2026-01-02T08:00:00Z",
      "coverage": {"scope": "all", "include_dev": true},
      "diagnostics": []
    }
  ],
  "findings": [],
  "summary": {"applicable": 1, "executed": 0, "cached": 1, "incomplete": 0, "blocking": 0},
  "policy": {"fail_on": "critical", "incomplete": "warn", "exit_code": 0}
}
```

JSON includes all normalized findings, including below the human report threshold, and any coverage issues; stable ordering by check ID and finding ID with deterministic timestamps in tests. Human output is presentation-only: vulnerabilities group by check and package with severity counts; default and quiet respect `report_on` while JSON keeps the full list. Verbose mode expands advisories and safe diagnostics. Product principle: collect comprehensively, report selectively. Known severity threshold is ordinal info < low < medium < high < critical; unknown gets its own visible warning and is nonblocking by severity alone (incomplete coverage policy may gate an unclassifiable required result). Upcoming model deadlines and abandonment notices remain visible even when their severity is below report_on. Policy can use `fail_on: none` to disable severity gates, but coverage rules remain independent. No generic aggregate score in v0.1.

## 9. Testing and engineering standards

- Test-first for new behaviors; no live HTTP, subprocess dependency or real credential needed in default test suite. Inject clock, fake process runner and fake HTTP client. Use test fixtures from sanitized or synthetic source data with documented version; keep live smoke tests manually opt-in.
- Unit tests: schema validation, path safety, fingerprints, schedule boundary/invalidations, lock/store, normalization, severity/exit precedence, deadline calculation and remediation selection.
- Feature tests: fresh run, second invocation from new application instance, critical persistence, file change, expired TTL, force, status read-only, CI error, offline, unavailable/partial results preserving prior evidence, unknown source/format, malformed output, custom trust gate.
- Benchmark warm command across separate processes with 10 cached check fixtures and confirm zero mock provider calls/network/scanner invocations. Record measured median/p95 and hardware, do not encode timing-sensitive assertions into normal CI.
- Composer scripts: `test` (Pest), `analyse` (PHPStan), `lint` (Pint check), `check` (all). CI on PHP 8.3 and another currently supported version compatible with constraints; install locked deps for main job, include dependency-compatibility checks as appropriate. Never mask failing tests.
- Keep production files concise and typed. Do not introduce framework-specific magic, general event buses or repository abstractions beyond the result store. Document breaking schema changes with migration/versioning.

## 10. Future extensions (not implement now)

Optional PHPStan/Larastan, Snyk CLI/API, node/runtime EOL, Laravel configuration, database auditing, SARIF imports, MCP interface and remote inventory monitoring. Preserve the normalized result boundary so a future opt-in exporter can transmit minimized data, but do not create remote APIs, event infrastructure or fake SaaS abstractions in v0.1. Redis Streams has a legitimate role only if a future hosted platform needs asynchronous ingestion and correlation.

Read [PRODUCT.md](PRODUCT.md) for priorities and [ROADMAP.md](ROADMAP.md) for phase acceptance gates.
