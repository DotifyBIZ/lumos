# Content tools

The screens here shape what visitors reach: content types, redirects, the
site's search and the link check. Editors write pages, posts and media in
their own screens, described in the [guide for editors](../editors/index.md).

## Content types

Settings › Content types adds kinds of content beside pages and posts, such
as events or team members, and sets the extra fields of each. It needs the
permission "Change site settings".

The list shows Pages, Posts and each added type, with its address, its number
of entries and whether it is **Public** (its entries have pages on the site)
or **Internal**.

### Add a content type

1. Open Settings › Content types.
2. Under **New content type**, fill in **Name of one** (Event) and **Name of
   many** (Events), each up to 60 characters.
3. Leave **Address** empty to make it from the name of many, or type letters,
   digits and hyphens.
4. Turn **Public** off for a type whose entries have no page of their own.
5. Add its fields (below) and press **Add**.

The new type gets its own item in the Content section of the admin menu, where
its entries are written in the same editor as posts.

Limits: a site has at most 30 content types. An address that the system uses,
a language code, `category`, `tag` or `feed`, or one another type has, is
refused.

### Fields

Each row of the **Fields** table is one extra field:

- **Label**: up to 60 characters.
- **Holds**: Text, Number, Choice, Date, Link, Yes or no, Image, File, Group,
  Repeater, or an entry of Pages, Posts or a content type.
- **Choices**: for a Choice, 1 to 50 options separated by commas.
- **Required**: the editor must fill it in.
- **In a group**: puts the field inside the Group or Repeater above it.

A type has at most 30 fields; a repeater holds at most 50 rows. Open Pages or
Posts in the list to set their extra fields; the rest of those two cannot be
changed here and they cannot be deleted.

### Change or delete a type

- Open a type from the list, change it and press **Save**. While it has
  entries its **Address** cannot change.
- **Delete the content type** needs the type to have no entries in any
  language: "Delete its entries first."

## Categories and tags

Posts › **Categories and tags** (a button on the Posts screen) lists them with
their address and number of posts. It needs the permission "Edit anyone's
content". New ones are typed in the post editor; here they are changed.

- Open one to change its **Display name** or **Address**. The old address
  leads to the new one.
- **Merge into** moves the posts of one into another of the same kind and
  language and removes it. This cannot be undone.
- **Delete** removes the category or tag; its posts stay.

## Redirects

Website › Redirects sends visitors from an old address to a new one with a
permanent redirect (301). It needs the permission "Publish and unpublish",
because a redirect changes what visitors reach. A redirect is used only when
nothing is at the old address.

Lumos also adds one itself when an entry's address changes; that one leads to
the entry wherever it is now, so moving it again makes no chain.

### Add a redirect

1. Open Website › Redirects.
2. Type the **Old address** as a path, such as `/old-page`. For a language
   other than the main one, start with its code, such as `/pl/old-page`.
3. Type **Leads to**: a path on the site, or an address that starts with
   `https://`.
4. Press **Add a redirect**.

An address that the admin uses, one that leads to itself, one that would make
a loop, and one that already leads elsewhere are refused.

The list shows the newest first, 100 to a page (**Newer**, **Older**), with the
**Visits** each has had. The bin icon deletes a redirect; its old address then
no longer leads on.

### Not found

Under **Not found**, the addresses visitors asked for and did not find, the
most asked first, with the number of **Visits** and the last one. The site
keeps the most recent 1000.

- **Redirect** opens the form above with the old address filled in.
- The cross takes an address off the list.

## Site search

Website › Site search shows what visitors search for and tunes the results. It
needs the permission "Publish and unpublish".

- **Searches with no results** and **Most searched** list up to 50 searches
  each, with the number of searches and the last one. The site keeps the most
  recent 1000. The cross takes a search off the list.
- **Pinned results** put a page or post first for a search.
- **Synonyms** make words that mean the same find the same things.

### Pin a result

1. In either list, press **Pin a result** beside a search, or open the
   **Pinned results** form.
2. Check **Search for**, and type the **Page or post address**, such as
   `/about`, with the language code first for a language other than the main
   one.
3. Press **Pin a result**.

An address with no page or post is refused. A site keeps at most 200 pinned
results. The cross under **Pinned results** unpins one. A result whose page
was deleted shows as **Deleted**.

### Synonyms

Type one group of words a line, separated by commas, such as
`coffee, espresso, latte`, and press **Save**. A group holds at most 20 words,
and a site at most 200 groups.

## Link check

Maintenance › Link check finds links and images in published entries that lead
nowhere on this site, and addresses that still point at the old WordPress site
after an [import](wordpress-import.md). It needs the permission "Publish and
unpublish".

Nothing is fetched from the outside: an address on this site is looked up the
way a visit would be.

1. Open Maintenance › Link check and press **Run the check**.
2. If a message says the check is not done, press it again to go on from where
   it stopped. A run lasts about ten seconds.
3. Read the table: the entry, the **Kind** (Broken link, Broken image or Old
   address), the **Address**, and **Leads to** where Lumos can suggest one.
4. For a finding with a suggestion, **Redirect** adds a redirect from the old
   address to the suggestion. It is not offered for an address that has a
   query, such as `?p=12`.
5. The cross dismisses a finding. Open the entry's title to fix it in the
   editor.

The check also runs as a scheduled task; see
[Monitoring](monitoring.md#scheduled-tasks). The list shows up to 500 findings.

## Search the admin

The magnifying glass in the top bar searches entries of every type, files and
people at once, up to 20 of each. A result is shown only for someone who may
see that list: content needs "View content in the admin", files "Upload files"
or "Edit and delete any file", and people "Add and manage users". Theme parts
are found for those who may change the theme.
