# 0004: WordPress sites move in through an exporter that Lumos pulls from

**Status:** Accepted · 2026-12-14

## Context

Dotify's site and its clients' sites run on WordPress with Elementor, and they
must move to Lumos quickly and stay editable (ADR 0003). The source has to give
more than WordPress's own export file: the Elementor layout of every page, the
Theme Builder templates and their conditions, the kit's colours and fonts, the
menus, and the SEO fields and redirects of Yoast, Rank Math and Redirection.

Shared hosting limits both ends. An upload can be capped at a few megabytes,
and a request can run for 30 seconds or less, while a site's media library can
hold gigabytes.

## Decision

**An exporter plugin is installed on the old site.** It lives in its own
repository, DotifyBIZ/lumos-exporter, under GPL-2.0-or-later as WordPress
expects, as Lumos is. The plugin only reads: it never
changes the site, and it removes its options when it is deleted.

**Lumos pulls, in short steps.** In WordPress, Tools → Lumos export creates a
token. The token is 32 random bytes, shown once, kept only as a SHA-256 hash,
and valid for 24 hours or until revoked. In Lumos, the import screen takes the
site's address and the token. Lumos then reads the site over HTTPS. Each
request of the admin's browser lets the server do one bounded step: one page
of one list, or a few media files. A step that times out runs again, and an
import that stopped resumes where it was.

**The plugin sends raw data, and Lumos converts it.** The Elementor JSON, page
settings, template types and conditions go across as WordPress stores them.
The mapping to Lumos layouts lives in Lumos. A better mapping then ships with a
Lumos update and can be applied to an import that is already in, without
touching the old site.

### The protocol, version 1

Every request is a GET to `<site>/?rest_route=/lumos-export/v1/<route>`. This
form works with or without pretty permalinks. The request carries the token
in an `X-Lumos-Token` header; some hosts strip `Authorization`. Every response
is JSON with `"v": 1`. A list comes 50 items at a time, as
`{"v": 1, "items": [...], "more": true}`, and takes `page`, counting from 1.

| Route | What it gives |
|---|---|
| `manifest` | The site: name, address, language, time zone, front page and posts page, WordPress and plugin versions (Elementor, Elementor Pro, Essential Addons, Yoast, Rank Math, Redirection, Polylang, WPML), the active kit's id, and how many entries of each type and media files there are |
| `entries?type=<post type>` | Entries of one type, any status but trash: id, slug, parent, order, title, excerpt, raw content, dates in UTC, author name, address, featured image, terms by taxonomy, page template, language and translations, `elementor` (data, page settings, template type, conditions) and `seo` (every `_yoast_wpseo_*` and `rank_math_*` field) |
| `terms?taxonomy=<taxonomy>` | Terms: id, name, slug, parent, description, language |
| `media` | Attachments: id, address, type, size in pixels, alt text, title, caption, date |
| `menus` | Menus with their items and the theme locations they fill |
| `redirects` | Redirects from Redirection, Rank Math and Yoast Premium: from, to, status code |
| `users` | Since exporter 1.4.0: users in id order: id, login, email, display, first and last name, nickname, bio, locale, website, registration date in UTC, roles, post count, avatar (a media id) and `password`, the hash WordPress keeps, sent only when the request came over HTTPS (else `null`). Entries carry `author_id`, comments `user`, and the manifest counts `users` |

Lumos downloads each media file from its public address. Each file is checked
as an upload is: images and sanitised SVG go in, and other files are listed in
the import report.

Before an import that writes anything starts, the admin chooses who of the
old site's users comes over, and as what: a role, or a visitor account. A
person whose email Lumos has already is linked to that account, which does
not change. A new account keeps the WordPress hash, and no password of its
own, until its first sign-in: Lumos checks the password against the hash
(WordPress 6.8's bcrypt of an HMAC, bcrypt, phpass, or an old MD5), then
stores its own hash and forgets the old one. An account that came without a
hash it can check is mailed a link to set its password when it tries to sign
in. The hash is kept on the account only: never in the import's state, its
map, its report or the log. An exporter older than 1.4.0 has no `users`
route: the import goes on without users, and its report says so.

Lumos remembers which source item became which Lumos item. Running an import
again then updates what it brought in before instead of copying it. Links
between entries are rewritten once all of them are in.

## Consequences

- One more repository to keep, and the plugin must be installed on each old
  site. Its only job is to read, so it rarely needs a new version.
- Importing needs outbound HTTPS from the Lumos host, which shared hosting
  allows.
- The token gives read access to drafts and private entries for a day. It is
  made by an administrator of the old site and can be revoked at once.
- With the users route, the token also gives the password hashes of the old
  site's users, over HTTPS only. A hash is as good as the password to an
  offline guesser, so a token for a site with many accounts is a secret to
  guard as well as the database it reads.
- A change to the protocol is a new version (`/lumos-export/v2/`). Lumos keeps
  reading the versions that plugins in the field still speak.
