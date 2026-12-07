# Deployment

Lumos cannot be installed yet: the installer is still being built. This page
describes what a host needs and how the document root is protected, which is
already true of the code.

## What the host needs

- PHP 8.2 or newer, with `ctype`, `curl`, `dom`, `fileinfo`, `json`,
  `mbstring`, `openssl`, `pdo_mysql` and `sodium`. Lumos refuses to start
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
