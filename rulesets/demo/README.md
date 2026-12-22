# Hearthvale

*A small valley realm to try every part of the engine: farm, build, trade, raid and make treaties.*

| | |
|---|---|
| Key | `demo` |
| Version | 1.23.1 |
| Family | empire |
| Engine | RealmForge `^0.6 \|\| ^0.7` |
| Turn model | Daily turns (24 a day, up to 120 banked) |
| License | CC BY-NC-SA 4.0 |

## The game

Hearthvale is the example ruleset that ships with RealmForge. It is not a game of its own: it is small, and it uses
nearly every config section once (all but `computer`, `messages`, `modules`, `paths` and `rankings`), so a new server has something to play straight
away and a ruleset author has a working example to copy.

- **Land:** plains (food and room for people), hills (ore) and marsh (nothing, until drained into plains), bought
  from a shared land market or explored; land taken in a march arrives unsettled.
- **Buildings:** houses, farms, granaries (grain spoils half as fast), temples and barracks (one more attack a
  day), and a grove only elves can build. Houses and farms take up land; temples and barracks take turns to build,
  four buildings at most at once; buildings may be pulled down for part of their cost.
- **Races and jobs:** humans, and elves and dwarves with bonuses of their own; miners dig ore for a wage (dwarves pay
  half), better as their skill grows; hire them from the people not yet working.
- **Army:** soldiers and archers to fight, spies for covert work, up to 20 mages for spells.
- **Turns:** farm or tax turns that boost one kind of income, exploring for land, a feast that costs grain and silver
  and lifts good cheer, and timed expeditions. Hills may be given up.
- **Actions:** draining marsh, foraging, alms for the poor, pillaging an enemy at war, and envoys to other realms that
  arrive at the nightly run (03:00 UTC).
- **War:** a raid takes land, an archers' volley takes people, and fire arrows burn buildings without a battle;
  watchtowers stand against raids; spies scout (even under protection), pilfer (one turn or two), spread
  rumours, reckon treaties and appraise a rival's worth; mages learn the Book of the Hearth (bless, cleanse) or the
  Book of Thorns (blight, gloom), and elves may learn both; six ops a day in all, scouting aside. A newcomer may give
  up its protection early.
- **Diplomacy and trade:** peace treaties, pacts, fealty, leagues and charters on your own terms, fellowships that elect a steward for a week and deal with other fellowships, group attacks in which allies pool their
  raids and marches (up to three of them, a half hour to join, each keeping 80% of its share of the spoils), a food and ore
  market, and trades between treaty partners, carried by soldiers, in which spies may change hands.
- **Raiders, coffers and titles:** the Thornhollow camp holds spearmen, silver, grain and land; spies track it, forays
  take a quarter of its loot and land (even under protection), and on some days it strikes back. A strongbox in the
  bank keeps silver safe from raids and pays a little each day, and merchant charters pay more for three days (a
  point less for every 1,000 silver in the common purse). The temple fund (from upkeep and the silver spent on the
  vale's own actions) pays the daily prize, and a shared tax feeds the common purse and is handed back by land. Upkeep
  that cannot be paid becomes debt that grows. Each day the leaders take three titles for a day, worth points: Warden
  of the Marches (most land), Marshal of the Vale (largest muster) and Master of Coin (most net worth).
- **Defeat:** a realm with no acre left falls (a march that takes the last of its land, or releasing it all), and a
  lord may give up the realm from the Realm page. The fallen are listed below the rankings, with the cause. A fallen
  realm may start again once, as a new one with a fresh start and a quarter of the silver it had, and under
  protection again.
- **Late joiners:** a realm founded after the first week starts a little poorer: 2% less silver and grain for each day
  after the seventh, down to three quarters of the start.
- **Round modifiers:** besides the engine's fast, slow, peaceful, no trade, no alliances, no aid and no messages
  rounds, a bountiful harvest (every realm gets half again as much food, shown on the bonuses list as a round-wide
  bonus) and lean times (a new realm starts with half the silver and the land market opens with half the acres),
  picked when the admin starts a round.
- **Goals and seasons:** a round may be played for a goal: besides the engine's first to a number of acres, first to a
  net worth and best net worth, the silver hoard (the first realm to hold the silver the admin sets, 5,000 by default,
  wins the round at once). The Hearthvale skirmish is a tournament season: three days, fast, with an hour of sign-up in
  which realms are founded and nothing runs, no joining or starting again after it begins, every realm starting equal,
  and the first to a hoard of 5,000 silver winning.
- **Offers:** a travelling merchant calls on every realm each day and stays twenty hours, selling 300 grain for 100
  silver; the grain also speeds growth by a tenth for twelve hours. The Offers tab shows what is on offer, and a number
  on the tab says how many wait.
- **Events:** a game year is a week in the vale, and each year a harvest festival falls on one of its days, drawn when
  the year begins: every realm gets 400 grain, and its people multiply a tenth faster for a day. The Round page lists
  the festivals that have come.
- **Names and navigation:** the engine's words are renamed in the lang file (realms, fellowships, the Marches, the
  Embassy, the Market square, the Standings), and the top bar puts the Round link first and adds a link to the ruleset
  guide, an address on another site.
- **Layout and style:** the pages are wide (`wide`, 1400 pixels at most), the Realm page puts the realm's overview,
  land and buildings in a main column and its stores, round pools, bonuses and news in a narrower column beside it (one
  column on a phone), and a small stylesheet in `assets/style.css` sets the brand's spacing and the card headings. The
  admin pages keep the engine's own layout and style.
- **Colours and themes:** three themes players pick on the Preferences page: Hearth (the default, warm and dark),
  Moonlit (dark blue, with a background image generated for it in `assets/moonlit.png`) and Parchment (light, with a
  serif font and its own sheet, `assets/parchment.css`). All start from a `theme` section that sets a font. The admin
  may offer fewer of them or change the default under **Settings**.
- **Pictures:** a logo in the header, a banner on the front page and the Round page, a favicon (the hearth fire in its
  shield, in the browser tab), and a small picture beside each race,
  land type, building, unit, resource, three ops (scout, bless, blight) and two attack types (raid, volley), from the
  `images` section. The files in `assets/` are generated by RealmForge's `scripts/make_demo_art.php`; a thing with no
  picture is shown by its name alone.
- **The map:** a map of the vale, nine by seven hexagons of meadow, forest, hills, marsh and lake, generated when a round
  starts (the `map` section), with a picture for each kind of ground (the `terrain` images). A realm is placed on it
  as it is founded, as far from the others as there is room, never on a lake; the Thornhollow camp has a hex of its own.
  The Map page draws it, with every place a link and a plain list under it; the admin's Map page can generate it again
  until the first realm is founded. Places are named by the ground and a number, such as "Forest 12".
- **The map's rules:** an attack reaches five steps, a volley three, and a scouting op reaches anywhere (a target farther away
  is refused as out of reach); a realm sees only what lies within four steps of it, so the Map page, the API's map and
  the War page's distances show nothing beyond (the admin's Map page still shows all). The War page's target list shows the
  distance to each realm, and may hide those out of reach or sort by distance. No travel time is set, so attacks stay
  instant. They come from the `rules` of the `map` section.
- **The round:** unrest, good cheer, honours, a daily prize, a score from land, people, troops and buildings, and a
  net worth from everything a realm owns; the rankings also show each realm's muster and gold. Rounds that start on
  their own are named after the vale's years (`round.names`: The Long Winter, The Barley Moon and six more), each
  once, after any names the admin has set.

## State

Version 1.0.0 shipped with RealmForge 0.1.0, and version 1.0.1 runs on RealmForge 0.1 and 0.2. Version 1.1.0 needs
RealmForge 0.2: it uses a meter, a paid focus action, bonuses, the wage and decay modifiers, a unit cap, land that may
be released and a daily cap on ops. Version 1.2.0 adds the ruleset's own actions, one of them queued, and a nightly
run. Version 1.3.0 adds watchtowers, fire arrows and leaving protection early. Version 1.4.0 adds two books of
spells to learn, rumours, a reckoning of treaties, a cleansing and a delayed gloom. Version 1.5.0 adds the muster
halls' drill, a calling chosen once, marsh to drain, and marches whose land arrives unsettled. Version 1.5.1 also runs on RealmForge 0.3. Version 1.6.0 needs
RealmForge 0.3: it adds net worth, two ranking columns, an appraisal, skilled miners to hire, buildings that take land or turns, pulling buildings down, a temple fund that fills from upkeep and the gold spent on the vale's own actions (alms, envoys, draining) and pays the daily prize, upkeep that can run into debt, a shared tax that drifts and is handed back each day, a bank with a strongbox safe from raids and merchant charters, a raider camp to track and raid, which strikes back, an oath of fealty that pays tribute for a shield, a league that grows out of peace and shares the forage, a charter whose proposer sets its terms, trade carried by soldiers between treaty partners, pillage against at most two enemies, spies for sale, protection that also stops aid, a daily supply of mages shared by the whole vale, building and treaties that take a turn, and three titles the leaders take each day. Version 1.6.1 also runs on RealmForge 0.4. Version 1.7.0 needs RealmForge 0.4: pilfering takes one turn or two, rolled each time, and the turns an empire would lose over its cap are played for it (farming while food is short, otherwise taxing). Version 1.8.0 needs RealmForge 0.4: a realm with no acre left falls, a lord may give the realm up, and a fallen realm may start again once, keeping a quarter of its silver. Version 1.9.0 needs RealmForge 0.4: a realm founded after the first week starts with a little less silver and grain. Version 1.10.0 needs RealmForge 0.4: it offers two round modifiers of its own, a bountiful harvest and lean times. Version 1.11.0 needs RealmForge 0.4: it offers a goal of its own, the silver hoard, and a tournament season, the Hearthvale skirmish. Version 1.12.0 needs RealmForge 0.4: it adds the travelling merchant's daily offer. Version 1.13.0 needs RealmForge 0.4: it adds the yearly harvest festival. Version 1.14.0 needs RealmForge 0.4: it names its things and pages (realms and fellowships, the Marches, the Embassy, the Market square and the Standings) and puts the Round link first in the top bar, with a link to the ruleset guide. Version 1.15.0 needs RealmForge 0.4: it sets a wide page, puts the realm page in two columns and ships a small stylesheet. Version 1.16.0 needs RealmForge 0.4: it names each treaty in full (Peace treaty, Oath of fealty), since the engine no longer adds "treaty" after the name. Version 1.17.0 needs RealmForge 0.4: it sets three themes, Hearth, Moonlit and Parchment, for players to choose from. Version 1.17.1 also runs on RealmForge 0.5. Version 1.18.0 needs RealmForge 0.5: it shows pictures, a logo, a banner and an icon for its races, land types, buildings, units, resources, three ops and two attack types. Version 1.19.0 needs RealmForge 0.5: it adds a small generated map, with a picture for each kind of ground. Version 1.20.0 needs RealmForge 0.5: it adds rules to the map, a reach for attacks and ops and fog of war within four steps. Version 1.21.0 needs RealmForge 0.5: it adds a favicon of its own. Version 1.21.1 also runs on RealmForge 0.6. Version 1.22.0 needs RealmForge 0.6: alliances elect a steward for a week at a time, with a vote when the steward leaves or when half the members file a motion of no confidence, and their leaders may set wars and treaties between alliances; allies may also pool their raids and marches in a group attack, with up to three in it and each taking 80% of its share of the spoils. Version 1.23.0 needs RealmForge 0.6: it offers eight names for rounds that start on their own (`round.names`). Version 1.23.1 also runs on RealmForge 0.7. Its numbers keep a test round short and lively; they are not balanced for a real game.

## Installing

It comes with the engine: the installer offers it, and the admin panel's **Ruleset** page can switch to it between
rounds. Its tested-version entry is in `config/rulesets.php`.

RealmForge's [RULESETS.md](../../docs/RULESETS.md) describes the package format and every config section.

## Files

| File | What it holds |
|------|---------------|
| `ruleset.json` | The manifest: key, name, tagline, version, family, engine range, author and license |
| `config.php` | Every game number, one config section each |
| `lang/en.php` | Hearthvale's wording |
| `assets/` | `style.css` (the ruleset's sheet), `parchment.css` (the Parchment theme's), `moonlit.png` (the Moonlit background) and the pictures of the `images` section (a logo, a banner, a favicon and the icons, and the five pictures of the ground, generated by `scripts/make_demo_art.php`) |
| `README.md` | This page |

## License

[Creative Commons BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/) or any later version: free to
share and adapt, not for commercial use.
