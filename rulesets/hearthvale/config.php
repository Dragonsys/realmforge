<?php

declare(strict_types=1);

/**
 * Ruleset "hearthvale": Hearthvale, the example ruleset that ships with the engine (docs/RULESETS.md). Its identity (key,
 * name, family, version) is in ruleset.json; this file holds every game number, one config section each
 * (src/Rulesets/RulesetSchema.php checks them). Its wording is in lang/en.php.
 */
return [
    'turn_model' => 'DailyTurns',
    'pace' => [
        'turns_per_day' => 24,
        'max_turns' => 120,
        'start_turns' => 60,
        'protection_turns' => 36,
    ],

    'resources' => [
        'gold' => ['start' => 1000, 'role' => 'money'],
        'food' => ['start' => 500, 'role' => 'food', 'decay' => 0.1],
        'ore' => ['start' => 0],
        // silver in the strongbox: no raid or thief can reach it
        'deposits' => ['start' => 0, 'safe' => true],
    ],

    'population' => [
        'start' => 100,
        'growth' => 0.1,           // 10% a turn toward capacity
        'overcrowd_loss' => 0.5,   // half the people above capacity leave each turn
        'food_per_person' => 1,
        'tax_per_person' => 1,     // gold per person at a 100% tax rate
        'tax_rate' => ['min' => 0, 'default' => 20, 'max' => 50],
        'starvation_loss' => 0.2,  // a turn with no food at all loses 20% of the people
        'base_housing' => 0,
    ],

    // Good cheer: from 0 to 100, starting at 50 and settling back toward 50 by 1 a turn; a hungry turn or unpaid
    // upkeep costs 5. A feast lifts it.
    'meters' => [
        'cheer' => ['start' => 50, 'toward' => 50, 'drift' => 1, 'hungry' => -5, 'unpaid' => -5],
    ],

    'land' => [
        'types' => [
            'plains' => ['start' => 50, 'housing' => 2, 'produces' => ['food' => 2]],
            'hills' => ['start' => 10, 'housing' => 1, 'produces' => ['ore' => 1], 'upkeep' => ['gold' => 1],
                'release' => true],
            // marsh grows nothing and can't be settled; draining turns it into plains
            'marsh' => ['start' => 5, 'settle' => false],
        ],
        // 100 acres for sale at the start, 48 more a day (2 an hour) up to 200; an acre costs 50 gold plus 1 for each
        // acre the buyer owns (60 acres: 110 gold); 10 acres a turn; a protected newcomer may buy 20 even when none
        // are for sale.
        'market' => [
            'stock' => 100,
            'max_stock' => 200,
            'refill_per_day' => 48,
            'price' => 50,
            'price_per_acre' => 1,
            'max_per_turn' => 10,
            'starter_acres' => 20,
        ],
    ],

    // A house stands on an acre of any land and a farm on 2 acres of plains; a pulled-down farm pays back half its cost,
    // anything else a quarter. Temples take 3 turns to raise and muster halls 2, with at most 4 buildings under way.
    'buildings' => [
        'house' => ['cost' => ['gold' => 100], 'housing' => 10, 'start' => 0, 'acres' => 1],
        'farm' => ['cost' => ['gold' => 200], 'produces' => ['food' => 10], 'upkeep' => ['gold' => 2], 'acres' => 2, 'land' => 'plains',
            'refund' => 0.5],
        'temple' => ['cost' => ['gold' => 500, 'ore' => 50], 'requires' => ['house'], 'excludes' => ['barracks'],
            'modifiers' => ['growth' => 1.5], 'build_turns' => 3],
        // a muster hall makes a soldier a turn, or 25 gold, as its drill shares say
        'barracks' => ['cost' => ['gold' => 500], 'excludes' => ['temple'], 'produces' => ['soldier' => 1, 'gold' => 25], 'mix' => 'drill',
            'modifiers' => ['attack' => 1.1, '+attacks' => 1], 'build_turns' => 2],
        'granary' => ['cost' => ['gold' => 150], 'modifiers' => ['decay.food' => 0.5]],
        'grove' => ['cost' => ['gold' => 300], 'races' => ['elf'], 'max' => 1],
        // each watchtower adds 5% to the defence against raids, and 5% to archers' defence
        'watchtower' => ['cost' => ['gold' => 250], 'per_building' => true,
            'modifiers' => ['against.raid' => 1.05, 'defence.archer' => 1.05]],
    ],

    'construction' => ['slots' => 4, 'refund' => 0.25],

    'units' => [
        // The matrix: archers fight soldiers at 1.2, which makes the two even for their cost (soldier attack against
        // archer defence is 2/50 = 2 x 1.2/60 a gold; archer attack against soldier defence is 1.2/60 = 1/50).
        'soldier' => ['cost' => ['gold' => 50], 'upkeep' => ['gold' => 1], 'food' => 0.5, 'attack' => 2, 'defence' => 1,
            'sell' => 0.5, 'start' => 10],
        // archers guard their own woods and are never lent to an ally
        'archer' => ['cost' => ['gold' => 60], 'upkeep' => ['gold' => 1], 'food' => 0.5, 'attack' => 1, 'defence' => 2,
            'races' => ['elf'], 'vs' => ['soldier' => 1.2], 'lends' => false],
        // spies may be sold on the players' market and traded in deals
        'spy' => ['cost' => ['gold' => 30], 'attack' => 0, 'defence' => 0, 'role' => 'agent', 'trade' => true],
        'mage' => ['cost' => ['gold' => 100], 'attack' => 0, 'defence' => 0, 'role' => 'mage', 'max' => 20],
    ],

    'jobs' => [
        // 5 miners to start with, skilled 3 of 5; a new hire starts at 1, and skill grows by 0.5 a day
        'miner' => ['produces' => ['ore' => 2], 'wage' => ['gold' => 1], 'start' => 5,
            'skill' => ['start' => 1, 'first_start' => 3, 'max' => 5, 'rise' => 0.5]],
    ],

    'races' => [
        'human' => ['modifiers' => []],
        'elf' => ['modifiers' => ['food_consumption' => 0.5, 'production.food' => 1.2, '+books' => 1], 'units' => ['archer'],
            'buildings' => ['grove']],
        'dwarf' => ['modifiers' => ['production.ore' => 2, 'growth' => 0.5, 'wage' => 0.5]],
    ],

    'actions' => [
        'farm' => ['turns' => 1, 'boost' => ['production.food' => 1.5]],
        'tax' => ['turns' => 1, 'boost' => ['income' => 2]],
        'explore' => ['turns' => 1, 'explore' => 5, 'land_type' => 'plains'],
        // a feast costs grain and silver as well as the turn: +10 cheer, and faster growth for 12 hours
        'feast' => ['turns' => 1, 'cost' => ['food' => 100, 'gold' => 50], 'meters' => ['cheer' => 10],
            'effects' => [['modifier' => 'growth', 'value' => 1.2, 'minutes' => 720]]],
    ],

    // The ruleset's own actions, on the Actions page. Alms: give gold to the poor, 20 a family, for +1 cheer each.
    // An envoy: gifts to another realm for 1-2 turns and 30 gold. It arrives at the next nightly run: the sender gains
    // 5 cheer, the other realm is told who sent it, and the round hears of it.
    // the muster halls' drill (all soldiers at first, the rest gold), and a calling chosen once, for good
    'empire_settings' => [
        'drill' => ['kind' => 'shares', 'targets' => ['soldier'], 'rest' => 'gold', 'start' => ['soldier' => 100]],
        'calling' => ['kind' => 'choice', 'options' => [
            'warlike' => ['modifiers' => ['attack' => 1.05]],
            'pious' => ['modifiers' => ['growth' => 1.1]],
        ]],
    ],

    'ruleset_actions' => [
        // a quarter of the marsh drained into plains a use
        'drain' => ['turns' => 1, 'cost' => ['gold' => 40], 'convert' => ['from' => 'marsh', 'to' => 'plains', 'share' => 0.25]],
        'alms' => ['params' => ['amount'], 'max_amount' => 20, 'turns' => 0, 'cost' => ['gold' => 20], 'meters' => ['cheer' => 1]],
        'envoy' => ['params' => ['target'], 'turns' => [1, 2], 'cost' => ['gold' => 30], 'meters' => ['cheer' => 5],
            'queue' => 'nightly', 'news' => true],
        // foraging the woods: 80 food a use, a harvest that a league partner shares in
        'forage' => ['turns' => 1, 'kind' => 'harvest', 'gives' => ['food' => 80]],
        // raiding an enemy's outlying farms: 60 food, only against an empire you are at war with
        'pillage' => ['params' => ['target'], 'turns' => 2, 'requires' => 'war', 'gives' => ['food' => 60], 'news' => true],
    ],

    // The nightly run, at 03:00 UTC: queued envoys arrive
    'nightly' => ['hour' => 3],

    // An expedition: soldiers leave for an hour and claim half an acre of plains each; a tenth of them are lost.
    'orders' => [
        'expedition' => ['travel_minutes' => 60, 'turns' => 2, 'units' => ['soldier'], 'loss' => 0.1, 'effect' => 'explore',
            'acres_per_unit' => 0.5, 'land_type' => 'plains'],
    ],

    // Turns an empire does not spend play themselves: farm while food is short, otherwise tax. Under DailyTurns these
    // are the turns that would be lost over the cap; under WorldCalendar, a day slot with nothing planned.
    'autoplay' => [
        ['action' => 'farm', 'below' => ['food' => 300]],
        ['action' => 'tax'],
    ],

    'attack_types' => [
        'raid' => ['attackers' => 'all', 'defenders' => 'all', 'takes' => 'land', 'share' => 0.1],
        'volley' => ['attackers' => ['archer'], 'defenders' => ['soldier', 'archer'], 'bonus' => 1.2,
            'takes' => 'people', 'share' => 0.05],
        // a march takes 5% of the land, which arrives unsettled
        'march' => ['attackers' => 'all', 'defenders' => 'all', 'takes' => 'land', 'share' => 0.05, 'captured' => 'unsettled'],
        // fire arrows: no battle, 100 gold and 1 turn, once a day and outside the daily caps; burns 2% of the buildings
        'fire_arrows' => ['battle' => false, 'turns' => 1, 'cost' => ['gold' => 100], 'daily' => 1, 'counts' => false,
            'takes' => 'buildings', 'share' => 0.02],
        // a foray on a raider camp takes a quarter of its loot and land; allowed under protection and outside the daily
        // caps, three a day
        'foray' => ['target' => 'raiders', 'attackers' => 'all', 'defenders' => 'all', 'takes' => 'loot', 'share' => 0.25,
            'in_protection' => true, 'counts' => false, 'daily' => 3],
    ],

    // One raider camp: 30 spearmen on 2,000 gold, 500 food and 25 acres, gaining 5 spearmen and 250 gold every 12 hours
    // up to 60 spearmen and 4,000 gold. On a third of its days it strikes with a raid's battle, at whoever raided it last
    // half the time, taking 5% of the gold and food; it keeps half of that and its band grows by a tenth after a win.
    'raiders' => ['camps' => ['hollow' => [
        'units' => ['soldier' => 30], 'loot' => ['gold' => 2000, 'food' => 500], 'land' => ['plains' => 15, 'marsh' => 10],
        'refill' => ['every' => 12, 'units' => ['soldier' => 5], 'loot' => ['gold' => 250]],
        'cap' => ['units' => ['soldier' => 60], 'loot' => ['gold' => 4000, 'food' => 500]],
        'strike' => ['attack' => 'raid', 'chance' => 0.33, 'share' => 0.05, 'takes' => ['resources'], 'grudge' => 0.5,
            'keep' => 0.5, 'grow' => 0.1],
    ]]],

    // Battles: 3 rounds, dice 0.8-1.2, 5% losses a round at even strength, 2 turns an attack; 5 attacks sent and 3
    // received a day; each repeat on the same target takes half as much; the target needs a quarter of your score.
    'combat' => [
        'rounds' => 3,
        'luck' => [0.8, 1.2],
        'loss_rate' => 0.05,
        'turns' => 2,
        'max_attacks' => 5,
        'max_hits' => 3,
        'repeat_gain' => 0.5,
        'min_score_ratio' => 0.25,
        'morale' => [1.0, 0.95, 0.85, 0.7],
        'leave_protection' => true,   // a newcomer may give up its protection early
        // allies pool their forces in one raid or march: up to 3 of an alliance within half an hour (2 or more to go), each getting 80% of its
        // proportion of the spoils; a whole alliance may be the target, and its strongest realm is the one fought
        'group' => ['enabled' => true, 'types' => ['raid', 'march'], 'window_minutes' => 30, 'min_members' => 2, 'max_members' => 3,
            'nations' => true, 'nation_target' => 'strongest', 'share' => 0.8],
    ],

    'ops' => [
        // scouting is allowed while protected, and so is tracking a raider camp
        'track' => ['family' => 'covert', 'agent' => 'spy', 'difficulty' => 1, 'target' => 'raiders', 'effect' => 'reveal',
            'in_protection' => true],
        'scout' => ['family' => 'covert', 'agent' => 'spy', 'difficulty' => 1, 'target' => 'enemy', 'effect' => 'reveal',
            'in_protection' => true],
        // pilfering takes one turn or two, rolled each time
        'pilfer' => ['family' => 'covert', 'agent' => 'spy', 'difficulty' => 2, 'target' => 'enemy', 'effect' => 'steal',
            'resource' => 'gold', 'share' => 0.1, 'loss' => 0.2, 'exposure' => 0.5, 'daily' => 2, 'turns' => [1, 2]],
        'bless' => ['family' => 'magic', 'agent' => 'mage', 'cost' => ['gold' => 100], 'difficulty' => 0.5,
            'target' => 'self', 'effect' => 'modifier', 'modifiers' => ['growth' => 1.5], 'minutes' => 720,
            'repeat_cost' => 2, 'group' => 'hearth'],
        'blight' => ['family' => 'magic', 'agent' => 'mage', 'difficulty' => 1, 'target' => 'enemy', 'effect' => 'destroy',
            'destroys' => 'resources', 'keys' => ['food'], 'share' => 0.2, 'group' => 'thorn'],
        // the rest: rumours lower a rival's cheer once a day each, a reckoning reveals its treaties, a cleansing ends
        // what enemies cast on you (the hearth book), and a gloom spell makes a rival uneasy an hour later (thorn)
        'rumour' => ['family' => 'covert', 'agent' => 'spy', 'difficulty' => 1, 'target' => 'enemy', 'effect' => 'meter',
            'meters' => ['cheer' => -10], 'daily_per_target' => 1],
        'reckoning' => ['family' => 'covert', 'agent' => 'spy', 'difficulty' => 1.5, 'target' => 'enemy', 'effect' => 'reveal',
            'reveals' => 'treaties'],
        // an appraisal tells what a rival is worth
        'appraise' => ['family' => 'covert', 'agent' => 'spy', 'difficulty' => 0.5, 'target' => 'enemy', 'effect' => 'reveal',
            'reveals' => 'networth'],
        'cleanse' => ['family' => 'magic', 'agent' => 'mage', 'cost' => ['gold' => 50], 'difficulty' => 1, 'target' => 'self',
            'effect' => 'dispel', 'group' => 'hearth'],
        'gloom' => ['family' => 'magic', 'agent' => 'mage', 'difficulty' => 1.5, 'target' => 'enemy', 'effect' => 'unrest',
            'steps' => 1, 'delay_minutes' => 60, 'group' => 'thorn'],
    ],

    // two books of spells; an empire learns one for good, and elves may also learn a second
    'op_groups' => ['max' => 1, 'groups' => ['hearth' => [], 'thorn' => []]],

    // at most 6 ops a day in all, scouting aside
    'op_limits' => ['per_day' => 6, 'exempt' => ['scout']],

    // peace: up to 3, binding for a day, +5% income for both, allows aid; pact: one, half of each other's army and
    // agents help defend; fealty: the proposer takes the acceptor under its shield (a third of its army defends the
    // acceptor), and the acceptor pays a tenth of its gold income as tribute and lends nothing. An empire holds at
    // most two pacts, fealties and leagues together. A league needs peace first and takes its place: half of each
    // other's soldiers defend, each gets a quarter of what the other forages, and neither helps a third empire against
    // the other. A charter's proposer sets its terms: how much of the army defends (up to 40%), a tribute from the
    // acceptor (up to 15% of all income), and how long it binds (up to 3 days).
    'treaties' => [
        'peace' => ['limit' => 3, 'binding_hours' => 24, 'peace' => true, 'aid' => true, 'modifiers' => ['income' => 1.05]],
        'pact' => ['limit' => 1, 'peace' => true, 'defend' => 0.5, 'covert' => 0.5, 'group' => 'bond'],
        'fealty' => ['binding_hours' => 48, 'peace' => true, 'group' => 'bond',
            'proposer' => ['defend' => 0.33], 'acceptor' => ['tribute' => ['gold' => 0.1]]],
        'league' => ['binding_hours' => 24, 'peace' => true, 'aid' => true, 'group' => 'bond', 'requires' => 'peace',
            'defend' => ['soldier' => 0.5], 'shares' => ['harvest' => 0.25], 'blocks_defend' => true],
        'charter' => ['peace' => true, 'group' => 'bond', 'defend' => 0.2, 'binding_hours' => 24,
            'custom' => ['defend' => [0, 0.4], 'tribute' => [0, 0.15], 'binding_hours' => [0, 72]]],
    ],
    'treaty_groups' => ['bond' => 2],

    // The world market sells food at 2 gold a unit when full (1000 of 2000 at the start: 3 gold), up to twice that
    // when empty, dearer still for buyers who hold much food; it buys back at half price. Ore: 5 gold, buying only.
    'market' => [
        'food' => ['price' => 2, 'stock' => 1000, 'max_stock' => 2000, 'refill_per_day' => 240, 'scarcity' => 1,
            'holdings' => 0.5, 'sell_share' => 0.5],
        'ore' => ['price' => 5, 'stock' => 100, 'max_stock' => 100, 'sell_share' => 0],
    ],

    // listings: 10% fee, 24 hours, 3 at a time; deals: 12 hours, 2 at a time, only with a treaty partner, carried by
    // soldiers (25 goods each)
    'trade' => [
        'fee' => 0.1,
        'listing_hours' => 24,
        'max_listings' => 3,
        'deal_hours' => 12,
        'max_deals' => 2,
        'requires_treaty' => true,
        'transport' => ['soldier' => 25],
    ],

    // aid costs a turn, twice a day, at most half of what you hold of each item; alliances of up to 3; two wars at once
    'diplomacy' => [
        'require_war' => false,
        'aid_turns' => 1,
        'aid_daily' => 2,
        'aid_share' => 0.5,
        'alliance_size' => 3,
        'max_wars' => 2,
        // the members of an alliance elect their steward for a week at a time; they may call a vote of no confidence, and
        // an alliance may go to war with, or sign a treaty with, another
        'nations' => ['enabled' => true, 'leader_title' => 'steward', 'election' => 'vote', 'term_hours' => 168, 'vote_hours' => 24,
            'win' => 'plurality', 'tie' => 'incumbent', 'no_confidence' => 0.5, 'relations' => true],
    ],

    // mages are scarce: the whole vale may train only 3 a day
    'military' => ['market' => ['mage' => 3]],

    // laying a foundation or sealing a treaty takes a turn of the lord's time
    'management' => ['build' => 1, 'treaty' => 1],

    // a newcomer under protection can't be attacked, spied on or sent aid, and can't send any
    'protection' => ['blocks' => ['attack', 'ops', 'aid']],

    // a realm with no acre left falls; it may give itself up, and a fallen one may start again once, keeping a quarter
    // of the silver it had (and its protection comes back)
    'defeat' => [
        'when' => [['measure' => 'land', 'at_most' => 0, 'state' => 'dead', 'reason' => 'no_land']],
        'abdicate' => 'dead',
        'restart' => ['allowed' => true, 'max' => 1, 'cooldown_hours' => 0, 'keeps' => ['gold' => 0.25], 'protection' => true],
    ],

    // a realm founded after the first week starts a little poorer: 2% less silver and grain for each day after the
    // seventh, never below three quarters of the start (day 8 keeps 98%). Rounds that start on their own, once the admin's
    // own names are used up, are named after the vale's years, each used once before the server's pattern takes over.
    'round' => [
        'join' => ['late' => ['after_day' => 7, 'scale' => ['gold' => 0.98, 'food' => 0.98], 'floor' => 0.75]],
        'names' => ['The Long Winter', 'The Barley Moon', 'The Wet Spring', 'The Lantern Year', 'The Quiet Summer',
            'The Ember Autumn', 'The Hollow Frost', 'The Silver Harvest'],
    ],

    // Round modifiers the admin may start a round with (the engine adds fast, slow, peaceful and no_trade): a harvest
    // round gives every realm half again as much food, and lean times halve the silver a new realm starts with and the
    // acres the land market opens with
    'round_modifiers' => [
        'harvest' => ['name' => 'A bountiful harvest', 'description' => 'Every farm and field yields half again as much food.',
            'modifiers' => ['production.food' => 1.5]],
        'lean' => ['name' => 'Lean times', 'description' => 'A new realm starts with half the silver, and only half the acres are for sale at first.',
            'scale' => ['resources.gold.start' => 0.5, 'land.market.stock' => 0.5]],
    ],

    // Round goals the admin may start a round with (the engine adds first_land, first_networth and best_networth): the
    // first realm to hold a hoard of silver wins the round at once
    'round_goals' => [
        'hoard' => ['name' => 'The silver hoard', 'description' => 'The first realm to hold the silver you set wins the round at once.',
            'measure' => 'resource.gold', 'kind' => 'first_to', 'target' => 5000],
    ],

    // Seasons: a tournament of three days with an hour of sign-up before it. Realms are founded in that hour, nothing runs
    // until it ends, nobody joins or starts again after, and the first to a hoard of 5,000 silver wins. It runs fast.
    'seasons' => [
        'skirmish' => ['name' => 'The Hearthvale skirmish', 'description' => 'A short tournament in which everyone starts equal and the first to a hoard of silver wins.',
            'days' => 3, 'modifiers' => ['fast'], 'goal' => ['key' => 'hoard', 'target' => 5000], 'tournament' => true, 'signup_hours' => 1],
    ],

    'unrest' => ['levels' => ['calm', 'uneasy', 'angry', 'revolt']],

    // Hall of Fame honours, and a daily prize of 100 gold for the top two empires
    'honours' => ['largest' => 'land', 'richest' => 'resource.gold', 'mightiest' => 'military'],
    // The temple fund (a shared round pool) starts at 500 silver, takes a tenth of upkeep and half of the gold spent on its actions, and pays the daily prize
    // and the common purse takes a shared tax of a tenth of income (5-20%, drifting 2 points a day), handing half back daily by land
    'pools' => [
        'temple_fund' => ['resource' => 'gold', 'start' => 500, 'collects' => ['upkeep' => 0.1, 'actions' => 0.5]],
        'common_purse' => ['resource' => 'gold'],
    ],
    'shared_tax' => ['pool' => 'common_purse', 'rate' => 0.1, 'min' => 0.05, 'max' => 0.2, 'drift' => 0.02, 'payout' => 0.5,
        'weight' => 'land'],

    // The bank: a strongbox (5% fee each way) paying 2% a day up to 200, and three-day merchant charters at 15%, a
    // point less for every 1,000 silver in the common purse (never below 5%)
    'bank' => [
        'accounts' => ['strongbox' => ['from' => 'gold', 'to' => 'deposits', 'fee' => 0.05]],
        'interest' => ['deposits' => ['rate' => 0.02, 'every' => 24, 'cap' => 200]],
        'holdings' => ['charter' => ['resource' => 'gold', 'term' => 3, 'rate' => 0.15,
            'floats' => ['pool' => 'common_purse', 'per' => 1000, 'step' => -0.01, 'min' => 0.05]]],
    ],

    // Three quarters of each turn's upkeep is due; the rest is debt, growing 5% a day
    'upkeep' => ['due_share' => 0.75, 'interest' => 0.05],
    'daily_prize' => ['top' => 2, 'resources' => ['gold' => 100], 'pool' => 'temple_fund'],

    'score' => [
        'land' => 10,
        'population' => 1,
        'units' => ['soldier' => 2, 'archer' => 2],
        'buildings' => ['house' => 5],
    ],

    // what a realm is worth: its land (marsh less), people, stores, troops, buildings and miners
    'networth' => [
        'land' => 20,
        'land_types' => ['plains' => 5],
        'population' => 1,
        'resources' => ['gold' => 0.1, 'food' => 0.05, 'ore' => 0.2],
        'units' => ['soldier' => 5, 'archer' => 6, 'spy' => 3, 'mage' => 10],
        'buildings' => ['house' => 10, 'farm' => 20, 'temple' => 50, 'barracks' => 50, 'granary' => 15, 'grove' => 30,
            'watchtower' => 25],
        'workers' => ['miner' => 2],
    ],
    // the rankings also show each realm's whole muster and its gold
    'ranking_columns' => ['muster' => 'units', 'gold' => 'resources.gold'],

    // a travelling merchant calls on every realm each day and stays twenty hours: 300 grain for 100 silver, and the
    // grain speeds growth by a tenth for twelve hours
    'offers' => [
        'merchant' => ['price' => ['gold' => 100], 'gives' => ['resources' => ['food' => 300],
            'effects' => ['modifiers' => ['growth' => 1.1], 'hours' => 12]], 'hours' => 20, 'max_open' => 1, 'chance' => 1],
    ],

    // a game year is a week in the vale, and each year a harvest festival falls on one of its days: every realm gets
    // 400 grain and its people multiply a tenth faster for a day
    'events' => [
        'year_days' => 7,
        'per_year' => 1,
        'list' => [
            'harvest_festival' => ['scope' => 'all', 'resources' => ['food' => 400],
                'effects' => ['modifiers' => ['growth' => 1.1], 'hours' => 24]],
        ],
    ],

    // the top bar: the Round link first, and a link to the ruleset guide (an address on another site)
    'navigation' => [
        'order' => ['round'],
        'links' => [
            ['key' => 'guide', 'label' => 'nav.guide', 'path' => 'https://github.com/Dragonsys/realmforge/blob/main/docs/RULESETS.md',
                'audience' => 'all'],
        ],
    ],

    // the page layout (docs/RULESETS.md#layout): a wide page, and the empire page in two columns with what the realm holds
    // beside the rest; `*` is where every section not named goes, in the engine's order
    'layout' => [
        'width' => 'wide',
        'pages' => [
            'empire' => [
                'columns' => 2,
                'proportion' => '2:1',
                'place' => [
                    'main' => ['empire.since', 'empire.report', 'empire.overview', 'empire.land', 'empire.buildings', '*'],
                    'side' => ['empire.stores', 'empire.pools', 'empire.bonuses', 'empire.news'],
                ],
            ],
        ],
    ],

    // colours and themes (docs/RULESETS.md#colours-and-themes): `theme` is what every theme starts from (here a font), each
    // entry of `themes` changes some of it; players pick one on the Preferences page. Hearth is the default.
    'theme' => ['font' => 'humanist'],
    'themes' => [
        'hearth' => ['colors' => ['bg' => '#1b1612', 'panel' => '#2a221b', 'line' => '#4a3b2d', 'text' => '#efe6d6',
            'muted' => '#a89a86', 'accent' => '#e0a23a', 'ok' => '#7fbf6f', 'bad' => '#e0705a', 'warn' => '#e6b24a']],
        'moonlit' => ['colors' => ['bg' => '#0d1424', 'panel' => '#162038', 'line' => '#2b3a5e', 'text' => '#dfe6f5',
            'muted' => '#98a6c4', 'accent' => '#8fb4ff', 'ok' => '#7fd6a0', 'bad' => '#ff8a7a', 'warn' => '#f2c36b'],
            'background' => 'moonlit.webp'],
        'parchment' => ['colors' => ['bg' => '#f2e8d5', 'panel' => '#fbf5e8', 'line' => '#cdbb9a', 'text' => '#2b2118',
            'muted' => '#6d5f4c', 'accent' => '#8a4b12', 'ok' => '#2f6b2f', 'bad' => '#a32a1a', 'warn' => '#8a5a00'],
            'font' => 'serif', 'stylesheet' => 'parchment.css'],
    ],
    'default_theme' => 'hearth',

    // pictures (docs/RULESETS.md#images): painted files in assets/. The logo sits in the header,
    // the favicon is the icon in the browser's tab (a PNG, scaled down from the logo), the banner is on
    // the front page and the Round page, and a picture goes beside each race, land type, building, unit, op, resource, attack type
    // and kind of ground. A thing with no entry here is shown by its name alone.
    'images' => [
        'logo' => 'logo.webp',
        'banner' => 'banner.webp',
        'favicon' => 'favicon.png',
        'races' => ['human' => 'race-human.webp', 'elf' => 'race-elf.webp', 'dwarf' => 'race-dwarf.webp'],
        'land_types' => ['plains' => 'land-plains.webp', 'hills' => 'land-hills.webp', 'marsh' => 'land-marsh.webp'],
        'buildings' => ['house' => 'building-house.webp', 'farm' => 'building-farm.webp', 'temple' => 'building-temple.webp',
            'barracks' => 'building-barracks.webp', 'granary' => 'building-granary.webp', 'grove' => 'building-grove.webp',
            'watchtower' => 'building-watchtower.webp'],
        'units' => ['soldier' => 'unit-soldier.webp', 'archer' => 'unit-archer.webp', 'spy' => 'unit-spy.webp', 'mage' => 'unit-mage.webp'],
        'ops' => ['track' => 'op-track.webp', 'scout' => 'op-scout.webp', 'pilfer' => 'op-pilfer.webp', 'bless' => 'op-bless.webp',
            'blight' => 'op-blight.webp', 'rumour' => 'op-rumour.webp', 'reckoning' => 'op-reckoning.webp',
            'appraise' => 'op-appraise.webp', 'cleanse' => 'op-cleanse.webp', 'gloom' => 'op-gloom.webp'],
        'attack_types' => ['raid' => 'attack-raid.webp', 'volley' => 'attack-volley.webp', 'march' => 'attack-march.webp',
            'fire_arrows' => 'attack-fire_arrows.webp', 'foray' => 'attack-foray.webp'],
        'resources' => ['gold' => 'resource-gold.webp', 'food' => 'resource-food.webp', 'ore' => 'resource-ore.webp',
            'deposits' => 'resource-deposits.webp'],
        'terrain' => ['meadow' => 'terrain-meadow.webp', 'forest' => 'terrain-forest.webp', 'hills' => 'terrain-hills.webp',
            'marsh' => 'terrain-marsh.webp', 'lake' => 'terrain-lake.webp'],
    ],

    // the vale's map (docs/RULESETS.md#map): nine by seven hexagons, generated when a round starts from the weights below and
    // smoothed once, so each kind comes in patches. Realms are spread across it as they are founded, one to a hex and never on a
    // lake, and the Thornhollow camp takes a hex of its own. Places are named by the name template, such as "Forest 12".
    'map' => [
        'kind' => 'hex',
        'width' => 9,
        'height' => 7,
        'terrain' => [
            'meadow' => ['weight' => 5, 'color' => '#7aa65a'],
            'forest' => ['weight' => 3, 'color' => '#3f7a4a'],
            'hills' => ['weight' => 3, 'color' => '#a8925a'],
            'marsh' => ['weight' => 1, 'color' => '#6a8f80'],
            'lake' => ['weight' => 2, 'color' => '#4a78b0', 'start' => false],
        ],
        'smoothing' => 1,
        'name' => '{terrain} {n}',
        'start' => ['mode' => 'spread', 'per_place' => 1],
        // the map's rules (docs/RULESETS.md#map-rules): an attack reaches five steps and a volley three, scouting reaches anywhere,
        // and a realm sees only what lies within four steps of it (the rest of the map is blank for it)
        'rules' => [
            'attack' => ['max_distance' => 5, 'range' => ['volley' => 3]],
            'op' => ['range' => ['scout' => 'any']],
            'fog' => ['mode' => 'radius', 'radius' => 4],
        ],
    ],

    // each day the leaders take a title for a day: the widest lands, the largest muster, the deepest coffers
    'daily_titles' => [
        'warden_of_the_marches' => ['category' => 'land', 'min' => 1, 'points' => 2, 'modifiers' => ['growth' => 1.1]],
        'marshal_of_the_vale' => ['category' => 'muster', 'min' => 50, 'points' => 1, 'modifiers' => ['attack' => 1.05]],
        'master_of_coin' => ['category' => 'networth', 'min' => 1, 'points' => 1],
    ],
];
