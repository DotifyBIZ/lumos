# 0006: A site's own code for outside tools, behind consent

**Status:** Accepted · 2026-12-26

## Context

Lumos loads four outside tools by their IDs: Google Analytics 4, Google Tag
Manager, Matomo and the Meta Pixel. Sites that move into Lumos also use tools
it has no setting for, such as Hotjar, Microsoft Clarity or the LinkedIn
Insight Tag, and the WordPress import finds their code on every page. Each
needs the snippet its vendor gives, and the site's Content-Security-Policy
refuses inline scripts and every outside host.

Pasting raw code into pages would load it before the visitor answers the cookie
banner, which the law does not allow, and would need `'unsafe-inline'` for every
page.

## Decision

Settings › Cookies holds the site's own code: at most ten pieces, each with a
name, a category (statistics or marketing), the code and the addresses it may
use. It is shown and saved only for someone who may also add raw HTML
(`content.html`), because it is code that runs on every page.

- Only scripts are accepted: inline JavaScript and `<script src>` with an
  `https://` address. Other HTML is refused, because it cannot wait for consent.
  A `<noscript>` fallback, which would track without asking, is dropped.
- Nothing is on the page before consent. `assets/consent.js` runs the pieces of
  the categories the visitor allowed, in order: a script it loads finishes
  before the code after it runs.
- The policy allows each inline part by its SHA-256 hash, never by
  `'unsafe-inline'`, and allows the piece's addresses (`https://example.com`,
  `https://*.example.com`, and their `wss://` form for live connections) for
  scripts, connections, styles, fonts and frames. Left empty, the addresses are
  those found in the code.
- The policy is loosened only while the code is set, for those addresses only.
- A new piece, or one that moves to another category, asks every visitor again.
  The generated cookie and privacy policies list each piece by its name.

## Consequences

- Anyone with `content.html` and `settings.manage` can run any script that
  loads from the addresses they allow, after consent. That is the same trust
  the raw HTML block already gives.
- A tool whose loader then adds more inline scripts, or loads from addresses
  that are not listed, is blocked by the policy until the addresses are added.
  Tags that Tag Manager adds as custom HTML stay refused.

## Alternatives rejected

- **A setting per tool.** Every vendor would need code in Lumos, and the next
  one would wait for a release.
- **Code in the theme or a raw HTML block.** Loads before consent and needs
  `'unsafe-inline'`.
- **`'strict-dynamic'`.** Would let any script those scripts load run, from any
  address, which the policy is there to stop.
