# Lumos: instructions for agents and contributors

## Authorship

A tool that helps write a change is not its author. Do not add a
`Co-Authored-By` trailer naming an AI model, and do not add "Generated with"
or any other agent credit to a commit, pull request, changelog entry, comment
or document. The person who directed the work is the author. CI rejects a pull
request that breaks this rule.

## Ask before changing the structure

Do not add a top-level folder, or a folder directly under `public/`, on your
own. Propose it, show the tree, and wait for a yes. An agreed change gets an
ADR in `docs/adr/`.

## Git

```
flow:    <type>/… → staging → main      pull requests target staging
merge:   a merge commit                  never a squash or a rebase-merge
branch:  <type>/<short-description>     feat/passkey-sign-in
commit:  <type>(<scope>): <summary>     fix(router): answer head on get routes
```

Types: `feat` `fix` `docs` `style` `refactor` `perf` `test` `build` `ci`
`chore` `revert`; branches may also use `hotfix` and `release`. Subjects are
lowercase, imperative, at most 72 characters, with no full stop at the end. A
pull request title follows the same grammar. CI checks all of it.

The roadmap is the repository's numbered milestones, done in order; each
issue in them is one pull request. A pull request closes its issue
(`Closes #24`). Work that has no issue gets one in the right milestone first.

## Always

- No secrets in the repository: `lumos-config.php` is written on each host.
- Validate input where it enters: requests, files, settings, module manifests.
- Every route requires sign-in unless it is deliberately public.
- New logic comes with a test.
- No runtime dependencies ([ADR 0001](docs/adr/0001-no-framework-no-runtime-dependencies.md)).
  Development tools are pinned in `composer.lock`.

## Project

- **What this is:** Lumos, a modular content management system in plain PHP
  and MySQL for shared hosting. Themes and modules are code that a site adds;
  there is no plugin marketplace.
- **Structure:** plain PHP web application, with the code inside `public/`
  behind deny rules. Deviations in
  [ADR 0002](docs/adr/0002-structure-inside-the-document-root.md).
- **Run locally:** `php -S 127.0.0.1:8000 -t public`, then open
  <http://127.0.0.1:8000>. The built-in server ignores `.htaccess`, so it
  serves files a real host denies: use it on your own machine only.
- **Run tests:** as CI does:

  ```
  composer install
  find public tests -name '*.php' -print0 | xargs -0 -n1 php -l
  vendor/bin/phpstan analyse --no-progress --memory-limit=1G
  vendor/bin/phpcs
  vendor/bin/phpunit
  ```

  Database tests need an empty throwaway database, named by
  `LUMOS_TEST_DB_HOST`, `_PORT`, `_NAME`, `_USER` and `_PASSWORD`. Without
  one they are skipped; with `LUMOS_TEST_DB_REQUIRED=1`, as in CI, they fail.
- **Deployed by:** not from here. A site's own repository takes a Lumos
  release, adds its theme and modules, and uploads `public/` to the document
  root. See [Deployment](docs/admins/installation.md).

### Rules that keep it safe

- Every folder in `public/` except `assets/`, `uploads/`, `modules/` and
  `themes/` holds an `.htaccess` that denies the web, and `public/.htaccess`
  denies it by path as well (`WebRootTest`).
- Modules and themes publish their `assets/` folder and nothing else
  (`WebRootTest`).
- `index.php` is the only PHP file directly in `public/` (`WebRootTest`).
- Uploaded files never run as code (`WebRootTest`).
- Every state-changing request in the admin and the installer carries the
  CSRF token (`App::dispatch`, `CsrfTest`).
- Secrets in settings are encrypted with the app key (`FoundationTest`).
- Every interface string is written in English and has a Polish translation
  with the same placeholders (`TranslationsTest`). To add a language, copy
  `public/lang/pl.php`.
- A migration that has been merged is never edited; add a new one (CI step
  "Merged migrations are never edited").
- No file under `public/config/`, `public/storage/` or `public/uploads/` is
  committed except the deny rules and the sample config (CI step
  "No host files committed").
