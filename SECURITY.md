# Security policy

Tangent 1.0.0 is the first stable release. Installation and upgrades have been verified on one shared server; initial installation has also been tested on a second server. Security reports are welcome, especially about authentication, invites, workspace separation and the client guest view.

## Reporting a vulnerability

Please do not open a public issue for security problems. Report privately through the repository's **Security** tab ("Report a vulnerability").

Include what you found, how to reproduce it, and the version or commit you tested. You will get a reply as soon as practical. This is a small project, so there is no guaranteed response time.

## Areas of most interest

- Access across workspaces, or a guest seeing internal content
- Login, password reset, invites and session or token handling
- Injection (SQL, script) and CSRF
- The installer and update pages, and their setup keys

## Scope

Security fixes are made on the current default branch; older tags are not maintained. Keep tested backups and apply updates promptly.
