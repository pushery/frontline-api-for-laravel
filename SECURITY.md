# Security Policy

## Supported versions

Security fixes are released for the latest minor version and for the minor version before it, each
as a patch release of that minor. While this package is in its `0.x` line, a minor version may change
the configuration or the control protocol, and the minor version before it keeps receiving fixes so
that an application can move when it is ready.

| Version | Supported |
|---|---|
| `0.x`, latest minor | Yes |
| `0.x`, previous minor | Yes |
| older | No |

## Reporting a vulnerability

**Please do not open a public issue for security vulnerabilities.**

Report them privately through GitHub's [private vulnerability reporting](https://github.com/pushery/frontline-api-for-laravel/security/advisories/new) (the "Report a vulnerability" button on the repository's Security tab). Include:

- a description of the vulnerability and its impact,
- the steps to reproduce it,
- the affected version(s),
- and, if possible, a suggested fix.

You can expect an acknowledgment within **3 business days** and an assessment of the report, including a remediation timeline, within **10 business days**. We will keep you informed throughout and credit you in the release notes once a fix ships, unless you prefer to remain anonymous.

## Dependency updates

This package declares version ranges, not a lock file: the versions of its dependencies in your application come from your own `composer.lock`. Keep them current with `composer update`, and run `composer audit` to check them against the known advisories.

This repository is a read-only mirror of the released tree. Releases arrive as tags, and it carries no update pull requests.
