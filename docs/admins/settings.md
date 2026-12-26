# Settings

Settings, in the Settings section of the admin menu, holds what applies to the
whole site. It needs the permission "Change site settings". Change what you
need and press **Save**.

## The site

- **Site name**: shown in the admin and used by the theme.
- **Logo**: an image from the media library.
- **Languages**: the first is the main language; the others get addresses that
  start with `/code/`, such as `/pl/`. Add one with **Add a language**; the
  arrows put them in order. An editor links a page to its translations in the
  page's settings. To add a language that is not offered, see
  [Developers](../developers/index.md#conventions).
- **Front page**: the page shown at the site's address. "None: the welcome
  page" shows Lumos's own welcome page.
- **Theme**: the theme that draws the site.
- **Time zone**: used for dates, and for the times that scheduled publishing
  goes by.
- **Largest file (MB)**: the largest file the media library accepts, from 1 to
  512. The host's own upload limit still applies.
- **Play YouTube background videos**: off by default, because YouTube then
  learns of every visitor.
- **Review changes before they go live**: changes by people who may not
  publish wait for someone who may to approve them. See
  [Review before going live](../editors/pages-and-posts.md#review-before-going-live).
- **Send other addresses to** the site's own address: any other domain that
  points at the site, and plain HTTP, is answered with a permanent redirect
  (301) to the address Lumos is installed on.
- **Comments on posts**, and **Who may comment**: "Anyone with a name and
  email" or "Only people signed in". Each comment is shown once approved. See
  [Forms and comments](../editors/forms-and-comments.md).

## Company and contact

**Company name**, **Tax ID**, **Phone**, **Email** and **Address** feed the
theme's contact blocks, the legal page drafts (see
[Privacy and cookies](privacy-and-cookies.md)) and the structured data search
engines read.

**Search engines see the site as run by** says whether that is an
organisation, a local business, a person, or nothing ("Not said").

**Rules for search engine robots (robots.txt)** is the text served at
`/robots.txt`.

**Profiles** are the site's Facebook, Instagram, X, LinkedIn, YouTube and
TikTok addresses. They are set once here and used by the "Social icons"
block and by search engines.

## Scheduled tasks

The table at the foot of Settings lists each task, when it last ran, what
started it and the result, and shows the cron line for the host. See
[Monitoring](monitoring.md#scheduled-tasks).

## Users and roles

Under People, owners and people with the matching permissions manage who can
sign in.

- **Users**: **Invite someone** with a name, email and role. The invitation is
  a sign-in link that works once and for 7 days. Lumos shows it to copy, and
  you send it to the person yourself; they choose their password with it. Later, **Make a sign-in link** gives a new link, and
  **Remove sign-in protection** removes someone's passkeys, authenticator app
  and recovery codes when they have lost their phone. A user can be disabled
  or deleted.
- **Roles**: a role is a set of permissions, shown as a grid. Lumos starts
  with Administrator (everything except managing owners), Editor (writes,
  edits and publishes all content, manages media and menus), Author (writes
  their own content; an editor publishes it) and Viewer (looks around and
  changes nothing). **Add a role** makes another. The owner, the account made
  at install, can always do everything. You can give only permissions you hold
  yourself.
- **Visitor accounts**: accounts for visitors, apart from the admin's users.
  See [Security](security.md#visitor-accounts).

An editor's day-to-day screens are described in the
[guide for editors](../editors/index.md).
