# Ownership

For the team that owns Lumos in the catalog.

## What the owner is accountable for

- The source in [DotifyBIZ/lumos](https://github.com/DotifyBIZ/lumos) and the
  releases cut from it.
- Security fixes, and getting them to every site that runs Lumos.
- The licence: Lumos is published under the GNU General Public License,
  version 2 or later.

## What it depends on

| Dependency | Used for |
|---|---|
| PHP 8.2 or newer | Runs Lumos. |
| MySQL 8.0 or MariaDB 10.6 or newer | All site data. |
| Apache with `mod_rewrite`, or nginx | Keeps the code inside the document root private. See [Installation](admins/installation.md). |
| Fraunces (SIL Open Font License) | The admin's display font, shipped in `public/assets/fonts/`. |
| Heroicons (MIT License) | The admin's icons, shipped in `public/assets/icons.svg`. |

Lumos has no runtime libraries ([ADR 0001](adr/0001-no-framework-no-runtime-dependencies.md)).
PHPUnit, PHPStan and PHP_CodeSniffer are development tools and are never
deployed.

## What depends on it

Dotify's own website is the first site built on Lumos. Client websites follow.
Nox, a central console for managing many Lumos sites, is planned.

## Data held

Today Lumos stores only settings, in the site's own database. A setting marked
secret, such as a mail password, is encrypted with the app key in
`lumos-config.php`. Logs in `storage/logs/` hold the time, the request path
and a reference for each error.

Users, content and form submissions arrive with later releases, and this page
will say how sensitive each is.

## Recurring duties

| Duty | Where its date comes from |
|---|---|
| Review the monthly Dependabot pull request for the development tools and GitHub Actions | Dependabot opens it on `staging` |

## Lifecycle

The owning team decides when Lumos is production, which versions are
supported and when they are retired. Today it is experimental. A support
policy is not decided yet; the owning team decides it before the first
release.
