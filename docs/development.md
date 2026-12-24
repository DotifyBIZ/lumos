# Local development

## What you need

- PHP 8.2 or newer with the extensions listed in [Deployment](deployment.md),
  and Composer for the development tools.
- For the database tests, MySQL or MariaDB with an empty database you can
  throw away. The tests drop every table in it.

## Run it

```bash
composer install
php -S 127.0.0.1:8000 -t public
```

Open <http://127.0.0.1:8000>. Until Lumos is installed, every page explains
that it is not set up yet. The built-in server ignores `.htaccess`, so it
serves files a real host denies: use it on your own machine only.

## Test it

The same commands CI runs:

```bash
find public tests -name '*.php' -print0 | xargs -0 -n1 php -l
vendor/bin/phpstan analyse --no-progress --memory-limit=1G
vendor/bin/phpcs
vendor/bin/phpunit
```

The database tests read their connection from the environment:

```bash
LUMOS_TEST_DB_HOST=127.0.0.1 LUMOS_TEST_DB_PORT=3306 LUMOS_TEST_DB_NAME=lumos_test \
LUMOS_TEST_DB_USER=lumos LUMOS_TEST_DB_PASSWORD=secret vendor/bin/phpunit
```

Without a reachable database they are skipped. CI sets
`LUMOS_TEST_DB_REQUIRED=1`, which turns a missing database into a failure.

## How the code is laid out

| Folder in `public/` | Holds | Web |
|---|---|---|
| `index.php` | The front controller | runs |
| `assets/` | The admin's stylesheet, icons and fonts | served |
| `src/` | The code, namespace `Dotify\Lumos\` | denied |
| `views/` | Plain PHP templates | denied |
| `lang/` | Translations, one file per language | denied |
| `database/migrations/` | Schema changes, applied in name order | denied |
| `config/` | `lumos-config.php`, written on the host | denied |
| `storage/` | Logs and sessions, written on the host | denied |
| `modules/`, `themes/` | Each one's code, and its `assets/` | `assets/` only |
| `uploads/` | Media, written on the host | served, never run |

## Modules

A module is a folder `public/modules/<key>/`, the key in lowercase letters,
digits and hyphens. It holds:

- `module.json`: `{"name": "Calculator", "version": "1.0.0", "description": "…"}`.
- `module.php`, which returns a function given the `App`. The function
  listens to `routes.register` for its addresses and screens, and to the
  filters `admin.nav`, `permissions`, `tasks` and `csp.site`. A menu item of `admin.nav`
  names its `group` by key: `content`, `site`, `people`, `settings` or
  `maintenance` (`""` puts it at the top); the old titles `Content`, `People`
  and `System` still work. To be placed in
  pages, it lists what it can draw in the filter `module.blocks` and draws
  one in the filter `block.<key>`.
- Optionally `database/migrations/`, applied when the module is turned on;
  `lang/<code>.php`; `views/`; and `assets/`, the only folder the web reaches.

Modules are turned on and off under Modules in the admin (`modules.manage`). Only modules
that are on are loaded. Turning one off removes its addresses, screens,
permissions and tasks, but keeps its tables and settings. A module that
fails while loading is logged and left out.

Lumos ships one module, `calculator`: price calculators built from fields and
a formula under Calculators, and placed in a page as a block.

## Conventions

- **Strings.** Write every interface string in English inside `t('…')` or
  `plural('…', '…', $n)` and add its translation to `public/lang/pl.php`.
  `TranslationsTest` lists any string that is missing. A new language is a
  copy of `pl.php` with its values translated.
- **Migrations.** A new file in `public/database/migrations/` named
  `YYYYMMDDHHMMSS_what_it_does.sql`. Never edit one that has been merged.
- **Errors.** Throw `HttpException` with an English message for anything the
  visitor should see; Lumos translates it. Everything else is logged with a
  reference the visitor can quote.

## Release

Set `App::VERSION` in `public/src/App.php`, merge to `main`, then tag that
commit `v` and the version (`v0.2.0`) and push the tag. The Release workflow
checks the tag against `App::VERSION`, packs `public/`, `LICENSE` and
`README.md` into `lumos-<version>.zip` and publishes it as a GitHub release.
Sites find it with "Check for updates".
