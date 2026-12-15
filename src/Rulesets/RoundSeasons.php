<?php

declare(strict_types=1);

namespace RealmForge\Rulesets;

/**
 * Seasons and tournaments (docs/RULESETS.md#seasons-and-tournaments, docs/ENGINE_PLAN.md 0.4.0 part 3): a ruleset's own
 * packaged rounds, its `seasons` section. A season is a `name`, an optional `description`, the round's length in `days`
 * (unused where the ruleset gives a set end day, `round.ends_on_day`), its `modifiers` (keys of the round modifiers), a
 * `goal` (`key` of a round goal and, for a `first_to` goal, its `target`) and, for a tournament, `tournament: true` with
 * `signup_hours`.
 *
 * Choosing a season (the admin's start form, or the `rounds.season` setting for rounds that start on their own) fills the
 * round's length, modifiers and goal, and labels the round with the season's name. A tournament round opens its sign-up
 * first: it is created with its start `signup_hours` ahead.
 */
final class RoundSeasons
{
    /** The keys of a definition. */
    public const KEYS = ['name', 'description', 'days', 'modifiers', 'goal', 'tournament', 'signup_hours'];

    /** The keys of a season's goal. */
    public const GOAL_KEYS = ['key', 'target'];

    public const MAX_SIGNUP_HOURS = 720;

    /**
     * The seasons of a config, in the ruleset's order.
     * @param array<string,mixed> $c
     * @return array<string,array{name:string, description:?string, days:?int, modifiers:list<string>,
     *     goal:?array{key:string, target:?int}, tournament:bool, signup_hours:int}>
     */
    public static function catalogue(array $c): array
    {
        $out = [];
        foreach (is_array($c['seasons'] ?? null) ? $c['seasons'] : [] as $key => $def) {
            if (!is_array($def)) {
                continue;
            }
            $goal = is_array($def['goal'] ?? null) && is_string($def['goal']['key'] ?? null) ? $def['goal'] : null;
            $out[(string)$key] = ['name' => is_string($def['name'] ?? null) ? $def['name'] : (string)$key,
                'description' => is_string($def['description'] ?? null) ? $def['description'] : null,
                'days' => is_int($def['days'] ?? null) ? $def['days'] : null,
                'modifiers' => is_array($def['modifiers'] ?? null) ? array_values(array_filter($def['modifiers'], 'is_string')) : [],
                'goal' => $goal === null ? null : ['key' => $goal['key'], 'target' => is_int($goal['target'] ?? null) ? $goal['target'] : null],
                'tournament' => ($def['tournament'] ?? false) === true,
                'signup_hours' => ($def['tournament'] ?? false) === true && is_int($def['signup_hours'] ?? null) ? $def['signup_hours'] : 0];
        }
        return $out;
    }

    /**
     * A season looked up by key.
     * @param array<string,mixed> $c
     * @return array{name:string, description:?string, days:?int, modifiers:list<string>,
     *     goal:?array{key:string, target:?int}, tournament:bool, signup_hours:int}
     * @throws InvalidRoundSeason for a key that is not a season of the config
     */
    public static function find(array $c, mixed $key): array
    {
        $catalogue = self::catalogue($c);
        if (!is_string($key) || !isset($catalogue[$key])) {
            throw new InvalidRoundSeason("'" . (is_scalar($key) ? (string)$key : '?') . "' is not a season of this ruleset");
        }
        return $catalogue[$key];
    }
}
