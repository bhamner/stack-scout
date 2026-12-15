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
- A flaw in PHP, Composer, npm, or their registries

Report those to the project that owns them.

## Supported versions

Stack Scout is not published. Security fixes land on the default branch.
