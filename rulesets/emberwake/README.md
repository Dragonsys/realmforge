# Emberwake

*A frontier cluster of burnt-out stars and hungry traders: learn the lanes, find the free ports and keep clear of the conflict zone.*

| | |
|---|---|
| Key | `emberwake` |
| Version | 0.2.0 |
| Family | traders |
| Engine | RealmForge `^0.9` |
| Universe | 120 sectors in a disc 400 light-years across |
| License | CC BY-NC-SA 4.0 |

## The game

Emberwake is the demo ruleset of the Traders family, the way Hearthvale is for the Empire family, Reedmere for Orders and Brackenmoor for
Saga. It is a short config file with no class and no extra tables, and it shows an author how a space-trading game is put together. It is
small on purpose, and it grows with the family: each phase of the Traders plan adds the sections that phase builds, so the demo always uses
what the family can do. So far that is the universe and the captain's ship: you can join a round and fly, and ship classes, cargo, ports and trade
come with the next phases of [docs/TRADERS_PLAN.md](../../docs/TRADERS_PLAN.md). The folder has no images, only the colours of its theme and of its
zones in `config.php`.

**What you can do.** Start a round and the game builds the cluster. Sign up on the Cluster page, give your ship a name, and she is waiting in
sector 1 with 200 turns. From there you can ride a warp lane to any sector linked to yours for a turn a jump, and see the lanes out of the sector
you are in. The lane plotter finds the shortest course to any sector within 20 jumps and tells you what it will cost, and the autopilot rides it
for you until you arrive or your turns run out. Free flight takes you straight to any sector, whether a lane leads there or not, for a turn
for every 12 light-years. The local scan is free and lists the lanes and ships in your sector, and the long-range scan, for a turn, shows every
sector within two jumps. Every sector you visit or scan counts as explored, and the number of sectors explored is your score in the rankings.
Turns come back at 2 every 2 minutes up to 1,500, and your ship's page warns you when they are nearly full and can send a note to your inbox
when they are. The galactic date (GSD 3.25 is day 3 and a quarter since the round began) shows on the ship page. You can still open the galaxy map
to see every sector at its place in the disc, with the warp links between them and the zone each one lies in, read all of it from the JSON API,
and look at the numbers on the Round settings page. The admin's Universe page shows what was built and can build it again, as long as no ship has
joined.

**The cluster.** A hundred and twenty sectors, numbered from 1. Sector 1 sits at the centre, and the others are spread outward from it in a loose
spiral, so sectors with nearby numbers are mostly near each other in space. Every sector is joined to the next in a chain that closes into a loop, and
each is given two to four more links, mostly to neighbours in space and now and then to somewhere far off, so the cluster is a web and not a line.
No sector has more than ten links, and every sector can be reached from sector 1.

**The zones.** Concord Space is sector 1 and the sectors linked straight to it. Out beyond it are a free-port zone and a conflict zone, each in one
piece and each about a twelfth of the cluster (ten sectors), grown from a random sector. The rest is open space. What each zone means for the law,
for trade and for a captain's safety comes with the phases that build those.

## Installing

It comes with the engine. The installer offers it, and a server that is switched to the Traders family on the admin dashboard's **Game family** card
starts with it. Like the other demos it is there to try the engine, not to run a live game.

## Wording

The names of the four zones and the words Emberwake uses for its pages and for a ship signing up and flying are in `lang/en.php`. The sectors are named by the `name` template in `config.php`, so sector 17 is Ember 17; the
engine words everything else, and a ruleset can reword any of it by setting the same key in its own lang file.
