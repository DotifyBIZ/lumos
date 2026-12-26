# Site design

Two screens under Website set how the site looks: Brand and Theme parts. Both
need the permission "Change the theme". Which theme draws the site is chosen
in [Settings](settings.md#the-site).

## Brand

Website › Brand holds the site icon, the brand colours and the site's own
fonts.

### Set the site icon

1. Open Website › Brand.
2. Under **Site icon**, choose an image from the media library.
3. Press **Save**.

An icon that is not an image in the media library is refused.

### Add and change colours

Each colour has a name and a value. Lumos turns it into a CSS variable,
`var(--l-c-name)`, shown beside it once it is saved, and the variable is
written into every page. Change a colour here and it changes wherever the
variable is used.

1. Open Website › Brand.
2. Fill in one of the empty rows at the foot of **Colours**: pick the colour,
   then type its **Colour name**.
3. Press **Save**.

- A colour keeps its variable name for good. Renaming it later changes the
  label, not the variable, so nothing that uses it loses its colour.
- A row without a name is dropped on save. This is how you remove a colour.
- A value is `#rgb`, `#rrggbb`, `#rrggbbaa` or `rgb()` / `rgba()`. A value
  with transparency shows as text instead of a colour picker.
- A site has at most 24 colours. A colour that cannot be read stops the save
  with "A colour could not be read. Give each a name and a colour."

A WordPress import brings in the Elementor kit's global colours here. See
[Importing a WordPress site](wordpress-import.md).

### Add a font

Fonts are added by name from Google Fonts. Lumos downloads the files once and
serves them from the site itself, so visitors' browsers do not contact Google.

1. Open Website › Brand.
2. Under **Fonts**, type the **Font name** as Google Fonts writes it, such as
   Montserrat.
3. Press **Add**.

The list shows each font with its number of files. Delete one with the bin
icon; this cannot be undone.

- Only the Latin and Latin extended character sets are downloaded.
- The server needs to reach Google Fonts when you add a font. "Google Fonts
  has no font by this name" means the name is wrong; "The font could not be
  downloaded. Try again in a moment." means the download failed.
- A name is letters, digits and spaces, up to 60 characters.

## Theme parts

Website › Theme parts lists headers, footers, popups and synced sections that
are built in the page editor. The list shows each part's title, its kind,
whether it is published or a draft, and where it shows.

| Kind | What it is |
|------|------------|
| **Header** | The top of a page. |
| **Footer** | The foot of a page. |
| **Popup** | A box over the page. |
| **Synced section** | A block of content kept in one place, shown where a layout places it. |

### Make a part

1. Open Website › Theme parts.
2. Type a **Title**, choose the **Part** and press **Create**.
3. Press **Open in the editor**, build it and publish it there. It shows on
   the site only once it is published. Opening the editor needs the permission
   "Edit anyone's content".

A new header, footer or popup is set to show on the entire site.

### Choose where a part shows

A header, footer or popup shows where its conditions say. A synced section has
none.

1. Open the part from the list.
2. Under **Where it shows**, choose **Show on** or **Hide on**, then a place.
   The places are Entire site, Front page, All pages, All posts, Category and
   tag pages, Page not found, and each page by name.
3. Fill in the empty rows below to add more, or set a row's place to empty to
   remove it.
4. Press **Save**.

A part has at most 20 conditions. A part with none shows nowhere.

### Settings of a popup

A popup also has these, saved with its conditions:

- **Link that opens it**: the address to use as a link, such as `#popup-12`.
  It cannot be changed.
- **Opens**: **Only from its link**, or **When the page loads**.
- **After seconds**: 0 to 600.
- **Times per visitor**: 0 to 100. 0 opens it on every visit.
- **Width in pixels**: 200 to 1600.
- **Position**: **Top**, **Middle** or **Bottom**.
- **Full width**, **Dim the page** and **Close button**: switches. Without
  **Dim the page** the page stays in use while the popup is open.

### Delete a part

1. Open the part and press **Delete**.
2. The next screen lists, under **Used in**, the places that use it.
3. Press **Delete** again. This cannot be undone.

The list is a warning only: a part that is in use can still be deleted.
