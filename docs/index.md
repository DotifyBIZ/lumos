# Lumos

Lumos is a content management system for websites, written in plain PHP with a
MySQL or MariaDB database. It runs on ordinary shared hosting: no build step,
no command line and no Composer on the server. It is built to move Dotify's
website, and then its clients' websites, off WordPress.

**Status:** early development. The core is in place: routing, security
headers, sessions, CSRF protection, encrypted settings, translations and
database migrations. The installer, sign-in and content editing come next, so
Lumos cannot yet be installed on a site.

- For admins: [Deployment](deployment.md)
- For the owner: [Ownership](ownership.md)
- For developers: [Local development](development.md)
- Decisions: [Architecture decision records](adr/README.md)
