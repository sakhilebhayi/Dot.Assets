---
version: alpha
name: Assets control room
description: The Dot.Assets design system. A control room: graphite grounds, one amber signal colour, panels that share edges, a state bar that answers in words, and figures as tabular readouts. Roboto (the shared Dot face) for text, Martian Mono only for codes and figures.
colors:
  primary: "#8a5c07"
  secondary: "#17191d"
  tertiary: "#f2a70b"
  neutral: "#f3f3f0"
  ground-light: "#f3f3f0"
  surface-light: "#fbfbf9"
  sunken-light: "#e8e8e3"
  ink-light: "#17191d"
  ink-2-light: "#363a42"
  ink-3-light: "#585d68"
  line-light: "#d7d8d2"
  line-strong-light: "#767b86"
  brand-light: "#8a5c07"
  brand-soft-light: "#f8ecd0"
  on-brand-light: "#ffffff"
  ground-dark: "#14161a"
  surface-dark: "#1b1e24"
  raised-dark: "#232730"
  sunken-dark: "#101216"
  ink-dark: "#eceef1"
  ink-2-dark: "#c7ccd4"
  ink-3-dark: "#a1a8b4"
  line-dark: "#2e333d"
  line-strong-dark: "#6c7380"
  brand-dark: "#f2a70b"
  brand-soft-dark: "#392b0c"
  on-brand-dark: "#14161a"
typography:
  display:
    fontFamily: Roboto
    fontSize: 4.25rem
    fontWeight: 800
    lineHeight: 1.1
    letterSpacing: -0.03em
  headline:
    fontFamily: Roboto
    fontSize: 2rem
    fontWeight: 700
    lineHeight: 1.1
  body:
    fontFamily: Roboto
    fontSize: 1rem
    fontWeight: 400
    lineHeight: 1.55
  readout:
    fontFamily: Martian Mono
    fontSize: 3rem
    fontWeight: 500
    lineHeight: 1.1
rounded:
  control: 6px
  sheet: 12px
spacing:
  unit: 4px
---

# Assets control room

The direction is the Dot control room (see the owner's `dot-design-language` note), applied to a platform whose job is accountability: what is owned, where it is, who answers for it, and the proof.

## Structure

- **Panels share edges.** A bay is one cell of a ruled grid (`.cr-bays`, `.cr-loop`), never a card floating in a gutter. Each cell draws its own right and bottom rule inside its box, so an unfilled track never shows as a block.
- **A state bar answers first.** `.cr-state` says in words whether anything needs a person, before any figure. It never claims a number it cannot back: on the overview it says what is true (nothing is waiting; the register holds no assets yet).
- **Figures are readouts.** `.cr-read`: tabular lining numerals, the unit and what it counts beside it. A figure exists only if a real table backs it.
- **One signal colour.** Amber (`--brand`) is the action and the signal: `#8a5c07` on light grounds (6.3:1 on white), `#f2a70b` on dark. Status uses the tone tokens plus a word and a shape, never colour alone.

## Rules

- Tokens only. No literal colour or font outside `resources/css/tokens.css`; Tailwind colour utilities resolve through the "Tailwind bridge" there and are for the Jetstream views only.
- Light and dark are first class (`light-dark()`); night is not the default, the person's system is. The choice is kept by dot-ui under `assets-theme`.
- Mode: the landing page persuades (one headline, one action, then proof of how the work is done); everything signed-in operates (scan, compare, decide). Brand lives in precise details, not decoration.
- Components live in `resources/views/components/ds/*` (ported from the shared Dot kit); pages compose them. The header is the shared dot-ui header with this platform's mark and wordmark.
- Before UI work is called done: contrast on every ground, 320 px reflow, keyboard focus, reduced motion, the axe sweep (`sh tests/a11y/run.sh`) and `impeccable detect` on the changed files.

## Icons and mark

The mark (`public/images/assets-mark.svg`) is a scan bracket around a stored item, in the amber signal on graphite. Icons are the inline set in `App\Support\Icons`, one drawing grammar: 24 px grid, 1.75 stroke, round caps, `currentColor`.
