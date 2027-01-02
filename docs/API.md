# JSON API

Every RealmForge server answers a JSON API at `/api/v1`, so players can write their own tools and a mobile client is
possible. It reads the same game and runs the same engine calls as the web pages: each action is one transaction.

The API's paths are fixed. A ruleset's `paths` section ([RULESETS.md](RULESETS.md#paths)) renames only the web pages
and never `/api/v1`.

## Tokens

A player makes personal tokens on the **API tokens** page (`/account/tokens`), up to five at a time. A token looks
like `rf_` followed by 40 hex digits. It is shown once: the server keeps only a fingerprint (its SHA-256 hash). Send it
with every call:

```
Authorization: Bearer rf_0123456789abcdef0123456789abcdef01234567
```

A token can do anything its player can do in the game, so keep it secret, and delete it on the tokens page when a
program no longer needs it. Tokens stop working while their player is banned or locked, and an admin's password reset
or "sign out everywhere" deletes them.

## Limits

Each token may make `api.per_minute` calls a minute (60 by default, and the admin sets it under **Settings**). Every
answer to a call made with a valid token carries `X-RateLimit-Limit` and `X-RateLimit-Remaining`. Past the limit the
answer is `429` with `Retry-After` (the seconds left in the minute). The admin can turn the API off (`api.enabled`).
Every call but `GET /api/v1` then answers `404` with `api_off`, and `GET /api/v1` says `"enabled": false`.

## Answers

Answers are JSON objects. A refusal has a `4xx` status and says why:

```json
{"error": "not_enough", "message": "You need 120 Gold but have 80."}
```

| Status | Meaning |
|--------|---------|
| 200 | Done; the object holds the result |
| 401 | No token, or an unknown one (`bad_token`) |
| 404 | No such address (`not_found`), a round id that is not a number (`no_such_round`), the API is off (`api_off`), or no game is running on this server (`no_game`) |
| 405 | The address does not take this method (`not_allowed`) |
| 409 | An action with the same `Idempotency-Key` is still running (`in_progress`) |
| 422 | The game refused (`error` is the same key the web pages use), no round is running (`no_round`) or it has ended (`round_closed`), or a parameter is wrong (`bad_param`, `bad_json`, `no_action`) |
| 429 | Too many calls this minute (`rate_limited`) |
| 503 | The server has database migrations waiting, or an admin is restoring a backup, and the game is being updated (`updating`; `Retry-After` is 300) |

A round id that is a number but names no round gets empty `results` and `hall_of_fame`, and a null `round`.

An empire that has fallen (see [Defeat and starting over](RULESETS.md#defeat-and-starting-over)) is refused with
`empire_out` on every action that changes it, except `restart` and `abdicate`. Every action aimed at it, by an attack,
op, aid, trade deal, treaty, alliance invitation or ruleset action, is refused with `target_out`. It stays readable,
and `me` shows its `status`.

## Reading

| Call | Answers |
|------|---------|
| `GET /api/v1` | The API version and limits; needs no token |
| `GET /api/v1/me` | `player` (`user_id`, `username`), the `round`, `unread_messages`, and the player's `empire` in it (null before founding or without a round; then the answer has only these four keys). The `empire` has its `empire_id`, `name`, `score`, `turns`, `protected_turns`, `population`, `race`, `unrest`, `tax_rate`, `resources`, `land`, `buildings` and `units`, its `turns_cap` (null when the game banks no turns: the `max`, the warning mark `warn_at`, whether turns are `near` the cap or `full`, and the seconds until `full_in`) and whether the `turns_reminder` is on, its `clock` (null without a `pace.clock`: the `unit`, turns or minutes, the turns `left`, `per_day`, `resets_at` (when the next day's turns arrive) and `shows_at`, the story's time as minutes after midnight, or null), its `meters` when the game has any, its learned `op_groups`, its `op_tier`, its `settings`, its `unsettled_land`, its `networth` and its `ranking_columns`, its `workers` and their `skills` (job => skill), its `idle` people, the buildings under way in `construction` (each with an `id`, `building`, `count`, turns `left` and the `cost` paid) and its `free_land` when buildings take acres, its `debt` per resource and `auto_pay_debt`, and whether it is in play: its `status` (`active`, `dead` or `out`), when and why it fell (`out_at`, `out_reason`: a key the ruleset words), how many times it has started again (`restarts`), `restart` (null while it is in play; otherwise `allowed` (the game lets it start again and it has starts left), `reason` (null, or why not yet or at all: `restart_off`, `restart_limit` or `restart_wait`), `at` (the time its cooldown ends) and `left` (starts left)) and `abdicate` (null, or `dead` or `out`: the state it may give itself up to). Beside `empire`, the answer has the round's `pools` (key => amount; null without pools), the `bank` (null without one: the empire's `holdings` and today's `rates` per holding), `raiders` (null without raider camps: the round's `camps` and what the empire last saw of each, `known`: `units`, `loot`, `land`, `seen_at` and `source`, scout or raid), `shared_tax_rate` (null without a shared tax), `offers` (null without offers: the open offers, soonest to close first, each `offer_id`, `kind`, `params`, `price`, `gives`, `posted_at` and `expires_at`) and `titles` (null without daily titles: the round's `holders`, each `title`, `owner`, `name`, `id`, `since`, `days` and `points`, and the empire's own title `points`; days and points are null while hidden until the round ends), and the empire's `alliance` (null without one; left out when the ruleset has alliances off), `treaties`, `deals`, `listings`, world `market` prices, `outgoing` attacks, its latest `reports` about other empires (each `kind`, battle or op, its `id`, the time it was made `at`, its `age` in seconds, whether it is `stale`, the `target` and the `report`), calendar `plans`, `queued_actions` (the ruleset's actions waiting for their time), recent `news`, what the empire can `afford` (`buildings`, `units` and world-market `goods`, key => entry, and `land`, one entry or null without a land market; each entry the price of one with every modifier applied, `each`, the most it can buy now, `max`, and what it lacks for one, `short`, resource => amount) and the `modifiers` in force (`totals`, modifier => total: a multiplier, or for a `+` bonus a number to add; and `sources`, each part with its `kind`, race, building, setting, rule (the ruleset's own), round (a round modifier every empire gets: the `key` is `round:<key>`, with its `name` when the ruleset words it), effect or treaty, its `key`, the `count` of buildings, the `modifier` and `value`, whether another empire put it on, `hostile`, when it ends, `expires_at`, and a treaty's `partner` and `partner_name`) |
| `GET /api/v1/round` | The running `round` (`round_id`, `name`, `number`, `ruleset`, `starts_at`, `ends_at`), or null, and its `sections`: the same settings as the public Round page (`/round`), or an empty list without a round. Each section has a `key`, a `title`, a `note` (null, or a line the ruleset adds) and its `rows`; each row has a `key`, a `label`, the `value` as the page words it and `data`, the number, boolean, list or map behind it. A game shows only the sections its ruleset uses. The empire family's are `round` (name, `status` of `pending` (a tournament in its sign-up window, or a round that starts later), `running` or `over`, `starts`, `ends` or, once over, `ended`, `reason` and `winner`, the `ruleset` with its version and the `engine`), `pace` (by the turn model: turns, action turns or actions a day, the most stored, the start, protection and what it blocks, the daily `clock`, the length of a game day, the `nightly` hour), `season` (first, only when the round has one: the `season` row with its `key`, `name`, `tournament` and `signup_hours`; for a tournament also `signup`, with `open` and `starts_at`, and `tournament`, the rules), `modifiers` (the round modifiers it was started with, after `pace`, only when it has any: each row's `key` is the modifier's, its `label` its name, its `value` its description and its `data` the key), `limits` (attacks sent and received a day, `attack_types`, the `score_ratio` a target needs, `op_types` and `ops_per_day`, `alliance_size` (not with alliances off), `max_wars`), `features` (what is switched on or off, among them `alliances`, `aid` (on only while a treaty type allows it too) and `messages` (players writing to each other): each row's `data` is true or false), `events` (round-wide random events, only when the ruleset has them: `year_days` and `per_year`, then `struck_none`, or a `struck` row for each event that has struck, newest first: its `label` is the event's name, its `value` the round day it was due and its `data` the `year`, `slot`, `event`, `day`, `struck_at` and `hit`, the number of empires it hit; events still to come are not shown), `join` (`joining`: open, or closed and why, `close_below`, `close_days_left` and `late`, a late empire's smaller start), `end` (`ends_on_day`, `remaining`, `days_left` and, with a goal, `goal` (its `key`, `name`, `kind`, `measure` and `target`) and `goal_rule`, how it is won) and `defeat` (what makes an empire fall, whether it may start again, give up or sit idle) |
| `GET /api/v1/rankings` | The running round's `rankings` (empires in play only) and `fallen`, the empires that left play, latest first, each with `empire_id`, `name`, `status`, `reason`, `at`, `score`, `land`, `population` and `race` (empty when the ruleset hides them with `defeat.rankings`); each ranking has its `networth` and the ruleset's `columns` (and, with daily titles, the `titles` it holds and its `title_points`, left out while `rounds.hide_points` hides them); `?sort=` orders them by `score`, `networth`, `land`, `population`, `points` (title points; score while they are hidden) or a column key, and without it by what the round is ranked by (the measure of a `best` round goal; otherwise title points with `rounds.rank_by: points` unless they are hidden; otherwise score) |
| `GET /api/v1/map` | Only for a ruleset with a `map` section: the running round's `map` (`round_id`, `kind`, `width`, `height`, `neighbours`, `terrain` (key => `name`, `color`), `places` (each with `key`, `seq`, `x`, `y`, `terrain`, `name`, `terrain_name` and `occupants`: `kind`, `ref`, `name`, `mine`, `owner`; and, in a game whose family says who holds a place (an Orders ruleset with a `placeOwners()` hook), `holder`: null or the holder's `kind`, `ref`, `name`, `mine`, `tone` and `label`, public, so it is there for a place seen before but out of sight), `links` (graph maps: `a`, `b`, `weight`, each pair once), `you` (the key of the caller's own place, or null; null too for a player who stands in many places, such as an Orders side, whose own units are the occupants marked `mine`), `fog` (`mode` `none`, `radius`, `explored` or `custom`, and `radius`) and `counts`), or null without a round; with fog, `places` holds only the places the caller may see (each has `visible`: false for a place seen before, which has no `occupants`), `links` only those between them, and the counts are of what is shown; a caller with no empire sees none; with `?place=<key>`, `place` is that place with its `neighbours` (each with its `weight`), otherwise null. An unknown place, or one the fog hides, is the refusal `no_such_place`. It is the same view as the Map page, and `empire.place` in `me` (key, name, terrain, terrain name, `x`, `y`; null without a map or off it) agrees with it |
| `GET /api/v1/news` | The running round's public `news` |
| `GET /api/v1/rounds` | Past `rounds`, latest first, each with its `round_id`, `name` and `number`, the `ruleset` it was played with (a server may have switched since) and its `end_reason` (`time`, `admin`, `remaining`, `goal`, or the key the game gave; null for a round that ended before 0.4.0). A round a player's action ended shows in `me`'s `round` with its end moved to the time of the action, and is then over |
| `GET /api/v1/rounds/{id}/results` | A past round's final standings (`results`), each with its `details` (land, population, net worth, race and more; and a `note`, the lang key of the short note the ruleset gave the empire, when it gave one), and the `round` they belong to (`round_id`, `name`, `number`; null when there is no such round) |
| `GET /api/v1/rounds/{id}/hall-of-fame` | A past round's `hall_of_fame`, by category, whose empire entries carry the same `note` in their `details` when the ruleset gave one, and the same `round` |
| `GET /api/v1/targets` | The War page's list of other empires (`targets`: each `empire_id`, `uid` (the id of the player who owns it), `name`, `rank`, `score`, `land`, whether it is `protected`, out of attack `range` or a `friend`, whether you are at `war` with it, what the rankings page shows of it (`population`, `networth`, `race`, `titles`, `title_points` and the ruleset's ranking `columns`, less what the ruleset's `rankings.hide` hides; a ruleset class may add public fields of its own, which never replace these) and, with a map, its `distance` in steps (link weights on a graph) and `reach`: true when you may act on it from where you stand, false when not) and the `filters` used: `?hide=` (comma-separated: `protected`, `range`, `friends`, `idle`, `reach`) and `?sort=` (`rank`, `score`, `land` or `distance`), or without them the player's kept filters. `reach` hides the empires not known to be in reach; `distance` sorts the nearest first. Without a map, or when you or the empire stand nowhere, `distance` is null and `reach` true. Where fog hides an empire's place both are null (the rankings still show it) |
| `GET /api/v1/actions` | Every action's name and the parameters it reads |

**Nations.** With `diplomacy.nations.enabled` on, `GET /api/v1/me` also has `nation`: null without an alliance, else `enabled`, `voting`
(members elect), `title` (the ruleset's word for the leader), `leader_id`, `leader_since`, `term_ends` (null without a term), `election` (null,
or the open one: `election_id`, `kind` (`term`, `vacancy` or `confidence`), `opened_at`, `closes_at`, `candidates` (each `empire_id`, `name`,
`votes`), `voted` and `members` (counts), `my_vote` (an empire id or null) and `standing`) and `motions` (null where no-confidence motions are
off, else `filed`, `needed` and `mine`). With `relations` on too it has `alliance_relations` (the alliance's pending and active wars and
treaties: `relation_id`, `kind` (`war` or `treaty`), `type`, `other_id`, `other`, `other_tag`, `proposed_by_me`, `status` (`pending` or `active`),
`proposed_at`, `started_at` and `binding_until`) and `alliances` (the round's alliances with their `alliance_id`, `name`, `tag`, `members` and
`score`, to pick a target for a war or treaty). The `alliance` entry carries `leader_since` and `home_server` (null: reserved for play between
servers, unused). A game with nations off leaves these keys out and refuses the actions with `nations_off` or `relations_off`.

**Group attacks.** With `combat.group.enabled` on, `GET /api/v1/me` also has `group_attacks` (null otherwise): the `types` that may be
grouped, the `settings` (`window_minutes`, `min_members`, `max_members`, `partners`, `nations`, `share`, `turns`, `launch_early`, `cancel`), `mine`
(the `group_id` of the group the empire is in, or null), `mates` (alliance mates who could join) and `open`, the groups of the empire's
alliance that are open. Each has `group_id`, `opener_id`, `opener`, `type`, `target` (`kind` `empire` or `alliance`, `id`, `name`), `launch_at`,
`seconds_left`, `members` (each `empire_id`, `name`, `units` and `strength`), `pooled` (all the units), `strength`, `joined`, `mine` (the
opener), `can_join`, `blocked` (null, or `key` and `params` of the refusal that stops this empire joining), `can_launch`, `can_cancel` and
`cost` (the turns joining costs). A game without group attacks leaves the key null and refuses the actions with `group_off`.

## Actions

`POST /api/v1/actions/{name}` with the parameters as one JSON object (`Content-Type: application/json`). Numbers may
be JSON numbers or strings of digits, and `units`, `resources`, `gives` and `wants` are objects of key to count, such as
`{"soldier": 20}`. Which actions a game allows depends on its ruleset, so a game without combat refuses `attack`, and
so on.

To make a retry safe, send an `Idempotency-Key` header (1 to 64 letters, digits and `_ . : -`) with an action. A repeat
with the same key from the same token runs nothing and gets the first answer again, with the same status and the header
`Idempotent-Replayed: true`. A repeat while the first is still running gets 409 `in_progress`, a key already used for
another action gets 422 `key_reused`, and a malformed key gets 422 `bad_param`. A refusal is kept and replayed like any
answer, but after a server error the key is freed, so a retry with it runs. Keys are kept for a day. Without the header
an action runs each time it is sent.

| Action | Parameters | Does |
|--------|------------|------|
| `found` | `name`, `choices` (such as `{"race": "human"}`) | Found the player's empire in the running round. Refused with `join_closed` (`why` `few` or `days_left`, and `n`) when the ruleset's `round.join` rules have closed joining, or (`why` `started`) when a tournament has begun. In a tournament's sign-up window it is the only action that works (the round is `pending`); the empire starts when the round does |
| `turns` | `action` (blank for an ordinary turn), `times` | Spend turns. Refused with `not_ticking` when the game's clock does not tick (spending a turn runs nothing; the turns pay for attacks, ops and actions) |
| `build` | `building`, `count` | Build, or start building when the building takes turns |
| `cancel_build` | `queue` (an `id` from `construction`) | Stop a building under way, for all its cost back |
| `demolish` | `building`, `count` | Pull buildings down, for the ruleset's refund |
| `hire`, `fire` | `job`, `count` | Put idle people to work in a job, or send workers back |
| `offers` | none | The open offers, as `offers` (refused with `no_offers` where the ruleset has none) |
| `accept_offer` | `offer` | Take an offer: pays its price, gives what it promises and runs its action in one step; answers `kind`, what was `paid`, what it `gave`, its `effects` and the action's `result` (refused with `no_offer`, `offer_closed`, `offer_expired` or `not_enough`) |
| `decline_offer` | `offer` | Turn an offer down |
| `deposit`, `withdraw` | `account`, `amount` | Move resources into a bank account and back; answers with what arrived (`received`) |
| `invest` | `holding`, `amount` | Buy a bank holding for its term; answers with its `holding_id` |
| `cash_in` | `holding` (its id) | Cash a holding in: its amount, plus its interest once the term is over (`paid`, `interest`, `resource`, `early`) |
| `pay_debt` | `resource`, `amount` | Pay up to that much of the empire's upkeep debt in a resource |
| `auto_pay` | `on` (1 or 0) | Turn auto-pay of debt on or off |
| `train`, `release` | `unit`, `count` | Train or release units |
| `buy_land` | `land_type`, `acres` | Buy land from the land market |
| `release_land` | `land_type`, `acres` | Give up land of a type that may be released, for nothing |
| `tax` | `rate` | Set the tax rate |
| `set_setting` | `setting`, `value` (shares: target => percent; a rate; or the option chosen) | Change one of the empire's settings |
| `settle` | `land` (land type => acres) | Give unsettled acres their land types |
| `send_order` | `order`, `units` | Send units on an order |
| `attack` | `target` (an empire id), `type`, `units` (none for an attack type without a battle) | Attack; answers the `battle` report, or null while the army is on its way, and the `turns` it cost (rolled, when the type's cost is a range) |
| `restart` | `choices` (such as `{"race": "human"}`) | Start the fallen empire again as a new one, where the game allows it (refused with `not_out`, `restart_off`, `restart_limit` or `restart_wait`, with the time in `until`) |
| `abdicate` | `confirm` (true) | Give the empire up, where the game allows it (`abdicate_off` otherwise; `confirm_needed` without `confirm`) |
| `leave_protection` | none | Give up the empire's new-empire protection early, where the game allows it |
| `turns_reminder` | `on` (1 or 0) | Turn on or off the inbox reminder when stored turns are nearly full |
| `target_filters` | `hide` (a list of `protected`, `range`, `friends`, `idle`, `reach`), `sort` (`rank`, `score`, `land` or `distance`) | Keep the player's filters for the War page's target list; answers the `filters` kept |
| `raid` | `camp`, `type` (an attack type with `target: raiders`), `units` | Raid a raider camp; answers the `battle` report, with the `gains` (loot) and `land` taken, and the `turns` it cost |
| `scout` | `op` (an op with `target: raiders`), `camp` | Scout a raider camp; answers the op's `result`, with the camp's `units`, `loot` and `land` under `camp`, and the `turns` it cost |
| `cast` | `op`, `target` (when the op has one) | Cast a spell or run a covert op; answers the op's `result` (for an op with a delay: `queued` and `due_at`) |
| `op_chance` | `op`, `target` | The chance the op would work on the target now, as a `band` from 0 (hopeless) to 7 (all but sure); nothing is paid |
| `learn_group` | `group` | Learn an op group (a spell book) for good |
| `act` | `action`, and as the action reads them: `target`, `item`, `amount` | One of the ruleset's own actions; answers its `result`; for one that waits, `result` is `{"queued": true, "due_at": ...}` (`due_at` null: the nightly run) |
| `plan`, `cancel_plan` | `day`, `slot`, and for `plan`: `action`, `units`, `target`, and for a build, training, deal or treaty plan `count`, `gives`, `wants`, `terms` | Plan or cancel a calendar day's action; `plan` answers the `day` it went to |
| `propose_treaty` | `target`, `type`, `terms` (optional: term => value, within a type's `custom` bounds) | Propose a treaty |
| `accept_treaty`, `decline_treaty`, `withdraw_treaty`, `end_treaty` | `treaty` | Answer, withdraw or end a treaty |
| `declare_war`, `end_war` | `target` | Declare or end a war (a war on an empire you are already at war with, whichever side declared it, is refused with `at_war`) |
| `send_aid` | `target`, `resources`, `units` | Send aid to a partner (refused with `aid_off` when the ruleset has `diplomacy.aid` off) |
| `create_alliance` | `name`, `tag` | Found an alliance. All six alliance actions (this one, `invite`, `remove_member`, `join_alliance`, `decline_invite` and `leave_alliance`) are refused with `alliances_off` when the ruleset has `diplomacy.alliances` off |
| `invite`, `remove_member` | `empire` | Invite or remove an empire (the leader) |
| `join_alliance`, `decline_invite` | `alliance` | Join, or turn down, an alliance that invited the empire |
| `leave_alliance` | | Leave the alliance |
| `stand_for_leader`, `no_confidence` | | With `diplomacy.nations` on and `election` set to `vote`: stand in the alliance's open election; file a motion of no confidence in the leader (refused with `no_confidence_off` when the ruleset sets no `no_confidence`, `election_open` while an election is open, `motion_filed` the second time and `leader_motion` for the leader). Both are refused with `nations_off` otherwise |
| `vote_leader` | `empire` | Vote in the alliance's open election for a member who stands (`no_election`, `not_standing`); a later vote replaces the earlier one while the election is open |
| `declare_alliance_war`, `end_alliance_war` | `alliance` | The leader of an alliance declares war on another alliance, or ends one it declared (`alliance_not_at_war`); the war counts against `max_wars` and every member of both alliances is at war with the other side. Needs `diplomacy.nations` with `relations` on, else `relations_off` |
| `propose_alliance_treaty` | `alliance`, `type` | The leader offers a treaty of one of the ruleset's types to another alliance's leader (`treaty_exists`, `treaty_in_force`, `at_war`, `treaty_requires`, `same_alliance`, `no_such_alliance`) |
| `accept_alliance_treaty`, `decline_alliance_treaty`, `withdraw_alliance_treaty`, `end_alliance_treaty` | `relation` | The other leader answers an offer; the proposer withdraws it; either leader ends a treaty once its `binding_hours` have passed (`treaty_binding`, `no_treaty`) |
| `open_group_attack` | `type`, `units`, and `target` (an empire id) or, where `combat.group.nations` allows, `alliance` (an alliance id) | Open a group attack of your alliance (see [group attacks](RULESETS.md#group-attacks)); your units leave home and are held in it. Answers the `group_id` and the `turns` it cost. Refused with `group_off` (a game without group attacks), `group_type` (the type may not be grouped), `group_in` (you are in a group), `no_alliance` and the refusals of an attack of your own |
| `join_group_attack` | `group`, `units` | Join an open group attack of your alliance (or of a treaty partner, with `combat.group.partners`), committing the units; answers the `turns` it cost. Also `no_group`, `group_closed` (its window is over), `group_full`, `group_not_yours`, `group_in` |
| `leave_group_attack` | `group` | Leave a group you joined before it launches; your units come home (the opener calls the group off instead: `group_opener`). `group_not_in` |
| `launch_group_attack` | `group` | The opener launches early once `min_members` are in; answers the opener's `battle` report (null when too few could fight, and the group was called off) and `turns` 0. `group_not_opener`, `group_too_few`, `group_no_early` |
| `cancel_group_attack` | `group` | The opener calls the group off; every member's units come home (`group_no_cancel` where the ruleset forbids it) |
| `market_buy`, `market_sell` | `resource`, `amount` | Trade with the world market (a resource with `trade: false` is refused with `not_tradable`, as it is in listings and trade deals) |
| `list_goods` | `resource`, `amount`, `price` | Offer goods to other players |
| `buy_listing` | `order`, `amount` | Buy from another player's listing |
| `cancel_listing` | `order` | Take a listing back |
| `offer_deal` | `target`, `gives`, `wants` | Offer a trade deal |
| `accept_deal`, `decline_deal`, `withdraw_deal` | `deal` | Answer or withdraw a deal |
| `send_message` | `to` (a player id), `subject`, `body` | Start a conversation; answers its `message_id`, which is also the thread's id. Refused with `messages_off` when the ruleset has `messages.players` off, as `reply_message` is; reading and deleting, `inbox`, `threads` and the unread count work as before, so the game's own notices still come |
| `threads` | | The player's conversations, the latest reply first; the notices thread has a null `other_id` |
| `read_thread` | `thread` | A conversation's messages, oldest first (marks them read) |
| `reply_message` | `thread`, `body` | Answer a conversation (not the notices thread) |
| `delete_thread` | `thread` | Delete the player's copy of a conversation |
| `inbox` | | The player's `inbox` and `sent` messages, one by one |
| `read_message`, `delete_message` | `message` | Read or delete one message |

An action with nothing to report answers `{"ok": true}`, and the others answer what they made or cost, such as
`{"empire_id": 7, "turns": 48, "score": 720}` or `{"deal_id": 12}`.

## Orders games

A game of the Orders family (see [ORDERS_PLAN.md](ORDERS_PLAN.md)) has sides and units where an Empire game has empires, so it answers a different set of calls. Everything in [Tokens](#tokens), [Limits](#limits) and [Answers](#answers) holds, and so does the `Idempotency-Key` header. Nothing here ever shows another side's orders for the open turn: each call finds the caller's own side from the token.

| Call | Answers |
|------|---------|
| `GET /api/v1/me` | The `player`, the `round`, the open `turn` and the caller's `side`, where an Empire game has an `empire` (and no `unread_messages`): `side_id`, `name`, `seat`, `status` (`active`, `dormant` or `out`), `score`, `rank`, its `units` (`unit_id`, `type`, `name`, `place`, `power`, `can_move`, `moves` and `reach`, the places the unit may be ordered to) its `orders` for the open turn and the `side_orders` it gave as a whole (below); `side` is null before joining. The `turn` is the one `GET /api/v1/turn` gives |
| `GET /api/v1/turn` | The open `turn`, or null: `turn_no`, `status`, `opens_at`, `deadline`, `seconds_left`, `orders_open` (false once the lock before the deadline has begun), and `ordered` and `units`, how many of the caller's units have an order and how many it has (both null before joining) |
| `GET /api/v1/orders` | `turn_no`, the caller's own `orders` for the open turn, one per unit that has one: `unit`, `type` (`hold`, `move`, `support`, or a ruleset's own), `to`, `at` or `from` and `to` as the type reads them, `retreat` when given, `revision` and `updated_at`, and `side_orders`, the orders the side gave as a whole with no unit to carry them (a ruleset's extra types with side scope), each with its `slot`, `type`, `place` and `extra` when it has them, `revision` and `updated_at`. Refused with `no_side` before joining |
| `GET /api/v1/reports` | `reports`, the caller's side's reports, newest first: `turn_no`, `resolved_at` and a `summary` (`moved`, `bounced`, `dislodged`, `destroyed`: what the side saw). Refused with `no_side` before joining |
| `GET /api/v1/reports/{turn}` | One report of the caller's own side, never another's: `turn`, `resolved_at`, `summary`, `orders` (each of the side's own units with what it was given, what was applied and why it changed, and the `outcome`: `held`, `moved`, `bounced`, `supported`, `cut`, `void`, `retreated` or `destroyed`, with who or what stopped it, cut it or pushed it out when the side could see), `seen` (events of the rest of the board that were in sight at the start or the end of the turn, with `place_a` and `place_b` null where the side could not see the place, the `who` of each, and the `order` behind it as the ruleset's `reports.reveal` allows), `side_orders` (the orders the side gave as a whole, each with its `slot`, `type`, `place` and `extra`), `changes` (the units the ruleset's settle hook gave the side or took from it: `kind` `create` or `remove`, `unit`, `type`, `name` and `place`, always listed whatever the fog), `board` (what the side sees now), `notes`, `score`, `rank` and `next_deadline` (null after the last turn). A turn the side has no report for, or one that is not a number, is `no_such_turn` |

Actions (all of them are the caller's own side; a unit that is another side's is `not_your_unit`):

| Action | Parameters | Does |
|--------|------------|------|
| `join` | `name`, `seat` (in a ruleset with seats), `choices` | Join the running round as a new side; answers `side_id`, `name`, `seat` and the ids of its `units`. Refused with `already_joined`, `no_such_seat`, `seat_taken`, `bad_side_name`, `side_name_taken`, `join_closed` (`why` `over` or `full`) or `map_full` (no free place for the new side's units) |
| `set_order` | `unit`, `type`, and as the type reads them `to`, `at`, `from`, `retreat` (a list of places) | Write or replace one unit's order; answers it as `order`. A `hold` takes no place, a `move` takes `to`, a `support` of a unit that holds takes `at`, and a `support` of a move takes `from` and `to`. An order of a type the ruleset added (`orders.extra`) takes its place as `to` or `at` according to the type's `place` setting: none for `none`, a place next to the unit for `adjacent` (`place_needed`, `bad_place`, `not_adjacent` and `blocked_terrain` as for a move), any place of the map for `any`; `bad_place` when a `none` type is given one |
| `set_orders` | `orders` (a list of up to 500 objects like the above, each with its `unit`) | Write several in one transaction: all of them or none, and a unit twice in one request is `bad_order`. Answers `orders` |
| `clear_order` | `unit` | Take one order back so the unit holds; answers `cleared` (0 or 1) |
| `clear_orders` | | Take every order of the open turn back, those of its units and those it gave as a whole; answers `cleared` |
| `set_side_order` | `type`, `place`, `extra` (an object), `slot` | Give an order of a type the ruleset declared with `scope: side`, which no unit carries; answers it as `order`, with its `slot`. `place` is needed, optional or not allowed as the type's `place` setting says, and `slot` (1 up) names the slot to replace; with none, the order goes in the first free slot (or is returned as it is when the side has it already). A type may be given `per_turn` times |
| `clear_side_order` | `slot` | Take back the side's order in that slot; answers `cleared` (0 or 1) |
| `rename_unit` | `unit`, `name` (blank clears it) | Name a unit, in a ruleset with `sides.rename_units`; refused with `not_allowed` otherwise; answers `unit` and `name` |

An order is checked as it is written, against what the writer can know (the unit, the places, the terrain and who is next to whom), and never against who stands where. The refusals are `no_side`, `side_out`, `turn_closed` (the lock before the deadline has begun, or the turn is being settled), `not_your_unit`, `unit_gone`, `bad_order`, `bad_place`, `not_adjacent`, `blocked_terrain`, `cannot_move`, `support_off` and `too_many_choices`, and, for an order of the side as a whole, `place_needed` (the type needs a place and none was given) and `too_many_orders` (the side has the type's `per_turn` orders already, or there is no such slot; `max` is the limit). A refusal that names a place (`bad_place`, `not_adjacent`, `blocked_terrain`) words it by its name as the map shows it, so the `message` reads "Plain 12 is not next to the unit." and not "3_2 is not next to the unit."; the answer is still `error` and `message`, with the same `error` key.

The other reads answer in an Orders game too, with sides in place of empires. `GET /api/v1/round` has one section, `pace`, with the `turn_hour` and the `turn_length`. `GET /api/v1/rankings` lists each side with its `rank` (sides that are level share one), `side_id`, `name`, `status`, `score` and the `units` it holds under `columns`, and takes `?sort=units`; its `fallen` is always empty. `news`, `rounds` and a past round's `results` and `hall-of-fame`, `map` (above) and `actions` work as they do for Empire games. `GET /api/v1/targets` is only for the Empire family.

## Saga games

A game of the Saga family (see [SAGA_PLAN.md](SAGA_PLAN.md)) has a character where an Empire game has an empire. [Tokens](#tokens), [Limits](#limits) and [Answers](#answers) work as they do for the other families, and the calls below are read from the caller's own character only: it is found from the token's account, never from a parameter.

| Call | Answers |
|------|---------|
| `GET /api/v1/me` | The `player`, the `round` (null with none), whether it is `open` and the caller's `character` (null before it is made): `character_id`, `name`, `level`, `top_level`, `xp`, `xp_next` (null at the top level), `hp`, `max_hp`, `gold`, `bank`, `alive`, `points` (stat points to spend), `stats` (each with its `value` and `max`), `budgets` (each with what is `left`, whether it can `carry` and its `max`), `choices`, `score`, `rank`, `here` (the place, who it is `for`, its `actions` and its `exits`: each with its `place`, `cost`, whether the character `may` go and, if not, `why`), `last_day` (the number, time and notes of the last new day, null before the first), `next_day_at`, `news`, `equipment` (what it wears: slot => item), `gear` (what that adds to each stat), `buffs` (the timed effects on it: buff key => `rounds` left, -1 until removed) and `fight` (the fight it is in, null when it is in none) |
| `GET /api/v1/character` | `character`: the same object, refused with `no_character` before one is made |
| `GET /api/v1/place` | `here`: where the character stands and where it can go, and what the place offers (each part null when the place does not have it, and all but `active` null while the character is in a fight): `active` (the fight it is in), `fight` (the place's `monsters`, each with its `level` and `hp`, what meeting one `cost`s, whether the character `may` and, if not, `why`), `shop` (its `stock`: each item with its `type`, `price`, `min_level`, `bonus`, `heal`, how many the character `held`, whether it `may` buy one and, if not, `why`; and what it `buys`: each carried item with its `quantity` and what it is `worth`), `bank` (the character's `gold` and `bank`) and `duel` (what a duel `cost`s, and the `challengers`: each other living character in the place with its `character_id`, `name`, `level` and whether it may be challenged or `why` not) |
| `GET /api/v1/inventory` | `worn` (slot => item) and `carried` (a list with how many of each), every item with its `type`, `bonus`, `heal`, `buff`, `min_level` and whether it is `wearable` or `usable`; the `slots` of the ruleset; and `limits` (item kind => how many are `held`, the `limit` and the `stack`) |
| `GET /api/v1/fight` | `fight`: the fight the character is in, or null |
| `GET /api/v1/fights` | `fights`: the character's last 50 fights, newest first, as the fighter or as the one a duel was fought against, without their blows |
| `GET /api/v1/fights/{id}` | `fight`: one of them with every blow in its `log`. Refused with `no_such_fight` for a fight the character was not in |

A fight is an object with `fight_id`, `kind` (`monster` or `duel`), `character_id` and `character_name` (who fought), `foe_character_id` (null for a monster), `foe` (the monster's key, or the other character's name), `foe_level`, `place`, `status` (`active`, `won`, `lost`, `fled` or `drawn`, from the fighter's side: in a duel `won` means the challenger won, whoever reads it), `rounds`, `hp_start`, `foe_hp`, `foe_max_hp`, `log` (every blow: `round`, `by` (`hero` for the fighter, `foe`), `kind` (`attack`, `flee` or `regen`), `hit`, `damage` and the `hp` left to whoever it struck), `outcome` (a victory's `xp`, `gold` and `levels` gained, or a defeat's `gold` and `xp` lost, as plain amounts to be read with the `status`; a duel adds `foe_gold` and `foe_xp`, what the other side lost or took) and `started_at` and `ended_at`.

Actions:

| Action | Parameters | Does |
|--------|------------|------|
| `create_character` | `name`, `choices` (an object: an option for every group the ruleset offers, `class` and each origin group) | Make the caller's character in the running round; answers `character_id` and `name`. Refused with `no_round`, `create_closed`, `already_created`, `bad_character_name`, `character_name_taken` and `bad_choice` |
| `spend_points` | `points` (an object: stat key => whole number) | Put the points a level gave into stats, all or none; answers the `character`. Refused with `no_character`, `bad_stat`, `not_enough_points`, `stat_maxed` and `bad_param` |
| `move` | `to` | Walk to a place the current one links to, spending what it costs; answers the `place`, what was `spent` and `here`. Refused with `no_character`, `round_closed`, `in_fight`, `no_path`, `place_dead_only`, `place_living_only` and `not_enough_budget` |
| `buy` | `item`, `quantity` (default 1, at most 99) | Buy from the shop the character stands in; answers the `item`, `quantity`, gold `spent`, `gold` left and the `character`. Refused with `no_shop_here`, `not_sold_here`, `item_level`, `not_enough_gold`, `too_many_of_item`, `pack_full` and `bad_param` |
| `sell` | `item`, `quantity` (default 1) | Sell what is carried (not what is worn) to the shop at its buying share; answers the `item`, `quantity`, `earned`, `gold` and the `character`. Refused with `no_shop_here`, `no_such_item`, `not_carried`, `item_worn` and `bad_param` |
| `deposit`, `withdraw` | `amount` | Move gold between hand and the bank in a place with the bank; answers the `amount`, `gold`, `bank` and the `character`. Refused with `no_bank_here`, `not_enough_gold` (deposit), `not_enough_bank` (withdraw) and `bad_param` |
| `equip` | `item` | Wear or wield a carried item in the slot of its kind; what was there goes back to the pack. Answers the `item`, `slot`, what was `replaced` and the `character`. Refused with `no_such_item`, `not_wearable`, `not_carried` and `item_level` |
| `unequip` | `slot` | Take off what is in a slot. Answers the `item`, `slot` and `character`. Refused with `nothing_worn` |
| `use_item` | `item` | Use up one carried item: it heals what it says, never past the most hit points, and puts on its buff. Answers the `item`, `healed`, `hp`, `buff` and the `character`. Refused with `no_such_item`, `not_usable`, `not_carried`, `fallen` and `nothing_to_heal` (an item that would do nothing is not used up) |
| `fight` | `monster` (optional: one of the place's, else the dice pick) | Begin a fight in a place with the `fight` action, spending what `combat.cost` says. Nothing is struck yet. Answers the `fight` and the `character`. Refused with `fallen`, `no_fight_here`, `bad_monster` and `not_enough_budget` |
| `attack` | none | Play one round of the fight the character is in: it strikes, the monster answers, the buffs lose a round. Answers the `fight`, the `blows` of the round, `ended` (null while the fight goes on, else `won`, `lost` or `fled`) and the `character`. A victory pays experience and gold, a defeat costs what the ruleset's death rules say, both in the same call. Refused with `no_fight` |
| `flee` | none | Try to run: it works by the ruleset's `combat.flee` chance and ends the fight at no cost, and a failed try costs the round. Same answer as `attack`. Refused with `no_fight` and `cannot_flee` |
| `pvp` | `target` (a `character_id` from the place's `challengers`) | Challenge another character in the same place, to a duel that is played out at once against its saved stats, gear and full health. Answers the `fight` (read its `status`) and the `character`. Refused with `no_duels`, `no_duel_here`, `no_such_character`, `duel_self`, `fallen`, `target_elsewhere`, `duel_level_low`, `duel_level_range`, `target_protected` and `not_enough_budget` |

While a character is in a fight every action but `attack` and `flee` is refused with `in_fight`, and every action here is refused with `round_closed` once the round is over.

The other reads answer in a Saga game too, with characters in place of empires. `GET /api/v1/round` has one section, `pace`, with the hour a game day begins (`day_hour`) and how long it lasts (`day_length`). `GET /api/v1/rankings` lists each character with its `rank` (characters that are level share one), `character_id`, `name`, `status` (`alive` or `dead`), `score` and its `level` under `columns`, and takes `?sort=level` (level, then experience) in place of the default order by score; its `fallen` is always empty. `news`, `rounds`, a past round's `results` and `hall-of-fame`, and `actions` work as they do for the other families. A Saga game has no map yet, so `GET /api/v1/map` and `GET /api/v1/targets` are not there.

## Traders games

A game of the Traders family (see [TRADERS_PLAN.md](TRADERS_PLAN.md)) has a ship where an Empire game has an empire. [Tokens](#tokens), [Limits](#limits) and [Answers](#answers) work as they do for the other families, and the calls below are read from the caller's own ship only: it is found from the token's account, never from a parameter. A sector is named by its number, and its `name` is what the ruleset calls it.

| Call | Answers |
|------|---------|
| `GET /api/v1/me` | The `player`, the `universe` of the running round (`sectors`, `links`, `radius` and the `zones` with how many sectors each has; null with no round), the `round` (null with none), whether it is `open`, the galactic date `gsd` (`day`, `hundredths` and `text`, "37.73") and the caller's `ship` (null before it is made): `ship_id`, `name`, `sector` (`sector`, `name` and `zone`), `links` (the sectors it is linked to, the same way), `turns` (`held`, `max`, `warn_at`, `near`, `full`, `full_in` in seconds, `per_tick` and `tick_minutes`), `turn_multiplier`, `turns_used`, `score` (the sectors explored), `rank`, `explored` (how many), `reminder` (whether the inbox note for full turns is on), `free_flight` and `long_range_scan` (what the ruleset allows), `max_jumps` and `gsd`. The turns are the ones the ship is owed at the moment of the call, counted in |
| `GET /api/v1/ship` | `ship`: the same object, refused with `no_ship` before one is made |
| `GET /api/v1/plot?to=N` | The course the ship would fly to sector N, changing nothing and costing nothing: `from`, `to`, `route` (each sector it passes, the last being N), `jumps`, `turns` (the cost now, with a ship's half-turn jumps counted), `have`, `enough` and `max_jumps`. Refused with `no_ship`, `no_such_sector`, `already_there` and `route_too_long` (no route within the ruleset's `max_jumps`) |
| `GET /api/v1/explored` | `explored`: every sector the ship has visited or seen from afar, in order of number, each with `sector`, `first_seen`, `last_seen` (Unix times) and whether it has `visited` it |

Actions:

| Action | Parameters | Does |
|--------|------------|------|
| `create_ship` | `name` (3 to 32 letters, digits, spaces, dots, dashes and apostrophes) | Make the caller's ship in the running round, in sector 1 with the ruleset's starting turns; answers `ship_id`, `name` and `sector`. Refused with `no_round`, `ship_signup_closed`, `no_universe_yet`, `has_ship`, `bad_ship_name` and `ship_name_taken` |
| `move` | `to` | A warp jump to a sector the ship's is linked to, for a turn times the ship's turn multiplier (a fraction of a turn is carried to the next jump). Answers `from`, `to`, `spent`, `turns` left, the arrival `sector` and the `ship`. Refused with `no_ship`, `round_closed`, `no_such_sector`, `already_there`, `not_linked` and `not_enough_turns` (with the turns it `need`s and the ship `have`s) |
| `free_flight` | `to` | Fly straight to any sector, for ceil(distance / speed x the ruleset's cost multiplier) turns (at least one) times the ship's multiplier, when the ruleset allows it. Answers as `move` does and the `distance` in light-years. Refused with `free_flight_off` and the refusals of `move` but `not_linked` |
| `autopilot` | `to` | Fly the shortest course (at most `max_jumps`), one jump at a time, in one transaction. Answers `from`, `to`, the `route`, how many jumps it `moved`, where it is `at`, what it `spent`, the `turns` left, `stopped` (null on arriving, else why it stopped short: `turns`) and the `ship`. Refused with the refusals of `plot`, and with `not_enough_turns` or `autopilot_stopped` when it could not make the first jump |
| `local_scan` | none | Free. Answers the `sector`, its `links` and the other `ships` in it (`ship_id` and `name`), and marks the sector explored |
| `long_range_scan` | none | When the ruleset allows it, for its cost in turns: the sectors within its reach, nearest first, each with its `jumps` away, its `zone` and how many `links` it has. Answers the `reach`, what it `spent`, the `turns` left and the `sectors`; every one is marked explored. Refused with `scan_off` and `not_enough_turns` |
| `turns_reminder` | `on` (1 or 0) | Switch the inbox note that says the ship's turns are full; answers the `ship`. Refused with `no_ship` |

Every action but `create_ship` and `turns_reminder` also answers the `ship` as it is afterwards, and each one is refused with `no_ship` before the ship is made and with `round_closed` once the round is over.

`GET /api/v1/round` has a section `round` for the universe (the sectors, their spread, the links and the zones) and a section `pace` for the turns a ship earns and holds, the turns a new ship starts with, the longest course, whether free flight and the long-range scan are allowed and whether the map has fog. `GET /api/v1/rankings` lists each ship with its `rank` (ships that are level share one), `ship_id`, `name`, `status`, `score` (the sectors explored) and the `turns_used` under `columns`, and takes `?sort=turns_used` (the most turns spent first) in place of the default order by score; its `fallen` is always empty. `GET /api/v1/map` shows the whole galaxy, or with the ruleset's fog only what the caller's ship has explored. `news`, `rounds`, a past round's `results`, `hall-of-fame` and `actions` work as they do for the other families.

## Example

```sh
curl -s https://game.example/api/v1/actions/build \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"building": "house", "count": 2}'
```
