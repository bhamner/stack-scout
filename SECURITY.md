# Security Policy

## Reporting a vulnerability

Report a suspected vulnerability in Stack Scout privately:

[Open a private security advisory](https://github.com/bhamner/stack-scout/security/advisories/new)

That form is visible only to the repository maintainers until a fix is published. Do not open a public issue, pull request, or discussion for a security report.

Include:

- What is affected, and what someone can do with it
- Steps to reproduce, or a proof of concept
- The commit or version you tested
- A suggested fix, if you have one

Please allow a few days for an initial response. If the report is accepted, a fix is prepared in private and published with the advisory. If it is declined, you will get a short explanation.

## Scope

Reports about Stack Scout itself are in scope. That includes the CLI, configuration parsing, how checks are run, and how reports are rendered.

These are out of scope:

- A vulnerability in an application that Stack Scout scans
- An advisory that Composer or npm already reports for a dependency of some other project
- A flaw in PHP, Composer, npm, an AI provider API, or their registries

AI lifecycle checks read dependency names from the root manifest and recognized model variables from the process environment and the project's `.env` file. They do not upload source code, execute configuration, or store the raw `.env` file. A configured credential reference is sent only to that provider's official model-list endpoint, and the secret is not written to the cache, the report, or logs. The check fingerprint and the project lifecycle catalog each store a hash of the credential, so a different credential misses both caches and does not reuse another account's model list. Unrelated environment values are not read.

The AI integration registry is declarative JSON. Stack Scout does not execute commands or code from a registry document, and a downloaded registry cannot change authentication endpoints or provider adapters. A document that is malformed, uses an unsupported schema, contains an unknown field, or exceeds the size limit is rejected. The previous valid registry stays in use. The download URL is fixed to the Stack Scout repository and is not taken from project configuration.

Report those to the project that owns them.

## Supported versions

Stack Scout is not published. Security fixes land on the default branch.
