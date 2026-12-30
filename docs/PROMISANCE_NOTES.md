# QM Promisance 4.81: study notes

This is phase 2 of [REALMFORGE_PLAN.md](REALMFORGE_PLAN.md). These notes describe how QM Promisance 4.81 (QMT
Productions, 2001-2014, GPL v2 or later) works. They are a prose spec ([CLEAN_ROOM.md](CLEAN_ROOM.md)), so build work
reads these notes and never the original. The original lives outside this repository (for example
`../realmforge-reference/qmpromisance/`), and every `file:line` below is relative to that folder and is there only for
checking the spec.

The notes record mechanics and formulas only. No game text is copied, because RealmForge writes all its own wording.

Contents:

1. [File map](#1-file-map)
2. [Tables](#2-tables)
3. [Settings and starting values](#3-settings-and-starting-values)
4. [Modifiers, networth and size](#4-modifiers-networth-and-size)
5. [One turn](#5-one-turn)
6. [The scheduler](#6-the-scheduler)
7. [Economy actions](#7-economy-actions)
8. [Markets](#8-markets)
9. [Bank and lottery](#9-bank-and-lottery)
10. [Combat](#10-combat)
11. [Magic](#11-magic)
12. [Races, eras, units, buildings](#12-races-eras-units-buildings)
13. [Clans](#13-clans)
14. [News and messages](#14-news-and-messages)
15. [Accounts](#15-accounts)
16. [Rounds and history](#16-rounds-and-history)
17. [Admin tools](#17-admin-tools)
18. [Bugs and quirks](#18-bugs-and-quirks)
19. [Patterns not to copy](#19-patterns-not-to-copy)
20. [What to keep: mapping to RealmForge](#20-what-to-keep-mapping-to-realmforge)

## 1. File map

About 28,000 lines of PHP 5-era code, page-per-file, with global state.

| Path | What it does |
|------|--------------|
| `index.php` | Front controller: loads config, opens the database, sets the round-phase constants (`ROUND_SIGNUP/STARTED/CLOSING/FINISHED`, :190-220), checks IP bans, runs turns on page load when cron is off (:186), then includes `pages/<page>.php` from a whitelist. |
| `config.php` | Every tunable as a PHP constant, plus `$empire_defaults` (starting values) and styles. |
| `turns.php` | Command-line turn runner for cron; calls `prom_turns::doUpdate()`. |
| `classes/prom_entity.php` | Base class: lazy-loaded row, dirty-field tracking, `save()`. |
| `classes/prom_empire.php` | The empire: creation, modifiers, networth, finances, food, **`takeTurns()` (the per-turn tick)**, news attachments, protection and vacation checks. |
| `classes/prom_empire_effects.php` | Timed and counted effects in the `empire_effect` table (`m_` wall-clock expiry, `r_` turns left, `p_` permanent). |
| `classes/prom_turns.php` | The scheduler: normal (every 10 min), hourly and daily updates, lottery draw, market expiry, idle cleanup, clan cleanup, ranks. |
| `classes/prom_race.php`, `prom_era.php` | Race and era data (modifier tables, unit power per era). |
| `classes/prom_spell.php`, `spells/*.php` | Spell base class (cost, power) and the 14 spells. |
| `classes/prom_clan.php` | Clan creation, relations, passwords. |
| `classes/prom_user.php`, `prom_session.php` | Accounts and database-backed sessions. |
| `classes/prom_vars.php` | World variables (`var` table) with `var_adjust` deltas. |
| `classes/prom_html.php`, `includes/html.php` | Form and table helpers. |
| `includes/database.php` | PDO wrapper for MySQL, PostgreSQL and SQLite, and the lock-row system. |
| `includes/auth.php` | Login check, page header and footer (which open and commit the page transaction). |
| `includes/news.php` | Empire and clan news: event codes, rendering, search. |
| `includes/permissions.php` | IP and email bans. |
| `includes/constants.php` | Flags (`UFLAG_*`, `EFLAG_*`, `CRFLAG_*`, ...) and event codes. |
| `includes/misc.php` | Input helpers, validators, password hashing, unit lists. |
| `includes/magic.php` | Spell registry. |
| `pages/*.php` | One file per page: farm, cash, land, build, demolish, military, magic, bank, lottery, aid, markets, clan pages, messages, news, scores, signup, login, and so on. |
| `pages/admin/*.php` | Admin and moderator tools. |
| `pages/manage/*.php` | Player settings for empire, user and clan. |
| `install/` | Schemas for MySQL, PostgreSQL and SQLite, and the installer. |
| `lang/en-US/` | All player-facing text, including the in-game guide. |
| `util/*.php` | Command-line maintenance scripts. |

## 2. Tables

From `install/prom.mysql`. All integer keys, times stored as Unix seconds in `int` columns.

| Table | Holds | Notes |
|-------|-------|-------|
| `user` | Account: username, bcrypt password, flags, email, preferences, last IP, career stats (kills, deaths, attacks, `u_numplays`, `u_avgrank`, `u_bestrank`). | Survives round resets. |
| `empire` | One wide row per empire: ~75 columns. Owner `u_id` (0 = unlinked/dead) and `u_oldid`; name, race, era, rank, clan; turns, stored turns, turns used; networth, cash, food, peasants; units `e_trparm/lnd/fly/sea/wiz`; health, runes; industry split `e_indarm/lnd/fly/sea` (%); land, the seven building counts and freeland; tax; bank, loan; private-market stock `e_mkt*` and sell counters `e_mktper*`; attack counter `e_attacks`, sharing `e_sharing`, vacation, idle time, score, validation code. | RealmForge splits this into `empires` plus `empire_resources`, `empire_land`, `empire_units`, `empire_buildings` (plan, "Shared data model"). |
| `empire_effect` | `(e_id, ef_name, ef_value)`: timers and counters, name prefix gives the kind. | Keep the idea. |
| `empire_news` | Event log per empire: source and target empire and clan, `n_event`, nine numeric data slots `n_d0..n_d8`, flags READ/LOCK/GOTTEN. | Also carries "attachments" (goods to credit). |
| `empire_message` | Private messages, with reply reference and flags. | |
| `clan`, `clan_invite`, `clan_relation`, `clan_topic`, `clan_message`, `clan_news` | Clans, invites, alliances and wars, the clan forum, clan news. | |
| `market` | Public-market lots: type, seller, amount, price, `k_time` (arrival time). | |
| `lottery` | Tickets for the next draw. | |
| `history_round`, `history_empire`, `history_clan` | Hall of fame per finished round. | |
| `var`, `var_adjust` | World variables (round dates, turn schedule, jackpot) and pending deltas. | |
| `lock` | One row per lockable entity, taken with `SELECT ... FOR UPDATE`. | |
| `log`, `turnlog` | Event log and turn-run log. | |
| `permission` | IP and email bans and exceptions with expiry. | |
| `session` | Sessions, `ENGINE=MEMORY`. | |

## 3. Settings and starting values

`config.php`. The ones that drive play:

| Setting | Value | Meaning |
|---------|-------|---------|
| `TURNS_FREQ` | 10 | Minutes between turn grants |
| `TURNS_COUNT` / `TURNS_UNSTORE` | 1 / 1 | Turns granted per tick, and released from storage per tick |
| `TURNS_INITIAL` | 100 | Turns at signup |
| `TURNS_MAXIMUM` / `TURNS_STORED` | 250 / 100 | Turn cap; overflow goes to storage up to this cap |
| `TURNS_PROTECTION` | 200 | Turns of new-empire protection |
| `TURNS_VALIDATE` | 150 | Turns before email validation is required |
| `TURNS_ERA` | 500 | Turns before an era change is allowed |
| `TURNS_OFFSET_DAILY` | 720 | Minutes after round start for the daily update |
| `VACATION_START` / `VACATION_LIMIT` | 12 / 72 | Hours before vacation protects; minimum vacation length |
| `BUILD_COST` | 3500 | Base building price |
| `DROP_DELAY` | 43200 | Seconds after gaining land before dropping land is fast again |
| `BANK_SAVERATE` / `BANK_LOANRATE` | 4.0 / 7.5 | Base rates (see §9) |
| `PVTM_TRPARM/LND/FLY/SEA/FOOD` | 500 / 1000 / 2000 / 3000 / 30 | Base unit and food prices |
| `PVTM_MAXSELL` | 8000 | Basis points of troops sellable to the game |
| `PUBMKT_START` / `MAXTIME` | 6 / 72 | Hours until a lot appears; hours it stays |
| `PUBMKT_MAXSELL` / `MAXFOOD` | 25 / 90 | Percent of troops / food that may be listed |
| `INDUSTRY_MULT` | 2.5 | Troop-factory output multiplier |
| `MAX_ATTACKS` | 30 | Attack counter limit (doubled internally, §10) |
| `LOTTERY_MAXTICKETS` / `LOTTERY_JACKPOT` | 3 / 1,000,000,000 | Tickets per empire; base jackpot |
| `AID_MAXCREDITS` / `AID_DELAY` | 5 / 3600 | Aid burst and refill time |
| `MESSAGES_MAXCREDITS` / `MESSAGES_DELAY` | 5 / 600 | Message burst and refill time |
| `CLAN_*` | see §13 | |
| `IDLE_TIMEOUT_*` | see §15 | |
| `SCORE_ENABLE` | false | Score-based ranking instead of networth |
| `EMPIRES_PER_USER` | 1 | |

**Starting empire** (`$empire_defaults`, config.php:151-190): cash 100,000; food 10,000; peasants 500; units 100 /
50 / 20 / 10 and no wizards; land 250 = `bldpop` 20, `bldcash` 10, `bldcost` 5, `bldfood` 15, `freeland` 200;
private stock 4000 / 3000 / 2000 / 1000 units and 100,000
food; industry 25% each; health 100; tax 10%.

## 4. Modifiers, networth and size

**Modifiers** (prom_empire.php:227-258). Race, era and effects each carry percent adjustments named `mod_<name>`.

```
getModifier(n)  = max(0, 100 + race.mod_n + era.mod_n + effect.mod_n) / 100      // linear
getModifier2(n) = total < 0 ? 100 / (100 - total) : (100 + total) / 100          // symmetric; unused by the rules below
```

The modifier names in use: `offense`, `defense`, `buildrate`, `expenses`, `magic`, `industry`, `income`, `explore`,
`market`, `foodcon`, `runepro`, `foodpro`. No spell adds modifiers in 4.81, so in practice they come from race and era.

**Networth** (prom_empire.php:611-628):

```
nw = trparm*1 + trplnd*2 + trpfly*4 + trpsea*6        // unit weights = base price / 500
   + trpwiz*2 + peasants*3
   + (cash + bank/2 - loan*2) / 2500
   + land*500 + freeland*100
   + food / log10(max(10, food)) * 0.06
nw = max(0, floor(nw))
```

**Size bonus** (prom_empire.php:337-341), used by income, bank rates and spell costs:

```
size = round(clamp(atan(log(max(nw,1), 1000) - 1) * 2.1 - 0.65, 0.5, 1.7), 3)
```

## 5. One turn

`prom_empire::takeTurns($n, $action, $interruptable, $condensed, &$result)` (prom_empire.php:654-981) is the heart of
the game. Every action that costs turns calls it, and each turn runs these steps in order:

1. Update networth. If the action is `land` (explore), add `explore()` acres (§7).
2. **Savings** (skipped while protected): if `bank > nw*100`, the excess goes back to cash; otherwise
   `bank += round(bank * (4.0 - size)/52/100)`, capped at `nw*100`.
3. **Loan interest**: `loan += round(loan * (7.5 + size)/52/100)`.
4. **Finances** (`calcFinances`, :371-379):
   ```
   pci      = round(25 * (1 + bldcash/land) * mod(income))
   income   = round((pci * tax/100 * health/100 * peasants + bldcash*500) / size)
   income  *= 1.25 if action == cash
   expenses = round(trparm*1 + trplnd*2.5 + trpfly*4 + trpsea*7 + land*8 + trpwiz*0.5)
   expbonus = min(0.5, (mod(expenses) - 1) + bldcost/land)
   expenses -= round(expenses * expbonus)
   wartax   = ceil(outboundWars * nw/100 + (action == war ? expenses/10 : 0))     // clans only
   cash    += income - expenses - wartax
   ```
5. **Loan payment**: if cash is negative and `loan > 2 * nw*50` (only `nw*50` in the closing week), the empire is in
   loan trouble: cash is set to 0 and nothing is paid. Otherwise `paid = min(round(loan/200), cash)`. When cash is
   negative this is negative, so the shortfall is added to the loan.
6. **Industry** (:772-775), for each unit type t with weights arm 1.2, lnd 0.6, fly 0.3, sea 0.2:
   `units_t += ceil(bldtrp * ind_t/100 * weight_t * mod(industry) * 2.5)`.
7. **Food** (`calcProvisions`, :359-368):
   ```
   production  = round((10*freeland + 85*bldfood * sqrt(1 - 0.75*bldfood/land)) * mod(foodpro))
   production  = round(production * 1.25) if action == farm
   consumption = round((trparm*0.05 + trplnd*0.03 + trpfly*0.02 + trpsea*0.01 + peasants*0.01 + trpwiz*0.25)
                       * (2 - mod(foodcon)))
   ```
   If food goes below 0 it is set to 0 and the empire is in food trouble.
8. **Health**: `+1` while `health < 100 - max((tax - 10)/2, 0)`.
9. **Population** (:809-831):
   ```
   t = tax/100
   taxpenalty = t > 0.40 ? (t - 0.40)/2 : t < 0.20 ? (t - 0.20)/2 : 0
   popbase = round((land*2 + freeland*5 + bldpop*60) / (0.95 + t + taxpenalty))
   change  = (popbase - peasants) / 20
   m       = 4 / ((tax + 15)/20) - 7/9;  if change < 0: m = 1/m
   peasants += round(change * m * m), never below 1
   ```
10. **Runes**: `round(bldwiz * 1.1)`, or `rand(round(1.1*bldwiz), round(1.5*bldwiz))` when `bldwiz/land > 0.15`;
    then `* mod(runepro)`.
11. **Wizards** (:844-856): grow by `0.45 / 0.30 / 0.15 / 0.10 * bldwiz` while below `25 / 50 / 90 / 100` wizards per
    tower; shrink by `5%` of wizards above 175 per tower. The change is multiplied by
    `sqrt(1 - sign(change)*0.75*bldwiz/land)` and rounded.
12. Effects counted in turns tick down; `turnsused++`, `turns--`.
13. **Trouble**: on loan or food trouble, peasants and every unit type lose 3%. An interruptable action (farm, cash,
    explore) stops there; others keep going. The return value is negative when the last turn had any trouble.

The farm, cash and explore pages are just `takeTurns(n, 'farm'|'cash'|'land', true)`: their only rules are the 1.25
multipliers and the explore step.

## 6. The scheduler

`prom_turns::doUpdate()` (prom_turns.php:575-668) runs from cron (`turns.php`) or, if cron is off, on page loads. It
takes a global lock, re-checks that work is due, applies `var_adjust` deltas, then **catches up every missed
interval** in a loop:

- **Normal, every `TURNS_FREQ` minutes** (`update_normal`, :146-179), all set-based SQL:
  - Grant `1 + min(stored, 1)` turns to empires not on vacation and not disabled; overflow above 250 goes to storage
    (cap 100).
  - Private-market sell counters decay by `100 * (1 + bldcash/land)` basis points.
  - Private-market stock refills (§8).
  - `e_attacks -= 1` while positive; `e_sharing -= 1` while positive; expire clan invites older than 48 h.
- **Hourly** (`update_hourly`, :120-144): vacation counter +1; negative attack counters step toward 0 by 2; after the
  closing time, force finished vacations off; delete expired effects.
- **Daily, starting 12 h after round start** (`update_daily`, :107-118): lottery draw; with `SCORE_ENABLE`,
  `score += sqrt(nw / 1,250,000)`.

After the loop, it does a few things once per run. It expires public-market lots, unlinks idle and dead empires,
cleans up empty clans and rebuilds ranks (dense ordinal by networth, or by score then networth). It also ends the round
early if one empire is left after the closing time, and marks empires idle for 30 min as offline. At the round end the
schedule is cleared.

## 7. Economy actions

| Action | Page | Turns | Rule |
|--------|------|-------|------|
| Farm | farm.php | n | `takeTurns(n, 'farm')`: food production +25% |
| Cash | cash.php | n | `takeTurns(n, 'cash')`: income +25% |
| Explore | land.php | n | `takeTurns(n, 'land')`: acres per turn below |
| Build | build.php | `ceil(total/rate)` | below |
| Demolish | demolish.php | `ceil(total/rate)` | below |
| Drop land | demolish.php | `ceil(amount/rate)` | below |
| Aid | aid.php | 2 | §8 |
| Bank, lottery, markets | | 0 | §8, §9 |

There is **no "buy land" action** and **no unit training**. Land comes from exploring and attacks, and units from the
private market and the troop factories.

**Explore** (prom_empire.php:631-643): each turn brings `acres = ceil(20 / (land*0.00022 + 0.25) * mod(explore))`, all
as freeland and free of charge. At 250 acres that is 66 a turn.

**Build** (build.php:22-33, 36-104):

```
cost per building = round(3500 + land*0.1)
rate per turn     = round(mod(buildrate) * (land*0.015 + 4))       // a 400 cap is commented out
can build         = min(floor(cash/cost), rate*turns, freeland)
```

Each turn runs `takeTurns(1)` first; if it reports any trouble (even plain negative cash) building stops before that
turn's buildings. Each building turns one acre of freeland into that building type.

**Demolish** (demolish.php:22-27): refund `round((3500 + land*0.1)/5)` per building, rate
`min(floor((land*0.02 + 2) * mod(buildrate)), 200)` per turn. Buildings go back to freeland.

**Drop land** (demolish.php:29-36): rate `max(ceil((land*0.02 + 2) * mod(buildrate)/10), 50)` per turn, divided by
10 while the 12-hour `m_droptime` effect from a recent land gain is active. Only freeland can be dropped, and never
below 1000 acres.

## 8. Markets

**Private market** (selling to and buying from the game, no turns):

```
buy  = round(max(base * (1 - (0.8*bldcost/land + 0.2*bldcash/land)) * (2 - mod(market)), 0.6*base))
sell = round(min(base * m_t * (1 + 0.8*bldcost/land + 0.2*bldcash/land) / (2 - mod(market)), 0.5*base))
       m_t = 0.32 / 0.34 / 0.36 / 0.38 for arm / lnd / fly / sea
food: buy 30 flat, sell 6 flat
```

- Buying is limited by the empire's own private stock `e_mkt<t>`, which refills each tick when
  `stock/K < land + 2*bldX`: `stock += M*(land + bldX)` with (K, M, X) = arm (250, 8, bldcost), lnd (200, 5,
  bldcost), fly (180, 3, bldcost), sea (150, 2, bldcost), food (2000, 50, bldfood).
- Selling troops is limited by a decaying counter: `allowed = (8000 - e_mktper<t>)/10000 * owned`; each sale adds
  `round(sold/owned * 10000)` to the counter. Sold units vanish; they do not refill the stock.

**Public market** (player to player, no turns, not while protected):

- A seller lists at most `round((owned + listed) * 25%) - listed` troops (90% for food), priced between 20% and 250%
  of base. Goods leave the seller at once and the lot appears to buyers 6 hours later.
- A buyer names a maximum price; lots at or below it fill cheapest first, then oldest. The seller receives
  `price*amount` minus a **5% tax that goes to the lottery jackpot**.
- Unsold lots expire 72 hours after they appear. The seller gets back all but
  `floor(amount * (min(max(price - base, 0)/base, 0.3) + 0.2))` (20-50%, more for overpriced lots), and the lost part
  adds `lost*base/5` to the jackpot.
- Proceeds and returns are credited lazily, as news "attachments" the seller collects on the next page view.

**Aid** (aid.php, 2 turns, not while protected): a shipment carries up to 20% of each resource, and a convoy of at
least `2 * floor(nw/10000)` sea units goes along and is given away. It is refused if the target is more than 10 times
the sender's networth (50 times within the clan or an ally), is on another era without a gate, or is at war with the
sender's clan. The credit system allows a burst of 5 shipments, then one per hour, and aid to the clan and allies is
free and unlimited outside the closing week.

## 9. Bank and lottery

**Bank** (bank.php, no turns): the loan rate is `7.5 + size` (8.0-9.2), the savings rate `4.0 - size` (2.3-3.5), the
loan cap `nw*50` and the savings cap `nw*100`. No new loans are made in the closing week. Interest is applied **per
turn spent** at `rate/52` (§5), not by real time, and savings earn nothing while protected. Nothing settles at the
round end, because networth already counts `bank/2` and `-loan*2`.

**Lottery** (lottery.php, prom_turns.php:66-104): a ticket costs `round(nw / log25(nw))`, at most 3 per empire, and
the price goes to the jackpot. One draw a day picks `rand(1, 3 * empire rows)`, and the holder of that number wins the
whole jackpot, which resets to 1,000,000,000. If nobody holds it, the jackpot carries over. Tickets are cleared after
each draw, and the jackpot also collects the market tax and expired-lot losses.

## 10. Combat

`pages/military.php`. Six attack types: `standard` and `surprise` use all four unit types; `trparm`, `trplnd`,
`trpfly`, `trpsea` use one type each.

**Who may attack whom:**

- The attacker needs 2 turns and health above 10, and must not be protected or an admin.
- The target must have land, an owner, and not be protected, on vacation, disabled or an admin.
- Different eras need an active `m_gate` effect on either side.
- Not the same clan, not an allied clan; war with the target's clan sets the war flag.
- Networth range: refused if the target is above `nw1 * 20` or (with clans) below `nw1 / 20`; 50 and 5 without
  clans; 50 at war.
- Attack counter: refused at `e_attacks >= 60` (not at war). Each attack adds 2 for the attacker and takes 1 off the
  target; it drops 1 per turn tick, and negative values recover 2 per hour.
- **Desertion** before the attack (not at war): against a target smaller than `nw1/2.5`,
  `revolt = (nw1/nw2)/125`; larger than `nw1*2.5`, `revolt = (nw2/nw1)/100`; halved without clans; capped at 10%.
  Every unit type loses `ceil(units*revolt)`.
- Cost: 2 turns (taken as `war` at war, which adds war tax), then `health -= 8`; a surprise attack costs 5 more.

**Power** (:43-131):

```
off = Σ era1.o_t * sent_t        * mod1(offense) * health1/100
def = Σ era2.d_t * defenders_t   * mod2(defense) * health2/100     // defenders = ceil(0.9*units) if sharing
off *= 1.20 if war;  off *= 1.25 if surprise
ally help (not surprise): each clanmate sharing forces adds ceil(10% of each unit) at their own era power,
    defence modifier and health; total capped at def
towerdef = blddef2 * 450 * min(1, trparm2 / (150*blddef2 + 1));  def += towerdef
win if off > def * 1.05
```

Unit power comes from the **era**, not the race (§12).

**Losses** (applied on both win and loss):

```
omod = sqrt((def - towerdef)/(off + 1)) * (surprise ? 1.2 : 1);  dmod = sqrt(off/(def + 1))
attacker loss_t = min(rand(0, ceil(sent_t * a_t * omod) + 1), sent_t)
defender loss_t = min(rand(0, ceil(def_t * d_t * dmod) + 1), def_t, round(0.9*sent_t) + rand(0, round(0.2*sent_t) + 1))
```

| Unit | a / d (standard, surprise) | a / d (single type) |
|------|----------------------------|---------------------|
| arm | 0.1455 / 0.0805 | 0.1155 / 0.0705 |
| lnd | 0.1285 / 0.0730 | 0.0985 / 0.0530 |
| fly | 0.0788 / 0.0675 | 0.0688 / 0.0445 |
| sea | 0.0650 / 0.0555 | 0.0450 / 0.0355 |

**Land on a win** (:171-198, 315-385). For each building type and freeland: `loss = min(rand(1, ceil(n*pcloss + 2)),
n)`, `gain = ceil(loss*pcgain)`.

| Type | pcloss | pcgain |
|------|--------|--------|
| bldcash, bldpop, bldcost | 0.07 | 0.70 |
| bldtrp | 0.07 | 0.50 |
| bldfood | 0.07 | 0.30 |
| bldwiz | 0.07 | 0.60 |
| blddef | 0.11 | 0.60 |
| freeland | 0.10 | 0 |

Air attacks: `pcloss *= 1.25`, `pcgain *= 0.72`. Land and sea attacks: towers and wizard towers `pcloss *= 1.30`,
`pcgain *= 0.70`, others `pcgain *= 0.90`.

- `standard`: the defender loses `loss` acres and buildings; the attacker gains `loss` acres, `gain` of them as
  captured buildings and the rest as freeland. Only `standard` captures buildings.
- `surprise` and `trparm`: the attacker gets everything as freeland.
- `trplnd`, `trpfly`, `trpsea`: the defender loses `loss` buildings but only `gain` acres (the rest becomes
  freeland); the attacker gains `gain` acres of freeland.
- After a win the attacker gets the 12-hour `m_droptime` effect. A target left with 0 land is killed. Optional score
  (off by default): win `1 + floor((nw2/nw1 - 1)*2)` points (1 if the target is not bigger), loss minus half, kill
  `max(score2/5, 100)`.

## 11. Magic

`classes/prom_spell.php`, `spells/*.php`, `pages/magic.php`. Wizards come from wizard towers (§5), spells cost runes.
Every cast takes 2 turns and needs health of at least 20.

```
cost  = ceil(mult * (land*0.10 + 100 + bldwiz*0.20 * mod(magic) * size))     // precedence as written, see §18
self  = trpwiz * mod(magic) / max(bldwiz, 1)
enemy = (trpwiz1 / ((land1 + land2)/2) * mod1(magic)) / (max(trpwiz2, 1) / land2 * 1.05 * mod2(magic))
failure: lose rand(ceil(1% of wizards), ceil(5% + 1)) wizards
```

Success is a **fixed threshold, with no dice**. Hostile spells follow the attack rules (no protection, eras, clans,
networth range 10x or 30x at war, the attack counter, desertion of wizards only) and cost 6 health, while spying skips
all of that.

| Spell | Target | Cost mult | Succeeds when | Effect |
|-------|--------|-----------|---------------|--------|
| spy | enemy | 1.00 | enemy > 1 | Shows the target's main stats |
| blast | enemy | 2.50 | enemy > 1.15 | Each unit type and wizards −3% (−1% shielded) |
| shield | self | 4.90 | self ≥ 15 | `m_shield` 12 h; if under 9 h left reset to 12 h, else +3 h |
| storm | enemy | 7.25 | enemy > 1.21 | Food −9.12%, cash −12.66% (−3.04% / −4.22% shielded) |
| runes | enemy | 9.50 | enemy > 1.3 | Runes −3% (−1% shielded) |
| struct | enemy | 18.00 | enemy > 1.7 | Each building type −3% (−1% shielded) if it is at least 1% of land (towers 1/150); buildings become freeland |
| food | self | 17.00 | self ≥ 30 | Cash-spell amount / 30 as food |
| cash | self | 17.50 | self ≥ 30 | `round(wiz * health/100 * 65 * (1 + sqrt(bldwiz/land)/2) * mod(magic) / size²)` |
| gate | self | 20.00 | self ≥ 75 | `m_gate` (allows cross-era attacks), timing as shield |
| ungate | self | 14.50 | self ≥ 80 | Ends the gate |
| fight | enemy | 22.50 | self ≥ 50, then enemy > 2.2 | Wizard battle that takes land (below) |
| steal | enemy | 25.75 | enemy > 1.75 | Takes 10-15% of the target's cash (3-5% shielded) |
| advance | self | 47.50 | self ≥ 90, era timer done | Next era; 500-turn timer |
| regress | self | 47.50 | self ≥ 90, era timer done | Previous era (disabled by default) |

**fight**: on a win the caster loses `rand(0, round(5%*w1 + 1))` wizards and the target `rand(0, round(7%*w2 + 1))`
(re-rolled if over 50 times the caster's loss). The target loses `min(rand(1, ceil(n*pc/3 + 2)), n)` of each
building type (pc 0.05 to 0.11, freeland 0.10), all as land going to the caster as freeland. On a loss the rates are
8% and 4%. Shields do not stop it.

## 12. Races, eras, units, buildings

**Races** (prom_race.php:26-151), percent adjustments:

| Race | off | def | build | exp | magic | ind | inc | explore | market | foodcon | runepro | foodpro |
|------|-----|-----|-------|-----|-------|-----|-----|---------|--------|---------|---------|---------|
| 1 Human | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 | 0 |
| 2 Elf | −14 | −2 | −10 | 0 | 18 | −12 | 2 | 12 | 0 | 0 | 12 | −6 |
| 3 Dwarf | 6 | 16 | 16 | −8 | −16 | 12 | 0 | −18 | −8 | 0 | 0 | 0 |
| 4 Troll | 24 | −10 | 8 | 0 | −12 | 0 | 4 | 14 | −12 | 0 | −8 | −8 |
| 5 Gnome | −16 | 10 | 0 | 6 | 0 | −10 | 10 | −12 | 24 | 0 | −12 | 0 |
| 6 Gremlin | 10 | −6 | 0 | 0 | −10 | −14 | −20 | 0 | 8 | 14 | 0 | 18 |
| 7 Orc | 16 | 0 | 4 | −14 | −4 | 8 | 0 | 22 | 0 | −10 | −14 | −8 |
| 8 Drow | 14 | 6 | −12 | −10 | 18 | 0 | 0 | −16 | 0 | 0 | 6 | −6 |
| 9 Goblin | −18 | −16 | 0 | 18 | 0 | 14 | 0 | 0 | −6 | 8 | 0 | 0 |

**Eras** (prom_era.php): Past, Present, Future. Era modifiers: explore 0 / +40 / +80, industry −5 / 0 / +15, runepro
+20 / 0 / 0. Unit power (offence / defence):

| Era | arm | lnd | fly | sea |
|-----|-----|-----|-----|-----|
| Past | 1 / 2 | 3 / 2 | 7 / 5 | 7 / 6 |
| Present | 2 / 1 | 2 / 6 | 5 / 3 | 6 / 8 |
| Future | 1 / 2 | 5 / 2 | 6 / 3 | 7 / 7 |

**Units**:

| Code | Base price | Upkeep / turn | Food / turn | Networth | Factory weight |
|------|------------|---------------|-------------|----------|----------------|
| trparm | 500 | 1 | 0.05 | 1 | 1.2 |
| trplnd | 1000 | 2.5 | 0.03 | 2 | 0.6 |
| trpfly | 2000 | 4 | 0.02 | 4 | 0.3 |
| trpsea | 3000 | 7 | 0.01 | 6 | 0.2 |
| trpwiz | not sold | 0.5 | 0.25 | 2 | grown by wizard towers |
| peasants | | | 0.01 | 3 | |

**Buildings** (one acre each):

| Code | Effect |
|------|--------|
| bldpop | +60 population base (land 2, freeland 5) |
| bldcash | +500 cash a turn; raises per-capita income; 20% weight in market prices; faster market-counter decay |
| bldtrp | Troop factories: output split by the industry percentages (§5) |
| bldcost | Upkeep cut `bldcost/land` (with the expense modifier, max 50%); 80% weight in market prices; refills troop stock |
| bldwiz | Runes and wizards (§5); spell power |
| bldfood | Food (§5); refills food stock |
| blddef | +450 defence each, scaled by `min(1, trparm/(150*blddef))` |
| freeland | 10 food, +5 population base, +100 networth |

Land upkeep is 8 a turn per acre; every acre adds 500 networth.

## 13. Clans

Settings: a member can leave only after 72 h and rejoin after 24 h, unsharing takes 2 h, relation changes after 48 h,
a clan may have 3 alliances and 3 wars, invites last 48 h, and late joining is allowed. The size limit is
`round(10 + live empires/100)`.

- Any unprotected empire can create a clan for free outside the closing week. The name is 8 characters, and members
  join with a shared clan password or an invite.
- There are four roles: leader, assistant and two officers. All four manage relations, the leader and assistant manage
  members and the clan profile, and only the leader changes the top two slots. If the leader's empire goes, the
  assistant takes over, then the richest active member.
- An alliance request becomes mutual on acceptance, and ending one needs 48 h. War is declared one-sided and takes
  effect at once, while peace is a request the other side accepts.
- In play, a clan cannot attack or cast hostile spells on its own members or allies. War widens the networth range,
  lifts the attack limit and desertion, gives +20% offence and costs war tax. Members who share forces lend 10% of
  their units to a defending clanmate (capped at 100% of the defender's own defence) at the price of 10% of their own
  defence.
- The clan forum has topics, sticky and locked flags, and a news topic for officers.
- The clan ranking is the total networth of its members.

## 14. News and messages

- Empire news is an event code (attachments 100-105, magic 201-214, military 300-307, clan 400-428) plus nine numbers.
  It is shown for 7 days and never purged within a round. "Attachment" events carry goods (market proceeds, returns,
  lottery winnings, aid) that are credited when the player next views the page.
- Clan news covers member, rank, relation-request and relation events.
- The public news search shows the last 100 attacks, hostile spells (not spying) and aid.
- Private messages allow a burst of 5, then one per 10 minutes, and one reply per message. Reports go to a moderator
  inbox, deletion is soft, personal notes are stored as a message to oneself, and silenced empires cannot message
  players.

## 15. Accounts

- A user owns empires (1 per round by default). bcrypt passwords via the bundled phpass.
- Signup checks name uniqueness, a typed-twice email against an email ban list, and a typed-twice password. The
  empire gets the starting values, 100 turns and a validation code.
- Email validation is required only after 150 turns, and the game then locks until the code is entered. The code can
  be resent once an hour.
- Sessions are database rows (2 h idle). The whole page runs in one transaction, with lock rows taken by
  `SELECT ... FOR UPDATE` in the header and committed in the footer.
- Moderator and admin are flags on the user. An admin's empire is marked and cannot interact with players.
- Bans are IPv4 mask, IPv6 CIDR and email wildcard entries with expiry and hit counts. There is no automatic
  multi-account detection, so admins compare last IPs and flag empires by hand.
- Vacation protects an empire after 12 h, lasts at least 72 h, gives no turns while away, and is not allowed in the
  closing week.
- Idle removal ("unlinking", `u_id = 0`): new empires idle 3 days, stalled at validation 2 days, active empires 14
  days, dead empires 2 days, self-deleted empires 3 days (at once while protected). Unlinked empires leave their
  clan, market lots and tickets, and appear in the graveyard.

## 16. Rounds and history

- There are three world times: `round_time_begin`, `round_time_closing` and `round_time_end`. Signups are open before
  the closing time. Between closing and end is the **closing week**, with no signups, no clan creation, no vacation
  and no new loans, aid to allies no longer free, and new-empire protection ended for everyone.
- The round ends at `round_time_end`, or early after the closing time if one empire is left.
- Recording history (admin, after the end) writes the round row, unlinks dead and deleted empires, re-ranks, adds
  career stats to users, copies surviving empires and clans into the history tables, and updates each user's average
  and best relative rank (`1 - (rank - 1)/maxrank`).
- The reset truncates every per-round table (empires, news, messages, clans, market, lottery, effects, sessions). It
  keeps users, history, log and bans, resets the jackpot, recreates admin and moderator empires and reschedules turns.

## 17. Admin tools

The admin tools cover users (edit, flags, delete if no empires), empires (flags: multi, disabled, validated,
silenced; delete and undelete; link and unlink; change owner), the empire editor (resources, units, land, race, era),
clans (leader, rename), the market (remove lots), messages (report inbox, read any message), the event log, bans, round
history, round dates and reset, and the ability to play as any empire. Command-line utilities rebuild locks, fix ranks
and IDs, and edit world variables.

## 18. Bugs and quirks

These behaviours should be fixed rather than ported, unless a ruleset wants one on purpose:

1. **Spell cost precedence** (prom_spell.php:24): `mod(magic) * size` multiplies only the wizard-tower term.
2. **Tower defence** counts on every attack type, uses the defender's full infantry (ignoring sharing and health),
   and is left out of the attacker's loss factor but not the defender's.
3. **The defender always loses units**, even when the attack fails.
4. **Health can go negative**: attacks are allowed at 11 health and a surprise attack costs 13.
5. **Costs paid before an abort**: desertion, runes, health and the attack counter are applied before the turns are
   taken; if the turns fail, they are lost anyway.
6. **Small targets are only protected when clans are on** (military.php:499); magic uses a range of a million.
7. **Shield and gate stack forever**: recasting with 9 h or more left adds 3 h without a cap.
8. **An unknown spell name is a fatal error** (includes/magic.php:52: wrong class name).
9. **Building stops on any trouble**, including plain negative cash that is otherwise allowed, so a turn can pass
   with nothing built.
10. **Demolish never checks its own limit**; build and demolish divide by zero if the build-rate modifier is 0.
11. **Aid convoy return code is dead**: the ships sent are always a gift.
12. **Public-market best price** relies on old MySQL `GROUP BY` ordering (pubmarketbuy.php:34); wrong on MySQL 8.
13. **Lottery odds** count every empire row, dead and deleted included; ticket price divides by zero at networth 1.
14. **Bank interest per turn** (`rate/52`), so the effective rate depends on turn speed; savings earn nothing while
    protected, loans always accrue.
15. **Delayed credits**: market proceeds, returns and lottery winnings arrive only when the player views news.
16. **Clan relation checks** (`$flags == ALLY | MUTUAL`, manage/clan.php:60 and others) are always true because of
    operator precedence; one clan action is missing from the lock list.
17. Others: ban hits are recorded on the wrong entry; the search page's offline filter is inverted; the 400 build-rate
    cap is commented out; sharing counts as on while unsharing counts down; the attack counter going negative gives
    targets extra attacks later.

## 19. Patterns not to copy

- **No CSRF protection**: only a method check and a substring Referer check that a crafted URL passes.
- `$_REQUEST` input, mixing GET, POST and cookies.
- **Password change without the current password.**
- **Escaping on input** instead of on output, and not everywhere: stored XSS in the self-delete reason (shown to
  admins) and the admin clan rename; unanchored URL and email regexes let `javascript:` links through.
- No session ID change at login, no HttpOnly, Secure or SameSite cookie flags, no login throttling, and different
  errors for unknown user and wrong password.
- Validation and delete codes from `md5(uniqid(mt_rand()))`, compared with `!=`, one code for both uses.
- SQL assembled by string concatenation for limits, `IN` lists and filters (values are mostly bound).
- `TRUNCATE` in the reset, which commits implicitly; history recording that is neither atomic nor idempotent.
- Admins can delete the audit log, read all private messages and play as any empire; admin-made users get a fixed
  default password.
- Global state, constants for config, `exit` mid-page, `do { } while (0)` for control flow, HTML built inside the
  turn code.
- Turn processing on anonymous page loads with `ignore_user_abort` and no time limit.

## 20. What to keep: mapping to RealmForge

**Keep (as concepts, rewritten):**

- The **per-turn tick** of §5 as the `baronies` ruleset's `tick()`: savings and loan interest, income, upkeep, factory
  output, food, health, population, the trouble penalty. Every number moves to the ruleset's `config.php` (the
  `baronies` package lives in the add-ons repository, Dragonsys/rf-modules, not in this one).
- **Networth** and the **size factor** as the shared score and the brake on big empires.
- The **scheduler shape**: set-based SQL per interval, catch-up of missed intervals, daily and hourly jobs. RealmForge
  already has this (`src/Core/Scheduler.php`), and the normal, hourly and daily jobs become tasks.
- **Effects table** with time-based and turn-based expiry.
- **Turn bank**: a cap plus stored overflow.
- **Combat**: the power formula with modifiers, health and towers, the 1.05 win margin, random losses with caps,
  land and building capture by type, attack counters, networth range and desertion.
- **Markets**: the private market with per-empire stock and sell limits, and the public market with delayed arrival,
  expiry with loss, and a tax feeding the jackpot.
- **Clans** as the base for alliances (decided 2026-12-10: treaties replace clans; the engine has both treaties, in
  `DiplomacyService`, and alliances, in `AllianceService`, and a ruleset may switch alliances off).
- **Round phases** including the closing week, unlinking idle empires, the graveyard, and the history tables.
- **Page-wide transaction with lock rows**: RealmForge's `Database::transaction()` plus `SELECT ... FOR UPDATE` on
  the empire rows gives the same guarantee.

**Change:**

- Credit market proceeds, returns, aid and lottery wins **in the same transaction** instead of through news
  attachments.
- Make bank interest time-based, or say plainly that it is per turn, and settle or ignore the bank at the round end on
  purpose.
- Fix the bugs in §18.
- One `empires` row plus `empire_resources`, `empire_land`, `empire_units` and `empire_buildings` rows instead of 75
  columns, so each ruleset can name its own land, units and buildings.
- News as typed events with a JSON payload instead of nine numeric slots.
- Real CSRF tokens, escaping on output, `password_hash`, `random_bytes` codes with `hash_equals`, session ID change at
  login, rate-limited login and actions (RealmForge's phase 1 already provides most of this).

**Drop or postpone:**

- Races and eras as Promisance has them: `baronies` has neither; `glassfalcon` gets its own races in its ruleset
  (plan phase 10).
- Spells: `baronies` has espionage ops instead (the op system, phase 6); `glassfalcon` gets its own spells.
- Lottery and bank in `baronies` (the shared `bank` feature, from engine 0.3.0, is there if it wants one; the
  `sovereign` ruleset has bonds, a bank and a lottery, plan phase 11).
- Page-load turn processing without cron; the in-game guide; styles; BBCode.

**Mapping the Promisance economy onto `baronies`** (the proposal made before phase 3). The plan's land types are
farmland, mines, towns, barracks, labs and fortified zones, and its units are infantry, armour, aircraft and missiles:

| Promisance | `baronies` | Note |
|------------|----------|------|
| bldfood | farmland | Food |
| bldcash | mines | Gold income |
| bldpop | towns | Population and taxes |
| bldtrp | barracks | Troop output, split by percentages |
| bldwiz | labs | Research instead of runes and wizards |
| blddef | fortified zones | Tower defence |
| bldcost | none | Open question: drop it, or fold the upkeep cut into barracks |
| trparm / trplnd / trpfly / trpsea | infantry / armour / aircraft / missiles | Rock-paper-scissors matrix replaces era unit power |
| health | popular support / military morale | The plan's "out of balance" penalty |
| attack types | standard / raid / guerrilla / nuclear | `standard` keeps the land rules; the others are new |

Questions that were open before phase 3 (the `baronies` ruleset in the add-ons repository has the answers):

1. Does `baronies` keep a private market with per-empire stock, or a simpler fixed-price shop?
2. Is the turn rate Promisance's 1 every 10 minutes (144 a day, cap 250) or the plan's 40 a day with a cap of 100?
3. Does `bldcost` (upkeep cut) survive, and as what?
4. Bank in `baronies`: keep loans as the overdraft (negative cash rolls into the loan), or drop them?
