# Installation

This page describes what a host needs, what is uploaded, how Lumos is first
installed, and how the document root is protected. To update a site, see
[Updates](updates.md).

## What the host needs

- PHP 8.2 or newer, with `ctype`, `curl`, `dom`, `fileinfo`, `json`,
  `mbstring`, `openssl`, `pdo_mysql`, `sodium` and `zip`. Lumos refuses to start
  without them and says which one is missing.
- Recommended: `gd` with WebP, so images are kept as WebP with smaller copies
  (without it they stay as uploaded), and Imagick built with HEIC support, so
  iPhone photos are taken from any browser.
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
   manager, and reload the page. The installer starts in your browser's
   language; change it in the corner above the steps. The site keeps it.
4. Open `config/setup-code.php` on the server, for example over FTP, copy the
   code and enter it. Only someone who can read the server's files can
   install.
5. Enter the database's name, user and password, and its server and port
   if your host gives others than `localhost` and `3306`.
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
