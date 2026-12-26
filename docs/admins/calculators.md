# Calculators

The Calculator module builds price calculators. A visitor ticks boxes, picks
choices and types numbers, and the page shows the total as they go. You build
a calculator in the admin and place it in a page as a block. The module is
code that a site adds, and it is off until you turn it on.

## Turn it on

1. Open Settings › Modules. It needs the permission "Turn modules on and off".
2. Find **Calculator** and press **Turn on**, then confirm.

The module makes its database table when it is turned on. Once it is on, the
**Calculators** item appears in the Content section of the admin menu.
**Turn off** hides the screen and the block; the saved
calculators stay. See [Operations](operations.md#modules).

## Who can build them

The permission is "Build price calculators", in the group Calculators. Give
it to a role (see [Settings](settings.md#users-and-roles)).
Without it, the **Calculators** menu item and its screens are not there.

## The Calculators screen

Open Content › **Calculators**. The list shows each calculator by name.

- To add one, type **Calculator name** (up to 80 characters) under **New
  calculator** and press **Add**. The new calculator opens, empty.
- Open one from the list to change it.
- **Delete the calculator** at the bottom of its screen asks first and cannot
  be undone. A page that placed it then shows nothing in its place.

Saving and deleting are written to Activity.

## Build a calculator

1. Open the calculator and fill in the **Fields** table, one row a field.
   The table ends with two empty rows; fill them in to add more.
2. Write the **Formula**.
3. Set **Total label** and the currency settings (below).
4. Press **Save**.

A row left completely empty is dropped. A calculator has at most 30 fields.

### Fields

Each row has a **Label**, a **Kind**, a **Name in the formula** and
**Choices**.

- **Label**: what the visitor reads. Up to 120 characters, or 500 for a Note.
- **Kind**:
    - **Checkboxes**: the visitor ticks any of the choices. The field is
      worth the sum of the ones ticked, and 0 with none ticked.
    - **One choice**: the visitor picks one, and the first is picked at
      first. The field is worth the one picked.
    - **Number**: the visitor types a number, 0 or more, starting at 0. The
      field is worth that number.
    - **Note**: text between the fields. It is worth nothing and needs no
      name. Web addresses and email addresses in it become links.
- **Name in the formula**: small letters, digits and `_`, starting with a
  letter, at most 32 characters, such as `basic` or `size_m2`. Each name is
  used once. A Note has none.
- **Choices**: for **Checkboxes** and **One choice**, one choice a line,
  written `label = value`. Add `|` and a hint to show a small line of text
  beside the choice:

  ```
  Basic package = 100
  Extra pages = 40.5 | Per page
  ```

  The value is a number; a comma works as the decimal point. Each choice has
  a label up to 120 characters and a hint up to 300. A field has at most 50
  choices and at least one.

### Formula

The formula turns the fields into the total. It accepts:

- the names of the fields,
- numbers, written `12`, `12.5` or `12,5`,
- `+`, `-`, `*` and `/`,
- brackets, and a minus sign in front of a value.

It does the usual order: `*` and `/` before `+` and `-`. For example,
`(basic + extra) * size`. Dividing by zero gives 0. It cannot hold anything
else, such as functions, rounding or conditions. It is at most 500
characters, and every name in it must be the name of a field.

A formula that cannot be worked out is not saved. The screen says why, for
example "The formula names a field that is not here." or "The formula has a
bracket that is not closed."

### Total and currency

- **Total label**: the words beside the total, up to 120 characters.
- **Currency**: up to 10 characters, such as `USD` or `$`. Leave it empty to
  show the number alone.
- **Currency after the number**: on writes `1 234,00 USD`; off writes
  `USD 1 234,00`.
- **Decimal places**: 0 to 4. A new calculator shows 2.
- **Decimal separator**: `,` or `.`. A new calculator uses `,`.
- **Thousands separator**: **None**, **Space**, `.` or `,`. It is dropped if
  it would equal the decimal separator.

## Place it in a page

1. Open the page in the editor. The calculator must be saved first.
2. In the **Widgets** tab, press **Calculator**. The button is there only
   when at least one calculator exists.
3. In the settings of the block, choose which calculator under **Calculator**.
4. Save or publish the page.

The block is a module block, the one the editors know as "Module". The
calculator is not drawn in the editor itself; the page shows it. To change
what it shows, change the calculator. Every page that places it shows the
change.

There is no shortcode; a calculator goes into a page only as this block.

## What visitors see

The page shows the fields in the order of the table, then the total line:
the **Total label** and the sum. The total is there before the visitor does
anything, with every box unticked, every choice at its first and every
number at 0.

As the visitor ticks, picks or types, the total changes at once, in the
visitor's browser. It needs JavaScript; without it the visitor sees the
starting total. Pressing Enter sends nothing, and nothing the visitor
chooses is stored or sent to the site. The calculator is a way to work out a
price, not an order form. The block loads its own small stylesheet and
script, which take the theme's type and colours.

The total is shown to the decimal places set; the visitor's browser works it
out from the formula with the same rules as the admin.

## Limits

| What | Limit |
| --- | --- |
| Calculator name | 80 characters |
| Fields in a calculator | 30 |
| Choices in a field | 50 |
| Field label | 120 characters (Note: 500) |
| Choice label | 120 characters |
| Choice hint | 300 characters |
| Name in the formula | 32 characters |
| Formula | 500 characters |
| Total label | 120 characters |
| Currency | 10 characters |
| Decimal places | 0 to 4 |

Nothing is saved when a field or the formula is wrong; the screen marks the
row or the formula with the reason and keeps what you typed. Reasons include
"Give the field a label.", "Two fields have this name." and "Write each
choice as: label = value.".

## WordPress import

The WordPress import brings the calculators of the Cost Calculator plugin by
Stylemix in as Lumos calculators, before the pages that place them. See
[Importing a WordPress site](wordpress-import.md).

- The module must be on first. Without it the calculators are left out and
  the report says: "Cost calculators need the Calculator module. Turn it on
  under Modules and import again."
- Only published calculators come in. Others are counted as skipped.
- Import again updates the calculators an earlier import made instead of
  making new ones.

What comes over:

| In the plugin | In Lumos |
| --- | --- |
| Checkbox, toggle, checkbox with image | Checkboxes |
| Radio button, drop down, drop down with image | One choice |
| Quantity, range, range button, multi range | Number |
| HTML, text | Note |
| The options of a field: text, value, hint | The choices: label, value, hint |
| The field's alias | The name in the formula |
| The first total's formula and label | **Formula** and **Total label** |

What does not come over:

- **Currency and number format.** The plugin keeps them in its own settings.
  Every imported calculator gets a note in the report, "Set its currency: the
  plugin kept it in its own settings." Open each one and set **Currency**
  and the separators.
- Any other kind of field. The report names each, "This field could not come
  in."
- A field with no label, or no usable alias.
- Every total after the first. Each is named in the report.
- The first total's formula, if it cannot be worked out here. The calculator
  comes in without a formula, and the total is named in the report.
- The plugin's templates.

Check each imported calculator on its page, and write any formula that did
not come.
