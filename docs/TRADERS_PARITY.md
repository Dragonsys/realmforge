# Traders parity checklist

This is my checklist for bringing the Traders family up to everything bnt-enhanced does, so that Traders can replace it
([TRADERS_PLAN.md](TRADERS_PLAN.md), "Feature parity with bnt-enhanced"). It is phase 1 of that plan. Each row is one
feature of the game, with a short spec in my own words (the rule, the formula and the defaults that define it), the
build phase that should deliver it and where it stands today.

It describes **bnt-enhanced 3.3.0-dev**, meaning the 3.2.0 release plus everything merged since, together with the
features I have planned for it and not yet built (those are marked `later`). bnt-enhanced keeps changing, so this is a
living checklist: when a new version adds or changes a feature, the row is added or edited here (see
[Keeping this current](#keeping-this-current)).

The specs were written from bnt-enhanced's documentation and from play, which is spec work under
[CLEAN_ROOM.md](CLEAN_ROOM.md). They describe mechanics only: rules, formulas, defaults, flows and edge cases. There is
no code, no copied wording and no copied data tables here, and the numbers are bnt-enhanced's defaults, given to show the
shape of a rule. In Traders they are ruleset data and open to balancing ("rules are data"). Build work reads this file
and the plans, never bnt-enhanced's source. Where bnt-enhanced took a name from the original BlackNova Traders, this
checklist uses a new neutral name instead (see [Names](#names)), and names I invented for bnt-enhanced are kept.

## How to read it

Every table has the columns `ID`, `Feature`, `Spec`, `Phase` and `Status`. The **phase** is the build phase of
[TRADERS_PLAN.md](TRADERS_PLAN.md#build-phases) that should deliver the row: 2 universe, 3 ships, ports and trade, 4
planets, 5 combat, 6 law, 7 NPCs, events and news, 8 rounds, modes, layouts and modifiers, 9 `frontier`, 10 data import.
A few rows sit in a later phase than their section (the map layouts other than the random web, for example, belong to
phase 8 even though phase 2 builds the map). Sections follow the build order. Admin, API and account rows carry the phase
that first needs them.

| Status | Meaning |
|--------|---------|
| `to do` | Not started. Everything begins here |
| `in progress` | A phase is building it now |
| `done` | Built in Traders and tested |
| `done (core)` | The RealmForge core already does it for every family, so Traders only has to use it (with a pointer to the core doc) |
| `later` | bnt-enhanced's own planned feature (an open issue there): not parity yet, built when bnt-enhanced gets it |
| `decide` | I should choose before building, because Traders may not want to copy it. Each is listed under [Open questions](#open-questions) |
| `skip` | Deliberately not built, with a reason in the row. None so far |

The areas are universe, ships and trade, planets, combat, law, NPCs and events, rankings and the social game, rounds and
modes, running a server, and data import.

## Universe

Phase 2 builds sectors, links, travel and the map on the core's `graph` map kind
([ENGINE_PLAN.md](ENGINE_PLAN.md#050-names-images-and-maps)). The zones and the random web layout come with it, and the
other layouts wait for phase 8. Phase 2 is built in parts. Part 1 (0.9.0, [#260](https://github.com/Dragonsys/realmforge/issues/260))
has the universe: numbered sectors in a disc, the random web of two-way links within the link limit, the four zones, the admin's
pages to make it and make it again before anyone has joined, and the basic galaxy map. Part 2 adds the captain's ship: signing up, turns and
their accrual, warp jumps, the course plotter and autopilot, free flight, the scans, the explored-sector record and the galactic date. Every link in part 1 is two-way, because the core's map stores links in both directions; one-way links
need a table of the family's own and come with the layouts that use them. Starbases, ports and black markets are phase 3.

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| U-01 | Sector graph | Numbered sectors 1 to N joined by warp links that may be one-way or two-way. Every sector stays reachable from sector 1 and can get back to it. A universe has 1,000 sectors by default, at least 10 and at most 5,000, chosen when it is built. Built with two-way links; one-way links are not yet. | 2 | in progress |
| U-02 | Sector positions | Each sector has a position inside a disc of radius 1,000 light-years with sector 1 at the centre, laid out so that linked sectors sit near each other. The positions feed free flight and the galaxy map. | 2 | done |
| U-03 | Link limit | A sector has at most 10 links (the limit applies when a lane editor adds one), and the last way out of a sector can never be removed. The generated web keeps to the limit; the lane editor is not built yet. | 2 | in progress |
| U-04 | Random web layout | The default layout: a chain 1 to N closed into a loop, then two to five extra random two-way links for every sector. | 2 | done |
| U-05 | Port placement | Each sector draws a port type from a list with three empty outcomes out of seven, so about 57% of sectors hold a port, about 14% of sectors for each of the four commodities. A port's own product starts full, its imports start at a random 25 to 60% of the limit, and its colonists at 5,000 to 50,000. | 2 | to do |
| U-06 | Starbase placement | Sector 1 is always a starbase, and about 5% of the other ports become starbases, spread across the range of sector numbers. | 2 | to do |
| U-07 | Zones | Every sector is in one of four zones: open space (the default), Concord Space, a free-port zone and a conflict zone. A zone carries flags such as "protected" and a weight for the Scarcity quota, and the zone of a sector can be edited. The four zones are built; their flags and the editing are not yet. | 2 | in progress |
| U-08 | Concord Space | Sector 1 and its neighbours (on the dead-end layout, sector 1's whole cluster). It is the protected hub, and its rules are in the law section. | 2 | done |
| U-09 | Free-port and conflict zones | Each is one connected blob of about 8% of the sectors (at least 3), grown outward from a random start. Starbases outside Concord Space stay in open space. | 2 | done |
| U-10 | Black-market placement | About 7 black markets per 1,000 sectors, never in Concord Space or at a starbase. They are always marked on the map but only open in Smuggling rounds. | 2 | to do |
| U-11 | Sector names and notes | A sector may have a name; the admin can also give it a zone, a port type with its stock, a starbase or black-market flag, a marker message and add or remove warp links and unowned planets. | 2 | to do |
| U-12 | Create a universe | One transaction from the admin (or a script) that builds sectors, ports, planets and zones for the chosen mode, layout and modifiers. It refuses when a universe already exists. The admin makes the sectors, links and zones in one transaction; ports, planets and the modes come with their phases. | 2 | in progress |
| U-13 | Reset: keep players | Starts a new round with accounts, ships, credits, teams and news intact and every ship back in sector 1. Players eliminated by Ironman may start over at once. In Traders a new round is a new universe: accounts, news and the Hall of Fame carry over and each captain signs up again with a fresh ship in sector 1 (credits, teams and the rest come with the phases that build them). | 2 | done |
| U-14 | Reset: wipe everything | Also deletes every player and computer account with their history. Ship bans go and address bans stay. Zone owners are cleared. The core's admin already deletes accounts, and ends and starts rounds behind a confirmation. | 2 | done (core) |
| U-15 | What a reset clears | Universe, links, planets, sector defences, trade routes, known ports, the movement log, events, rumour seeds, salvage, customs stops, the explored-sector record, planet scans, mission counters and claims, lottery draws and tickets, planet markets and damage totals. Badges survive. Both modes post a news item. A round's end clears the universe, the ships and the explored record; the other things in the list are cleared by the phases that build them. | 2 | in progress |
| U-16 | Reset safeguards | A reset needs the admin password and a typed confirmation word, and runs in one transaction. The dashboard asks for a confirmation to end or start a round and writes the admin log. | 2 | done (core) |
| U-17 | Warp jump | A jump must follow a link and costs one jump times the class turn multiplier. Fractions carry over, so a class that pays half a turn a jump pays one turn per two jumps. | 2 | done |
| U-18 | Turn accrual | A ship gains 2 turns every 2 minutes, up to a cap of 2,500, while it has been active in the last 30 days. Missed time is caught up, at most 24 hours at once. Turns above the cap are lost, and Turn Surge multiplies the rate by 1.5. Turns are paid when the ship is next seen, so the 24-hour limit on catching up, which the cron-driven original needed, is not: the cap is the limit. Turn Surge comes with the events. | 2 | done |
| U-19 | Turn warnings | A "full in X" warning appears from 90% of the cap, and an opt-in inbox reminder is sent when turns are full. | 2 | done |
| U-20 | What costs turns | A warp jump (class multiplier), long-range scan 1, buying a rumour 1, attacking a ship 1, attacking a planet 5, a planet bombing run 1, claiming a wreck or scooping debris 1, scanning a planet 1, dumping cargo 1, moving credits between planets 1 and a sweep 1 per ten planets. Trading, upgrades, repairs, devices, planet-market purchases and lottery tickets are free. Jumps, free flight and the long-range scan cost turns; the rest come with the phases that build them. | 3 | in progress |
| U-21 | Course plotter | Plots the shortest warp route, up to 20 jumps, and shows its true turn cost, then follows it on command. | 2 | done |
| U-22 | Autopilot | Follows a plotted route and stops on a mine or sector-fighter hit, a threatening ship, a customs stop or running out of turns. It stops when the turns run out, and the list of reasons is built to take the others when mines, defences and customs exist. | 2 | in progress |
| U-23 | Plot-course shortcut | Each planet's sector on the planets page has a button that opens the plotter for it ("here" when the ship is there). | 2 | to do |
| U-24 | Free flight | An admin switch. The ship flies straight to any sector for ceil(distance / speed x cost multiplier) turns times the class multiplier, at least 1. Speed is 10 x 1.2^engine level light-years a turn, and damaged engines count at their working level. Built with the ruleset's own speed; the engine levels that raise it come with phase 3. | 2 | in progress |
| U-25 | Long-range scan | An admin switch. It costs 1 turn, reaches 2 jumps plus 1 for every 10 sensor levels (at most 4) and reports at most 150 sectors: ports, starbases, Concord Space, planet and ship counts, whether defences stand there, link counts, markers and the age of saved prices. Cloaked ships are hidden when their cloak beats the scanner's sensors. The reach is the ruleset's; the sensor levels, the cloak check and the port and planet details come with the phases that build them. | 2 | in progress |
| U-26 | Local scan | Free. It lists ships, planets, defences with their owners, links and long-range ship detector data for the current sector. It lists the sector's links and the other ships; planets, defences and detector data come with their phases. | 2 | in progress |
| U-27 | Galaxy map page | Every sector and link drawn at its position, with pan, zoom, search and a home button. It shows free-flight cost and saved-price age, and the ship can travel by warp or free flight from it. The core's map viewer draws the graph. Every sector and link is drawn at its position with its zone, and the galaxy page has a search for a sector number and a link to the ship's own sector; pan, zoom and travel from the map are not built. | 2 | in progress |
| U-28 | Explored-sector record | Each ship keeps one row per sector it has visited (by a jump or a scan of its own sector) or seen from afar (long-range scan or survey probe), with first and last time seen. A universe reset clears it. Built for jumps, flights and both scans; the survey probe comes with the devices. | 2 | in progress |
| U-29 | Hazard summary | Before a jump, a "known hazards" note lists what the ship already knows of the next sector: mines and sector fighters that are not its own or its team's (how many, whose), a dead end or one-way exit, Concord Space and the round's contested sector. It uses only what the ship has seen, says how old each note is, shows on the main page and the plotter (every sector of a course), the course preview carries a hazards list, and it can be switched off by the player. | 2 | to do |
| U-30 | On arrival | Things happen in a fixed order: mines, sector fighters, energy skimmer, known-port record, police and Wanted sightings, contraband inspection. A protected ship is turned back from sectors with hostile defences. | 2 | to do |
| U-31 | Universe time | The game's own calendar, the Galactic Standard Date: "GSD 37.73" is day 37 since the round's start, with hundredths of the day (each 14.4 minutes, cut and never rounded). It shows in the page header and on each news story, and a universe reset restarts it. Built on the ship page and in the API; the page header and the news stories do not show it yet. | 2 | in progress |
| U-32 | Sector ownership by bases | Enough planet bases in a sector would give the owner or team control of its zone rules. bnt-enhanced only resets the zone at three bases (see [Gaps](#gaps-in-bnt-enhanced)); the finished feature is its issue #161. | - | later |
| U-33 | Creating new sectors (#152) | A device (for example 100 million each, up to 20 per ship) that creates a brand-new sector with up to 3 links and an optionally hidden entrance. Today the map is fixed when the universe is built. | - | later |
| U-34 | Space debris to pick up (#151) | Random debris drifting through space, up to about 40 pieces at once, that a captain picks up for credits, energy, turns, fighters, torpedoes, armour, component levels or free devices, or that springs a booby trap or a wormhole to a random sector. The outcome list, odds and how it shows on scans and the map are open. | - | later |
| U-35 | Gate networks between sectors (#320) | Players or teams build gates in sectors they hold and link them so ships jump between them. Anyone who finds a gate can use it unless the owner guards or locks it. A late idea next to new sectors. | - | later |

## Ships, ports and trade

Phase 3 builds ships, upgrades, devices, ports and trade, and the Purse adapter for the shared bank. Skills, teams and the
bank are here too, because trade feeds all three. The four commodities are called ore, organics, goods and energy for now
(see [Open questions](#open-questions)).

### Ships and captains

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| S-01 | One ship per captain | An account has one ship at a time. Owning several ships is bnt-enhanced's planned issue #138 (planned as S-71). | 3 | done |
| S-02 | Six ship classes | Scout, merchant, warship, balanced (the default), stealth and detection. Each class has its own cargo multiplier, turn cost per jump, damage multiplier, defence multiplier, escape speed, starting credits, turns, cargo, fighters and torpedoes, and its own upgrade caps. Scouts are cheap to move, merchants carry twice the cargo, warships hit hardest. | 3 | to do |
| S-03 | Class values follow the round | A round's start credits and turns set the balanced ship's values, and the other classes keep their ratio to it. Everyone starts in sector 1 with 10 armour points. | 3 | to do |
| S-04 | Stealth bonus | The stealth class gets +5 cloak and the detection class +5 sensors, on top of their levels. The bonus counts in escape checks, long-range scans and contraband scans. | 3 | to do |
| S-05 | Defence multiplier | A class's defence value only divides the counter-fire its own attacks draw. It never protects the ship when it is the one attacked. | 5 | to do |
| S-06 | Upgrade caps per class | Each of the ten components has a cap for each class (35 to 50 in the defaults, 50 is the absolute limit), and the class's role shows in them: warships top out on weapons, armour and shields, merchants on hull and power. Caps are ruleset data. | 3 | to do |
| S-07 | Class trim | Every 6 minutes the game sells back, at the half refund, any level above the class cap, cuts energy, fighters, torpedoes and armour to the new limits (cargo is left alone) and messages the captain what was removed. | 3 | to do |
| S-08 | Refit (change class) | Only at a starbase, never for pirates. It costs a base price plus a price per total component level, times the starbase alignment factor, has a 24-hour cooldown, and is refused when the cargo will not fit, credits are short, or energy, fighters, torpedoes or armour would exceed what is left after trimming. Levels above the new caps are sold back at half; upgrades, cargo and devices are kept. | 3 | to do |
| S-09 | Class pictures | One picture per class for the status page and the sector scene, plus an icon and colour, through the core's `images` section. | 3 | to do |
| S-10 | Self-service class choice | A captain picks a class at sign-up and again when starting over. | 3 | to do |

### Components and upgrades

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| S-11 | Ten components | Hull (cargo holds), engines (speed and escape), power (energy capacity), computer (fighter capacity), sensors (scan range and seeing through cloaks), beams, torpedo launchers (torpedo capacity), shields, armour (armour-point capacity) and cloak. | 3 | to do |
| S-12 | Upgrade price | Going up a level costs round(1,000 x 1.5^current level x cost percent), where the cost percent is 100, or 200 in Cold War rounds. Level 0 to 1 costs 1,000. | 3 | to do |
| S-13 | Discounts | Engineering takes up to 40% off, then the starbase alignment factor applies. | 3 | to do |
| S-14 | Where and how to upgrade | Only at a starbase. An order buys 1 to 100 levels at once, each priced separately, all or nothing, and the page says how many levels the ship can afford. | 3 | to do |
| S-15 | Sell a level back | Returns half of that level's base price and is refused if the current load would no longer fit. | 3 | to do |
| S-16 | Saved upgrade target | One per ship (a component and a level), shown with its cost and the credits still needed on the upgrades and main pages and in the API, and cleared once reached. | 3 | to do |
| S-17 | Capacity formulas | Each capacity is its base times 1.5^level, rounded: holds 100 times the class multiplier, energy 500, and fighters, torpedoes and armour 100. Fighters, torpedoes and armour stop at 2,147,483,647. | 3 | to do |
| S-18 | Shared holds | Ore, organics, goods, energy, colonists and contraband all share the holds. | 3 | to do |
| S-19 | Fighters and torpedoes for sale | A starbase sells fighters (50 credits each) and torpedoes (100) up to the computer's and launchers' capacity, with the alignment price factor. | 3 | to do |
| S-20 | Armour points | Sold at a starbase for 5 credits a point (alignment factor applies), never past what the armour level holds, with a "fill up" button. Pirates are refused. They otherwise change only at sign-up, after a lifeboat or free rebuild, or in the admin editor. | 3 | to do |
| S-21 | Component damage | Damage is kept per ship, and any of the ten components can take it (beams, shields, armour, engines, cloak and sensors, and also hull, power, computer and torpedo launchers); it lowers a component to its level minus the damage (never below 0) in combat, escape and flight. It only arises in fights with chance in combat on. A lifeboat, a free rebuild and an NPC respawn clear it, and selling levels trims it. | 5 | decide |
| S-22 | Starbase repairs | Each damaged level costs 60% of the price of buying that upgrade level (engineering and alignment apply). One level or all of a component at a time. | 5 | decide |
| S-23 | Free repairs at home | A ship in a sector with one of its own planets regains 0.5% of its armour maximum (at least 1 point) every 2 minutes and one level of each damaged component every 6 hours since the damage. A switch turns it off, and computer players do not use it. | 4 | to do |
| S-24 | Skill points for levels | One skill point each time a component reaches a multiple of 5. In bnt-enhanced selling a level and buying it back earns the point again (see [Gaps](#gaps-in-bnt-enhanced)). | 3 | to do |

### Devices

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| S-25 | Device sales | Devices are bought at starbases with the alignment price factor, each with a price and a carry limit set in the ruleset. | 3 | to do |
| S-26 | Evasion drive | 50,000 credits, single use, no carry limit. It fires on its own when another ship attacks and throws the ship to a random sector. Not sold in Ironman rounds. | 5 | to do |
| S-27 | Mine ward | 25,000 credits, single use. Absorbs one minefield hit. | 5 | to do |
| S-28 | Lifeboat | 100,000 credits, one per ship. Rebuilds the ship at the next sign-in after it is destroyed. Not sold in Ironman rounds. | 5 | to do |
| S-29 | Energy skimmer | 100,000 credits, one per ship. Adds 100 energy per warp jump (or 1 per light-year of free flight), limited by free holds. Not used on trade routes and not sold in Fuel-Starved rounds. | 3 | to do |
| S-30 | Wake tracker | 10,000,000 credits, one per ship. Shows the last ship to enter the current sector and each linked sector. | 3 | to do |
| S-31 | Shielded cargo hold | 250,000 credits, up to 5. Each hides 10 contraband units from scans (Smuggling rounds). | 6 | to do |
| S-32 | Lane editor | 100,000 credits, up to 10. Creates or destroys a link (one-way or two-way) from the ship's sector to any sector. Neither end may be in Concord Space or at a safe starbase, a sector may hold at most 10 links and keep at least 1 way out, and it does not work on The Gauntlet. | 3 | to do |
| S-33 | Sector marker | 100 credits, up to 10. Sets the sector's marker message (100 characters, profanity-filtered), not in Concord Space or at a starbase. | 3 | to do |
| S-34 | Seeder torpedo | 1,000,000 credits, up to 10. Makes an empty planet the ship owns (name up to 40 characters), not in sector 1, Concord Space or a starbase, at most 5 planets per sector, not where others' defences stand. | 4 | to do |
| S-35 | Survey probe | 25,000 credits, up to 10, single use. Launched at a sector the ship knows, it charts everything within 3 jumps in full (ports, links, defences as they are then). Charted sectors count as seen from afar, and ports found become known ports. Sold in every round. | 3 | to do |

### Skills and the economy

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| S-36 | Four skills | Trading, combat, engineering and leadership, each 0 to 100. Raising a skill from level N costs 1 + floor(N/10) points, so the full 100 levels cost 550. | 3 | to do |
| S-37 | What skills do | Trading gives 0.5% better port prices per level (cap 50%), combat +1% damage per level (cap x2.0), engineering 0.4% off upgrades per level (cap 40%), and leadership 0.25% better port prices per level for teammates in the same sector (cap 25%, with trading plus leadership capped at 50%). | 3 | to do |
| S-38 | Earning skill points | 1 per 50,000 credits in a single trade, 3 per ship destroyed, 3 per planet captured, 1 per component level that is a multiple of 5 and 1 per 100 different sectors visited (once per sector). | 3 | to do |
| S-39 | Net worth | The sum of component levels (1,000 x 2^level each), cargo at base prices (colonists 5, contraband 1,000), fighters 50, torpedoes 25 and armour points 5 each, credits, devices at set values (survey probes, mine wards and markers count for nothing), planets' goods, colonists, fighters, torpedoes and credits, and the bank balance minus loans. | 3 | to do |
| S-40 | Score | Score is the square root of net worth, recalculated every 30 minutes. A team's score is the sum of its members'. A destroyed ship keeps the score it had when it was destroyed. | 3 | to do |
| S-41 | Starting stock | A new ship starts with energy, fighters and armour from the round or server settings (100, 10 and 10 by default), over the class values where the class sets its own. | 3 | to do |

### Ports and trade

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| S-42 | Commodity ports | An ore, organics, goods or energy port sells its own product and buys the other three. | 3 | to do |
| S-43 | Stock limits | Ore, organics and goods ports hold at most 100,000 and energy ports 200,000. Selling past the limit is still paid in full. | 3 | to do |
| S-44 | Price formula | price = base + swing x (limit - stock) / limit, so a full port is cheapest and an empty one dearest. Base and swing are per commodity (bases run from 3 to 15 credits, goods dearest and energy cheapest, with a swing of under half the base). Buy and sell prices are the same, so profit comes from differences between ports. | 3 | to do |
| S-45 | Trading bonus | You pay price x (1 - bonus) and receive price x (1 + bonus), times 1.2 in a Trade Boom. The bonus is the trading skill plus the best leadership among teammates in the sector, at most 50%. | 3 | to do |
| S-46 | Starbase alignment prices | On purchases only (commodities, fighters, torpedoes, armour points, repairs, devices, upgrades, refits): paragons pay 5% less (capped at 15%), outlaws pay 15% more and pirates are refused all starbase service. | 6 | to do |
| S-47 | Trading costs no turns | Trading is free of turns. | 3 | to do |
| S-48 | Side effects of a trade | A trade adds to lifetime trade volume, earns skill points, earns +1 alignment per 10,000 credits (at most +20 a day), refreshes the ship's saved prices for that port and counts toward trade missions. | 3 | to do |
| S-49 | Port page | A trade table with commodity, port status (Selling means you can buy, with "costs N cr each"; Buying means you can sell, with "pays N cr each"), price, port stock, your holds and a trade box, plus one line naming the port type and what it sells and buys. | 3 | to do |
| S-50 | Trade refusals | Named refusal reasons: no port, port won't sell, port won't buy, port stock, not enough credits, no cargo space, not enough cargo, port quota reached and service refused. | 3 | to do |
| S-51 | Port restocking | Every 2 minutes a port's exports refill 0.5% of the gap (a half-life near 4.6 hours) and its imports are consumed at 0.5%. The refill rate is times 1.5, 1.0 or 0.5 by ring on the ring layout, halved under Scarcity and multiplied by the round's production setting (capped). Port colonists refill 2% of the gap up to 100,000. | 3 | to do |
| S-52 | Colonists at ports | Colonists load or unload at any port for free, limited by the port's stock and the ship's holds. | 3 | to do |
| S-53 | Sell all and refill | One order sells everything the port buys, minus "keep" amounts (default: nothing kept of ore, organics and goods, all of the ship's energy, colonists never sold), then fills the free holds with the port's product (the player picks at a hub port). It is limited by holds, stock, any quota and credits (surcharge included). | 3 | to do |
| S-54 | Signed trade preview | The preview is signed, and if prices, stock or cargo change before the player confirms, the order is refused (plan changed). The order runs all or nothing in one transaction. | 3 | to do |
| S-55 | Known ports | Each ship remembers ports it has seen (on arrival, a scan or a survey probe) and their prices and stock as of its last dock or trade. Age is shown as "just now", minutes, hours or days ago. After 24 hours (admin setting, 0 = never) a snapshot is greyed out as stale, and ports seen only from afar show "never docked". It shows on the known-ports page, the long-range scan, the galaxy map, trade routes and the API. | 3 | to do |
| S-56 | Route ranking | Ranks two-way port pairs by credits per turn, from ports the ship has docked at, never stale ones, at most the 60 most recently priced (hard limit 500). Each leg buys what port A sells and sells it at B, limited by holds and A's stock; the top 10 show the older price's age and the jumps to the start. An admin switch turns it off, and it is always off in Ironman. Computer players use the same data. | 3 | to do |
| S-57 | Trade routes | Up to 10 per ship (setting), each named (40 characters) and run 1 to 10 times per click (setting), at most 20 jumps, by warp or free flight. The ends are port to port (different products) or port to planet (yours, or a teammate's shared planet when the switch is on); planet to planet is refused and so is another player's market. | 3 | to do |
| S-58 | Running a route | Port to port sells, buys the local product only if the other end pays more, flies and sells. Planet to port sells the planet's goods the port buys. Port to planet flies empty, or buys and delivers when "supply the planet" is set. A run stops on destruction, defences, a hostile ship, too few turns, no profit, losing access to the planet or a quota. No energy skimming on routes, and in Fuel-Starved rounds a route keeps an energy reserve. | 3 | to do |

### The bank

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| S-59 | Bank accounts | Every captain has a bank balance reachable from anywhere. Deposits survive losing the ship (an Ironman restart, a start-over or a self-destruct empties them). It uses the shared `bank` feature and a `Purse` adapter for credits. | 3 | to do |
| S-60 | Interest | 0.03% per 2-minute tick, compounded (about 24% a day), paid by the bank's own timed task. The shared bank's `interest` setting already pays a rate every so many hours to all owners. | 3 | to do |
| S-61 | Loans | A 10% fee is kept, so the captain receives 90% and owes 100%. Interest is 0.1% per tick. Total debt may be up to 25% of net worth, counting net worth as at least 10,000 (so anyone can borrow 2,500). Repayment comes from the bank balance. The shared bank has holdings and accounts but no loans yet. | 3 | to do |
| S-62 | Player transfers | A player sends credits to another player with a 5% fee on top, paid by the sender, and at most 50,000 a day between protected and unprotected accounts. | 3 | to do |
| S-63 | Mule limits | Four settings, each switched off at 0, cover transfers between players and deposits into a team treasury: minimum turns used before sending (100), the largest share of the sender's net worth one transfer may be (50%), the wait between transfers from one sender (5 minutes) and the wait between transfers from one sender to the same receiver (30 minutes). Taking credits out of a treasury is not limited. Each refusal says why. | 3 | to do |
| S-64 | Bank in the API | Every bank action is reachable through the API like any other action (bnt-enhanced's web-only bank is a gap, see [Gaps](#gaps-in-bnt-enhanced)). | 3 | to do |

### Teams

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| S-65 | Create and leave a team | A unique name of 3 to 50 characters. A captain must leave the current team first, sides are locked in Asymmetric Factions, and founding one earns a badge. A founder cannot leave while others remain. | 3 | to do |
| S-66 | Members and invites | No member limit, but at most 2 protected members. Any member may invite a captain with no team, who accepts or declines. The founder edits the team, kicks members and disbands it (the treasury goes to the founder). | 3 | to do |
| S-67 | Team board | Messages of up to 1,000 characters, the last 50 shown, with team statistics. | 3 | to do |
| S-68 | Team treasury | An admin switch. Any member deposits (subject to the mule limits), the founder withdraws and sets a daily withdrawal limit per member (0 = founder only), and every movement is logged. | 3 | to do |
| S-69 | Teammate rules | Teammates cannot attack each other, each other's sector defences do not hit them, and they give each other the leadership price bonus. Rounds are won by teams. | 3 | to do |
| S-70 | Team pages | Team list, team view, and a team ranking of the top 20 by total score plus a table of NPC factions. | 3 | to do |

### Planned in bnt-enhanced: ships and trade

These are open issues of bnt-enhanced, not built there yet. They become parity work when bnt-enhanced ships them. Many are
still ideas that need a decision there first.

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| S-71 | Buyable hulls and several ships (#138) | Buying new hulls during play and owning more than one ship, with spares kept at a planet shipyard. Ten hull classes from a cheap starter to a flagship, each with its own component limits, bought at a ship-sales port, with each lost ship of a class raising that class's price by 25%. | - | later |
| S-72 | More commodities (#153) | More trade goods beyond the four (candidates include medical goods, consumer electronics, software, construction equipment, satellites and planet-made goods such as prefab housing and ship hulls), each with a base price, a swing and holds per unit. A port would buy up to three of them, and wicked goods could affect alignment. | - | later |
| S-73 | A fifth good made from the others (#81) | A refined trade good made from other goods and used for upgrades or planet buildings. It rebalances port types, prices, production, routes, NPCs and the API, and needs a decision first. | - | later |
| S-74 | Electronic countermeasures (#139) | An eleventh component checked against an attacker's sensors to make a ship harder to hit or target, with class caps, prices, net worth and NPC loadouts to settle. | - | later |
| S-75 | Probes (#147) | Cheap drones (for example 10,000 each, up to 100 per ship) for scouting and traps: a sentry that reports ships entering a sector, seekers, hunters, probes that travel by warp or free flight, a finder for new planets and a costly trap that waits for a chosen player and class. Kinds, prices, lifetimes and how they are found are open. | - | later |
| S-76 | Sector log device (#272) | A starbase device that lists the ships that arrived or left the sector since the holder arrived, by name only, with cloaked ships hidden by sensors. It works only for the ship that carries it. | - | later |
| S-77 | Courier contracts board (#78) | A board at ports of delivery jobs ("bring 500 ore to sector N within T turns") for a reward, posted by NPCs or by players with the reward held in escrow. Failure could cost a penalty or alignment. It could use the shared offers feature. | - | later |
| S-78 | Data cores and research stations (#80) | Data cores drop from player kills and bounties and are traded in at research stations for temporary buffs such as faster engines, better scans or cheaper upgrades. Needs a decision. | - | later |
| S-79 | Collectable artifacts (#150) | Hidden artifacts collected in pieces (for example 14 kinds scattered as cloaked pieces, a killer taking some of the victim's), with rewards for completing sets. | - | later |
| S-80 | Casino (#154) | A casino at starbases with blackjack, roulette and slots and bets up to 1 billion, as a credit sink with a house edge, off for NPCs and in some modes. | - | later |

## Planets

Phase 4 builds settling, production, defence and the planet economy on scheduler ticks.

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| P-01 | Starting planets | A universe begins with 200 unowned planets (up to 10,000) in random sectors from 2 to N, never sector 1 (a rule of the data, not only of the generator). Names look like a star name and a number. Each starts with 10,000 to 50,000 of every commodity and 10,000 to 100,000 colonists. | 4 | to do |
| P-02 | Planets for NPC factions | A share of the new planets (10% by default, 0 to 50) goes to the NPC factions when the universe is built. The share is taken from the planets just created, so the total stays as configured, and planets a mode already assigned are left alone. A master switch governs NPC claims. Each faction's planets go where it belongs (Concord planets in Concord Space first, raider planets in the conflict zone then the farthest sectors or the hives, guild planets at ports linked to another port, free-captain planets in the free-port zone), each with its own starting colonists, fighters, torpedoes, base and credits. Each faction that gets planets has one retired holder NPC that is docked on its first planet, has no turns, never moves or respawns and does not count toward the population. Players attack and capture these planets by the normal rules. | 4 | to do |
| P-03 | Claiming | Bring at least 100 colonists to an unowned planet to colonise it (100 move to the planet), or create one with a seeder torpedo. A derelict planet (an Ironman leftover or one that broke away) must be at 0 fighters before anyone can land on or claim it. | 4 | to do |
| P-04 | Landing and leaving | A ship lands on and leaves a planet in its sector. A ship that stays landed keeps the planet tended, and a landed ship is not in a fight with sector defences. | 4 | to do |
| P-05 | Production | Every 2 minutes a planet with colonists earns colonists x 0.01 production points, split by the owner's percentages (default 20% each for ore, organics, goods and energy, 10% fighters, 10% torpedoes). A unit costs 1 point for a commodity, 10 for a fighter and 20 for a torpedo. The task catches up at most 720 cycles, and Harvest Season multiplies production by 1.5. | 4 | to do |
| P-06 | Storage | A planet stores at most 100 million of each commodity (1 billion of energy), 1 million fighters and 1 million torpedoes. | 4 | to do |
| P-07 | Food and growth | Colonists eat 0.001 organics each per tick. A starving planet loses 1% of its colonists and pays no tax; otherwise colonists grow 0.05% a tick up to 100 million. | 4 | to do |
| P-08 | Planet credits | Each tick a planet earns tax of colonists x 0.001 plus 0.05% interest on its credits. Credits are capped at 10 million, or 100 billion with a base. | 4 | to do |
| P-09 | Planet base | Costs 10 million credits plus 10,000 each of ore, organics and goods paid from the planet. It raises the credit cap, adds 10,000 to defence and makes the planet's return fire heavier (500 beam damage instead of 100). | 4 | to do |
| P-10 | Transfers | The owner, while landed, moves ore, organics, goods, energy, colonists, fighters and credits between ship and planet (torpedoes cannot be moved). Goods moved to the ship are checked against its holds, and fighters taken off are limited by the ship's computer. | 4 | to do |
| P-11 | Production percentages | The owner sets the percentage split of production among the six outputs on the manage page. | 4 | to do |
| P-12 | Team sharing | The owner can share a planet with the team: it becomes a trade-route end for teammates and shows on their planets page. Sharing ends on capture or when the owner leaves the team. | 4 | to do |
| P-13 | Planet scans that can fail | Another player's planet shows only its name, owner and base until scanned. The scan costs 1 turn (setting, 0 to 10) and rolls each value (colonists, credits, fighters, torpedoes, ore, organics, goods, energy, and the production split as one) at (10 + scanner's sensors - owner's cloak / 2) x 5 percent, kept between 5% and 95%, with the stealth and detection classes counted five levels higher. The result is saved with its age and is not updated until the next scan, and the owner is messaged who scanned. Your own, your team's and unowned planets need no scan. | 4 | to do |
| P-14 | Planets declare independence | A planet the owner leaves untended for 14 days (30 with a base) may break away, then rolls once a day at 20%. Landing, opening Manage, moving anything, changing production, building, sharing, claiming or capturing all count as tending. The owner is warned 5 days before the earliest day, again 1 day before, and told when it happens. A planet that breaks away is derelict, keeps 75 to 100% of its fighters, torpedoes and base, and gets a news line. NPC planets and faction capitals never break away, protection does not stop it, and the admin can switch it off for one planet. | 4 | to do |
| P-15 | Planet markets | The owner opens a market on a planet for ore, organics, goods and energy with a price per unit (up to 1,000, starting at what a port charges), a reserve the planet never sells below, who may buy (everyone or the owner's team) and whether ships with a bounty are refused. Any ship in the same sector may buy, limited by stock above the reserve, free holds and credits, at no turn cost, in one transaction with planet and ship locked; the credits go into the planet and the owner is messaged (repeat sales folded together). Nobody buys from their own planet. Planet markets have their own on/off switch, and the API's planet market endpoints also sit under the extended-endpoints switch, so both must be on. | 4 | to do |
| P-16 | Markets and ownership changes | A market closes and forgets its prices whenever the planet changes hands (capture, colonist claim, breaking away, an Ironman wipe or a new owner in the admin editor). The admin can edit a market. | 4 | to do |
| P-17 | Markets are not part of trade | In bnt-enhanced, planet markets are not in quick trade, route ranking or trade routes, and NPCs neither sell at nor buy from them. Whether Traders keeps it that way is a choice (see [Gaps](#gaps-in-bnt-enhanced)). | 4 | decide |
| P-18 | Moving credits between planets | Moves credits between the captain's own planets, both with a base, with nothing going to or from the bank account and no newbie transfer cap (L-22) in the way. A move takes an amount from one planet to another, and a sweep gathers credits from all the other planets with a base, optionally only from planets holding at least a minimum and taking at most a maximum from each (planets without a base are skipped and counted). The bank keeps a 5% fee (rounded up), a move costs 1 turn and a sweep 1 turn per ten planets, and a daily cap of its own (0 = none) limits what one ship moves; a sweep takes only what is left. | 4 | to do |
| P-19 | Planets page | A sortable table with filters for idle production, storage at 95% or more, starving, no fighters or torpedoes, no base and attacked in the last 24 hours, team planets listed apart, and a plot-course button per sector. | 4 | to do |
| P-20 | Planet page and manage page | A planet's public page (with scan and market purchases) and the owner's manage page: colonise, transfer, production, base, market, Stellar Gate and team share. | 4 | to do |
| P-21 | Planet pictures by owner | Five planet pictures (unowned and fallback, raider, Concord, NPC and player) through the core's `images` section. A sector with mixed owners shows the most notable one: raider, then Concord, then NPC, then player. | 4 | to do |
| P-22 | Planet limit while protected | A protected captain may own at most 3 planets. | 6 | to do |
| P-23 | Admin planet editor | Lists every planet 50 to a page with search (planet name, owner name or sector) and an editor for name (1 to 100 characters), owner (a player, an NPC or nobody), sector (not sector 1), colonists, fighters, torpedoes, base and defeated flags, the five stores, the six production shares (0 to 100, two decimals, exactly 100 in total), the market and the unrest switch. A new owner works like a capture. Nothing is saved unless every value is valid, and every change is logged. | 4 | to do |

### Planned in bnt-enhanced: planets

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| P-24 | Planet defence levels (#145) | Upgradable planet beams, shields, armour, torpedoes and fighters (cost factor 1.0671 per level), a base adding +20 defence and planet fighters guarding the sector. It replaces today's fighters, torpedoes and flat base bonus. | - | later |
| P-25 | Spies (#146) | Buyable spies (for example 400,000 each) planted on enemy ships or planets that steal money, destroy credits, fighters or torpedoes, sabotage production or very rarely capture a planet, with detection and counter-spies. | - | later |
| P-26 | Dignitaries on planets (#148) | Hired dignitaries (for example 1 million each, up to 5 per planet) that each do one job such as raising births, building interest, boosting production or hunting spies, with a tiny daily chance of turning embezzler. | - | later |
| P-27 | Planet buildings (#155) | Eight buildings that give planets new roles (hydroponics, solar plant, military, research, shipyard, bank, medical and a homeworld senate), unlocked in order and paid from the planet. | - | later |
| P-28 | Terraforming (#85) | A biome for each planet (barren, temperate, volcanic, ice, gas moon) and terraforming in tiers 0 to 3, with a one-time specialisation at tier 2 (agri-dome, forge world, energy array, fortress world) that costs credits and shipped-in goods and takes a build timer. Needs a decision. | - | later |
| P-29 | Infiltration (#316) | Agents sent to an enemy planet raise its unrest (from planet independence) until it revolts and goes over to their side, while the owner fights back by finding agents or keeping the planet calm. It should share an agent system with spies. | - | later |

## Combat

Phase 5 builds fights, sector defences, salvage and the ways a ship ends. Everything that costs a turn or credits runs in
one transaction with the rows it touches locked.

### Fights

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| C-01 | Ship against ship | Costs 1 turn. It is refused at a safe starbase, against a teammate, a landed ship or a protected ship, in no-PvP rounds, and when an NPC would hit its own faction. In Concord Space only outlaws and pirates may be attacked, and police may attack Wanted ships. | 5 | to do |
| C-02 | Escape | By default a fixed check, not a roll: the defender escapes if its engines times class speed beat the attacker's, or its cloak beats the attacker's sensors. | 5 | to do |
| C-03 | Damage | Attack = beam damage (round(100 x 1.5^level)) + torpedoes (at most 10 used, 10 each) + fighters. Each side commits at most 100 fighters and the larger side deals twice the difference. The defender's shields subtract round(100 x 1.5^level), and the result is multiplied by combat skill and the class damage multiplier. How the fighter losses are split is not written down yet (see [Open questions](#open-questions)). | 5 | to do |
| C-04 | Destruction | The defender is destroyed when the damage exceeds its armour capacity or its remaining armour points, otherwise the damage comes off armour. Energy plays no part. | 5 | to do |
| C-05 | Counter-fire | The attacker takes 50% of the defender's beam damage minus its own shields, divided by the attacker's class defence. | 5 | to do |
| C-06 | On a kill | The killer takes 10% of the victim's score in credits, every open bounty (paragons x1.25), the victim's contraband and Infamy in Pirate Havens, and earns 3 skill points. Alignment changes, news, attack logs, damage totals and mission counters update too. | 5 | to do |
| C-07 | Race-safe kills | If someone else destroys the target first, the attack is refused with a "target gone" reason. | 5 | to do |
| C-08 | Attack logs | Attacks made and received are logged and listed, and the combat page shows targets and (from the last scan) a planet's fighters, with "???" where no scan found them. | 5 | to do |
| C-09 | Combat rating | sqrt(offence x defence) with the class multipliers, used by NPCs to pick targets and by attack previews. | 5 | to do |
| C-10 | Chance in combat | Off by default. When on, four separately switched rolls replace fixed results: to hit (85% + 5% per beam level of the shooter - 5% per engine level of the target, between 10% and 95%, a hit doing 90 to 110% damage), component damage (30% for a damaging hit, 1 to 2 levels off beams, shields, armour, engines, cloak or sensors), a 5% lucky return hit doing double damage, and escape (30% + 10% per level of the better of the engine and cloak advantages, between 5% and 95%, with a 20% chance that a ship that escapes loses a level of engines, shields or armour). It has about 20 settings. | 5 | decide |
| C-11 | Replayable fights | With chance on, every number comes from one seedable integer generator that gives the same results on every PHP version. The fight report and API say when a roll mattered, each fight stores its seed with its attack log, and an admin Replays page plays it again roll for roll and shows whether it matches. | 5 | decide |
| C-12 | Ship against planet | Costs 5 turns, with up to 20 torpedoes and 200 fighters committed. The attack is repelled when the planet has at least as many fighters (the ship loses its fighters, the planet 30% of its own, and the ship takes 100 damage, or 500 with a base, less shields). Otherwise the ship's damage (beams + torpedoes + twice the extra fighters, times multipliers) is compared with 10,000 (for a base) plus planet torpedoes x 10: if higher, the base is knocked out or a baseless planet is captured (3 skill points, sharing ends); if not, the ship takes 200 damage (1,000 with a base) less shields. | 5 | to do |
| C-13 | Planet protection | A protected owner's 3 oldest planets cannot be attacked. A faction capital is shielded while its relays stand. The attacker does not need to scan first. | 5 | to do |
| C-14 | Orbital strike | An admin switch. For 1 turn a ship launches fighters at a planet: the planet's beams shoot down 100 of them (500 with a base), each costing the planet 1 energy, and the rest destroy planet fighters one for one. It never captures the planet or harms the ship. | 5 | to do |
| C-15 | Planet torpedoes | Planet torpedoes are never used up and cannot be moved. | 5 | to do |

### Sector defences

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| C-16 | Deploy and retrieve | A ship deploys fighters from its stock and mines from its torpedoes, at no turn cost and no quantity limit, as one stack per owner and type in a sector. Not at safe starbases, outlaws cannot deploy in Concord Space, and deploying ends newbie protection. Retrieving mines returns them as torpedoes. | 5 | to do |
| C-17 | Who defences hit | Never their owner, teammates or protected ships, and never at safe starbases. In Concord Space they hit only outlaws and pirates, and only if the owner is law-abiding. They hit no players in no-PvP rounds, and rogue (Ironman) defences hit everyone. There is no toll mode: defences always attack. | 5 | to do |
| C-18 | Mines | Only ships with hull level 8 or more can trigger them. The chance of a hit is min(80%, 20% x the mines in the sector), and a hit detonates 1 to 3 mines at 500 damage each straight to armour. | 5 | to do |
| C-19 | Sector fighters | Damage is twice the hostile fighters minus the ship's shield strength, applied to armour. The fighters are not used up. | 5 | to do |
| C-20 | Defence against defence | When a stack is deployed, each of the owner's stacks fights each enemy stack, and each side loses 50% of the other's quantity. | 5 | to do |
| C-21 | Fighter decay | Deployed fighters lose 1% every 6 minutes. Mines do not decay. | 5 | to do |
| C-22 | Defence view | A page lists the sector's defences with owners and lets the owner retrieve them. | 5 | to do |

### Salvage and losing a ship

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| C-23 | Wrecks | A destroyed ship can leave a wreck in Wreck Fields and Ironman rounds (see R-37 and R-39), claimed for 1 turn as far as free holds allow. | 5 | to do |
| C-24 | Dump cargo | Throws out whole amounts of ore, organics, goods, energy or colonists (at least one above 0, none more than the hold has), for 1 turn, refused in Concord Space. What is dumped becomes one debris field in the sector's salvage that any ship can scoop for 1 turn, lasting like a wreck and renewed by later dumps. Nobody has a first claim on it: anyone in the sector may scoop it at once. Dumping colonists costs 10 alignment. | 5 | to do |
| C-25 | Lifeboat rebuild | A destroyed ship with a lifeboat is rebuilt at the next sign-in: levels 0, armour 100, energy 1,000, fighters 100, cargo emptied, back in sector 1, devices lost except shielded holds, credits, skills, class, planets and bank kept, damage cleared. It gets a 24-hour respawn shield, at most once every 7 days. | 5 | to do |
| C-26 | Free rebuild for small ships | With no lifeboat, a ship whose ten component levels average 8 or less is rebuilt as the same ship with every level kept, damage repaired and the same basic load as after a lifeboat, but cargo and devices lost and no respawn shield. Once per ship per 7 days, a lifeboat always comes first, and it is off in Sudden Death and Ironman rounds. | 5 | to do |
| C-27 | Start over after losing the ship | With no lifeboat and no free rebuild due, the captain lands on a start-over page (and the API) to choose a new name (3 to 50 characters, unused, the old name counts as taken) and a class. The new captain starts like a fresh sign-up and nothing else carries over (no team, messages, contacts, missions, map, damage totals, badges, bank or alignment). Until then only that page, logout, news, rankings and help open. | 5 | to do |
| C-28 | The old ship after a start-over | It stays in the rankings as destroyed with its frozen score. Its email becomes an unusable placeholder, its password is blanked, its API tokens go, its planets break away, its defences and trade routes are removed, its bounties are cancelled (player bounties refund their placer) and its bank account is emptied. The free-rebuild, respawn-shield and self-destruct clocks carry over, and a ban follows the account through any number of restarts. | 5 | to do |
| C-29 | Self-destruct | A captain scuttles the ship by typing its name to confirm (the captain's name when the ship has none) and starts over on the same account as a brand-new ship of the same class: credits, turns, levels, cargo, devices and skills reset, bank and loan are cleared, alignment, Wanted and infamy start again, bounties are cancelled with refunds, planets break away, defences and routes are deleted and one news line runs. Team, messages, contacts, mission progress, explored map, badges, damage totals and Hall of Fame records stay, and the scuttle counts as the free rebuild used. It is refused within 24 hours of a fight, within 7 days of the last one, in Sudden Death and Ironman rounds, for NPCs and for a destroyed ship; through the API a GET asks for the confirmation and a POST carries it out. | 5 | to do |
| C-30 | Fallen commander | In Sudden Death and Ironman rounds, an eliminated player sees only a fallen-commander page. | 8 | to do |

### Planned in bnt-enhanced: combat

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| C-31 | Ship capture (#141) | Capturing a beaten ship instead of destroying it (for example when it is worth under 170% of yours), with a boarding roll. What the captor gets depends on the several-ships issue (S-71). | - | later |
| C-32 | Sector missiles (#143) | A buyable missile (for example 1 million each, up to 5 per ship) fired at a ship or planet in the sector, doing 11,000 damage to shields and 9,000 to everything else, not in Concord Space or at starbases. | - | later |
| C-33 | Nova bombs (#144) | A very expensive gamble weapon (for example 1 billion, needs a large ship) that works only 5% of the time and blows up on its user 40% of the time, leaving a hit target with 95% of its levels. | - | later |
| C-34 | Cargo raids (#284) | An attacker stops a ship and demands part of its cargo, and the target pays, fights or flees. It counts as an attack for alignment, Wanted and bounties, is barred in Concord Space and against protected ships, and NPC raiders can use it. | - | later |

## Law

Phase 6 builds alignment, Wanted, police, bounties, contraband and protection. Concord is my name for the neutral
authority that guards the protected hub (see [Names](#names)).

### Alignment and protected space

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| L-01 | Alignment scale | A captain's alignment runs from -10,000 to +10,000 and every change is logged. Others see only the tier, by name colour: paragon (1,000 or more), lawful (100 to 999), neutral (-99 to 99), outlaw (-999 to -100), pirate (-1,000 or less). | 6 | to do |
| L-02 | Alignment changes | Attacking a law-abiding ship costs 100 and destroying it 250 more (300 for an NPC guard, police or free captain), while attacking an outlaw gains 50 and destroying one 150 (100 for a raider). Capturing a law-abiding owner's planet costs 150 and an outlaw's gains 50, and when your defences kill a law-abiding ship your alignment goes down in the same two steps as for an attack and a kill. A hostile act in Concord Space by an outlaw costs 500 and makes the captain Wanted, and port trading earns +1 per 10,000 credits (at most +20 a day). | 6 | to do |
| L-03 | Bullying | When a victim's score is under a quarter of the attacker's, the alignment losses double and a kill runs a "bully in the lanes" news story. | 6 | to do |
| L-04 | Drift | Alignment drifts 1% toward 0 each day (NPCs exempt). | 6 | to do |
| L-05 | Concord Space rules | Only outlaws and pirates can be attacked there, outlaws cannot deploy defences, and with alignment rules off it protects no one. | 6 | to do |
| L-06 | Wanted | A captain is Wanted for 7 days after the last offence (pirates always are). A news story runs when it starts and the board shows the last sector seen within 48 hours. Retired NPCs (planet holders, hive mind, faction command) are never Wanted, carry no Concord bounty and cannot have a player bounty placed on them. | 6 | to do |
| L-07 | Fines | Paid at a starbase (pirates cannot pay): the higher of 10,000 or 100 x the points below 0. Paying restores alignment to -99 and clears Wanted. Concord Amnesty halves fines. | 6 | to do |
| L-08 | Police dispatch | One police unit per 500 points of negative alignment (1 to 5), nearest first, assigned every 2 minutes. Temporary units are spawned for human offenders (at most 20) and stand down after 48 hours without contact. | 6 | to do |
| L-09 | Towing | Every 2 minutes Concord tows ships in sector 1 out to a random neighbour and sends a message saying which rule applied (not in Citadel Control rounds). | 6 | to do |
| L-10 | Towing by hull | A ship whose hull is above level 5 is towed. | 6 | to do |
| L-11 | Towing by score | A ship whose score is above a limit is also towed (0 = off), so a rich captain with a small hull can be towed. NPCs are treated like players. | 6 | to do |
| L-12 | Docked ships wait | A ship with the starbase's port page open (docked until it leaves the port, moves, lands or logs out) is skipped for up to 15 minutes from the first dock, then towed anyway. API calls that use the starbase count as docking. | 6 | to do |

### Bounties

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| L-13 | Concord bounty | Placed automatically on Wanted ships: 1,000 per 100 points below 0, at least 1,000, changing with alignment and removed when Wanted ends. | 6 | to do |
| L-14 | Player bounties | Paid from the bank, at least 10,000, not on yourself. Anonymous for a 10% fee. They expire after 30 days with 50% refunded. The target is messaged (an anonymous bounty gives the amount and never the placer). | 6 | to do |
| L-15 | Claiming bounties | Law-abiding killers claim every open bounty (paragons x1.25). Outlaws can claim only the Pirate Havens bounty. Never on a teammate. The first claim earns a badge. | 6 | to do |
| L-16 | Bounty board | The top 50, with Concord and player shares, who placed them (anonymous hidden) and expiry. | 6 | to do |
| L-17 | Cancelled bounties | A bounty on a ship that self-destructs or starts over is closed without a payout, and a player bounty refunds its placer as an expiry would. | 6 | to do |

### Newbie protection

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| L-18 | Who is protected | New human ships, including a captain who starts over. NPCs never. | 6 | to do |
| L-19 | When it ends | At the first of 14 active days or a score of the higher of 10,000 or 25% of the median score of active unprotected players, followed by 12 hours of grace during which the ship can be attacked, with a warning and a news item. It ends at once on opting out, attacking or deploying defences (after a confirmation). | 6 | to do |
| L-20 | What it covers | The ship and its 3 oldest planets. A protected ship is turned back from sectors with hostile defences. | 6 | to do |
| L-21 | Respawn shield | 24 hours after a lifeboat rebuild, at most once every 7 days. | 6 | to do |
| L-22 | Anti-abuse | A 50,000-a-day transfer cap between protected and unprotected accounts and at most 2 protected players per team (and at most 3 planets, see P-22). Protected players are also kept out of rumours, plagues and storms, but not pirate raids. | 6 | to do |
| L-23 | Protection page and opt-out | An admin page lists protected and shielded players with their sign-up address (see L-28) and can grant or end protection, and a player can opt out for good after a confirmation. | 6 | to do |

### Contraband and customs

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| L-24 | Contraband good | In Smuggling rounds a fifth good (relics) trades at black markets for about 1,000 credits a unit, at most 50 per ship, with market stock up to 200. Trading contraband costs 200 alignment. | 6 | to do |
| L-25 | Scans | A ship can be scanned on arrival: a starbase finds contraband 90% of the time, Concord Space 60%, a police ship 50%, minus 3% per cloak level and never below 10%. | 6 | to do |
| L-26 | Customs stop | A stopped captain may submit (pay a fine), bribe (25% of credits, at least 5,000, alignment -250) or flee (40% + 3% per engine level, between 10% and 90%, and failing doubles the fine and costs 500 alignment). | 6 | to do |
| L-27 | Seized-evidence drop-off | Handing contraband in at a starbase pays 500 credits and +5 alignment per unit. | 6 | to do |
| L-28 | Multi-account flags | The admin protection page flags possible multi-accounts by a shared sign-up address or device id. It only flags and never acts. It needs both values stored at sign-up, which has privacy consequences. | 6 | decide |

## NPCs, events and news

Phase 7 builds the living galaxy: NPC factions, the optional language-model driver, galactic events, rumours and the news
writer. The core's computer-player framework (`ComputerStrategy`, `ComputerHost`, the scheduler task and the model driver,
[CORE_SPEC.md](CORE_SPEC.md#computer-players)) supplies the shell, and Traders writes its own strategy and host for it.

### NPC factions

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| N-01 | NPC ships | NPCs are ordinary ships that cannot sign in and act only through the same game services as players. They are left out of the rankings. Core: computer players are accounts the game plays itself. | 7 | to do |
| N-02 | Factions | Five: Concord Patrol (police, strongly lawful, home in Concord Space), the Merchant Guild (traders, home in open space), Raiders (hostile, strongly outlaw, home in the conflict zone), Free Captains (neutral traders and opportunists, home in the free-port zone) and the Galactic Courier (the press, docked at sector 1 and impossible to attack). Each non-press faction has a loadout: component levels, fighters, torpedoes, credits and ship class, and the traders have trading skill. | 7 | to do |
| N-03 | Population | Each faction's count per 1,000 sectors (police 4, guild 10, raiders 3, free captains 4, courier 1) times the population percentage (25 to 400) times sectors/1,000, at least 1. | 7 | to do |
| N-04 | Respawn | An NPC destroyed is reset to its faction loadout 2 hours later, with damage cleared and its memory kept. | 7 | to do |
| N-05 | NPC advantages | A turn multiplier (1.0 by default), free repair and restock in its home zone, trading skills, and credits above 20 times the loadout's taxed away. | 7 | to do |
| N-06 | Relations | Police hunt raiders and Wanted ships, raiders are hostile to everyone but raiders, and the guild and free captains are neutral. An attack on the same faction is refused. | 7 | to do |
| N-07 | Scripted behaviour | Up to 3 actions per NPC per tick. Traders flee stronger threats to Concord Space, and plan the best port pair within 5 jumps then buy and sell. Free captains trade and also attack lone, weak outlaws. | 7 | to do |
| N-08 | Raider behaviour | Retreat home below 40% hull, attack ships rated below half their own strength (never at a starbase) then wait 180 minutes, smuggle between markets, lay mines on the busiest player lanes, and stalk or patrol. | 7 | to do |
| N-09 | Police behaviour | Chase Wanted ships to their last known sector, search nearby, and patrol the edges of Concord Space. Police dispatch is L-08. | 7 | to do |
| N-10 | Settling planets | Guild and free-captain traders now and then settle an unowned planet they come across, never in Concord Space, at a starbase or in sector 1 (police never): 10% chance each time they act in such a sector, 5 turns, then a 12-hour rest. The planet goes to the faction's holder (made on the spot if missing), starts with a quarter of a starting planet's colonists, fighters, torpedoes and credits and no base, and the news gets a "planet settled" report naming only the holder and the planet. The master switch for NPC planet claims (P-02) governs this too. | 7 | to do |
| N-11 | Raids on players' planets | Off by default. When on, raiders outside Raider Swarm rounds hunt planets with fewer fighters than they carry through the normal planet attack, and the planet passes to the raiders' holder. | 7 | to do |
| N-12 | Faction planet cap | A faction (its holder plus its NPCs) may hold at most 15% of all planets (0 to 50), and both settling and raids stop there. | 7 | to do |
| N-13 | Scripted ticks | NPCs act every 2 minutes, at most 25 NPCs and 200 ms per run. NPC population (respawn, credit cap, spawning, health alerts) runs every 10 minutes. | 7 | to do |
| N-14 | Spawning by hand | An admin spawns 1 to 10 NPCs of a faction, scripted or model-driven, and can give each a persona (temperament, speech style, up to 6 goals), a controller and a model with 3 fallback models. | 7 | to do |

### The language-model driver

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| N-15 | Optional driver | Off by default. The game server never calls a model: a separate worker plays only through the public API with each NPC's own token. The core's driver (`ComputerLlm`, `LlmTools`, `LlmText`) already has the family-neutral parts, so Traders writes its strategy and host, not a second driver. | 7 | to do |
| N-16 | Budgets and pacing | On/off and a model id, a daily budget per NPC (1 dollar), an overall daily budget (10 dollars), a budget per wake (0.25), a wake every 10 minutes at 10 or more turns and at most 8 steps per wake. The provider key is write-only. The core driver already limits calls per session, player and day. | 7 | to do |
| N-17 | Fallback to scripted | An NPC falls back to the scripted brain when the model is off, the worker has been silent for 15 minutes, 3 calls in a row failed or a budget is spent. | 7 | to do |
| N-18 | The tool list | Fourteen tools: go to, scan, find trade, trade, buy a rumour, attack a ship, deploy defences, land, leave, transfer to or from a planet, buy an upgrade, send a message, update its notebook and end turn. There is no tool for money transfers, the bank or teams, and none yet for scans, planet markets or the lottery. The core checks every tool call against the game's own action list. | 7 | to do |
| N-19 | Injection defences | Player text is wrapped and length-limited, the persona is restated every wake and messages that repeat the prompts are blocked. An NPC's messages are limited to 280 characters, 5 an hour, only to ships in sight or that wrote within 24 hours, with a profanity filter. The core already cleans player text before the model sees it. | 7 | to do |
| N-20 | Tokens and audit | NPC tokens last 30 days and renew themselves, only hashes are stored, and they work only with the worker key or from allowed addresses. A replayable action log is kept 30 days. | 7 | to do |
| N-21 | Model alerts | A stale worker, an error rate over 20%, 80% of the budget spent, a same-faction attack or a rejected token raises an alert on the admin NPC page (and can be emailed). | 7 | to do |
| N-22 | NPC admin pages | An NPC list with actions and model decisions, a controls page (kill switch, framework on or off, budgets, wake interval, worker address, key, issue tokens now, acknowledge alerts), wake now, and replay a wake. | 7 | to do |
| N-23 | Computer players as ordinary captains (#72) | bnt-enhanced's planned computer players would play the whole game as unlabelled competitors with a personality and difficulty, a human-like daily rhythm and an admin page, alongside the faction NPCs, and they may use optional model-driven chat and decisions within spend budgets. The core's computer-player framework (CORE_SPEC.md#computer-players) is this feature for every family. | - | later |

### News and the Courier

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| N-24 | Public news | The core supplies the news feed, and Traders adds its own entries: combat, milestones (trade, player, team), events (including announcements, rounds, lottery winners and planets settled by NPCs) and Concord items (Wanted, bullying, protection). | 7 | to do |
| N-25 | Daily newspaper page | One page is one day's paper, with a masthead (count of happenings and the edition), a strip for the round and day with a tally by kind, a lead story and columns for the front page, obituaries (every destroyed ship), honours (milestones) and a Concord bulletin. Repeats collapse into one line with the details beneath, and previous and newer skip empty days. | 7 | to do |
| N-26 | News filters | By kind: from the Courier, wire reports, combat, milestones, events and Concord. The front page shows the latest three Courier headlines. | 7 | to do |
| N-27 | Combat news | Every 15 minutes the game writes combat news (kills and captures) and keeps 100 articles. | 7 | to do |
| N-28 | Courier journalist | An optional model journalist picks stories by score (kills, captures, bounties, Wanted, top-10 ranks), writes at most 6 a day plus a daily digest, and fills prose into slots the server checks (falling back to a template). An admin review mode holds stories for approval. | 7 | to do |
| N-29 | Courier interviews | The journalist interviews captains scoring 50 or more (quotes up to 25 words, players can opt out) and NPCs in the same story. An NPC answers at once from a pool of answers per NPC kind and side of the story, or from its own short model answer (waiting 15 seconds, else the written answer is used), marked "(NPC)" and always after the player's. Questions come from pools of seven per event kind and role. | 7 | to do |
| N-30 | Story candidates | A task every 30 minutes gathers story candidates. The news review queue in the admin approves, edits, rejects or retracts a story with a reason. | 7 | to do |
| N-31 | Courier notices | The Courier sends system notices (tows, protection, interviews, alerts and admin replies) as messages. | 7 | to do |
| N-32 | Announcements | Admin banners with a severity (notice or important), a lifetime (1, 2, 6 or 12 hours, or 1, 3 or 7 days, or until ended), up to 500 characters, optionally posted to the news and served by the API. The core has announcements of 1 to 500 characters with an expiry. | 7 | done (core) |

### Rumours

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| N-33 | Buying a rumour | Off by default. Tavern talk costs 1 turn and 1,000 credits and names a region of about 10 sectors. An informant costs 1 turn and 10,000 credits, names the exact sector and is 15 points more likely to be true. Half price in the conflict zone, 3 a day per port per ship. | 7 | to do |
| N-34 | Truth of a rumour | 60% true, 25% stale and 15% false (starbases 75% true, conflict zone 45% true). The truth is revealed when the rumour expires after 6 to 24 hours. | 7 | to do |
| N-35 | Rumour topics | Fat cargo, a soft target, a price spike, a Wanted sighting, a raider nest and a rich unclaimed world. Never about protected players or retired NPCs. | 7 | to do |
| N-36 | Rumour seeds and approval | A task every 60 minutes refreshes the seeds, an admin switch turns on approval so the admin approves or retires lines one at a time or in bulk, and players have a rumour log. | 7 | to do |

### Galactic events

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| N-37 | Event schedule | An admin switch. Every hour there is a 25% chance of a local event and a 4% chance of a galaxy-wide event that lasts 12 to 48 hours. The admin can start any event by hand or end one. Owners get a message. Plagues and storms never hit protected players. The shared `events` feature is round-wide only, so local events need Traders' own code or its `hook: true` events. | 7 | to do |
| N-38 | Space plague | Weight 3. Kills 10 to 25% of the colonists of a planet with 10,000 or more. | 7 | to do |
| N-39 | Plasma storm | Weight 3. Drains 25 to 60% of a planet's energy. | 7 | to do |
| N-40 | Meteor swarm | Weight 2. Destroys 20 to 50% of the fighters and mines in a sector. | 7 | to do |
| N-41 | Colonist boom | Weight 2. Adds 5 to 15% colonists. | 7 | to do |
| N-42 | Port windfall | Weight 2. Refills a port's own product to its limit. | 7 | to do |
| N-43 | Pirate raid | Weight 2. Hits a random planet holding at least a billion credits and takes 1 to 20% of them (half with a base). It ignores newbie protection and NPC ownership. The repel chance is (fighters + 2 x torpedoes) / 10,000 percent, at most 75%; a repelled raid takes nothing and costs the planet 1 to 10% of its fighters. The owner is messaged either way. | 7 | to do |
| N-44 | Trade Boom | Galaxy-wide. Ports pay 20% more, so trading bonuses multiply by 1.2. | 7 | to do |
| N-45 | Turn Surge | Galaxy-wide. Turns accrue 1.5 times faster. | 7 | to do |
| N-46 | Harvest Season | Galaxy-wide. Planet production is 1.5 times. | 7 | to do |
| N-47 | Concord Amnesty | Galaxy-wide. Fines are halved. | 7 | to do |
| N-48 | Event banners | An active event shows as a banner, and the events page lists them. | 7 | to do |
| N-49 | More galaxy events (#172) | Galaxy-wide additions (a tech expo, a supply shortage, a solar flare, a mercenary guild sale, hyper-lane stabilisation) and one-place ones (an ancient derelict, an ion nebula, a mineral vein, a port embargo or strike, a wormhole anomaly, a nanite outbreak), started and ended from the admin. Needs a decision. | - | later |

## Rankings, messages and the social game

These features sit beside the build phases: rankings and messages are needed from phase 3, and the rest arrive with the
news and milestones of phase 7. Where the core already has the plumbing, the row says so.

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| T-01 | Player rankings | The top 100 captains, sortable by score, damage, turns used, last login, alignment, team or efficiency (score divided by turns used, counted from 150 turns). "Online" means active in the last 5 minutes and NPCs are hidden. The core's rankings page takes the family's columns. | 3 | to do |
| T-02 | Destroyed ships in the rankings | A destroyed ship stays listed with a "destroyed" tag and the score it had, until its captain starts over. The captain's own rank and the player count include it, its frozen score counts toward team totals, and the round's win check ignores it. Destroyed NPCs are left out. | 5 | to do |
| T-03 | Damage ranking | A second ranking for fighters rather than traders, built on four round totals every ship keeps: ships destroyed, enemy fighters destroyed in ship fights (the attacked ship is credited for the fighters it destroys too), planet fighters destroyed (planet attacks and bombing runs) and planets captured. The damage score is 100 per ship, 1 per fighter, 1 per planet fighter and 50 per planet taken by default, credited to whoever's ship, planet or sector defences did it (NPCs included), and nothing counts for a ship that destroys itself or for rogue defences. A new universe clears the totals, self-destruct and the Ironman restart keep them, a switch hides the tab, and the totals also come back in a damage object on the API's status, rankings and profile reads. | 5 | to do |
| T-04 | Captain profiles | A profile shows team, alignment tier, statistics (damage score and its four totals), milestones, badges, online status and Add contact and Block buttons. | 3 | to do |
| T-05 | Search | One search box for captains by name, planets (yours, your team's shared ones, those in your sector and those you have scanned), sectors (by number or name, only what the map shows; uncharted sectors only by number under Blind Navigation) and your own messages (by subject or the other captain's name). At least 2 characters (one digit finds a sector), 10 results of each kind, wildcards escaped. Web only. | 3 | to do |
| T-06 | Private messages | Conversations with replies, a subject up to 100 characters and a body up to 5,000, an unread count, per-side deletion and an hourly limit (30 in bnt-enhanced, 20 by default in the core). The core has all of this and game notices. Whether Traders keeps bnt-enhanced's profanity filter on messages is a detail for phase 3. | 3 | done (core) |
| T-07 | Delete many messages | A checkbox per message, a select-all and a "delete selected" button that asks to confirm the number first (it works without JavaScript, minus the prompt and select-all). | 3 | to do |
| T-08 | Contacts and block list | A contacts page saves captains so the compose box can offer them (up to 100), and a block list (up to 200). A message from a blocked captain is not delivered (not in any inbox, not counted as unread, the sender is told nothing and sees it in their Sent folder). Game messages are never blocked. Blocking removes the contact and you cannot add or block yourself. Open after a round ends. The core has no contacts or blocks. | 3 | to do |
| T-09 | Alerts as messages | The Courier messages a captain when their ship is attacked (also when it escaped, and a destroyed ship gets its own message), when their planet is attacked, bombed, captured or scanned, when a bounty is placed on them and when a ship buys at their planet market. Each names who did it as the attack logs do. NPCs are never messaged, nor anyone about what they did to themselves, and mines, fighters and Concord's own bounties send nothing. | 7 | to do |
| T-10 | Bundling alerts | While the earlier message of that kind is unread and under 60 minutes old (setting, 0 = off), it is rewritten ("Your ship was attacked 3 times in the last hour, by Xavier and Yolanda.", per planet for planet messages), under a lock so two events never send two messages. The count and names are read back from the message text. Each kind has its own switch. | 7 | to do |
| T-11 | Alert emails | A captain can tick "email me alerts while I'm away" (off by default, offered only while the mail driver is on). After 15 minutes without a page load, a task every 2 minutes sends one plain-text email listing the unread alerts, at most one per 60 minutes, each alert once, and banned accounts and captains with no address get none. The core sends no email today, so this depends on a mail driver (see [Open questions](#open-questions)). | 7 | decide |
| T-12 | Contact the admin | A form (category bug, report a player, question or other; subject up to 100, message up to 2,000) and an admin inbox with unread first, Done and All filters, reply (sent to the player as a Courier message and kept with the request) and mark done or reopen. Five requests per 24 hours (0 closes the page); each request may also be emailed to the admin. | 3 | to do |
| T-13 | Goal missions | Six lines of three tiers each, with a progress bar and a Claim button that pays credits once. Only the first unclaimed tier of a line is open, and progress is a running total, so a captain already past the next goal claims it at once. Lines: trader (port trades of at least 1,000 credits), merchant (credits traded), explorer (sectors visited), builder (bases built), bounty hunter (bounties collected) and warrior (ships destroyed), with goals that rise several times over from one tier to the next. First-tier rewards run from 20,000 to 250,000, with tiers 2 and 3 paying 3 and 10 times that. | 7 | to do |
| T-14 | Mission rules | Missions belong to the round, so a universe reset clears counters and claims (paid credits stay). NPCs never count or claim. A reward is paid once (keyed by ship, mission and tier) in one transaction with the ship locked. Switching missions off hides the page and refuses claims, while progress keeps counting. | 7 | to do |
| T-15 | Missions admin | Switch each mission off, set the goal and reward of each tier (whole numbers, goals rising from 1), rename it (40 characters) and describe it (300), reset to the defaults and set the trader minimum. Lowering a goal lets players claim that tier at once, and raising it never takes back a claimed tier. Every change is logged. | 7 | to do |
| T-16 | Tiered badges | For show only (no credits or skill points), on the profile (your own case shows unearned badges dimmed with what they ask for; another captain's shows only earned ones with tier and date). Five tiered badges follow the milestone levels: trader (credits traded), commander (score), colonist (planets owned), warrior (ships destroyed) and veteran (turns used). A switch hides them while they keep being earned. | 7 | to do |
| T-17 | One-time badges | Explorer (100 different sectors), bounty hunter (the first bounty collected), raid survivor (a raider attacked your ship and it survived), lottery winner and team founder, saved the moment they happen. | 7 | to do |
| T-18 | Badge rules | NPCs never earn badges, a universe reset keeps them, a destroyed ship keeps its own and a captain who starts over begins with none. The first use after an update turns levels already reached, and one-time events the records still show, into badges with their real dates. One picture per badge, with a plain lettered circle as the fallback. | 7 | to do |
| T-19 | Galaxy lottery | A lottery page (players only, never NPCs) with two draws and a pot each: a weekly one every Monday at 00:00 server time and a mega draw on the 1st of each month. Off in Sudden Death and Ironman rounds and when the admin turns it off. | 7 | to do |
| T-20 | Lottery tickets | A weekly ticket costs 1% of the captain's score, at least 1,000 credits; a mega ticket costs 5 times that. At most 10 weekly and 5 mega tickets per captain per draw, and a ticket is for one draw only. Buying checks credits, limits and switches in one transaction with the ship locked. | 7 | to do |
| T-21 | Lottery pot and draw | 75% of each ticket price goes into the pot and the rest leaves the economy. A draw has a chance of no winner (25% weekly, 50% mega, players are not told) and the pot then rolls over, as it does when nobody bought a ticket. Otherwise one sold ticket is picked with equal chances and its captain is paid the whole pot. A task every 10 minutes settles each draw once and makes up a missed run with a single draw. A universe reset starts the lottery over. | 7 | to do |
| T-22 | Lottery news | Each win is a news item (and a mega rollover a line) and earns the lottery-winner badge. | 7 | to do |
| T-23 | Lifetime milestones | A task every 30 minutes records milestones in the news: trade volume (1 million to 1 billion), score (2,500 to 100,000), planets (1 to 25), kills (1 to 100), turns used (1,000 to 100,000) and team milestones (members, score, planets, trade, kills). The admin can change the levels, and each level earns a badge tier. | 7 | to do |
| T-24 | Hall of Fame | Kept across resets. See R-07. | 8 | done (core) |
| T-25 | Starter flight (#262) | A short first-session checklist on the main page (scan, leave sector 1, dock, trade, buy a first upgrade, plot a course) paying small one-time rewards and a bonus for finishing, which hides itself once done. | - | later |
| T-26 | Team diplomacy (#315) | Non-aggression pacts and alliances between teams, shown on both team pages, with a public, costly break (a news line and a cooldown). | - | later |
| T-27 | Vassals (#321) | A weaker player becomes a stronger player's vassal, paying a share of income for protection, and either side can end it. It needs team diplomacy first. | - | later |

## Rounds, modes, layouts and modifiers

Phase 8 builds the game modes, the other map layouts and the modifiers as small classes with config, each registered
like a module ([TRADERS_PLAN.md](TRADERS_PLAN.md#architecture)). The `frontier` ruleset (phase 9) is not a bnt-enhanced
feature and has no rows here.

### Rounds

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| R-01 | Round lifecycle | One round at a time, started by the admin (or automatically after a pause), with a name, a length in days, an end by time, by an admin or from play with a declared winner, results, a Hall of Fame and news. The core does all of it. | 8 | done (core) |
| R-02 | Round record | A round stores its mode, variant, layout, modifiers, settings, start and end and a state (running, countdown or ended). The core stores modifiers, goal and season in the round's settings, and Traders keeps mode state in `tr_modes`. | 8 | to do |
| R-03 | Round settings | The admin sets them before the round starts and they override the server config for the whole round: length in hours (720, between 1 and 8,760), start turns (150), start credits (3,000), max turns (2,500), turns per tick (2 per 2 minutes, 0 to 1,000) and a production multiplier for planets and port regeneration (1.0, 0.1 to 20, with regeneration capped at 1.0). A script can set them from the command line. | 8 | to do |
| R-04 | Winning score | Score is the square root of net worth (100,000 score is 10 billion net worth). A team's score is the sum of its members' and a captain with no team competes alone. NPCs and destroyed ships never count toward a win. | 8 | to do |
| R-05 | Round check | Every minute the game recalculates every captain's score, then runs the mode's win check. | 8 | to do |
| R-06 | Ending a round | A team wins, time runs out, or the admin ends it (the highest team score wins). The winner is stored with a reason code (target, citadel, hives, gate, infamy, bounty, ascension, swarm, planets, overrun, held_out, capital, admin or time), a news item announces it and the Hall of Fame entry records mode, layout, modifiers, reason, winner, members and the final top 10. | 8 | to do |
| R-07 | Hall of Fame | Kept across every reset, with the winner's category and each round's end line. The core provides the Hall of Fame and its pages. | 8 | done (core) |
| R-08 | Round lock | After the round ends, every action is refused (the API answers that the round is closed) while reading pages, login, registration, messages, contacts, blocks, the API's auth calls and admin pages stay open. The core refuses actions in a closed round. | 8 | done (core) |
| R-09 | Scheduler after the round | The scheduler holds every Traders task except the round check, cleanup, metrics pruning, backup, update check and planet independence, and held tasks' clocks reset so nothing catches up later. | 8 | to do |
| R-10 | Round page | The public round page shows mode, countdown, rules, live team standings and the final top 10. The core renders `FamilyGame::roundInfo()`. | 8 | done (core) |
| R-11 | Rule notices | Each active round rule shows on the pages where it applies (main, combat, defences, devices, upgrades, port, planet and trade routes). The round page and the API list them all. | 8 | to do |
| R-12 | Tournament mode (#82) | Players compete in scheduled matches or brackets with fixed rules and a declared winner. It is the one item left on bnt-enhanced's comparison list and needs a design first. The core has tournament seasons. | - | later |
| R-13 | Relaxed mode (#318) | A mode with a slow turn rate and a stretched round, perhaps with softer attacks while a player is offline, for people who play a little each day. | - | later |
| R-14 | Alien races (#162) | Playable races chosen at sign-up, more NPC races, or race-based modes like Asymmetric Factions. Needs a decision on direction. | - | later |

### Game modes

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| R-15 | Mode framework | A mode and a variant are one class with config that sets defaults for the round (length, turns, credits, production, ports), a win check and any per-round state. New modes register without changing the engine. | 8 | to do |
| R-16 | Standard | The highest team score at the end of a 720-hour round wins. | 8 | to do |
| R-17 | Blitz | 48 hours, start and max turns 250, 50,000 credits, 4 turns per tick, production x5. Reaching a target score (100,000) starts a 60-minute countdown shown on every page and in the news, dropping below it cancels the countdown, and holding to the end wins; otherwise the top score at time-out wins. | 8 | to do |
| R-18 | Citadel Control | King of the hill, 336 hours, 24 control hours to win. Sector 1 is not Concord Space and is no safe zone (combat and defences allowed, though planets still cannot be made there), yet it still trades and has no planets or towing. The holder is the captain with the most sector fighters there (mines and rogue fighters do not count) and the holder's team gains the time held (at most 300 seconds per check). An NPC holder blocks everyone and gains nothing. News at 25, 50, 75 and 90%, and a control bar on the main page. | 8 | to do |
| R-19 | Raider Swarm: Extermination | Co-op, 336 hours, no PvP. Five hives (1 to 50) of 20,000 fighters each sit far from sector 1, each with a base and torpedoes of a tenth of its fighters. Every 60 minutes each living hive launches a raider (at most 3 alive per hive) that hunts planets. Capturing a hive kills it for good. Captains win when all hives fall. Raiders win at time-out or if the captains held planets and have held none for 24 hours. Living Galaxy is forced on and raiders x3. | 8 | to do |
| R-20 | Raider Swarm: Last Stand | Co-op, 168 hours, no PvP. A wave every 60 minutes, spawning in the farthest 10% of sectors, wave N has size + N - 1 raiders (at most 60 alive), each with +min(N-1, 10) component levels and fighters at (100 + 20 (N-1))%. Half march on the core (the 5 sectors nearest sector 1 outside Concord Space), the rest hunt planets. Raiders win with 10 raiders in the core at once or when the captains lose their planets; captains win if they hold a planet at time-out. | 8 | to do |
| R-21 | Cold War: Wonder Project | 720 hours with a ceasefire for the first half (no PvP, upgrades cost twice as much). A Stellar Gate on a planet has 10 tiers built one at a time (12 hours per tier, tier N costs N x 10,000 of each commodity plus N x 1,000,000 credits), each announced in the news, and a captor takes over the gate. First to tier 10 wins. | 8 | to do |
| R-22 | Cold War: Ascension | Same ceasefire and price rules. The winner is the team whose members' live ships reach a target sum of all ten component levels (750), with news at 25, 50, 75 and 90%. | 8 | to do |
| R-23 | Pirate Havens: Infamy | 336 hours, production x3, 10% ports. Trading earns no infamy; a player kill earns 100 + score/10, an NPC kill 25, capturing a player planet 75 (other planets 25), knocking out a base 10 and a claimed bounty 1 per 1,000 credits. A bounty is put on every pirate automatically (100 per score point) and anyone, outlaws included, may collect it. A most-wanted board lists them. First to the target (2,500) wins. Living Galaxy and Smuggling are recommended. | 8 | to do |
| R-24 | Pirate Havens: Bounty Target | Same setup, but the win is the total bounty on a team (5,000,000), counting all open bounties except those the team's own members placed. A destroyed captain loses infamy and price, at 1,000 per infamy. | 8 | to do |
| R-25 | Asymmetric Factions | 720 hours. The Empire and the Rebellion are two teams, each led by an NPC and owning a capital (50,000 fighters) and 3 relays (10,000 fighters each). Players join the smaller side and teams are locked. Empire ships get +2 hull, beams, armour and shields and start in sector 1; Rebel ships get +2 engines, cloak and sensors and start at the Rebel capital. A capital cannot be attacked while its side holds a relay. Capture the enemy capital to win, else the higher side score wins at time-out. | 8 | to do |

### Map layouts

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| R-26 | Layout generators | Each layout is a generator class, with the random web (U-04) as the default. Every layout keeps every sector reachable from sector 1 and back, and a generator may fill the core map through the map's class hook. | 8 | to do |
| R-27 | Concentric Rings | Sector 1 is a hub port. Inner, middle and outer rings by sector number (shares 10, 30 and 60%), each a loop with extra links inside it plus spokes inward. The port share is 70, 57 and 35% by ring and the restock factor 1.5, 1.0 and 0.5. Sector 1 has 6 to 8 links to the inner ring, extra links are 1 to 2 inner, 0 to 1 middle and none on the rim, and a spoke comes every 4 (middle) or 5 (rim) sectors. | 8 | to do |
| R-28 | Hub port | Sells all four commodities, buys none and is always full. It exists only on Concentric Rings. | 8 | to do |
| R-29 | The Gauntlet | One corridor from 1 to N, not looped (about 2.1 links per sector), with 10 to 15% of sectors given a bypass or a dead-end spur (half are spurs). Lane editors are not sold and cannot be used. | 8 | to do |
| R-30 | Dead-End Tycoon | Clusters of 10 to 15 consecutive sector numbers with a two-way web inside (1 to 2 inner links), joined only by one-way exits (1 to 2 per cluster) and 1 to 2 two-way wormholes across the map. The first exit of each cluster is part of a loop through every cluster, so there are no traps, and an exit avoids the reverse of one already made. Concord Space is sector 1's whole cluster. | 8 | to do |
| R-31 | Port placement override | Pirate Havens' `port_percent` overrides port placement on every layout except Concentric Rings. | 8 | to do |

### Modifiers

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| R-32 | Modifier framework | Modifiers are chosen per round from the start form and fixed for its length, checked as a whole by the family through `RoundHooks::chooseModifiers()`, and each is a class plus config. | 8 | to do |
| R-33 | Living Galaxy | The faction NPCs play this round at a population percentage (100, between 25 and 400), with the model driver off by default. Off means the factions stand down while the Courier stays. It is forced on in Raider Swarm. | 8 | to do |
| R-34 | Smuggling | Opens black markets and contraband (see L-24 to L-27) and the shielded holds (S-31). | 8 | to do |
| R-35 | Scarcity | Each port gets a random quota of units bought plus sold for the round (200,000 to 800,000 by default), times its zone weight (open 1.0, Concord 0.5, free-port 0.75, conflict 1.5). Over-limit trades are refused, restocking is slower (50%), and NPCs and trade routes respect the limits. | 8 | to do |
| R-36 | Fuel-Starved | Each warp jump burns 10 energy and free flight burns it per turn. Without enough energy the ship drifts: 3 times the turns and no energy used. Energy skimmers collect nothing and are not sold, and trade routes and NPCs keep a 20-jump reserve. | 8 | to do |
| R-37 | Wreck Fields | A destroyed ship leaves a wreck holding 35% of its cargo plus 35% of its upgrade and device cost as credits (the captain keeps their own credits). The killer has first claim for 30 minutes, then anyone in the sector can claim it for 1 turn, and wrecks last 48 hours. | 8 | to do |
| R-38 | Sudden Death (cooldown reset) | No lifeboats or evasion drives. A knocked-out player sees only the fallen-commander page (C-30) and after a 24-hour cooldown gets a new ship in sector 1, with skills and bank reset. The lottery (T-19) is off in this mode. | 8 | to do |
| R-39 | Ironman (permadeath) | As Sudden Death, but the player is out until the next reset. Their planets turn derelict (no owner or production, defences kept) and their sector defences go rogue for 24 hours, attacking everyone. Salvage (35%, first claim 30 minutes, 48 hours) includes credits. Route ranking is off, and there is no free rebuild, self-destruct or lottery. | 8 | to do |
| R-40 | Blind Navigation | Off by default. The players chart the galaxy, and it affects player ships only. The galaxy map shows only what you have charted (your own sector, visited sectors and sectors a survey probe revealed); a sector seen only by a long-range scan shows that it exists and how many links leave it, and every other sector is a dim unnamed dot. Links are drawn only out of charted sectors. The long-range scan reaches one jump less (never below 1) and shows no port details for uncharted sectors. The plotter and autopilot use only the warp links the ship knows and answer "no known route" otherwise, a route may end at an unexplored sector but never passes through one, and a link out of your own sector and free-flight jumps by number always work. Survey probes reveal the map. The plot and long-range scan answers say when navigation is blind. | 8 | to do |

## Running a server: accounts, admin, API and platform

Most of this is the RealmForge core and already works for every family, so the rows say `done (core)` and point to where
it is described ([CORE_SPEC.md](CORE_SPEC.md), [API.md](API.md), [INSTALL.md](INSTALL.md), [MODULES.md](MODULES.md)).
Traders only adds the game-specific half: its own pages, admin pages through `FamilyAdminPages`, its editor fields through
`FamilyGame::playerEditor()` and its API actions. Some rows are gaps in the core itself (no mail, no IP bans, no password
change); those need core work and a core issue, not Traders-only work.

### Accounts

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| A-01 | Account sign-up | An email that is valid and unused, a password of at least 8 characters (the core allows 8 to 72) and a captain name that is unused. bnt-enhanced allows names from 3 to 50 characters and the core 3 to 24, so Traders starts with the core's rule. | 3 | done (core) |
| A-02 | Founding a ship | Sign-up also asks for a ship class (default balanced) and starts the ship with the round's starting credits, turns and stock, 10 armour points and every component at level 0, puts it in sector 1 under newbie protection and, in Asymmetric Factions, on a side. The sign-up address and a device id are recorded (see L-28). So far a sign-up is a name and a ship in sector 1 with the starting turns; classes, credits, armour and protection come with phase 3. | 3 | in progress |
| A-03 | Login and sessions | Email and password with bcrypt, sessions with a new id at login, a banned account refused with its reason, no timeout for players and a one-hour admin session. | 3 | done (core) |
| A-58 | Failed-login limits | Wrong passwords are counted over 15 minutes per address (10), per account (5, the email compared ignoring case and spaces) and, for admin login, per address (5). The limits are checked before the password, a good login clears only the account count, and a limit of 0 turns that check off. The sign-in and API token endpoints answer 429 with a Retry-After header. | 3 | to do |
| A-04 | Login with a destroyed ship | A destroyed ship with a lifeboat respawns, a small one is rebuilt free, and otherwise the captain lands on the start-over page (the API answers that the ship is destroyed and says where to start over). Ironman-eliminated players go to the fallen page. | 5 | to do |
| A-05 | Password reset by email | A request answers the same whether or not the address has an account, tokens are stored hashed and last 60 minutes, a new token cancels older ones, and the limits are 3 emails per account per hour and 5 requests per minute per address. A reset revokes every API token and emails a "password changed" notice. The admin can also make a reset link to send by hand. The core has an admin password reset but no mail. | 3 | decide |
| A-06 | Change password | A page (current password plus a new one, six tries a minute, open after a round ends) that also revokes all API tokens. The core has no player password change yet. | 3 | to do |
| A-07 | Forced password change | An admin switch in the player editor revokes all the player's tokens and, until they choose a new password, the game opens only the change-password page and sign-out while the login API answers that a change is required. Finishing a reset clears it. Logged with the number of tokens revoked. | 3 | to do |
| A-08 | Bans by account | A ban needs a reason, ends the player's sessions and tokens and is lifted with a note. The core has bans, timed locks and the admin log. | 3 | done (core) |
| A-09 | Bans by address and length | A ban by address or CIDR range (which also blocks sign-up), alone or with an account, for 1, 3, 7 or 30 days or permanently, with history kept. The core has account bans and timed locks only, no address bans. | 3 | to do |
| A-10 | Bans follow the account | A ban belongs to the account, so one placed from a retired ship lands on the live ship and says which captain got it, lifting it lifts it for the whole account, and an active ban on any earlier ship of the chain still blocks the new one and stops alert emails. | 5 | to do |
| A-11 | API tokens | Named tokens made on a page, shown once, stored only as a hash, with a last-used stamp and revoked one at a time or all together from the token page. A token lasts 90 days for a player and 30 for an NPC, and logging out, a password reset or a forced reset revokes tokens too. The core allows 5 per player (bnt-enhanced 10), and a reset or "sign out everywhere" deletes them. | 3 | done (core) |
| A-12 | Player settings | Toggles on the status page: turns-full reminder, Courier interview opt-out, protection opt-out, hazard summary and alert emails, with links to API tokens, change password, contact the admin, self-destruct and dump cargo, and a rumour log. The core's Preferences page stores them. No email change and no self-deletion (only the admin deletes accounts). The turns-full reminder is a switch on the ship's page; the rest come with their phases. | 3 | in progress |

### Web pages and look

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| A-13 | Player pages | Public: login and sign-up, news, rankings (score and damage tabs, teams, factions), round page, Hall of Fame and help. Core play: main sector view, warp move, galaxy map, scan, known ports, long-range scan, plotter, status and the fallen and start-over pages. Also planet pages, the port, trade routes, devices, events, law and bounty pages, combat and defences, planet management, teams, messages, upgrades, skills, missions, bank, lottery, search, profiles, contact the admin, API tokens and change password. | 3 | to do |
| A-14 | Menu and banners | About 27 menu links (one fewer while the lottery is closed) and a search box, with banners for events, announcements (newest 3) and round rule notices, and a footer with version, source link, game-list link and admin link. The core has the bar, footer and navigation settings. | 3 | done (core) |
| A-15 | Page style and width | The classic look and a darker "Deep Space" style with a grouped sidebar and a top bar with sector, turns and credits, pages that fill the window (with an optional width cap) and a narrow-screen menu. The core has themes, layout and page widths, so this is a Traders theme and layout, not new engine work. | 3 | done (core) |
| A-16 | Pictures | Ship class pictures, station pictures for ports and starbases, planet pictures by owner, a sector scene, a page background, a logo and one picture per badge, served with version stamps so a cache serves a changed file. The core's `images` section and asset routes do this, and Traders supplies the art (art comes when the family is complete). | 3 | to do |
| A-17 | Admin picture upload | The admin replaces any of the 16 pictures from a page: PNG, JPEG or WebP up to 8 MB checked by content, at most 4096 pixels and 12 megapixels, re-encoded to WebP with transparency and stored outside the shipped files, with Restore original. It needs PHP GD with WebP or Imagick. The core takes pictures from the ruleset's package only. | 3 | decide |
| A-18 | In-game help | A help page renders the documentation with all text escaped first. | 3 | decide |
| A-19 | Accessibility | Labelled form fields, aria labels, a mobile layout, reduced-motion support and rule notices marked as notes. | 3 | to do |

### Admin panel

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| A-20 | Admin access and roles | One server password plus player admin roles (moderator, gamemaster, administrator), CSRF-checked forms, a one-hour session, login throttling, and an admin log of every edit with old and new values. Admin pages bypass bans and the round lock. | 3 | done (core) |
| A-21 | Admin menu and dashboard | A grouped menu on every page and a dashboard with counts of players, active players, teams, planets and sectors, the ten most recently active players and reminders (pending migrations, a newer release, no universe, unread contact requests). The core has the menu and dashboard, and Traders adds its links, counts and reminders. | 3 | to do |
| A-22 | Player editor, ship half | Player (name, credits, turns, score), ship (name, class, sector, the ten levels up to the class limit, cargo, fighters, torpedoes, armour and devices, all checked against capacity, plus component damage with Clear and Clear all) and alignment (adjust with a reason, clear Wanted). A retired ship shows as moved to the new captain. Traders gives these fields to the core's one-form editor. | 3 | to do |
| A-23 | Team admin | List teams and delete them. | 3 | to do |
| A-24 | Universe admin | Status, create (mode and variant with their round settings, layout, sector and planet counts, modifiers), reset (keep players or start a new game, needing the admin password and a typed word) and end the round now (needing the admin password). | 2 | to do |
| A-25 | Sector editor | Edit one sector's name, zone, port type and stock, marker, starbase and black-market flags, links and unowned planets (see U-11). | 2 | to do |
| A-26 | Content switches and review | Switches for protection, the Courier journalist, news review mode, rumours, rumour approval and events; the news review queue; and the rumour approval page. | 7 | to do |
| A-27 | Events admin | Start a galaxy-wide event (kind and hours), end it, or fire a random local one, including a pirate raid. | 7 | to do |
| A-28 | Logs and statistics | A page with the last 50 combat log entries, and a statistics page with players (total, active, destroyed), economy (credits), military, planets, teams and a top 10. | 5 | to do |
| A-29 | Maintenance mode | An admin switch with a message and an "expected back" time: pages answer 503 with a retry header, the scheduler pauses and admins can still play. The core has a maintenance state only for migrations and restores, not a switch. | 3 | to do |
| A-30 | Migrations page | Lists migrations as applied, pending or changed, and applies the pending ones, each in its own transaction, with a lock wait of 10 seconds and a statement limit of 120 seconds. | 3 | done (core) |
| A-31 | Performance page | Request timings by route (average, slowest, 5xx errors, slow requests over 1,000 ms, peak memory) for the hour, day and week, scheduler runs and failures per task, database size and connections, PHP and OPcache state, machine load and free disk, kept for 14 days. The core shows scheduler runs only. | 3 | to do |
| A-32 | Backups | Make one with a note, upload, download, delete, and restore (type a word, a safety backup first, everything reloads in one transaction, older backups restore into a newer schema). Automatic every 24 hours keeping 7, while manual backups are kept without limit. The core has backups and a stepped restore. | 3 | done (core) |
| A-33 | Game list | Opt in to the public game list with a description, player counts and a listing file. The core does it for every family. | 3 | done (core) |
| A-34 | Announcements and bans | Announcement and ban pages. The core has both. | 3 | done (core) |
| A-35 | Admin-editable game settings | bnt-enhanced has about 170 gameplay settings in 21 groups on one admin page (features, new players, turns, starbase prices, bank, lottery, planets, missions, law, protection, rebuild, rankings, self-destruct, repairs, chance in combat, travel, trade routes, events, alerts and communication), each taking effect on the next request with a one-click reset. In Traders rules live in the ruleset's config and the core's Settings page edits only a fixed list of keys, so how much an admin may change live is a choice. | 3 | decide |
| A-36 | Update check | Once a day the game asks GitHub for the latest release and only notifies the admin. | 3 | decide |

### API

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| A-37 | API basics | Bearer tokens, a rate limit per token run as a token bucket (60 requests a minute for players, 30 for NPCs) with rate-limit headers and a 429 with Retry-After, a JSON answer shape, idempotency keys and an off switch. The core API is the same for every family and uses its own answer shape (an `error` key and a 4xx status) instead of bnt-enhanced's success wrapper. | 3 | done (core) |
| A-38 | Every action in the API | Each player action on the web is also an API action (`POST /api/v1/actions/{name}`), and each page's data is a read (`GET /api/v1/{list}`): main, scan, known ports, status, move, planet view, planet market (set up and buy), land, leave, planet scan, claim, customs answer, dump cargo, trade, refill, trade routes, devices, plot, go, free flight, long-range scan, team, combat, planets, ship (upgrade, target, refit, repairs, self-destruct), start over, password reset, messages, contacts, blocks, alignment, bounties, fines, rankings, profiles, missions, lottery, protection, news, rumours and settings. bnt-enhanced leaves out the bank, downgrades, starbase fighter and torpedo buys, colonists, skills, colonise, production and base, team create, invite and kick, team and faction rankings, search, the galaxy map and contact the admin; Traders should not. An admin switch can turn the extended endpoints off. | 3 | to do |
| A-39 | Refusal keys | Each of bnt-enhanced's named refusals (trade refusals, target gone, load too large, no fighter room, round over, protection confirm, PvP off, protected target, defences block protected, rumour limit, no route, no known route, update needed, and the transfer limits) becomes a game error key with its own wording. | 3 | to do |
| A-40 | NPC agent endpoints | Calls reserved for NPC tokens: an observation, go to with pathfinding, trades, the notebook, and for the Courier: news candidates, stories and rumour lines. | 7 | to do |

### Platform

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| A-41 | Requirements | PHP 8.4 or newer and a database server. Traders runs on MariaDB 10.11+ and MySQL 8.4+ (bnt-enhanced uses PostgreSQL 16+, and its planned MySQL support, #74, is moot). | 3 | done (core) |
| A-42 | Web servers | Apache, nginx, Synology Web Station or PHP's built-in server, with the game-list file routed to the game. | 3 | done (core) |
| A-43 | Web installer | Asks for the database settings and an admin password, tests the connection, loads the schema, writes the local config and deletes itself, and refuses a database that already has tables. | 3 | done (core) |
| A-44 | Migrations | One migration file per new feature's tables or columns, safe to run again, with recorded checksums. Traders' tables live in `database/migrations/traders/`. | 2 | done (core) |
| A-45 | Config layers | Defaults, then the local file, then environment variables, then mode presets, then the admin's settings, then the round's own settings. | 3 | done (core) |
| A-46 | Scheduler runners | Due tasks run from cron or from a web cron URL with a key, and page loads take over only when cron has been silent for 10 minutes. Missed cycles are caught up (at most 720), overlapping runs are locked out and nothing runs in maintenance. | 3 | done (core) |
| A-47 | Traders scheduler tasks | The game's own timed tasks: turn generation, turn reminders, alert email, port production (2 minutes), planet production and planet repair (2 minutes), bank interest (2 minutes), ranking update (30 minutes), news generation (15 minutes), fighter decay and class trim (6 minutes), tow (2 minutes), cleanup (60 minutes), metrics prune and backup (24 hours), NPC population (10 minutes), NPC ticks and police dispatch (2 minutes), alignment drift (24 hours), model worker (1 minute), protection tick (10 minutes), news candidates and milestones (30 minutes), rumour seeds, random events and planet independence (60 minutes), lottery draw (10 minutes) and round check (1 minute). | 3 | to do |
| A-48 | Security practices | CSRF tokens on every POST, bcrypt passwords, prepared statements and escaped output, a typed word or the admin password for destructive admin actions, rate limits, hashed tokens and verified TLS for mail. The core enforces these for every family. | 3 | done (core) |
| A-49 | Mail | A built-in mail sender (SMTP with STARTTLS or SSL, PHP mail, log or none) used for password resets, NPC alerts, alert emails and optionally contact requests. The core has no mail at all. | 3 | decide |
| A-50 | Command-line scripts | Create a universe, spawn NPCs, simulate NPCs, run the model worker, mark starbases and black markets, add port colonists, fix a planet's owner, set the admin password and run migrations. The core has `migrate` and `set_admin_password`. | 2 | to do |
| A-51 | Tests | A test for every formula and for turn processing (`php tests/run.php`), plus mock servers for the model provider. | 3 | to do |
| A-52 | Player-chosen themes (#168) | Each player chooses their theme from those the admin allows. The core already has this (`themes.offered` and the player's `ui.theme`), although bnt-enhanced's own #168 is still open. | 3 | done (core) |

### Planned in bnt-enhanced: platform

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| A-53 | Multiple realms (#73) | Several independent game worlds on one installation, each with its own mode, settings, schedule, round and Hall of Fame, and a player signs up once and holds a captain in as many realms as they like. The core runs one round and one ruleset per server. | - | later |
| A-54 | Universe Link Network (#163) | Linking separate installations so captains travel through link gates between universes, with shared news and a network-wide ranking, signed server-to-server requests and per-admin limits. Needs a decision. | - | later |
| A-55 | Docker setup (#271) | An optional `compose.yml` with web, database and scheduler services, volumes, a guide and a CI build. | - | later |
| A-56 | Fair-play report (#277) | An admin report that flags possible problems without acting: impossible values, credit feeding between accounts, several accounts per person, scripted web play and exploits, run daily and on demand. | - | later |
| A-57 | Sortable tables (#283) | One shared client script sorts any marked table when a column header is clicked, ordering numbers, credits, dates and ages by value, leaving empty cells last and marking the sorted header with `aria-sort`. Paged tables sort on the server instead, only by a whitelist of columns, and every table stays readable without scripts. The sort is remembered per tab; bnt-enhanced shipped this in 3.3.0-dev. | 3 | to do |

## Moving players from bnt-enhanced

Phase 10. [TRADERS_PLAN.md](TRADERS_PLAN.md#moving-players-from-bnt-enhanced) decides that only data moves, never code: a
one-off export to JSON from bnt-enhanced's database, read by a Traders import script.

| ID | Feature | Spec | Phase | Status |
|----|---------|------|-------|--------|
| I-01 | Export format | A script on the bnt-enhanced side writes accounts and Hall of Fame entries to JSON. | 10 | to do |
| I-02 | Import accounts | Creates core accounts with the same email, captain name and password hash (bcrypt on both sides), without ships, planets or teams, which start fresh in Traders' first round. Name and email clashes are listed for a person to settle. | 10 | to do |
| I-03 | Import Hall of Fame | Loads each past round's mode, layout, modifiers, reason, winner, members and final top 10 as archived rounds and Hall of Fame entries. | 10 | to do |
| I-04 | Import bans | Carries over active bans with their reasons so a banned player does not come back by moving. | 10 | to do |
| I-05 | Badges and lifetime totals | Whether badges, trade volume and kill totals carry over. The plan names accounts and Hall of Fame entries only. | 10 | decide |
| I-06 | Rounds in progress | A round in progress finishes on bnt-enhanced and the next round starts on Traders. bnt-enhanced keeps running until Traders reaches parity. | 10 | to do |

## Gaps in bnt-enhanced

Where bnt-enhanced's documentation and its behaviour disagree, or a feature is unfinished, Traders does not copy the
flaw. Each gap and how Traders treats it:

- **Sector ownership by bases** only resets the sector's zone at three bases (its issue #161). Traders waits for the
  finished rule (U-32).
- **Scheduler intervals in the config** (for ticks, ports, the bank, ranking and fighter decay) exist but are not read. In
  Traders every interval is ruleset data and is really read.
- **Two sets of starting values.** Two config keys (1,200 turns and 1,000 credits) are not what a round uses, which is
  150 turns and 3,000 credits. Traders has one source, the round's settings (R-03).
- **Stale code comments** still call a law feature a modifier. Nothing to carry over.
- **CORS preflight** is documented but the router knows only GET and POST, so a preflight gets a 404. The core's API
  should answer preflights; this is a core check.
- **Login throttling** (its issue #336) has shipped there, but login CSRF tokens are sent and not checked (#335) and the
  72-byte sign-up limit is still open (#337, below). The core checks CSRF on every POST and throttles admin sign-in;
  player login throttling is A-58.
- **The 72-character password limit** is enforced on reset and change but not at sign-up (its issue #337). The core applies 8 to 72 at
  sign-up (A-01).
- **The bank is web-only** except moving credits between planets, so the mule limits reach the API only through team
  treasury deposits, and the API leaves out a long list of actions. In Traders every action is in the API (S-64, A-38).
- **Planet markets** are not part of quick trade, route ranking or trade routes, and NPCs neither sell at nor buy from
  them. Traders decides whether to keep that (P-17).
- **The fixed commodity list** (four goods, plus contraband in Smuggling rounds) is wider in the planned #153 (S-72).
- **Model-driven NPCs** have no tools for planet markets, the lottery, scans or the newer planet features. Traders adds
  tools as those features land (N-18).
- **Quirks that are bugs in spirit.** Selling a level and buying it back earns the multiple-of-5 skill point again, so
  Traders awards it once per level reached (S-24). A lifeboat rebuild gives 1,000 energy, above the level-0 capacity of
  500, which Traders keeps only if I decide it is a deliberate gift (C-25).
- **The defence multiplier** never protects a defender, which reads oddly next to its name. Traders keeps the rule and
  calls it what it is (S-05).

## Names

bnt-enhanced took some names from the original BlackNova Traders, so this checklist and the Traders rulesets use new,
neutral ones. The list, as a generic description and the name I propose (I keep names I invented for bnt-enhanced):

| Generic description | Proposed new name |
|---------------------|-------------------|
| The neutral authority that guards the protected hub, its police, bounty, amnesty and bulletin | the Concord, with Concord Space, Concord Patrol, the Concord bounty, Concord Amnesty and the Concord bulletin |
| The hostile AI raider race, its hive-mind NPC and its holder, and the swarm mode named for it | the Raiders, "Raider Brood" and the Raider Swarm mode |
| The default zone, the zone with trade privileges and the zone where fighting is expected | open space, the free-port zone and the conflict zone |
| The interstellar bank | the Meridian Bank (the shared `bank` feature underneath) |
| The device that fires when you are attacked and jumps the ship to a random sector | the evasion drive |
| The device that absorbs one minefield hit | the mine ward |
| The device that rebuilds a destroyed ship | the lifeboat |
| The device that gathers energy as the ship moves | the energy skimmer |
| The device that shows the last ship to enter a sector | the wake tracker |
| The device that creates or destroys warp links | the lane editor |
| The device that sets a message on a sector | the sector marker |
| The torpedo that creates a planet | the seeder torpedo |
| The fighter bombing run against a planet | the orbital strike |
| The straight-line jump to any sector by distance | free flight |
| The tool that plots a route and flies it | the course plotter |
| The all-selling port in sector 1 on the ring layout | the hub port |

Kept because I invented them for bnt-enhanced: the six ship classes (scout, merchant, warship, balanced, stealth and
detection), the four skills, the alignment tiers, the Merchant Guild and Free Captains, the game modes and modifiers,
Stellar Gate, survey probes, shielded cargo holds, the galaxy lottery, missions and badges, the Galactic Courier, and
Galactic Standard Date. The names of the four commodities and the ten ship components are generic words, and I ask below
whether to keep them.

## Open questions

The first three come from [TRADERS_PLAN.md](TRADERS_PLAN.md#open-questions). The rest came up while writing this list.

1. **Working names:** Starlane Traders and Frontier?
2. **`frontier`:** its own ruleset or a `starlane` game mode?
3. **Invented names:** keep bnt-enhanced's invented names (its news writer, its contraband), or rename everything?
4. **Commodities and components:** keep ore, organics, goods and energy and the ten component names (hull, engines,
   power, computer, sensors, beams, torpedo launchers, shields, armour and cloak)? They are generic words, but the sets
   are the original game's.
5. **Chance in combat (C-10, C-11, S-21, S-22):** build the optional rolls, component damage and replays at parity, or
   leave them for later? They are off by default and a large slice of the combat code.
6. **Admin-editable settings (A-35):** how much of the roughly 170 gameplay settings stays editable live, given that
   Traders keeps rules in ruleset config?
7. **Picture uploads (A-17):** should an admin be able to replace the game's pictures from a page, or is the ruleset
   package enough?
8. **In-game help (A-18)** and **update check (A-36):** wanted at all?
9. **Mail (A-05, A-49, T-11):** the core sends no email. Should a mail driver come to the core, which would make password
   reset by email and alert emails possible, or does Traders go without email?
10. **Privacy of sign-up records (L-28):** bnt-enhanced records the sign-up address and a device id to flag several
    accounts. Should Traders, and what would the privacy policy say?
11. **Planet markets (P-17):** do trade routes, route ranking and NPCs get to use them?
12. **Badges and totals on import (I-05):** do lifetime totals and badges move with the players?
13. **Where the core gaps go:** change password, forced change, address bans and maintenance mode are missing from the
    core (A-06, A-07, A-09, A-29). I should file them as core issues so every family gets them.
14. **Thin specs:** the split of fighter losses in ship combat (C-03), how a class's combat and speed multipliers combine
    in the damage and escape checks, and the step-by-step NPC decision rules are not written down fully enough to build
    from. They need a spec pass, or a play test, before phase 5 and phase 7.

## Keeping this current

bnt-enhanced changes and this list has to follow it. When a new version or release of bnt-enhanced comes out, I compare
its changelog and its feature documentation with the rows here, add a row (with the next free ID in its section) for
every new feature, edit the spec of any feature whose rule changed, and move a row from `later` to `to do` once the
feature is released there. A new row states the version it arrived in. When a phase builds a feature I change its status
to `in progress` and then to `done` in the same change that merges the code, with the tests in place. Rows are never
renumbered, so an ID stays a stable reference in issues and commits.

The version this list describes is at the top, and I update it whenever I check the list against bnt-enhanced.
