# Clean-room policy

On 2026-12-10 Dragonsys decided that RealmForge is a complete rewrite. Only the **concepts** of the original games
are taken. Every line of code, every piece of text and every piece of art in this repository is written new for it,
which makes Dragonsys the sole author and lets the project carry whatever license Dragonsys chooses.

## License

- **Everything** (code, text, art, data and docs): Creative Commons Attribution-NonCommercial-ShareAlike 4.0
  International, or (at your option) any later version of that license with the same license elements
  (`CC BY-NC-SA 4.0 or later`). Decided 2026-12-10.
- RealmForge is free and non-commercial. Nobody may sell it, charge people to play on a server running it, or sell
  in-game advantages, though donations that only cover hosting, with nothing given in return, are fine.
- Dragonsys, as the sole copyright holder, may grant separate written permissions (for example for a paid server)
  without changing the public license. Outside contributions need the contributor's agreement to these terms.

The repository switched from GPL v2 to this license on 2026-12-10, after the clean-room audit described below.
`LICENSE` holds the notice and the full legal code.

## What may be taken from the originals

- Game concepts and mechanics: what a player does, what systems exist, how they interact.
- Formulas and numbers, written down as rules in our own words and checked against play, then balanced for this
  project.
- Facts about the originals (who made them, when, what they did), for credits and docs.

## What may not be taken

- Code, in any language, in any form: no copying, no line-by-line or function-by-function translation, no "port
  then rewrite".
- Text: no names of places, characters, items or monsters, no descriptions, dialog, help text or news lines.
- Art, maps, ANSI screens, data files and content packs.
- Trade names of the originals, for the games themselves.

## Sources and their licenses

| Source | License | Use |
|--------|---------|-----|
| QM Promisance 4.81 | GPL v2 or later | Reference only |
| BlackNova Traders, bnt2, bnt-enhanced | AGPL | Reference only (bnt-enhanced's own original designs may be reused as designs); Traders replaces bnt-enhanced |
| LotGD community modules (including the converted set in Dragonsys/lotgd-modules) | Their authors' licenses | Reference only: ideas may be specced and rebuilt as new modules |
| Legend of the Green Dragon and its forks | CC BY-NC-SA 2.0 plus the authors' terms | Reference only (decided 2026-12-10: Saga is a clean rewrite) |
| Solar Imperium, Falcon's Eye Remake | GPL v2 | Reference only |
| The original door games (BRE, SRE, TAL, Falcon's Eye, Falcon's Honor, PimpWars, On The Seventh Day, Food Fight, NetRunner, Operation: Overkill II, Land of Devastation, The Clans, Usurper, LORD II, Swords of Chaos, Global War) | Owned by their authors and publishers | Play them and read their manuals for concepts only |

## How the work is split

1. **Spec work.** Reading an original (its source code, data files and manuals, or playing it) is allowed only to
   write a spec, which describes behaviour in plain prose: rules, formulas, flows and edge cases. A spec has no code,
   no copied text and no copied data tables. Specs live in `docs/` (for example `PROMISANCE_NOTES.md`) or as private
   notes.
2. **Build work.** Code, text and art are written only from the specs, the design docs and the build plans. Build work
   never opens an original's source or data files, and the reference copies live outside this repository's folder.
3. A spec may be checked against an original later. Code may not.

## Audit

Before the license changes, every file in `src/`, `config/`, `database/`, `public/`, `lang/`, `scripts/`, `bin/` and
`tests/` is reviewed:

- Files written while an original's source was open, or modelled on another project's file (the core files modelled
  on bnt-enhanced: router, session, database, scheduler, rate limiter, installer, admin auth), are rewritten from a
  short spec of their behaviour.
- Engine files written during phases 3-4 are compared with QM Promisance; anything that follows its structure closely
  is rewritten from `PROMISANCE_NOTES.md`.
- The audit and its outcome are recorded in `docs/CLEAN_ROOM_AUDIT.md`.

After that, `LICENSE`, `README.md`, the autoloader's header and the page footer switch to CC BY-NC-SA 4.0 or later.
This was done on 2026-12-10, and the record is [CLEAN_ROOM_AUDIT.md](CLEAN_ROOM_AUDIT.md).
