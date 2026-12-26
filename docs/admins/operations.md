# Operations

Screens for keeping the site running: Mail, Health, Activity, API tokens and
Modules. [Updates and backups](updates.md), [Security](security.md) and
[Monitoring](monitoring.md) cover the rest of Maintenance and Settings.

## Mail

Settings › Mail sets how the site sends mail. It needs the permission "Change
site settings".

1. Open Settings › Mail.
2. Choose **Sent through**: the host's `mail()`, **SMTP** or **Microsoft 365**.
3. Fill in **Sender address** (required) and **Sender name**.
4. Fill in the fields of the choice (below) and press **Save**.
5. Under **Send a test message to**, check the address and press **Send**.

**SMTP**:

- **Server**, such as `smtp.example.com`, and **Port**.
- **Encryption**: STARTTLS, SSL/TLS or None. A user name is not allowed with
  None, because a password is never sent unencrypted.
- **User name** and **Password**.

**Microsoft 365**: **Tenant ID** (or its domain), **Client ID** and **Client
secret** of an Entra app with the Mail.Send application permission.

Passwords and the client secret are stored encrypted and never shown again; an
empty field keeps the one stored. After the SMTP server, port, encryption or
user changes, the password must be typed again, so it goes only to the server
it was given for.

The test message records whether it was sent. [Health](#health) shows it as
"Last mail test".

## Health

Maintenance › Health shows the site's checks, each **Good**, **Warning** or
**Problem**. It needs the permission "Change site settings". The same checks
are read by Nox.

| Check | Warning | Problem |
|-------|---------|---------|
| **PHP**, **Database** | | Their versions, always Good. |
| **Free disk** | under 500 MB | under 100 MB |
| **Last backup** | over 1 day old | over 7 days old, or never |
| **Last off-site copy** | a copy is set up and none has been made yet | the last copy failed |
| **Last task run** | over 1 hour ago | over 24 hours ago, never, or any task failing |
| **Last mail test** | never tested, or over 30 days ago | the last test failed, or over 90 days ago |
| **Page cache** | | its folder is not writable |
| **Failed sign-ins in 24 hours** | 10 | 50 |
| **Pending database updates** | | any, or the error of one that failed |
| **Smaller image copies** | PHP's GD extension is missing | |

With no off-site copy set up, that row reads "Off" and is Good. The page cache
reads "Off" when it is disabled.

For what to do about backups, see [Updates and backups](updates.md#backups);
for tasks, [Monitoring](monitoring.md#scheduled-tasks).

## Activity

Maintenance › Activity is the log of what people did in the admin, newest
first, 50 to a page (**Newer**, **Older**). It needs the permission "See the
activity log".

Each row shows **When** (in the site's time zone), **Who** with the IP address,
**What**, and the **Details**. **Nobody signed in** marks an action with no
signed-in user. **Show** narrows the list to Signing in,
Users, Roles, Pages or Settings, or everything.

An action a module adds, without a label of its own, shows by its code. How
long IP addresses are kept is in [Privacy and cookies](privacy-and-cookies.md).

## API tokens

Maintenance › API tokens makes the tokens that programs use to read the site's
health and metrics, such as [Zabbix](monitoring.md#zabbix). It needs the
permission "Manage API tokens".

### Make a token

1. Open Maintenance › API tokens.
2. Type a **Token name**, up to 100 characters, such as Zabbix.
3. Optionally set **Expires**: a date from today on. The token works to the
   end of that day (UTC). Empty means never.
4. Under **Access**, keep **Read health and metrics** ticked. It is the only
   access a token can have.
5. Press **Make a token**.
6. Copy the token, which starts `lumos_`, with **Copy**. It is not shown again.

### Revoke a token

Press **Revoke** beside it and confirm. Programs that use it are refused at
once. The list shows each token's access, expiry and when it was last used;
**Revoked** and **Expired** are marked.

## Modules

Settings › Modules lists the modules found in the site's `modules/` folder
with their version and status: **In use**, **Not in use** or **Broken**. It
needs the permission "Turn modules on and off". Modules are code a site adds;
see [Modules and themes](../developers/modules-and-themes.md).

- **Turn on** asks first, because the module's code runs on every page. A
  module that has a database table makes it when turned on. If that fails,
  the module stays off and the details are in the log.
- **Turn off** stops the module. Its data stays.
- A **Broken** module shows its reason and cannot be turned on.

Turning a module on or off is written to [Activity](#activity). A module adds
its own screens and permissions to the admin once it is on.
