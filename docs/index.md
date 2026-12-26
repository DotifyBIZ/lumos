# Lumos

Lumos is a content management system for websites, written in plain PHP with a
MySQL or MariaDB database. It runs on ordinary shared hosting: no build step,
no command line and no Composer on the server. It is built to move Dotify's
website, and then its clients' websites, off WordPress.

**Status:** early development, not yet released. Lumos installs on a host
from the browser, signs people in with passwords, passkeys and two-factor
codes, and edits pages, posts, menus, media, headers, footers, popups and synced sections in a
visual editor. It imports a WordPress site built with Elementor. More of the
roadmap is in the repository's milestones.

## Guides

- **For editors**, people who write and edit a site: [Getting started](editors/index.md)
  covers signing in and the dashboard, then
  [pages and posts](editors/pages-and-posts.md), [media](editors/media.md),
  [menus](editors/menus.md) and [forms and comments](editors/forms-and-comments.md).
  Each page is also in Polish: [po polsku](editors/index.pl.md).
- **For admins**, who run a site and its host: [Overview](admins/index.md)
  covers [installation](admins/installation.md), [updates and
  backups](admins/updates.md), [settings](admins/settings.md), [importing a
  WordPress site](admins/wordpress-import.md), [privacy and
  cookies](admins/privacy-and-cookies.md), [security](admins/security.md) and
  [monitoring](admins/monitoring.md).
- **For developers**: [Local development](developers/index.md),
  [modules and themes](developers/modules-and-themes.md) and
  [release](developers/release.md).
- **For the owner**: [Ownership](ownership.md).
- **Decisions**: [Architecture decision records](adr/README.md).
