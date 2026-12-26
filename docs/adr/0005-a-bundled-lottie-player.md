# 0005: A bundled Lottie player

**Status:** Accepted · 2026-12-26

## Context

Lottie animations (Bodymovin JSON, exported from After Effects or LottieFiles)
are common on the sites that move into Lumos, and site builders want to place
new ones on pages. Playing one means interpreting its layers, shapes and
keyframes frame by frame: a renderer is a library of tens of thousands of lines.
Writing one is out of scope for Lumos.

[ADR 0001](0001-no-framework-no-runtime-dependencies.md) rules out runtime
dependencies, so this is an explicit exception, for one file.

## Decision

Lumos ships one pinned file, `public/assets/blocks/lottie-web.min.js`: the light
SVG build, `lottie_light.min.js`, of lottie-web 5.13.0 (MIT, licence beside it
as `lottie-web.LICENSE.md`), copied unchanged from the npm package. The light
build draws SVG only and has no `eval` or `new Function`, so the site's
Content-Security-Policy stays strict.

- The file is loaded only on a page that has an animation block, by
  `assets/blocks/lottie.js`, from the site's own address.
- It changes only with a Lumos release. A test pins its SHA-256, so CI fails when
  the file is changed by accident or by hand.
- The media library accepts a JSON file only when it is a Lottie animation: an
  object with a version, frame rate, first and last frame, size and layers.

## Alternatives rejected

- **Our own player.** A faithful one is a project of its own, and a partial one
  would play most real animations wrongly.
- **Still images or video instead.** Loses the sharp, small, scalable result that
  makes people choose Lottie, and a migrated site's animations would be lost.
- **The full build (`lottie.min.js`) or a CDN.** The full build needs
  `unsafe-eval` for expressions; a CDN would send visitors' addresses to a third
  party and break on hosts that block it.

## Consequences

- A third-party file sits in the repository. Security fixes in lottie-web reach
  sites only through a Lumos release, and updating means replacing the file,
  its hash in the test and this record's version.
- Animations that use After Effects expressions, and the canvas and HTML
  renderers, are not supported.
- A page without an animation block costs nothing.
