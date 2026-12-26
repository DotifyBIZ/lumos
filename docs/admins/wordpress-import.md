# Importing a WordPress site

Lumos moves a WordPress site built with Elementor in through an exporter
plugin on the old site. The reasons are in
[ADR 0004](../adr/0004-wordpress-sites-move-in-through-an-exporter.md). Lumos
pulls the site in short steps, so it works on shared hosting.

You need:

- A Lumos site that is installed, and an account with the permission "Import a
  WordPress site".
- The exporter plugin, Lumos Exporter, installed and active on the old site. It
  only reads: it never changes the site.
- An old site that answers over HTTPS from the Lumos host.

## Get a token

On the old site, open Tools › Lumos export and make a token. Choose how long it
works: one day for a single import, or a week or a month for a move you run
again. It is shown once and works until then, or until you revoke it. Keep it out of anything
public.

## Run an import

1. In Lumos, open Maintenance › Import.
2. Enter the WordPress site address and the token.
3. Press **Dry run** to see what would come in without writing anything, or
   **Import the site** to import.
4. For an import that writes, Lumos first shows the old site's users. Tick who
   comes over and choose a role for each, or "Visitor account". Someone whose
   email already exists here is marked "Already here" and linked to that
   account, which does not change. Press **Continue**.
5. Leave the screen open while the steps run: templates, categories, tags,
   media, users, calculators, pages, posts, other entries, page order, headers
   and footers, menus, comments, submissions, links, redirects, fonts and page
   scripts. A step that times out is tried again. **Stop** ends the import;
   what came in stays.
   Calculators need the [Calculator module](calculators.md#wordpress-import)
   turned on.

A new user keeps their WordPress password hash and no password of their own
until their first sign-in, when Lumos checks the password and stores its own
hash. A user who came without a hash Lumos can check is mailed a link to set a
password when they try to sign in. If the site uses Microsoft sign-in, the
choice "Connect Microsoft accounts at first sign-in" connects people on their
first Microsoft sign-in.

An exporter older than 1.4.0 cannot send users: the import goes on without
them, and the report says so. The Elementor kit, which holds the site's
colours and fonts, must come across; if it does not, the import stops before
it writes any content.

## Read the report

When an import ends, the screen shows a table of what was new, updated and
skipped for each kind of content, then:

- **Widgets not converted yet**: Elementor widgets Lumos has no block for,
  with how often each appears. Those places show as "Not converted yet" in the
  editor.
- **Page scripts**: tracking and other code found in the old pages, each with
  the tool it was recognised as, such as Google Analytics 4 or Matomo.
  Review each one. **Add** puts a recognised tool into the cookie settings (see
  [Privacy and cookies](privacy-and-cookies.md)); **Leave out** drops it.
  Other code that is only scripts, such as Hotjar, Microsoft Clarity or the
  LinkedIn Insight Tag, can be added whole with **Add as own code**, by
  someone who may add raw HTML; it then runs after consent like the other
  tools. Code with other HTML shows "Cannot be added".
- **Not imported**: what could not come in and why, such as a file that is
  not an allowed type.

For a dry run, "Would come in" lists each item and whether it would be new,
updated or skipped. **Close** ends the dry run.

## Check the result

**Compare pages**, at the top of the Import screen, shows the old and the new
page side by side, with a status and remarks for each, so you can sign off
page by page. Maintenance › Link check finds broken links and images, such as
ones that still point at the old site.

## Run it again

Lumos remembers which item on the old site became which here. **Import again**
updates what an earlier import brought in instead of copying it, and brings
anything new. A better conversion that comes with a Lumos update is applied
the same way. Links between entries are rewritten after everything is in.
