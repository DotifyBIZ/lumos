# 0001: No framework and no runtime dependencies

**Status:** Accepted · 2026-12-07

## Context

Lumos has to run on the shared hosting its sites already use: upload by FTP,
no shell, no Composer on the server. Every library it ships is code in each
site's document root that somebody must keep current by hand, on every site,
and that most site owners will never update.

## Decision

Lumos is plain PHP 8.2 with its own small kernel: a router, a request and
response, sessions, a PDO wrapper, a migrator, views and translations. It
ships no Composer packages. Composer is used for development tools only
(PHPUnit, PHPStan, PHP_CodeSniffer), and `vendor/` is never deployed.

Cryptography uses PHP's own extensions: `sodium` for encryption and Ed25519,
`openssl` for the other signature checks, `hash_hmac` and `random_bytes`.

## Alternatives rejected

**A framework (Laravel, Symfony).** Mature and well reviewed, but it brings
hundreds of files into every site's document root and an update cadence that
shared hosting cannot follow. Its security advantage lasts only while it is
updated.

**A few libraries for the hard parts (WebAuthn, mail, HTML sanitising),
committed in `vendor/`.** All of the update problem, for the parts where an
outdated copy is most dangerous.

## Consequences

- We own security-critical code a library would otherwise provide: the
  WebAuthn parser, the HTML sanitiser, the SMTP client. Each needs tests per
  attack, not per method, because the tests are the review a library's
  maintainers would otherwise do.
- The kernel stays small on purpose. A feature that would need a large
  dependency is a reason to write less, not to add one.
