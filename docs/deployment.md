# Deployment

This page describes what a host needs, how Lumos is installed and updated, and
how the document root is protected.

## What the host needs

- PHP 8.2 or newer, with `ctype`, `curl`, `dom`, `fileinfo`, `json`,
  `mbstring`, `openssl`, `pdo_mysql`, `sodium` and `zip`. Lumos refuses to start
  without them and says which one is missing.
- MySQL 8.0 or MariaDB 10.6 or newer, with an empty database and a user that
  can create tables in it.
- Apache with `mod_rewrite`, or nginx with the rules below.

## What is uploaded

The whole `public/` folder goes into the document root. Nothing else in the
repository is uploaded.

Lumos keeps its own code inside `public/`, because shared hosting usually
lets you upload only into the document root. Deny rules keep that code
private: only `index.php` runs, and only `assets/`, `uploads/` and the
`assets/` folder of each module and theme are served as files.

These live only on the host and must be excluded from every upload, because an
FTP mirror deletes what it does not have:

- `config/lumos-config.php` and `config/setup-code.php`
- everything in `uploads/` and `storage/` except their `.htaccess`

## First install

1. Create an empty MySQL or MariaDB database and a user for it in your host's
   panel.
2. Upload the `public/` folder into the document root.
3. Open the site in a browser. Lumos opens its installer and writes a setup
   code to `config/setup-code.php`. If it says it cannot write its settings,
   let the web server write to `config/`, for example in your host's file
   manager, and reload the page.
4. Open `config/setup-code.php` on the server, for example over FTP, copy the
   code and enter it. Only someone who can read the server's files can
   install.
5. Enter the database's server, port, name, user and password.
6. Name the site and create the first owner: the one account that can do
   everything.

Lumos then writes `config/lumos-config.php`, deletes the setup code and signs
you in, ready to add a passkey or an authenticator app. Until
`lumos-config.php` exists, every address leads to the installer.

### Scheduled tasks

Add a cron job in your host's panel that runs once a minute. Settings shows
the exact line, for example:

```
* * * * * php /home/site/public_html/index.php tasks
```

If cron is missing, visits start the tasks that are due, after the page has
been sent. That works only where PHP runs under FPM or LiteSpeed, and only
while the site has visitors. Under Settings, "Scheduled tasks" shows when each
task last ran and what started it.

### Backups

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

## Update

An owner can upload a release as a zip under Packages in the admin. The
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
Then continue with step 3 below. Modules and themes are uploaded
the same way, each as a zip with one folder named after its key.

By hand:

1. Back up the database.
2. Upload the new `public/` folder over the old one, but do not mirror it:
   leave the files that exist only on the host, listed above, where they are.
3. Open the site. The first request after new code makes its database
   changes on its own; while they run, for a few seconds, the site answers
   503 with Retry-After. If a change fails, the site and the admin keep
   working, the dashboard and Health say so, and Lumos tries again every five
   minutes.

## Check after every upload

Each of these must answer 403 or 404, never 200:

```bash
curl -sI https://example.com/config/lumos-config.sample.php
curl -sI https://example.com/src/App.php
curl -sI https://example.com/views/errors/message.php
curl -sI https://example.com/storage/.htaccess
```

`GET /api/v1/health` answers `{"status":"ok"}` when Lumos can reach its
database, and 503 otherwise.

`GET /api/v1/metrics` answers the version, the PHP version, database updates
waiting, the last file check, failed sign-ins, refused requests and errors in
the last 24 hours, failing scheduled tasks, the newest backup, and recent
changes, form submissions and comments waiting. It needs an API token with
the metrics scope, made under System › API tokens and sent as
`Authorization: Bearer lumos_…`. The token is shown once; revoking it refuses
it on its next request.

## Zabbix

[zabbix-template-lumos.json](zabbix-template-lumos.json) is a Zabbix 7.0
template, "Lumos by HTTP". Import it under Data collection › Templates, link
it to a host and set its macros:

- `{$LUMOS.URL}`: the site's address, such as `https://example.com`.
- `{$LUMOS.HOST}`: its host name, for the TLS certificate check.
- `{$LUMOS.TOKEN}`: an API token with the metrics scope.

It reads `/api/v1/health` and `/api/v1/metrics`, opens the front page, and
warns when the site is down or slow, files differ from the release, sign-ins
fail often, errors are logged, a task fails, the newest backup is older than
two days, database updates wait, or the certificate is near its end. The
certificate check needs Zabbix agent 2 on the server or proxy that polls.
Change the limits with the other `{$LUMOS.*}` macros.

## Nox

Nox watches many Lumos sites from one place. Under System › Nox an owner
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

1. The zip is checked as an upload under System › Packages is. A zip that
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
saved since. Later, restore the backup under System › Backups. Both are
logged under Activity.

`GET /api/nox/v1/backups` lists the backups kept here, newest first, as
`{"backups":[{"name","size","created"}]}`.

`POST /api/nox/v1/restore?backup=lumos-….zip&change=CHG-123` backs the site
up, then restores that backup, as System › Backups does, and answers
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

## Statistics

The site counts its own visits without cookies, so it needs no consent banner
for them. Each page sends its view to `/stats` once it is shown, cached pages
too. A visitor is told apart for one day by a hash of their address and
browser, with a salt replaced every day and never kept, so no one can tell who
it was or follow them to the next day. Kept per day and page: views, visitors
and the other site they came from. Programs that say so are not counted.

Statistics, below Dashboard, shows the last 7, 30 or 90 days. People who may
change settings can turn counting off there.

## Cookies and outside analytics

System › Cookies sets the outside tools a site may load: Google Analytics 4,
Google Tag Manager, Matomo and the Meta Pixel. With none set, there is no
banner. With any set, each page asks once, in a banner at the bottom, and loads
nothing from outside until the visitor answers:

- **Statistics** loads Google Analytics and Matomo.
- **Marketing** loads the Meta Pixel.
- Google Tag Manager loads when either is allowed. Google's Consent Mode v2
  signals (`analytics_storage`, `ad_storage`, `ad_user_data`,
  `ad_personalization`) are set from the answer before it loads.

The answer stays in the visitor's browser, so cached pages still serve
everyone. A visitor changes it with the small button the banner leaves, or with
any link to `#cookie-settings`, for example in the footer menu. Allowing less
than before deletes the tools' cookies and reloads the page.

The site keeps each answer as the record of consent: a random number the
browser made, what was allowed, when, and the version of the question. There is
no address and no name. Records are kept as long as form submissions (Privacy).
Adding a tool, or **Ask everyone again**, asks every visitor again.

The banner's title and text default to the site's language. A privacy page
chosen there is linked from the banner. The Content-Security-Policy allows the
tools' hosts only while they are set. Tags that Tag Manager adds as custom
HTML need inline scripts, which the policy refuses.

## Admin addresses

Under System › Security an owner can list the IP addresses and ranges the
admin answers to, sign-in included; every other address gets 403, and the
refusal is logged. Saving a list without your own address is refused. Behind
a proxy or CDN, list its ranges as trusted proxies too, so the visitor's own
address is read. Locked out all the same, say from a new connection? Add
`'admin_allowlist' => false,` to `config/lumos-config.php` over FTP, sign in,
fix the list, then take the line out again.

## Request filtering

Before Lumos does anything else, it refuses requests that only scanners and
attacks send, with 403, and logs them: WordPress sign-in and XML-RPC, `.env`
and `.git`, path traversal, script and SQL injection in the query string, and
known scanner user agents. It reads the path, the query and the user agent,
never the body. Old WordPress upload addresses still reach their redirects. If
it ever stands in a real visitor's way, `'firewall' => false,` in
`config/lumos-config.php` turns it off.

## Privacy

Under System › Privacy an owner sets how long the site keeps form
submissions (24 months by default) and IP addresses (90 days). A daily task
deletes what is older: submissions, IP addresses in the activity log, signed-in
browsers and sign-in attempts not seen since, and log files. Visitor accounts
never confirmed are deleted after a week.

To answer a request about one person, enter their email address. The site
finds their visitor account, their comments and the form submissions with that
address as an answer. "Export" downloads it as JSON; "Erase" deletes it. The
activity log records that it was done, not the address. Admin users are
changed or deleted under Users.

"Legal pages" drafts a privacy policy, a cookie policy or an accessibility
statement (deklaracja dostępności, for public bodies), in Polish for a Polish
page and in English for any other. Each is written from the site's settings:
the company and contact details, what the site keeps and for how long, the
outside tools of the cookie banner by its categories, and the forms, comments,
accounts, videos and maps it really has. Square brackets mark what the site
cannot know, such as the hosting provider. The draft is a new page at the next
free address, so it never replaces one already there, such as an imported
privacy page. Read it, fill in the brackets and publish it.

## Microsoft sign-in

The `entra` module lets people sign in to the admin with Microsoft Entra ID.
Turn it on under Modules, then, in the Entra admin centre:

1. Register an app (single tenant). Add a Web redirect URI: the one shown under
   System › Microsoft sign-in.
2. Under Token configuration, add the groups claim (security groups, as group
   IDs) to the ID token.
3. Under Certificates & secrets, make a client secret.

Paste the Directory (tenant) ID, the Application (client) ID and the secret
under Microsoft sign-in, and list which group gives which role, one
`group ID = role` per line; the first match wins. Everyone gets their group's
role on each sign-in, and the change is written to Activity. Someone in no
listed group is refused.

A Microsoft account is known by its Entra tenant and object ID, never by its
email. The first sign-in makes an account, unless one with that email already
exists: its holder signs in to it with their password and connects Microsoft
under Your account. Owners are made by hand, so no group gives that role, and
an owner neither connects nor signs in with Microsoft, so Lumos's second step
always guards them. For everyone else Entra's own multi-factor rules apply;
Lumos does not ask for its second step after a Microsoft sign-in. Passwords and
passkeys keep working.

Accounts that Microsoft sign-in made before it knew accounts by their ID are
not connected and have no password: send each a sign-in link from Users, so
they can choose one and connect Microsoft.

## Visitor accounts

Visitors can have accounts of their own on the site, apart from the admin's
users; they never open the admin. Under People › Visitor accounts, turn on
"Visitors may register". Mail must be set up under System › Mail: the site
mails a link to confirm each address, and a link to set a new password.

The pages are at `/account` (`/account/sign-in`, `/account/register`,
`/account/forgot`), in the theme's layout and the site's first language; a
page with the same address is hidden by them. A theme replaces them by
shipping its own `account.php`. The "Visitor account" block shows links to
sign in and register, or the account's name once signed in. A visitor signed
in comments under the account's name. Accounts can be deleted by their owner
or under Visitor accounts.

A page or post marked "Only for signed-in visitors" asks anyone else to sign
in first, and comes back to it after. The site's own people see it too. It is
left out of the sitemap and the site search, and is never kept or indexed;
lists of posts still show its title and summary.

## nginx

nginx does not read `.htaccess`. These rules do the same work. They have not
yet been run on a live nginx server.

```nginx
root /path/to/public;
index index.php;

location ^~ /.well-known/ { try_files $uri =404; }
location ~ (^|/)\. { return 403; }
location ~ ^/(config|src|views|lang|database|storage|scripts|vendor)(/|$) { return 403; }
location ~ ^/(modules|themes)/[^/]+/assets/ {
    location ~* \.(php[0-9]?|phtml|phar|pht)(\.|$) { return 403; }
    try_files $uri =404;
}
location ~ ^/(modules|themes)(/|$) { return 403; }
location ^~ /uploads/ {
    add_header X-Content-Type-Options nosniff always;
    location ~* \.(php[0-9]?|phtml|phar|pht|cgi|pl|py|sh|asp|aspx|jsp)(\.|$) { return 403; }
    location ~* \.(svgz?|[sx]?html?|xht|xml|xslt?)$ {
        add_header X-Content-Type-Options nosniff always;
        add_header Content-Security-Policy "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox" always;
    }
}
location ~* \.(sql|log|bak|dist|sample|neon|lock|ini)$ { return 403; }
location = /index.php {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
    fastcgi_pass unix:/run/php/php8.2-fpm.sock;
}
location ~* \.(php[0-9]?|phtml|phar|pht)(\.|$) { return 403; }
location / { try_files $uri /index.php$is_args$args; }
```

The `.htaccess` also lets browsers keep static files and compresses text. On
nginx, add `expires 30d;` inside `location ^~ /uploads/`, `expires 7d;` inside
the module and theme `assets/` location, and turn compression on:

```nginx
gzip on;
gzip_types text/css application/javascript application/json application/xml application/rss+xml image/svg+xml;
```
