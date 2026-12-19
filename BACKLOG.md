# Backlog

What is open, and why it is worth doing. `CHANGELOG.md` says what shipped, `AGENTS.md` says why
the code is the way it is; this file is the third question — what is known to be missing.

An entry earns its place by being a decision someone would otherwise have to rediscover. Things
that are merely imaginable do not belong here, and an entry that turns out to be wrong should be
deleted rather than left to rot.

## Test harness

- **A check can keep its row and lose most of its population, and nothing watches for that.**
  Raised by an independent review of 26.8.9, verified, and left open deliberately.
  `every renderable item became a figure` examines 53 — 51 real galleries plus 2 synthetic — so a
  mutation that stops the real galleries reaching it leaves the name in the report backed by 2
  assertions. `[EMPTY]` catches a population that falls to *zero*; a partial collapse has nothing
  watching it, and the mutation can still report `KILLED` off the synthetic remainder.

  **The obvious fix is wrong and was measured before being rejected.** Making a population change
  a verdict would fail correct mutations: `B52` shifts three populations by legitimately making
  one more gallery render. So `--names` prints the deltas as information instead. What is still
  missing is a rule that separates a legitimate shift from a collapse — probably "a check whose
  population falls by more than half while still passing", which is a heuristic and wants a real
  example before being encoded. Do not encode one without a case that would have caught something.

## Code

- **`Lichtbild_Settings::render_page()` calls into `Lichtbild_Post_Types` while `Lichtbild_Post_Types`
  holds a `Lichtbild_Settings`.** A static-level cycle, harmless today, and worth not deepening: it
  means the options store renders UI that knows about the type registrar.
