# Brackenmoor

*A small moorland adventure: pick a calling, walk the tracks out of a hamlet, fight what lives on the heath and grow stronger a day at a time.*

| | |
|---|---|
| Key | `brackenmoor` |
| Version | 1.1.0 |
| Family | saga |
| Engine | RealmForge `^0.8` |
| Day | Begins at 04:00 UTC and lasts 24 hours |
| License | CC BY-NC-SA 4.0 |

## The game

Brackenmoor is the demo ruleset of the Saga family, the way Hearthvale is for the Empire family and Reedmere for Orders. It is
a short config file with no class and no extra tables, and it shows an author how a character game is put together. It is small
on purpose, and it grows with the family: each phase of the Saga plan adds the sections that phase builds, so the demo always
uses what the family can do.

**What you can do so far.** The family is built in phases, and Brackenmoor is playable as far as the family has got. You can make a
character, read its sheet, put the points of a new level into its stats, and walk between the places of the moor, spending
journeys as you go. A new day refills your fights and journeys, heals you, raises you if you fell and pays your bank interest.
There are no fights, shop, bank or rest yet: those places say what they are for and nothing more. Fights, items and the shop
arrive with the next phase of [docs/SAGA_PLAN.md](../../docs/SAGA_PLAN.md). Its pictures will come once the family is complete,
so the folder has no images yet, only the colours of its theme in `config.php`.

**The character.** You take up one of two callings and say where you come from. A moorguard hits hard and takes a beating, while a
trapper hits where it counts and walks further each day. You come from the fens, the uplands or the hamlet itself, and each gives a
small edge of its own. Three stats count: might, cunning and grit. Might is how hard you hit, cunning is how often you land a
blow, and grit is how much of one you can take. There are eight levels, and every new level gives two points to spend.

**The day.** A game day begins at 04:00 UTC. You get ten fights a day, and twenty journeys that carry over when you do not use
them, up to forty. A new day heals you by 60 percent of your hit points and raises you if you fell the day before. The bank pays
a little interest on what you leave in it, unless you hold a great deal already or let too many fights go to waste.

**The moor.** It is six places, all within reach of the hamlet. Walking out costs journeys, and walking home is free.

| Place | What it is for |
|-------|----------------|
| Kettlewick | The hamlet, where you start. A shop, a bed and a bank |
| The reed track | Fights with bog rats and gaunt hounds (1 journey) |
| The old causeway | Fights with bog rats and mire wisps (1 journey) |
| Heathrise | Fights with gaunt hounds and mire wisps, on the way to the cairns (2 journeys) |
| The cairns | The hardest fights (mire wisps and cairn stalkers) and a hermit's small shop (2 journeys) |
| The wake stone | Where the fallen wait for the morning |

A defeat costs you half your gold in hand and a twelfth of your experience, but never a level.

## State

Version 1.1.0 is the Brackenmoor of phase 2. It adds what makes a character playable: a place costs journeys to walk to, a new day
brings the fallen back to the hamlet, and everything phase 1 could read (stats, callings and origins, levels, items, monsters,
places, budgets, the day and healing, the bank's interest, the cost of dying and the score) is now used by a running game,
except the items, monsters, shop, bank and fights, which wait for phase 3. Version 1.0.0 was the first Brackenmoor, with the
config and nothing to run it.

## Installing

It comes with the engine. The installer offers it, and a server that is switched to the Saga family on the admin dashboard's
**Game family** card starts with it. Like the other demos it is there to try the engine, not to run a live game.

## Wording

All names and text are in `lang/en.php`: the stats, the budgets, the two callings and where a character is from, the items, the
monsters and every place, with a line about each of the places and callings.
