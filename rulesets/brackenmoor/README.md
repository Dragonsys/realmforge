# Brackenmoor

*A small moorland adventure: pick a calling, walk the tracks out of a hamlet, fight what lives on the heath and grow stronger a day at a time.*

| | |
|---|---|
| Key | `brackenmoor` |
| Version | 1.2.1 |
| Family | saga |
| Engine | RealmForge `^0.8 \|\| ^0.9` |
| Day | Begins at 04:00 UTC and lasts 24 hours |
| License | CC BY-NC-SA 4.0 |

## The game

Brackenmoor is the demo ruleset of the Saga family, the way Hearthvale is for the Empire family and Reedmere for Orders. It is
a short config file with no class and no extra tables, and it shows an author how a character game is put together. It is small
on purpose, and it grows with the family: each phase of the Saga plan adds the sections that phase builds, so the demo always
uses what the family can do.

**What you can do.** You make a character, read its sheet, put the points of a new level into its stats and walk between the places
of the moor, spending journeys as you go. At Kettlewick you can buy gear and remedies, sell what you no longer need and leave gold
in the bank. Out on the tracks you look for monsters and fight them a round at a time: you strike or try to run, and whatever you
met strikes back. Winning pays experience and gold, and losing costs you, as the section on defeat says. Two of the tracks also let
you challenge other characters standing there to a duel, and every fight you were in, duels included, is in your fight log to read
blow by blow. A new day refills your fights, journeys and duels, heals you, raises you if you fell and pays your bank interest. Resting
at the hamlet's bed is not in yet: it waits for a later phase of [docs/SAGA_PLAN.md](../../docs/SAGA_PLAN.md), so for now the new day
is what mends you, and a poultice or a draught is how you carry on in between. The pictures will come once the family is complete, so
the folder has no images yet, only the colours of its theme in `config.php`.

**The character.** You take up one of two callings and say where you come from. A moorguard hits hard and takes a beating, while a
trapper hits where it counts and walks further each day. You come from the fens, the uplands or the hamlet itself, and each gives a
small edge of its own. Three stats count: might, cunning and grit. Might is how hard you hit, cunning is how often you land a
blow, and grit is how much of one you can take, and how many hit points you have. There are eight levels, and every new level gives
two points to spend.

**The day.** A game day begins at 04:00 UTC. You get ten fights and two duels a day, and twenty journeys that carry over when you do
not use them, up to forty. Meeting a monster costs a fight and a challenge costs a duel. A new day heals you by 60 percent of your hit
points and raises you if you fell the day before. The bank pays a little interest on what you leave in it, unless you hold a great deal
already or let too many fights go to waste.

**Gear and remedies.** You wear one thing in your hand, one on your body and one round your neck. A cudgel, an axe or a spear adds to
your might, a coat or a jerkin to your grit, and a peat charm to your cunning; the better ones ask for a level. Poultices and
draughts are used up: they heal you at once, and then go on working for a few rounds of a fight. A poultice keeps knitting you together,
and a draught makes every blow you land hit harder. The shop pays 45 percent of what something cost when you sell it back.

**Fights.** A fight is a few rounds. In each one you strike first, and what you fight answers if it is still standing. Your chance to
land a blow depends on your cunning against its, and the damage on your might less what its grit soaks up. You get away from a fight
a little more often than not, and a try that fails costs the round. A fight that you leave open waits for you, but you cannot walk,
shop or do anything else until it is over.

**Duels.** On the reed track and at Heathrise you can challenge another living character who is standing there, as long as you are both
at least level 2 and no more than two levels apart. The duel is played out at once against how the other character was when it last
played: with the gear it wears, its full hit points and no remedies running. Its player does not have to be there, and is told
afterwards. The winner takes a tenth of the loser's gold in hand and a twentieth of its experience, and the loser falls. A duel that nobody
wins in 30 rounds is a draw and costs only the duel itself. A character that has just been challenged is left alone for half an hour.

**The moor.** It is six places, all within reach of the hamlet. Walking out costs journeys, and walking home is free.

| Place | What it is for |
|-------|----------------|
| Kettlewick | The hamlet, where you start. A shop for gear and remedies and a bank |
| The reed track | Fights with bog rats and gaunt hounds, and duels (1 journey) |
| The old causeway | Fights with bog rats and mire wisps (1 journey) |
| Heathrise | Fights with gaunt hounds and mire wisps, and duels, on the way to the cairns (2 journeys) |
| The cairns | The hardest fights (mire wisps and cairn stalkers) and a hermit's small shop (2 journeys) |
| The wake stone | Where the fallen wait for the morning |

A defeat costs you half your gold in hand and a twelfth of your experience, but never a level.

## State

Version 1.2.0 is the Brackenmoor of phase 3. It is the first one that is a whole game to play: the items, monsters, shops and bank of
the config are used by a running game, a fight is played a round at a time, and two places allow duels. Poultices and draughts are the
first effects that last over rounds (two new `buffs`), a character has a chance to flee, and duels have their own daily budget. Rest
and training have no effect yet. Version 1.1.0 made the outer places cost journeys and brought the fallen back to the hamlet, and
1.0.0 was the first Brackenmoor, with the config and nothing to run it. Version 1.2.1 also runs on RealmForge 0.9.

## Installing

It comes with the engine. The installer offers it, and a server that is switched to the Saga family on the admin dashboard's
**Game family** card starts with it. Like the other demos it is there to try the engine, not to run a live game.

## Wording

All names and text are in `lang/en.php`: the stats, the budgets, the two callings and where a character is from, the item types and
the slots they fill, the items, the effects they leave behind, the monsters and every place, with a line about each of the places and
callings.
