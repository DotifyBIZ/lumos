# 0003: Page bodies are layouts of sections, columns and blocks

**Status:** Accepted · 2026-12-09

## Context

Sites built with Elementor must move to Lumos as exact, editable copies: the
same sections and columns, the same spacing, colours and type on desktop,
tablet and phone. A flat list of blocks cannot hold that. Pages must also stay
fast: Elementor sends far more CSS and JavaScript than a page uses, and Lumos
must not.

## Decision

The body of every entry, page or post, is one layout document, stored as JSON
in `content.body`:

```json
{"v": 1, "sections": [
  {"id": "k3x9a2mq", "type": "section", "style": {"desktop": {"padding": "40px 0px 40px 0px"}}, "children": [
    {"id": "p0w8r1dd", "type": "column", "style": {"desktop": {"width": "50%"}}, "children": [
      {"id": "z7c4b5ne", "type": "heading", "content": {"html": "Hello", "tag": "h2"},
       "style": {"desktop": {"title.color": "#1d1d1b"}, "mobile": {"title.font-size": "28px"}}}
    ]}
  ]}
]}
```

- A section holds 1 to 10 columns. A column holds blocks, or inner sections
  whose columns hold blocks: one level of nesting, as in Elementor.
- A container is Elementor's flexbox or grid container (added 2026-12-22). It
  stands where a section or a block does and holds blocks and containers,
  up to 20 deep. Its direction, wrapping, alignment, gap and grid columns are
  styles per device like any other, drawn on its inner box.
- Blocks are the leaves: heading, text, image, button, spacer, divider,
  counter, html and posts (the newest posts) so far. A post is a layout with
  one section, one column and one text block. The post template, a layout
  edited like a page, draws every post once it is published: its post-title,
  post-content, post-image, post-date and post-terms blocks show the post.
- Styles are per device. Desktop is the base; tablet and phone hold only what
  differs below 1025 px and 768 px, Elementor's breakpoints. A key is
  `[part][:hover].property`, such as `title.color` or `:hover.background-color`.
  Every property has a strict value grammar, so a stored style is safe to
  print inside a `<style>` element.
- A page gets one inline `<style>`: the base CSS of the block types it uses,
  then one rule set per styled node. Its SHA-256 hash goes into that
  response's Content-Security-Policy, so the policy keeps refusing every other
  inline style. A block that needs a script, such as the counter, adds one
  deferred file; pages without one load no JavaScript.
- Base CSS repeats Elementor's defaults and specificity, so an unstyled block
  looks as it did. A theme restyles one with a more specific selector, and a
  node's own styles still come last.
- Changing styles needs the `content.design` permission. Without it, a save
  must keep every node's style as stored, and a new node may only copy the
  style of a node already on the page. People who write content can add,
  move and remove blocks and sections on a page they cannot restyle.

## Consequences

- The flat block list from the first content release is gone; the migration
  renames `content.blocks` to `content.body`. No site ran it.
- The editor, the Elementor importer and search all read one format.
- The default theme constrains the page to a reading column. Full-width pages
  need a page template, which comes with the page settings in the editor.
