<?php

declare(strict_types=1);

/**
 * Hearthvale's wording. It overrides any line of the engine's lang/engine/en.php and names the ruleset's items
 * ('name.<key>'); an item without a name here is shown as its key, capitalised.
 */
return [
    // names for things and pages (docs/RULESETS.md#names-for-things-and-pages): a game of realms and fellowships
    'term.empire' => 'realm',
    'term.empires' => 'realms',
    'term.alliance' => 'fellowship',
    'term.alliances' => 'fellowships',
    'page.war' => 'Marches',
    'page.diplomacy' => 'Embassy',
    'page.market' => 'Market square',
    'page.rankings' => 'Standings',
    // the themes players may choose (the Preferences page)
    'theme.hearth' => 'Hearth',
    'theme.moonlit' => 'Moonlit',
    'theme.parchment' => 'Parchment',
    // the link the ruleset adds to the top bar
    'nav.guide' => 'Ruleset guide',
    // why a realm fell (defeat)
    'reason.no_land' => 'it lost its last acre',
    // the terrain of the map
    'terrain.meadow' => 'Meadow',
    'terrain.forest' => 'Forest',
    'terrain.hills' => 'Hills',
    'terrain.marsh' => 'Marsh',
    'terrain.lake' => 'Lake',
    // resources
    'name.gold' => 'Silver',
    'pool.temple_fund' => 'Temple fund',
    'pool.common_purse' => 'Common purse',
    'camp.hollow' => 'Thornhollow camp',
    'attack_type.foray' => 'Foray',
    'op.track' => 'Tracking',
    'name.deposits' => 'Strongbox silver',
    'account.strongbox' => 'Strongbox',
    'holding.charter' => 'Merchant charter',
    'name.food' => 'Grain',
    'name.ore' => 'Iron',
    // land
    'name.plains' => 'Meadows',
    'name.hills' => 'Hills',
    // buildings
    'name.house' => 'Cottage',
    'name.farm' => 'Farmstead',
    'name.temple' => 'Shrine',
    'name.barracks' => 'Muster hall',
    'name.grove' => 'Elder grove',
    'name.granary' => 'Granary',
    'name.watchtower' => 'Watchtower',
    'name.marsh' => 'Marsh',
    'name.drain' => 'Drain the marsh',
    'name.march' => 'March',
    'setting.drill' => 'Muster hall drill',
    'setting.calling' => 'Calling',
    'option.warlike' => 'Warlike',
    'option.pious' => 'Pious',
    // units and jobs
    'name.soldier' => 'Spearman',
    'name.archer' => 'Longbow',
    'name.spy' => 'Sneak',
    'name.mage' => 'Hedge-witch',
    'name.miner' => 'Miner',
    // peoples
    'name.human' => 'Valefolk',
    'name.elf' => 'Woodkin',
    'name.dwarf' => 'Hillkin',
    // what a turn is spent on, and orders
    'action.farm' => 'Work the fields',
    'name.tax' => 'Collect rents',
    'name.explore' => 'Walk the borders',
    'name.feast' => 'Hold a feast',
    'name.expedition' => 'Border march',
    // attacks, covert ops and spells
    'name.raid' => 'Raid',
    'name.volley' => 'Arrow storm',
    'name.fire_arrows' => 'Fire arrows',
    'name.scout' => 'Scout',
    'name.pilfer' => 'Pilfer',
    'name.bless' => 'Harvest blessing',
    'name.blight' => 'Blight',
    'name.rumour' => 'Spread rumours',
    'name.reckoning' => 'Reckoning',
    'name.appraise' => 'Appraisal',
    'name.cleanse' => 'Cleansing',
    'name.gloom' => 'Gloom',
    'op_group.hearth' => 'Book of the Hearth',
    'op_group.thorn' => 'Book of Thorns',
    // treaties: each type named in full, as it reads in "signed a ..." and "ended its ..."
    'name.peace' => 'Peace treaty',
    'name.pact' => 'Shield pact',
    'name.fealty' => 'Oath of fealty',
    'name.league' => 'Valley league',
    'name.forage' => 'Forage the woods',
    'hint.forage' => 'Gather 80 food from the woods. A league partner gets a quarter as much.',
    'name.charter' => 'Charter',
    'name.pillage' => 'Pillage farms',
    'hint.pillage' => 'Carry off 60 grain from the farms of an empire you are at war with.',
    // the realm's own actions, with a line on the Actions page
    'name.alms' => 'Give alms',
    'hint.alms' => 'Give 20 silver to each poor family. Every gift lifts good cheer by 1.',
    'name.envoy' => 'Send an envoy',
    'hint.envoy' => 'Send gifts to another realm. The envoy arrives at the next nightly run, and the whole vale hears of it.',
    // meters
    'name.cheer' => 'Good cheer',
    // moods
    'level.calm' => 'Content',
    'level.uneasy' => 'Grumbling',
    'level.angry' => 'Angry',
    'level.revolt' => 'In revolt',
    // ranking columns
    'ranking.muster' => 'Muster',
    'ranking.gold' => 'Gold',
    'title.warden_of_the_marches' => 'Warden of the Marches',
    'title.marshal_of_the_vale' => 'Marshal of the Vale',
    'title.master_of_coin' => 'Master of Coin',
    // offers
    'offer.merchant' => 'The travelling merchant',
    'offer.merchant.desc' => 'A merchant of the high roads has pulled his wagons up at your gate. His grain is cheap, and the people eat well on it: they multiply faster for half a day.',
    // events
    'event.harvest_festival' => 'The harvest festival',
    'headline.harvest_festival' => 'The harvest festival has come to the vale: every realm\'s granaries are filled.',
    'outcome.harvest_festival' => 'The harvest festival has come to your realm. You gained {gave} and your people multiply faster for {hours} hours.',
    // honours
    'hall.honour.largest' => 'Widest lands',
    'hall.honour.richest' => 'Deepest coffers',
    'hall.honour.mightiest' => 'Strongest muster',
    // how a round ended, as the line on its Hall of Fame (docs/RULESETS.md, "However a round ends"): the engine's lines cover any other ending
    'hall.ended.time.first' => 'The year turned on {round}, and {winner} stood highest in the vale with a score of {score}.',
    'hall.ended.time.shared' => 'The year turned on {round} with {winner} standing level at the top, each on a score of {score}.',
    'hall.ended.time.none' => 'The year turned on {round}, and no realm was left in the vale to be counted.',
    'hall.ended.admin.first' => 'The keepers of the vale called {round} to a close before its time, with {winner} standing highest on a score of {score}.',
    'hall.ended.admin.shared' => 'The keepers of the vale called {round} to a close before its time, with {winner} standing level at the top, each on a score of {score}.',
    'hall.ended.admin.none' => 'The keepers of the vale called {round} to a close before its time, with no realm left to count.',
    'hall.ended.remaining.declared' => 'The vale had emptied by the end of {round}, and {winner} was the realm left standing, on a score of {score}.',
    'hall.ended.goal.declared' => '{winner} was the first to reach {target} {goal_measure}, and the whole vale gave it {round}.',
];
