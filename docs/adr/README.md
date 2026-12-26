# Architecture decision records

One file per decision that is worth its reasoning: the alternatives rejected
and what the choice costs later. A record is never edited after it is
accepted; a decision that changes gets a new record that supersedes it.

| ADR | Decision |
|---|---|
| [0001](0001-no-framework-no-runtime-dependencies.md) | No framework and no runtime dependencies |
| [0002](0002-structure-inside-the-document-root.md) | The code lives inside the document root, with modules, themes and translations beside it |
| [0003](0003-page-bodies-are-layouts.md) | Page bodies are layouts of sections, columns and blocks, styled per device |
| [0004](0004-wordpress-sites-move-in-through-an-exporter.md) | WordPress sites move in through an exporter plugin that Lumos pulls from in short steps |
| [0005](0005-a-bundled-lottie-player.md) | One pinned Lottie player is bundled, as the single exception to no runtime dependencies |
| [0006](0006-own-code-behind-consent.md) | A site's own code for outside tools runs after consent, allowed by its hash and addresses |

**Status values:** Accepted · Superseded by NNNN · Reversed.
