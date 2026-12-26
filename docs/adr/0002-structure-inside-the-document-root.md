# 0002: The code lives inside the document root

**Status:** Accepted · 2026-12-07

## Context

Shared hosting usually lets an upload write only into the document root, so
the code cannot sit above it. Lumos also has parts a plain web application
does not: modules and themes that carry both code and public files,
translations, uploads, and a database that an installer, not a person, keeps
current.

## Decision

Everything that ships is in `public/`, the document root, and only
`index.php` and the asset folders are reachable:

- `assets/` and `uploads/` are served as files; uploads never run as code.
- `modules/<name>/` and `themes/<name>/` publish their own `assets/` folder
  and nothing else.
- `config/`, `src/`, `views/`, `lang/`, `database/` and `storage/` are denied
  twice: by their own `.htaccess`, and by path in `public/.htaccess`, so
  losing one file on the host leaves the folder closed.
- Migrations live in `public/database/migrations/` and are applied by Lumos
  itself (the installer, and later the update screen), not by hand. There is
  no `schema.sql`: the migrations are the schema.
- The admin's stylesheet is written by hand in `public/assets/`, with no build
  step. The admin has a design of its own, so it does not link a shared design
  system.

`WebRootTest` fails when a folder would ship without its deny rules.

## Alternatives rejected

**Code above the document root.** Safer, and the right choice where the host
allows it, but most of the hosting Lumos targets does not.

**A `schema.sql` beside the migrations.** A second description of the schema
that can drift from the first, for an installer that can simply apply the
migrations in order.

## Consequences

- The deny rules are the only thing between the internet and the code, which
  is why they are tested and why the deployment guide lists the checks to run
  after every upload.
- On nginx, which ignores `.htaccess`, the same rules must be written into
  the server configuration ([Installation](../admins/installation.md)).
