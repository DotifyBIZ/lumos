# Updates and backups

This page describes how a site is updated, by hand, by itself or by Nox, and
how it is backed up.

## Update from the admin

An owner can upload a release as a zip under Maintenance › Packages. The
zip holds the repository with `public/` in it, or `public/` alone. Lumos
checks the zip, backs up the site, and replaces its own files and the
modules and themes the release ships. It never touches the config, storage
or uploads. If any file cannot be written, the files already replaced are
put back. "Check for updates" on the same screen finds the newest release on
GitHub; updating to it runs as steps on one screen: backup, download,
install, database. The files a release replaced are kept,
so "Go back" returns to the release before, as long as the database has not
changed since. Once it has, restore the backup made before the update first.
Each release carries a list of its files' checksums, and "Check the files" on
the same screen, run daily as well, reports files changed or gone since, and
PHP files that are not Lumos's own in its code folders or in uploads.
Modules and themes are uploaded
the same way, each as a zip with one folder named after its key.

## Update by hand

1. Back up the database.
2. Upload the new `public/` folder over the old one, but do not mirror it:
   leave the files that exist only on the host, listed in
   [Installation](installation.md#what-is-uploaded), where they are.
3. Open the site. The first request after new code makes its database
   changes on its own; while they run, for a few seconds, the site answers
   503 with Retry-After. If a change fails, the site and the admin keep
   working, the dashboard and Health say so, and Lumos tries again every five
   minutes.

## Automatic updates

Under Maintenance › Packages, an owner can turn on "Update automatically". The
scheduled task "Automatic updates" then looks for a newer release every six
hours and installs it as the update screen does: after a backup, one update at
a time. The screen shows when Lumos last updated itself, or why an automatic
update failed. A site that Nox manages is never updated this way: the switch is
replaced by "Nox updates this site." and updates arrive through Nox, below.

## Backups

Only owners see Backups in the admin. Lumos makes a backup every day (it can
be turned off) and on request. Each one is a zip of the database and the
uploaded files, kept in `storage/backups`; the newest seven stay. Each backup
can be copied off the host, to an S3-compatible bucket (path-style addresses,
over HTTPS), to an SFTP server or to a WebDAV folder (over HTTPS). SFTP needs
the PHP `ssh2` extension; without it the option is greyed out. In a bucket or
an SFTP folder Lumos keeps the newest 1 to 90 copies it made (7 by default) and
removes older ones; other files there are never touched. A WebDAV folder's old
copies are left to its own rules. Secret keys and passwords are stored
encrypted, and asked for again when the address, server or user changes. A copy
that fails never fails the backup: the Backups screen and the Health screen
("Last off-site copy") show it. SFTP checks the server's key against its SHA-1
fingerprint before it signs in: enter what
`ssh-keyscan host | ssh-keygen -lf - -E sha1` shows (`SHA1:…`), or the same
fingerprint as hexadecimal digits.

To move a site, or to start again after losing one:

1. Install Lumos as above, on an empty database.
2. Sign in as the new owner, open Backups and upload the backup. A file larger
   than the host allows to upload can be copied into `storage/backups` over
   FTP instead.
3. Restore it. Lumos first backs up the site as it is, then replaces the
   database and the uploaded files, and signs you out. Sign in with an account
   from the backup.

A new install has its own app key, so what the old key encrypted cannot be
read and is removed: authenticator apps, recovery codes, passkeys, and saved
passwords such as the mail server's. Passwords still sign in. Set the rest up
again.

## Nox

Nox watches many Lumos sites from one place. Under Maintenance › Nox an owner
connects the site: it makes a key, shows it once with the address to give Nox,
`https://example.com/api/nox/v1`, and keeps it encrypted. **New key** replaces
it; **Disconnect** removes it, and the address answers 404 again.

`GET /api/nox/v1/site` answers with the site's name, address and languages,
the Lumos, PHP and database versions, the theme and its version, each module
with its version and whether it is on or failing, and the same figures as
`/api/v1/metrics`.

Each request carries three headers:

- `X-Nox-Time`: the Unix time it was sent. More than five minutes from the
  site's clock is refused.
- `X-Nox-Nonce`: 16 to 64 letters, digits, `-` or `_`, never sent twice. The
  site remembers each for ten minutes and refuses it a second time.
- `X-Nox-Signature`: the hex HMAC-SHA256, with the key, of these lines joined
  by a newline: the time, the nonce, the method in capitals, the path with its
  query (encoded as RFC 3986), and the hex SHA-256 of the body (of an empty
  string for `GET`).

A request that is not signed right gets 401.

### Pushed updates

`POST /api/nox/v1/update?change=CHG-123` puts a module, a theme or a Lumos
release in place, sent as the body with `Content-Type: application/zip`. The
`change` names Nox's change record: letters, digits, `_`, `.`, `:` or `-`,
at most 64. One update runs at a time; a second gets 409.

1. The zip is checked as an upload under Maintenance › Packages is. A zip that
   cannot be used gets 422, and nothing changes.
2. The site is backed up. If that fails, nothing changes.
3. The package goes in, the database changes it brings are made, and the site
   reads itself as Nox does. If a change fails, or the site does not answer
   with the new version, the files go back, and the database too if it
   changed; the answer is 500 with the code `rolled_back`. A site that cannot
   reach itself at all is not counted as failing: Nox reads it next.

`POST /api/nox/v1/rollback?change=CHG-123` takes back the last update pushed,
named by its change record, within an hour of it: the files, and the database
from the backup if the update changed it, which also takes back anything
saved since. Later, restore the backup under Maintenance › Backups. Both are
logged under Activity.

`GET /api/nox/v1/backups` lists the backups kept here, newest first, as
`{"backups":[{"name","size","created"}]}`.

`POST /api/nox/v1/restore?backup=lumos-….zip&change=CHG-123` backs the site
up, then restores that backup, as Maintenance › Backups does, and answers
`{"restored","before","change"}`, `before` being the backup made first. It
holds the same lock as an update. Errors: 400 `change_required`, 404
`not_found`, 409 `busy`, 500 `restore_failed`. It is logged under Activity.

### Support sign-in

Nox signs Dotify support in with a link:

```
https://example.com/admin/nox/support?email=…&name=…&time=…&nonce=…&signature=…
```

`time` and `nonce` are as in the headers above, and `signature` is made the
same way, as a `GET` with no body, over the path below the site's address and
the query before `&signature=`, in the order sent. The link works once and
for five minutes.

The first sign-in of an address makes an Administrator account for it, with
no password, so it can be used only from Nox. An address that belongs to
anyone else is refused, and so is a support account an owner has turned off
under Users. Each sign-in is logged under Activity.

