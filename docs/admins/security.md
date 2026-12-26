# Security

## Admin addresses

Under Settings › Security an owner can list the IP addresses and ranges the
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

## Microsoft sign-in

The `entra` module lets people sign in to the admin with Microsoft Entra ID.
Turn it on under Modules, then, in the Entra admin centre:

1. Register an app (single tenant). Add a Web redirect URI: the one shown under
   Settings › Microsoft sign-in.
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
"Visitors may register". Mail must be set up under Settings › Mail: the site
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

