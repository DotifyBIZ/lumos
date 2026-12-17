# Security policy

## Reporting a vulnerability

Please do not open a public issue. Report privately, either through GitHub's
private vulnerability reporting (the repository's Security tab, "Report a
vulnerability") or by email to **cert@dotify.biz**.

Include the affected version or commit, the steps to reproduce, and the impact
as you understand it. We acknowledge reports and agree a fix with you before
anything is made public.

## Supported versions

Lumos has no release yet. Report against the latest commit on `main`.

## Where to look hardest

- **The document root.** Lumos keeps its code inside `public/` behind deny
  rules. Any way to read a file under `config/`, `src/`, `views/`, `lang/`,
  `database/` or `storage/`, or to run a PHP file other than `index.php`, is a
  vulnerability.
- **Uploads.** An uploaded file must never run as code or act as the site.
- **Sessions and forms.** Every state-changing admin request needs a valid
  CSRF token.
- **Secrets.** Secrets in settings are encrypted with the key in
  `lumos-config.php`; a way to read one in plain text is a vulnerability.
