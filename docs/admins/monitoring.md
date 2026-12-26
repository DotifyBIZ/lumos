# Monitoring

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
the metrics scope, made under Maintenance › API tokens and sent as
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

## Statistics

The site counts its own visits without cookies, so it needs no consent banner
for them. Each page sends its view to `/stats` once it is shown, cached pages
too. A visitor is told apart for one day by a hash of their address and
browser, with a salt replaced every day and never kept, so no one can tell who
it was or follow them to the next day. Kept per day and page: views, visitors
and the other site they came from. Programs that say so are not counted.

Statistics, below Dashboard, shows the last 7, 30 or 90 days. People who may
change settings can turn counting off there.


## Scheduled tasks

Lumos runs its own work as scheduled tasks: scheduled publishing, the search
index, smaller image copies, the file check, the link check, the privacy
clean-up, the daily backup and automatic updates. A cron job that runs once a
minute starts them; the line to use is under Settings and in
[Installation](installation.md#scheduled-tasks). Under Settings, "Scheduled
tasks" shows for each task when it last ran, whether cron or a visit started
it, and whether it is done or failed, with the reason. A failing task also
shows in `/api/v1/metrics` and in the Zabbix template.
