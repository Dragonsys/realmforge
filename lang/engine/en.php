<?php

declare(strict_types=1);

/**
 * The engine's own wording, in plain English. A ruleset overrides any line in lang/<ruleset>/en.php and names its
 * items there ('name.plains' => 'Grasslands'). See src/Core/Lang.php for how {parameters} are filled in.
 */
return [
    // ---------------------------------------------------------------- what one request of turns did
    'event.explored' => 'Your scouts claimed {acres} acres of {land_type}.',
    'event.produced' => 'Your realm produced {amount} {target}.',
    'event.taxes' => 'Taxes brought in {amount} {resource}.',
    'event.upkeep' => 'Upkeep cost {amount} {resource}.',
    'event.unpaid' => 'You were {short} {resource} short of your upkeep.',
    'event.fed' => 'Your people and troops ate {amount} food.',
    'event.famine' => 'Famine: you were {short} food short and {lost} people died.',
    'event.population' => 'Population changed by {change} (room for {capacity}).',
    'event.decay' => '{amount} {resource} spoiled.',
    'event.unrest_worse' => 'Your people grow restless: they are now {level}.',
    'event.unrest_better' => 'Your people settle down: they are now {level}.',

    // ---------------------------------------------------------------- news (news.<event>)
    'news.founded' => 'The realm of {empire} was founded.',
    'news.turns' => 'You spent {turns} turns ({action}).',
    'news.built' => 'You built {count} {building}.',
    'news.famine' => 'Famine: you were {short} food short and {lost} people died.',
    'news.unpaid' => 'You could not pay {short} {resource} of upkeep.',
    'news.unrest_worse' => 'Your people grew restless: they are now {level}.',
    'news.unrest_better' => 'Your people settled down: they are now {level}.',
    'news.order_sent' => 'Your {order} set out with {units} units; it arrives in {minutes} minutes.',
    'news.order_back' => 'Your {order} returned: {acres} acres claimed, {lost} units lost.',
    'news.plan_failed' => 'Your {order} planned for day {day} could not set out, so that action was auto-played.',
    'news.days' => 'Days {first} to {last} passed; {auto} actions were auto-played.',
    'action.' => 'no focus',

    // ---------------------------------------------------------------- refusals (error.<key>)
    'error.bad_username' => 'A player name is 3 to 24 letters, digits, spaces, dots, dashes or underscores, starting and ending with a letter or digit.',
    'error.bad_email' => 'That is not an email address.',
    'error.bad_password' => 'A password is {min} to {max} characters.',
    'error.username_taken' => 'That player name is taken.',
    'error.email_taken' => 'That email address already has an account.',
    'error.bad_login' => 'That name and password do not match an account.',
    'error.throttled' => 'Too many tries. Wait a few minutes and try again.',
    'error.bad_empire_name' => 'An empire name is 3 to 32 letters, digits, spaces, dots, dashes or apostrophes.',
    'error.bad_choice' => 'Please make every choice on the form.',
    'error.has_empire' => 'You already have an empire in this round.',
    'error.name_taken' => 'Another empire has that name.',
    'error.no_empire' => 'You have no empire in this round yet.',
    'error.no_round' => 'No round is running. Check back soon.',
    'error.round_closed' => 'This round is over.',
    'error.round_active' => 'A round is already running.',
    'error.bad_round_name' => 'A round name is 1 to 64 characters.',
    'error.bad_round_length' => 'A round lasts 1 to 365 days.',
    'error.unknown' => 'There is no {item} in this game.',
    'error.bad_count' => 'Enter a number of at least 1.',
    'error.not_enough' => 'You need {need} {resource} but have {have}.',
    'error.cannot_build' => 'You cannot build {building}: {reason}.',
    'reason.race' => 'only another race can build it',
    'reason.requires' => 'it needs another building first',
    'reason.excluded' => 'a building you own rules it out',
    'reason.max' => 'you have as many as you may',
    'error.wrong_race' => 'Your race cannot train {unit}.',
    'error.too_few' => 'You only have {have} {unit}.',
    'error.bad_tax_rate' => 'The tax rate must be from {min}% to {max}%.',
    'error.no_market' => 'This game has no land market.',
    'error.market_limit' => 'You may buy only {acres} more acres before your next turn.',
    'error.market_empty' => 'Only {acres} acres are for sale.',
    'error.no_turns' => 'That takes {need} turns and you have {have}.',
    'error.not_daily' => 'This game does not use daily turns.',
    'error.not_calendar' => 'This game has no world calendar.',
    'error.bad_slot' => 'A day has no such action slot.',
    'error.too_far' => 'You can plan only {days} days ahead.',
    'error.plan_orders' => 'In this game, an order is planned as one of your day\'s actions.',
    'error.wrong_unit' => '{unit} cannot go on that order.',
    'error.form_expired' => 'The form expired. Please try again.',
];
