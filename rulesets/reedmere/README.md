# Reedmere

*Four fen-houses send warbands and barges to hold the crossings of a reedy river delta, and every order is sealed until the evening's settlement.*

| | |
|---|---|
| Key | `reedmere` |
| Version | 1.2.0 |
| Family | orders |
| Engine | RealmForge `^0.7` |
| Turn model | One turn a day, settled at 20:00 UTC |
| License | CC BY-NC-SA 4.0 |

## The game

Reedmere is the example ruleset of the Orders family, the way Hearthvale is for the Empire family. It is a small game
you can play from the first evening, and a short config file (no class, no extra tables) that shows an author how a
sealed-orders game is put together. Its pictures live in `assets/`: a heron medallion for the header and the tab
icon, a banner of the delta, a painted tile for each terrain on the map and a portrait of each unit, all listed in
the `images` section of `config.php`.

**The delta.** The map is eight columns by six rows, mirrored left to right and top to bottom. A wide channel runs
down the middle, with reed beds, fen and low hills on both banks. On foot the channel can be crossed in one place only,
the Ford, a block of four staithes in the middle of the map. Staithes (the landing stages where the stream is shallow)
are also the one kind of ground that both a warband and a barge can enter.

**The houses.** Four houses sit in the corners: Alderwick, Heronsholm, Otterbeck and Sedgewater. Each starts with a
watchtower on its hill, a warband on the staithe beside it and a barge on the water next to that.

| Unit | Power | Moves | Enters |
|------|-------|-------|--------|
| Warband | 1 | yes | reed beds, fen, hills and staithes |
| Reed barge | 1 | yes | the channel and staithes |
| Watchtower | 2 | no | hills |

**A turn.** Every house writes an order for each of its units: hold, move to a neighbouring place, or support a
neighbour's hold or move. Orders stay private and may be changed until ten minutes before the settlement, which comes
once a day at 20:00 UTC. Then every order is carried out at the same moment. Two moves into one place with the same
strength is a standoff, and nobody gets in. A support adds one to the unit it backs, a house's own or a rival's, and an
enemy move into the supporter's place cuts it. A unit that is pushed out falls back to one of up to three places it
listed, and is lost if none of them is free. A house sees what lies within two steps of its units and remembers the
places it has seen, and its report tells what happened in the places it could see.

**Computer players.** The engine can fill empty seats with computer players. In Reedmere they head for the staithes first,
which are the only ground both a warband and a barge can enter, and a raider presses its attacks harder than a turtle does.
The hints are the `computer` section of `config.php`.

**Idle houses.** A house that writes no orders for three turns in a row is marked dormant, and one more silent turn drops
it out of the round.

**The goal.** When the round ends, the house with the most units still standing leads: each is worth ten points, and
a tie goes to the house with more units in play. The engine's family scoring counts units only, so the game has no
points for ground held; the fighting is over who can keep the Ford and the river.

## Wording

All names, places and text are in `lang/en.php`: the houses, the three unit types, the terrain, every place of the map
and a few lines of the Orders pages and reports.
