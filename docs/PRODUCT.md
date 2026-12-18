# Stack Scout — Product requirements

**Status:** Initial working specification (v0.1)  
**Repository:** `stack-scout`  
**Proposed Composer package:** `bhamner/stack-scout`  
**Executable:** `stack-scout`

## 1. Product vision

Stack Scout is a local-first application health check orchestrator for developers. It brings security, dependency lifecycle, application checks and existing development tools into one consistent workflow. It runs only the checks that need to run and gives developers a concise, actionable result.

**Core promise:** One command. Every enabled check. No unnecessary rescanning.

An application can become unsafe or unsupported even if its code has not changed. Existing tests principally verify application behavior; maintaining application health also requires watching changes outside the repository. Stack Scout complements tests and static analysis instead of replacing them.

The initial deliverable is an open-source standalone PHP CLI, not a SaaS. It should be useful without an account, remote dashboard, database, subscription or AI API. Laravel and PHP developers are the initial audience, but the core must not depend on Laravel.

## 2. Problem and origin

The founder previously used Laravel Enlightn for application auditing. His current maintenance problems include:

- Security vulnerabilities discovered by another team that arrive as tickets after development work has already been completed.
- Slow, intrusive Snyk integration with Cursor. Multiple developers removed it after finding repeated, lengthy scans disruptive; it did not eliminate maintenance tickets.
- A personal script that checks critical vulnerabilities in direct Composer and npm dependencies, is run approximately daily by Cursor, and uses separately managed last-run state to avoid repetitive scans.
- AI model deprecations that may require code changes even when a project's code has not otherwise changed. A model checker has been researched and ticketed but not implemented.

The reference vulnerability script reads direct production and development dependencies, obtains Composer versions from the lockfile, attempts npm resolution from installed packages before falling back to declared versions, checks public Snyk package-page HTML (not the authenticated API), filters for critical findings and provides upgrade guidance that prefers the current major version. The bundled script tests verify version normalization, compatible upgrade selection and handling of pages with no direct vulnerabilities. These behaviors inform the product; its HTML scraping and approximate npm version fallback should not be carried forward.

The opportunity hypothesis is **developer experience and orchestration**, not superior proprietary vulnerability detection. Existing tools can supply intelligence; Stack Scout makes it practical to use them routinely.

## 3. Target users and jobs to be done

| User | Job | Benefit |
|---|---|---|
| Individual PHP/Laravel developer | Know whether a project has actionable maintenance issues before finishing a task | Less interruption and duplication |
| Small development team | Share check policies and enforce agreed risk thresholds in CI | Consistent standards |
| Developer using Cursor or another coding assistant | Retrieve current findings without invoking multiple slow tools | Lower latency and context consumption |
| Agency (future) | Keep multiple client projects healthy | Earlier detection of external risks |

Initial design partner: the founder. Actual adoption by other developers and willingness to pay are unproven; competitive activity does not establish commercial viability.

## 4. Product principles

1. **Fast by default:** a warm check with unchanged inputs should not make network requests or start scanners.
2. **Nonintrusive:** no hidden background jobs, unsolicited IDE scans or automatic changes to code.
3. **Actionable:** identify the affected resource, source, severity, evidence and next step.
4. **Bring your own tools:** integrate established scanners and user-defined commands using a common result model.
5. **Trustworthy:** distinguish healthy, actionable, unavailable, stale, skipped and not-yet-checked states. An incomplete check is not a clean result.
6. **Explicit policy:** developers choose execution frequency, included dependencies, reporting thresholds and failure thresholds.
7. **Local-first:** keep config, state and results local; send only requests necessary for explicitly enabled providers, documented per provider.
8. **Deterministic and testable:** use structured, authoritative sources where possible; no LLM inference for findings.
9. **Extensible without complexity:** use modest, typed contracts; introduce extension points when they have actual consumers.

## 5. v0.1 MVP scope

| ID | Requirement | Acceptance outcome |
|---|---|---|
| P01 | CLI initialization and configuration | A Composer or npm project can initialize a versioned YAML config without installing Laravel. |
| P02 | Provider registry and execution | Built-in providers and explicit custom commands share a standardized, versioned result contract. |
| P03 | Smart execution | Checks run on first use, interval expiry, relevant input change or explicit force; warm checks reuse findings. |
| P04 | Persistent state | Findings, fingerprints and last successful/attempted times survive separate invocations. A known unresolved critical remains visible when cached. |
| P05 | Failure and freshness semantics | Network, parse, timeout and missing-tool errors are distinguishable from a valid empty report. |
| P06 | Severity policies | Report and failure thresholds are separate. Unknown severity remains visible and is not silently classified as low. |
| P07 | Composer security and abandonment | Resolve locked versions and report findings through a supported structured provider. Show direct/transitive and dev/prod scope where known. |
| P08 | npm security | Use exact lockfile dependency information and supported npm audit JSON. Missing or unsupported lockfiles produce an incomplete result, not guessed versions. |
| P09 | AI model lifecycle | Recognized AI packages are evidence of a potential integration. Recognized model environment variables identify the models to monitor. Official provider APIs are the lifecycle source. OpenAI's model list is first. A detected package without a model identifier produces a nonblocking configuration warning and no provider request. |
| P10 | Custom check integration | Run an explicitly enabled command using safe argv/process execution; accept validated JSON findings. |
| P11 | Outputs | Human, quiet and deterministic versioned JSON formats; documented exit codes and no progress chatter in JSON stdout. |
| P12 | Developer workflow | Integrate with Cursor rules, local test commands and CI, without IDE plugins or mandatory MCP. |
| P13 | Tests and release | Automated offline tests, static analysis, formatting, CI and practical README examples. |

**MVP dependency defaults:** include production and development dependencies; scan direct and transitive where the provider supports both. A direct-only option reproduces the founder's workflow. Console reporting and gate defaults are critical-only for known severity, with lifecycle deadlines and unknown severity/coverage warnings still visible according to the architecture policy. JSON retains all normalized findings regardless of presentation filtering. Report abandonment and upcoming retirements as maintenance information; do not mislabel them as CVEs.

## 6. UX and core workflows

### First run

```sh
composer global require bhamner/stack-scout
cd my-project
stack-scout init
stack-scout check
```

The package installation command is the proposed public-release experience, not an assertion that the package is currently published. `init` detects project files, writes `stack-scout.yaml`, and explains local cache ignore rules. It does not install scanner dependencies or overwrite existing config.

### Daily development

```sh
stack-scout check --quiet
stack-scout status
stack-scout check --force
stack-scout check --only=security.composer
stack-scout check --format=json
```

Illustrative output (fictional dependency/model details):

```text
CRITICAL  composer:example/http-client@1.2.0
          Advisory EXAMPLE-001; update to a verified compatible fixed release

AI INTEGRATIONS
[COMPOSER] openai-php/client                         UNCONFIGURED
  OpenAI
  openai-php/client maps to OpenAI. Model lifecycle monitoring is not currently possible. Set OPENAI_MODEL=gpt-4o. Reference OPENAI_MODEL in the application's AI configuration.

4 applicable checks · 0 refreshed · 4 cached · 0 network requests
```

The summary states whether check coverage is incomplete. Quiet suppresses routine details, not errors or actionable findings. A fresh or input-invalidated check can require a network request; warm checks must not.

### Cursor integration

A project rule can instruct an agent:

> Before completing changes, run `stack-scout check --quiet` once from the project root. Do not add repeated scans or run with --force unless verifying a relevant fix. Report unresolved critical findings, upcoming retirements and unavailable checks; do not change dependencies or models without authorization. Use `stack-scout status --format=json` for previously collected details.

No MCP server or IDE integration is required for v0.1. The CLI manages its own check cadence instead of relying on the AI to remember last-run dates.

### CI

Use `stack-scout check --ci --format=json`. CI fails on configured blocking findings, and by default when an applicable check is unavailable or stale. A successful warm cached result is eligible within its configured freshness window. A fresh CI runner without the cache must run applicable due checks. Document safe CI caching keyed by project and runtime; never share untrusted cache across repositories or privilege boundaries.

## 7. Functional and quality requirements

- Warm execution target: under 500 ms for 10 enabled, cached checks on a documented reference workstation (measure, not promise).
- Warm path: zero network calls and zero scanner processes. `status`: never executes providers or makes network requests.
- Network/process work is bounded by explicit timeouts; failures get a short cooldown to avoid repeated expensive retries. Due checks run on command invocation, not on a schedule while the project is idle.
- Each result includes observed time, freshness, provenance and affected resource; vulnerability remediation must respect advisory coverage and not guess safe versions.
- No full source upload, telemetry, lockfile mutation, dependency installation or automatic remediation.
- Providers may disclose package names/versions to configured upstream sources; this is not strictly offline. An offline mode must never invoke network-dependent providers.
- Support macOS/Linux initially; keep platform-specific path/process handling isolated and document what is tested. Windows support is a later compatibility decision.
- Maintain machine-readable output compatibility within the schema version.
- Do not treat a passing check as a guarantee of application security, compliance, or continued availability.

## 8. Not in v0.1

- SaaS dashboard, user accounts, payment processing, remote monitoring or monitoring when no command is run.
- Laravel application bootstrapping, hosted services, Redis Streams, databases or queues.
- Recreating Enlightn's entire analyzer catalog or building an in-house security research database.
- AI-powered code scanning, automatic patching, paid AI inference, repository access or GitHub App permissions.
- Full source-code scanning, application bootstrapping, or execution of application configuration to discover models. Discovery reads manifest package names, then recognized or configured model variables from the process environment and a local `.env` file. Source-code discovery, once added, runs before a configuration warning. A commercial lifecycle platform such as Since.dev is not required and is not a dependency. Official provider APIs are the lifecycle source. Since.dev may later be an optional fallback that stays disabled unless a project turns it on.
- Mandatory Snyk CLI/API or scraping Snyk's HTML. Optional Snyk integration is a later provider after confirming access/terms and demand.
- Full plugin marketplace, SARIF, MCP, monorepo orchestration, additional package managers or enterprise compliance features.

## 9. Validation and commercial path

### Validate the CLI before hosting anything

1. Replace the existing criticals script in at least two representative projects, with permission if they are not personal projects.
2. Discover AI integrations from manifests, then from recognized model variables. Test a configured model, a missing variable, announced shutdown dates, missing dates, missing credentials, and failed requests. A missing variable is a nonblocking configuration warning. An announced shutdown date produces a retirement finding. A missing model or a missing date does not.
3. Compare results against original tooling using fixtures and authorized real projects; explain discrepancies rather than assuming matching vulnerability databases.
4. Track actual warm runtime, fresh runtime, network calls, missed known advisories, false positives and user effort.
5. Ask 5–10 independent developers to try the CLI on real projects and provide concrete feedback. Focus on repeat usage, setup friction, and whether it eliminates scripts or maintenance surprises.
6. Release to GitHub and Packagist only after source licensing, privacy, dependency vulnerabilities and documentation checks.

Suggested decision gate: use it personally for several weeks, successfully replace at least one script, demonstrate reliable warm execution, and find repeat external users before considering paid hosting.

### Future commercial option (not a commitment)

A hosted service could monitor declared dependency inventories for new findings without an active local developer, manage portfolios, alert teams and record historical changes. That is different recurring value from running the CLI. The free CLI must remain useful independently. Current budget: no required hosting, domain, paid data or paid AI inference. SaaS infrastructure and pricing remain separate future decisions.

## 10. Open decisions

- License is MIT. The source repository is [bhamner/stack-scout](https://github.com/bhamner/stack-scout). Packagist publication stays deferred until the release gate.
- Choose and verify actual upstream provider data access, severity coverage, attribution, automated access and redistribution terms before enabling production adapters.
- Official AI provider APIs are the primary lifecycle source. Stack Scout does not depend on Since.dev or another commercial lifecycle intelligence platform.
- OpenAI's model list is the first lifecycle adapter. Anthropic and Gemini stay in the integration registry until their own official adapters exist. The registry is a versioned JSON document that can be updated without a package release. Since.dev remains a possible later fallback and defaults to off.
- Compare practical CLI workflow with relevant competitors before claiming unique differentiation.
- Validate supported runtime/tool versions, benchmark environment and packaging against actual installations.

See [Technical architecture](ARCHITECTURE.md) and [MVP roadmap](ROADMAP.md) for implementation details. Architecture defines the CLI semantics; this document defines product intent.
