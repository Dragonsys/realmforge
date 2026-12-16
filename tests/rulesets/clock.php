<?php

declare(strict_types=1);

/**
 * Ruleset "clock": the made-up `test` ruleset run on a daily clock (pace.clock), for the clock tests. A day is 540
 * "minutes" of an evening's play, refilled at 05:00 UTC, none of it kept overnight (bank false). Spending runs no
 * tick (tick false: the economy runs in the nightly run at 05:00), so there are no focus actions and nothing to play
 * automatically. Attacks and ops cost minutes: a raid 60-120, a scout 10-30, a pilfer 45; a skirmish has no cost of
 * its own and pays the combat default of 90, and bless and blight cost nothing. The story clock shows 17:00 at the
 * day's start.
 */
$c = require __DIR__ . '/test.php';

$c['key'] = 'clock';
$c['name'] = 'Clock Realm';
$c['pace'] = [
    'turns_per_day' => 540,
    'max_turns' => 540,
    'start_turns' => 540,
    'protection_turns' => 0,
    'clock' => ['refill_hour' => 5, 'bank' => false, 'tick' => false, 'unit' => 'minutes', 'shows_from' => 1020],
];
$c['nightly'] = ['hour' => 5, 'tick' => true];
unset($c['actions'], $c['autoplay']);

$c['orders']['expedition']['turns'] = 120;
$c['combat']['turns'] = 90;
$c['attack_types']['raid']['turns'] = [60, 120];
$c['attack_types']['skirmish'] = ['attackers' => 'all', 'defenders' => 'all', 'takes' => 'land', 'share' => 0.05];
$c['ops']['scout']['turns'] = [10, 30];
$c['ops']['pilfer']['turns'] = 45;
// not set: bless and blight cost no turns

return $c;
