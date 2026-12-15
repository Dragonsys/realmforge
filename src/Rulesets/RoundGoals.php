<?php

declare(strict_types=1);

namespace RealmForge\Rulesets;

/**
 * Round goals (docs/RULESETS.md#round-goals, docs/ENGINE_PLAN.md 0.4.0 part 3): what a round is played for, picked by the
 * admin when the round starts and fixed until it ends. A goal is a `measure` and a `kind`:
 *
 * - `first_to`: the round ends the moment an empire reaches a target (the admin gives the number), and that empire wins;
 * - `best`: the round runs to its end date and its final standings are ranked by the measure instead of score.
 *
 * A measure is `score`, `networth`, `land`, `population`, one of the ruleset's ranking columns, or one of a Hall of Fame
 * honour's measures (`military`, `resource.<key>`, `unit.<key>`, `building.<key>`). A `best` goal takes only the measures
 * the rankings can sort by (score, networth, land, population or a ranking column), so the rankings page and the final
 * standings agree.
 *
 * The ruleset's own goals are its `round_goals` section (`name`, `description`, `measure`, `kind` and, for a `first_to`
 * goal, an optional default `target`); the engine adds `first_land`, `first_networth` and `best_networth`, the last two
 * where the ruleset has a `networth` section, unless the section names the same key (its own definition wins) or sets it
 * to false (hidden).
 */
final class RoundGoals
{
    /** The goals the engine offers every game, in the order the choices are listed. */
    public const BUILT_IN = ['first_land', 'first_networth', 'best_networth'];

    public const KINDS = ['first_to', 'best'];

    /** The keys of a definition. */
    public const KEYS = ['name', 'description', 'measure', 'kind', 'target'];

    /** The measures of an empire that need no item key, besides a ranking column. */
    public const OWN = ['score', 'networth', 'land', 'population'];

    /** The measures a `best` goal may use besides a ranking column: what the rankings sort by. */
    public const SORTABLE = ['score', 'networth', 'land', 'population'];

    /** The most a target may be. */
    public const MAX_TARGET = 1_000_000_000_000;

    public const NAME_MAX = 64;
    public const DESCRIPTION_MAX = 300;

    /**
     * The goals a config offers, in the order they are listed: the ruleset's own, then the engine's that fit it. Each has
     * a `name` and `description` (null for a built-in: the engine words it in lang `round_goal.<key>` and
     * `round_goal_desc.<key>`), whether it is `builtin`, its `measure` and `kind`, and the default `target` of a
     * `first_to` goal (null for none).
     * @param array<string,mixed> $c
     * @return array<string,array{name:?string, description:?string, builtin:bool, measure:string, kind:string, target:?int}>
     */
    public static function catalogue(array $c): array
    {
        $own = is_array($c['round_goals'] ?? null) ? $c['round_goals'] : [];
        $out = [];
        foreach ($own as $key => $def) {
            if (is_array($def) && is_string($def['measure'] ?? null) && in_array($def['kind'] ?? null, self::KINDS, true)) {
                $out[(string)$key] = ['name' => is_string($def['name'] ?? null) ? $def['name'] : null,
                    'description' => is_string($def['description'] ?? null) ? $def['description'] : null, 'builtin' => false,
                    'measure' => $def['measure'], 'kind' => $def['kind'],
                    'target' => is_int($def['target'] ?? null) ? $def['target'] : null];
            }
        }
        foreach (self::builtIns($c) as $key => $def) {
            if (!array_key_exists($key, $own)) {
                $out[$key] = $def;
            }
        }
        return $out;
    }

    /**
     * The engine's own goals for a config: first to a number of acres (every game), and first to a net worth or the best
     * net worth at the end where the ruleset values what an empire owns.
     * @param array<string,mixed> $c
     * @return array<string,array{name:?string, description:?string, builtin:bool, measure:string, kind:string, target:?int}>
     */
    public static function builtIns(array $c): array
    {
        $make = static fn(string $measure, string $kind): array => ['name' => null, 'description' => null, 'builtin' => true,
            'measure' => $measure, 'kind' => $kind, 'target' => null];
        $out = ['first_land' => $make('land', 'first_to')];
        if (!empty($c['networth'])) {
            $out['first_networth'] = $make('networth', 'first_to');
            $out['best_networth'] = $make('networth', 'best');
        }
        return $out;
    }

    /**
     * A goal a round may start with, checked: the key must be one of the config's goals and a `first_to` goal needs a
     * target (the number given, or the goal's default). A `best` goal has no target.
     * @param array<string,mixed> $c
     * @return array{key:string, measure:string, kind:string, target:?int}
     * @throws \InvalidArgumentException with the problem in words
     */
    public static function choose(array $c, mixed $key, mixed $target): array
    {
        $catalogue = self::catalogue($c);
        if (!is_string($key) || !isset($catalogue[$key])) {
            throw new \InvalidArgumentException("'" . (is_scalar($key) ? (string)$key : '?') . "' is not a round goal of this ruleset");
        }
        $def = $catalogue[$key];
        if ($def['kind'] === 'best') {
            return ['key' => $key, 'measure' => $def['measure'], 'kind' => 'best', 'target' => null];
        }
        $target = is_string($target) && trim($target) === '' ? null : $target;
        if (is_string($target) && preg_match('/^\d{1,13}$/', trim($target)) === 1) {
            $target = (int)trim($target);
        }
        $target ??= $def['target'];
        if (!is_int($target) || $target < 1 || $target > self::MAX_TARGET) {
            throw new \InvalidArgumentException("the goal $key needs a target of 1 to " . self::MAX_TARGET);
        }
        return ['key' => $key, 'measure' => $def['measure'], 'kind' => 'first_to', 'target' => $target];
    }
}
