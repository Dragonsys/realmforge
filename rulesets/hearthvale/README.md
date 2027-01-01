# Hearthvale

*A small valley realm to try every part of the engine: farm, build, trade, raid and make treaties.*

| | |
|---|---|
| Key | `hearthvale` |
| Version | 1.26.1 |
| Family | empire |
| Engine | RealmForge `^0.8 \|\| ^0.9` |
| Turn model | Daily turns (24 a day, up to 120 banked) |
| License | CC BY-NC-SA 4.0 |

## The game

Hearthvale is the example ruleset that ships with RealmForge. It isn't a game in its own right. It is small and uses
nearly every config section once (all but `computer`, `messages`, `modules`, `paths` and `rankings`), so a new server
has something to play straight away and a ruleset author has a working example to copy.

- **Land:** plains give food and room for people, hills hold ore, and marsh yields nothing until it is drained into
  plains. Land is bought from a shared land market or explored, and land taken in a march arrives unsettled.
- **Buildings:** houses, farms, granaries (grain spoils half as fast), temples and barracks (one more attack a day),
  and a grove only elves can build. Houses and farms take up land, while temples and barracks take turns to build,
  four buildings at most at once. Buildings may be pulled down for part of their cost.
- **Races and jobs:** humans, and elves and dwarves with bonuses of their own. Miners dig ore for a wage (dwarves pay
  half) and get better as their skill grows; you hire them from the people not yet working.
- **Army:** soldiers and archers fight, spies do the covert work, and up to 20 mages cast spells.
- **Turns:** farm or tax turns boost one kind of income. Other turns go on exploring for land, a feast that costs grain
  and silver and lifts good cheer, and timed expeditions. Hills may be given up.
- **Actions:** draining marsh, foraging, alms for the poor, pillaging an enemy at war, and envoys to other realms that
  arrive at the nightly run (03:00 UTC).
- **War:** a raid takes land, an archers' volley takes people, and fire arrows burn buildings without a battle.
  Watchtowers stand against raids. Spies scout (even under protection), pilfer (one turn or two), spread rumours,
  reckon treaties and appraise a rival's worth. Mages learn the Book of the Hearth (bless, cleanse) or the Book of
  Thorns (blight, gloom), and elves may learn both. There are six ops a day in all, scouting aside, and a newcomer may
  give up its protection early.
- **Diplomacy and trade:** peace treaties, pacts, fealty, leagues and charters on your own terms. Fellowships elect a
  steward for a week and deal with other fellowships. In a group attack, allies pool their raids and marches (up to
  three of them, a half hour to join, each keeping 80% of its share of the spoils). There is a food and ore market, and
  treaty partners can trade, carried by soldiers, with spies among the things that may change hands.
- **Raiders, coffers and titles:** the Thornhollow camp holds spearmen, silver, grain and land. Spies track it, forays
  take a quarter of its loot and land (even under protection), and on some days it strikes back. A strongbox in the
  bank keeps silver safe from raids and pays a little each day, and merchant charters pay more for three days (a point
  less for every 1,000 silver in the common purse). The temple fund, fed by upkeep and the silver spent on the vale's
  own actions, pays the daily prize, and a shared tax feeds the common purse and is handed back by land. Upkeep that
  cannot be paid becomes debt that grows. Each day the leaders take three titles for a day, worth points: Warden of the
  Marches (most land), Marshal of the Vale (largest muster) and Master of Coin (most net worth).
- **Defeat:** a realm with no acre left falls, either because a march takes the last of its land or because it
  releases it all, and a lord may give up the realm from the Realm page. The fallen are listed below the rankings, with
  the cause. A fallen realm may start again once, as a new one with a fresh start and a quarter of the silver it had,
  and under protection again.
- **Late joiners:** a realm founded after the first week starts a little poorer, with 2% less silver and grain for each
  day after the seventh, down to three quarters of the start.
- **Round modifiers:** besides the engine's fast, slow, peaceful, no trade, no alliances, no aid and no messages
  rounds, the admin can start a round with a bountiful harvest (every realm gets half again as much food, shown on the
  bonuses list as a round-wide bonus) or lean times (a new realm starts with half the silver and the land market opens
  with half the acres).
- **Goals and seasons:** a round may be played for a goal. Besides the engine's first to a number of acres, first to a
  net worth and best net worth, there is the silver hoard: the first realm to hold the silver the admin sets (5,000 by
  default) wins the round at once. The Hearthvale skirmish is a tournament season of three days, fast, with an hour of
  sign-up in which realms are founded and nothing runs. Nobody can join or start again once it begins, every realm
  starts equal, and the first to a hoard of 5,000 silver wins.
- **Offers:** a travelling merchant calls on every realm each day and stays twenty hours, selling 300 grain for 100
  silver, and the grain also speeds growth by a tenth for twelve hours. The Offers tab shows what is on offer, and a
  number on the tab says how many wait.
- **Events:** a game year is a week in the vale, and each year a harvest festival falls on one of its days, drawn when
  the year begins. Every realm gets 400 grain, and its people multiply a tenth faster for a day. The Round page lists
  the festivals that have come.
- **Names and navigation:** the engine's words are renamed in the lang file (realms, fellowships, the Marches, the
  Embassy, the Market square, the Standings). The top bar puts the Round link first and adds a link to the ruleset
  guide, an address on another site.
- **Layout and style:** the pages are wide (`wide`, 1400 pixels at most). The Realm page puts the realm's overview, land
  and buildings in a main column, with its stores, round pools, bonuses and news in a narrower column beside it (one
  column on a phone), and a small stylesheet in `assets/style.css` sets the brand's spacing and the card headings. The
  admin pages keep the engine's own layout and style.
- **Colours and themes:** players pick from three themes on the Preferences page: Hearth (the default, warm and dark),
  Moonlit (dark blue, with a picture of the valley by moonlight behind the page, `assets/moonlit.webp`) and Parchment (light, with a
  serif font and its own sheet, `assets/parchment.css`). All start from a `theme` section that sets a font. The admin
  may offer fewer of them or change the default under **Settings**.
- **Pictures:** there is a logo in the header, a banner on the front page and the Round page, and a favicon (a hearth
  fire under a crescent moon, in a gilded ring). Each race, land type, building, unit, resource, op (all ten) and
  attack type (all five) has a small picture beside it, from the `images` section; the ground of the map has
  one too. The pictures are WebP files in `assets/`, on a transparent background, and a thing with no picture is shown
  by its name alone.
- **The map:** a map of the vale, nine by seven hexagons of meadow, forest, hills, marsh and lake, is generated when a
  round starts (the `map` section), with a picture for each kind of ground (the `terrain` images). A realm is placed on
  it as it is founded, as far from the others as there is room and never on a lake, and the Thornhollow camp has a hex
  of its own. The Map page draws it, with every place a link and a plain list under it, and the admin's Map page can
  generate it again until the first realm is founded. Places are named by the ground and a number, such as "Forest 12".
- **The map's rules:** an attack reaches five steps, a volley three, and a scouting op reaches anywhere (a target
  farther away is refused as out of reach). A realm sees only what lies within four steps of it, so the Map page, the
  API's map and the War page's distances show nothing beyond (the admin's Map page still shows all). The War page's
  target list shows the distance to each realm, and may hide those out of reach or sort by distance. No travel time is
  set, so attacks stay instant. All of this comes from the `rules` of the `map` section.
- **The round:** it has unrest, good cheer, honours and a daily prize, a score from land, people, troops and
  buildings, and a net worth from everything a realm owns. The rankings also show each realm's muster and gold. Rounds
  that start on their own are named after the vale's years (`round.names`: The Long Winter, The Barley Moon and six
  more), each once, after any names the admin has set.

## State

Version 1.0.0 shipped with RealmForge 0.1.0, and version 1.0.1 runs on RealmForge 0.1 and 0.2. Version 1.1.0 needs
RealmForge 0.2 and uses a meter, a paid focus action, bonuses, the wage and decay modifiers, a unit cap, land that may
be released and a daily cap on ops. Version 1.2.0 adds the ruleset's own actions, one of them queued, and a nightly
run. Version 1.3.0 adds watchtowers, fire arrows and leaving protection early. Version 1.4.0 adds two books of spells
to learn, rumours, a reckoning of treaties, a cleansing and a delayed gloom. Version 1.5.0 adds the muster halls'
drill, a calling chosen once, marsh to drain, and marches whose land arrives unsettled. Version 1.5.1 also runs on
RealmForge 0.3.

Version 1.6.0 needs RealmForge 0.3. It adds net worth, two ranking columns, an appraisal, skilled miners to hire,
buildings that take land or turns, and pulling buildings down. A temple fund fills from upkeep and the gold spent on
the vale's own actions (alms, envoys, draining) and pays the daily prize, and upkeep can run into debt. A shared tax
drifts and is handed back each day. There is a bank with a strongbox safe from raids and merchant charters, and a
raider camp to track and raid, which strikes back. An oath of fealty pays tribute for a shield, a league grows out of
peace and shares the forage, and a charter's proposer sets its terms. Trade is carried by soldiers between treaty
partners, pillage works against at most two enemies, and spies are for sale. Protection also stops aid, a daily supply
of mages is shared by the whole vale, building and treaties take a turn, and the leaders take three titles each day.

Version 1.6.1 also runs on RealmForge 0.4, and every version from 1.7.0 to 1.17.0 needs it. Version 1.7.0 makes
pilfering take one turn or two, rolled each time, and plays the turns an empire would lose over its cap (farming while
food is short, otherwise taxing). Version 1.8.0 lets a realm with no acre left fall, lets a lord give the realm up, and
lets a fallen realm start again once, keeping a quarter of its silver. Version 1.9.0 starts a realm founded after the
first week with a little less silver and grain. Version 1.10.0 offers two round modifiers of its own, a bountiful
harvest and lean times, and version 1.11.0 offers a goal of its own, the silver hoard, and a tournament season, the
Hearthvale skirmish. Version 1.12.0 adds the travelling merchant's daily offer, and version 1.13.0 the yearly harvest
festival. Version 1.14.0 names its things and pages (realms and fellowships, the Marches, the Embassy, the Market
square and the Standings) and puts the Round link first in the top bar, with a link to the ruleset guide. Version
1.15.0 sets a wide page, puts the realm page in two columns and ships a small stylesheet. Version 1.16.0 names each
treaty in full (Peace treaty, Oath of fealty), since the engine no longer adds "treaty" after the name. Version 1.17.0
sets three themes, Hearth, Moonlit and Parchment, for players to choose from.

Version 1.17.1 also runs on RealmForge 0.5, and versions 1.18.0 to 1.21.0 need it. Version 1.18.0 shows pictures, a
logo, a banner and an icon for its races, land types, buildings, units, resources, three ops and two attack types.
Version 1.19.0 adds a small generated map, with a picture for each kind of ground. Version 1.20.0 adds rules to the
map, a reach for attacks and ops and fog of war within four steps. Version 1.21.0 adds a favicon of its own. Version
1.21.1 also runs on RealmForge 0.6.

Version 1.22.0 needs RealmForge 0.6. In it, alliances elect a steward for a week at a time, with a vote when the
steward leaves or when half the members file a motion of no confidence, and their leaders may set wars and treaties
between alliances. Allies may also pool their raids and marches in a group attack, with up to three in it and each
taking 80% of its share of the spoils. Version 1.23.0 needs RealmForge 0.6 and offers eight names for rounds that start
on their own (`round.names`). Version 1.23.1 also runs on RealmForge 0.7. Version 1.24.0 has new pictures, in the
style of the add-on games, and a picture for every op and every kind of attack. Version 1.25.0 plays the same and
only moves the ruleset's key and folder from `demo` to `hearthvale`, to match its name; a server that still says
`demo` keeps working. Version 1.25.1 also runs on RealmForge 0.8, and no longer on 0.6. Version 1.26.0 words how a round ended in its own voice, on the Hall of Fame. Version 1.26.1 also runs on RealmForge 0.9, and no longer on 0.7. The ruleset's numbers keep a test round short and lively, but they are not balanced for a real
game.

## Installing

It comes with the engine: the installer offers it, and the admin panel's **Ruleset** page can switch to it between
rounds.

RealmForge's [RULESETS.md](../../docs/RULESETS.md) describes the package format and every config section.

## Files

| File | What it holds |
|------|---------------|
| `ruleset.json` | The manifest: key, name, tagline, version, family, engine range, author and license |
| `config.php` | Every game number, one config section each |
| `lang/en.php` | Hearthvale's wording |
| `assets/` | `style.css` (the ruleset's sheet), `parchment.css` (the Parchment theme's), `moonlit.webp` (the Moonlit background) and the pictures of the `images` section (a logo, a banner, a favicon and the icons, with five pictures of the ground) |
| `README.md` | This page |

## License

[Creative Commons BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/) or any later version: free to
share and adapt, not for commercial use.
