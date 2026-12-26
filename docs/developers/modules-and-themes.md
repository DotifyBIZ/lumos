# Modules and themes

Modules add features; themes draw the site. Both are code that a site adds to
`public/modules/` or `public/themes/`: there is no marketplace.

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


## Themes

A theme is a folder `public/themes/<key>/`. It holds:

- `layout.php`, the frame of every page, with `page.php`, `post.php`,
  `welcome.php` and `404.php`. A theme may also override any core template,
  such as `blocks/heading.php`, and ships `account.php` to replace the visitor
  account pages.
- `theme.json`, which names the places the theme shows a menu in (printed
  with `$this->menu()`), the ready sections an editor can add, and under
  `"sources"` any other origins its pages load from, by directive, such as
  `{"style-src": ["https://cdn.example.com"]}`.
- `assets/`, the only folder the web reaches.

The theme prints `head` after its own stylesheet: the page's own styles and
scripts, which must come last. A page's `frame` says how it is drawn: in the
theme's column, across the full width, or full width without header and
footer. A header or footer built in the editor comes in `parts`, drawn, and a
theme prints it in place of its own.

The theme in use is chosen under Settings. Lumos ships one, `default`, which is
the model to copy: `public/themes/default`.
