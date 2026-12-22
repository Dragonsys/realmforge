<?php

declare(strict_types=1);

namespace RealmForge\Rulesets;

/**
 * Round modifiers (docs/RULESETS.md#round-modifiers, docs/ENGINE_PLAN.md 0.4.0 part 3): changes to a ruleset's config
 * that the admin picks when starting a round and that hold until it ends. A modifier is a definition with any of
 *
 * - `set`: config path => new value, for a value that exists;
 * - `scale`: config path => factor, for a number that exists (a whole number stays whole);
 * - `off`: optional sections or keys to remove (`bank.interest`, `ops`);
 * - `modifiers`: round-wide multipliers, or `+` bonuses, that every empire gets (ConfigRuleset::modifier() and
 *   bonus() read them; the bonuses list shows each as the source `round:<key>`).
 *
 * A path is dotted keys (`pace.turns_per_day`, `units.knight.cost.gold`); a key that holds a dot itself, such as the
 * modifier `decay.food`, is found too. The ruleset's own definitions are its `round_modifiers` section; the engine adds
 * `fast`, `slow`, `peaceful`, `no_trade`, `no_alliances`, `no_aid` and `no_messages` (builtIns()) wherever they make sense, unless the section names the same key
 * (its own definition wins) or sets it to false (hidden).
 *
 * apply() turns a config and a choice into the config the round plays on, and checks the result with RulesetSchema; a
 * modifier may not add or remove an item key (a resource, unit, land type, building, job, meter, race or empire
 * setting). A ruleset's own `set` must name a value the config has; the engine's built-ins may also set a switch the
 * config leaves out because it defaults to on (`diplomacy.alliances`), which creates the key. The applied config keeps the section, lists the choice in `round_active` and keeps the config it was applied
 * to in `round_base`.
 */
final class RoundModifiers
{
    /** The modifiers the engine offers every game, in the order the choices are listed. */
    public const BUILT_IN = ['fast', 'slow', 'peaceful', 'no_trade', 'no_alliances', 'no_aid', 'no_messages'];

    /** The parts of a definition. */
    public const PARTS = ['set', 'scale', 'off', 'modifiers'];

    /** The keys of a definition. */
    public const KEYS = ['name', 'description', 'set', 'scale', 'off', 'modifiers'];

    /** A config path: dotted keys, each a short lowercase word (a `+` bonus name may start with a plus). */
    public const PATH = '/^\+?[a-z0-9_]+(\.\+?[a-z0-9_]+)*$/';

    /** Sections whose keys a modifier may not add to or remove from: what an empire's stored state is keyed by. */
    public const ITEM_SECTIONS = ['resources', 'land.types', 'units', 'buildings', 'jobs', 'meters', 'races', 'empire_settings'];

    /** The top-level keys a modifier may not touch: the ruleset's identity and the round modifiers themselves. */
    public const LOCKED = ['round_modifiers', 'round_goals', 'seasons', 'round_active', 'round_base', 'key', 'name', 'tagline', 'family', 'version', 'class', 'turn_model'];

    /** The longest name and description a ruleset's own definition may have. */
    public const NAME_MAX = 64;
    public const DESCRIPTION_MAX = 300;

    // ------------------------------------------------------------------ what there is to choose

    /**
     * The choices for a config, in the order they are listed: the ruleset's own, then the built-ins that make sense for
     * it. Each has a `name` and `description` (null for a built-in: the engine words it in lang `round_modifier.<key>`
     * and `round_modifier_desc.<key>`), whether it is `builtin`, and its `set`, `scale`, `off` and `modifiers`. This is
     * a cheap look at the config: whether a built-in works with the rest of it is known only by trying it (apply()).
     * @param array<string,mixed> $c
     * @return array<string,array{name:?string, description:?string, builtin:bool, set:array<string,mixed>,
     *     scale:array<string,int|float>, off:list<string>, modifiers:array<string,int|float>}>
     */
    public static function catalogue(array $c): array
    {
        $own = is_array($c['round_modifiers'] ?? null) ? $c['round_modifiers'] : [];
        $out = [];
        foreach ($own as $key => $def) {
            if (is_array($def)) {
                $out[(string)$key] = self::define($def, false);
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
     * The engine's own modifiers for a config, where they make sense:
     *
     * - `fast` and `slow`: the pace twice as quick or half as quick. DailyTurns: turns a day and the turns kept
     *   (x2, x0.5). ContinuousWithActions: the economy tick and the time a turn stands for (x0.5, x2: the same
     *   production per tick, ticks twice as often) and the action turns a day and kept (x2, x0.5). WorldCalendar: the
     *   length of a game day (x0.5, x2: each empire still plans its actions a day, so twice as many in the same time).
     *   Starting turns and protection stay as the ruleset sets them.
     * - `peaceful`: attacks (and the group attacks of `combat.group`), ops (with their daily cap and books) and raiders off, and the `against.<type>`,
     *   `covert.<group>` and `magic.<group>` modifiers that named them. Only where there is something to switch off.
     * - `no_trade`: player trade (listings and deals) and the world market off. Only where there is either.
     * - `no_alliances` (and group attacks, which need alliances), `no_aid` and `no_messages`: `diplomacy.alliances`, `diplomacy.aid` and `messages.players` set to
     *   false. Each only while the switch is on; `no_aid` only where a treaty allows aid.
     *
     * @param array<string,mixed> $c
     * @return array<string,array{name:?string, description:?string, builtin:bool, set:array<string,mixed>,
     *     scale:array<string,int|float>, off:list<string>, modifiers:array<string,int|float>}>
     */
    public static function builtIns(array $c): array
    {
        $out = [];
        $pace = match (TurnModel::tryFrom((string)($c['turn_model'] ?? ''))) {
            TurnModel::DailyTurns => ['pace.turns_per_day' => 2.0, 'pace.max_turns' => 2.0],
            TurnModel::ContinuousWithActions => ['pace.tick_minutes' => 0.5, 'pace.turn_minutes' => 0.5,
                'pace.action_turns_per_day' => 2.0, 'pace.max_action_turns' => 2.0],
            TurnModel::WorldCalendar => ['pace.day_minutes' => 0.5],
            null => [],
        };
        if ($pace !== []) {
            $out['fast'] = self::define(['scale' => $pace], true);
            $out['slow'] = self::define(['scale' => array_map(static fn(float $f): float => 1 / $f, $pace)], true);
        }
        $has = static fn(string $section): bool => !empty($c[$section]);
        if ($has('attack_types') || $has('ops') || $has('raiders')) {
            $out['peaceful'] = self::define(['off' => ['attack_types', 'ops', 'op_limits', 'op_groups', 'raiders', 'combat.group']], true);
        }
        if ($has('trade') || $has('market')) {
            $out['no_trade'] = self::define(['off' => ['trade', 'market']], true);
        }
        $diplomacy = is_array($c['diplomacy'] ?? null) ? $c['diplomacy'] : [];
        if (($diplomacy['alliances'] ?? true) !== false) {
            $out['no_alliances'] = self::define(['set' => ['diplomacy.alliances' => false], 'off' => ['combat.group']], true);
        }
        $aidTreaty = array_filter(is_array($c['treaties'] ?? null) ? $c['treaties'] : [], static fn(mixed $t): bool => is_array($t) && !empty($t['aid']));
        if (($diplomacy['aid'] ?? true) !== false && $aidTreaty !== []) {
            $out['no_aid'] = self::define(['set' => ['diplomacy.aid' => false]], true);
        }
        $messages = is_array($c['messages'] ?? null) ? $c['messages'] : [];
        if (($messages['players'] ?? true) !== false) {
            $out['no_messages'] = self::define(['set' => ['messages.players' => false]], true);
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $d
     * @return array{name:?string, description:?string, builtin:bool, set:array<string,mixed>, scale:array<string,int|float>,
     *     off:list<string>, modifiers:array<string,int|float>}
     */
    private static function define(array $d, bool $builtin): array
    {
        return ['name' => is_string($d['name'] ?? null) ? $d['name'] : null,
            'description' => is_string($d['description'] ?? null) ? $d['description'] : null, 'builtin' => $builtin,
            'set' => is_array($d['set'] ?? null) ? $d['set'] : [], 'scale' => is_array($d['scale'] ?? null) ? $d['scale'] : [],
            'off' => is_array($d['off'] ?? null) ? array_values($d['off']) : [],
            'modifiers' => is_array($d['modifiers'] ?? null) ? $d['modifiers'] : []];
    }

    // ------------------------------------------------------------------ choosing and applying

    /**
     * A choice checked and put in order: the keys without repeats, in the order of catalogue(), and the config the round
     * would play on is checked as a whole (apply()).
     * @param array<string,mixed> $c a config no modifier has been applied to
     * @param array<int|string,mixed> $keys
     * @return list<string>
     * @throws InvalidRoundModifiers an unknown key, a set that cancels itself out, or a result RulesetSchema refuses
     */
    public static function choose(array $c, array $keys): array
    {
        $keys = self::order($c, $keys);
        self::apply($c, $keys);
        return $keys;
    }

    /**
     * The config with the chosen modifiers applied, in the order of catalogue(): each one's `set`, then `scale`, then
     * `off`. The result is checked by RulesetSchema, and the item keys of resources, land types, units and the other
     * item sections must be the same. With none chosen the config is returned as it is.
     * @param array<string,mixed> $c
     * @param array<int|string,mixed> $keys
     * @return array<string,mixed> the config, with `round_active` listing the keys applied and `round_base` the config
     *     as it was (a running round's ruleset still knows what a round could be started with)
     * @throws InvalidRoundModifiers
     */
    public static function apply(array $c, array $keys): array
    {
        $keys = self::order($c, $keys);
        if ($keys === []) {
            return $c;
        }
        if (isset($c['round_active'])) {
            throw new InvalidRoundModifiers($keys, ['the config already has round modifiers applied']);
        }
        $catalogue = self::catalogue($c);
        $out = $c;
        $problems = [];
        foreach ($keys as $key) {
            self::applyOne($out, $key, $catalogue[$key], $problems);
        }
        $problems = array_merge($problems, self::itemProblems($c, $out));
        if ($problems === []) {
            $out = self::pruneMapRanges(self::pruneImages(self::prune($c, $out)));
            $out['round_active'] = $keys;
            $problems = (new RulesetSchema())->validate($out);
        }
        if ($problems !== []) {
            throw new InvalidRoundModifiers($keys, $problems);
        }
        $out['round_base'] = $c;
        return $out;
    }

    /**
     * The keys, each once, in the order of catalogue().
     * @param array<string,mixed> $c
     * @param array<int|string,mixed> $keys
     * @return list<string>
     * @throws InvalidRoundModifiers
     */
    private static function order(array $c, array $keys): array
    {
        $catalogue = self::catalogue($c);
        $problems = [];
        $given = [];
        foreach ($keys as $key) {
            if (!is_string($key) || !isset($catalogue[$key])) {
                $problems[] = "'" . (is_scalar($key) ? (string)$key : '?') . "' is not a round modifier of this ruleset";
            } else {
                $given[$key] = true;
            }
        }
        if (isset($given['fast'], $given['slow']) && $catalogue['fast']['builtin'] && $catalogue['slow']['builtin']) {
            $problems[] = 'fast and slow cancel each other out';
        }
        $ordered = array_values(array_filter(array_keys($catalogue), static fn(string $k): bool => isset($given[$k])));
        if ($problems !== []) {
            throw new InvalidRoundModifiers(array_values(array_filter($keys, 'is_string')), $problems);
        }
        return $ordered;
    }

    /**
     * Apply one modifier to $c.
     * @param array<array-key,mixed> $c
     * @param array{name:?string, description:?string, builtin:bool, set:array<string,mixed>, scale:array<string,mixed>,
     *     off:list<string>, modifiers:array<string,int|float>} $def
     * @param list<string> $problems
     */
    private static function applyOne(array &$c, string $key, array $def, array &$problems): void
    {
        $at = "round_modifiers.$key";
        foreach ($def['set'] as $path => $value) {
            $path = (string)$path;
            // an engine modifier may set a switch the config leaves out (it defaults to on): the key is made
            $keys = self::locate($c, $path, "$at.set.$path", $problems, false, $def['builtin']);
            if ($keys === null) {
                continue;
            }
            if (self::keysOf($c, $keys) !== null && is_array(self::read($c, $keys)) !== is_array($value)) {
                $problems[] = "$at.set.$path must be " . (is_array($value) ? 'a value, not a list' : 'a list');
                continue;
            }
            self::write($c, $keys, $value);
        }
        foreach ($def['scale'] as $path => $factor) {
            $path = (string)$path;
            $keys = self::locate($c, $path, "$at.scale.$path", $problems);
            if ($keys === null) {
                continue;
            }
            $value = self::read($c, $keys);
            if (!is_int($value) && !is_float($value)) {
                $problems[] = "$at.scale.$path is not a number in the config";
            } elseif ((!is_int($factor) && !is_float($factor)) || $factor <= 0) {
                $problems[] = "$at.scale.$path must be a factor above 0";
            } else {
                self::write($c, $keys, is_int($value) ? (int)round($value * $factor) : round($value * $factor, 6));
            }
        }
        foreach ($def['off'] as $path) {
            $path = (string)$path;
            $keys = self::locate($c, $path, "$at.off.$path", $problems, $def['builtin']);
            if ($keys !== null && $keys !== []) {
                self::remove($c, $keys);
            }
        }
    }

    /**
     * The keys a path names, or null (a problem when $lenient is false) when it names nothing; with $create, a path that
     * names nothing gives its own keys, for a value to be made there.
     * @param array<array-key,mixed> $c
     * @param list<string> $problems
     * @return ?list<string>
     */
    private static function locate(array $c, string $path, string $at, array &$problems, bool $lenient = false, bool $create = false): ?array
    {
        if (preg_match(self::PATH, $path) !== 1 || in_array(explode('.', $path, 2)[0], self::LOCKED, true)) {
            $problems[] = "$at is not a path a modifier may change";
            return null;
        }
        $keys = self::keysOf($c, explode('.', $path));
        if ($keys === null && $create) {
            return explode('.', $path);
        }
        if ($keys === null && !$lenient) {
            $problems[] = "$at names nothing in the config";
        }
        return $keys;
    }

    /**
     * The actual keys, from the top, that a path's segments name; a key may hold dots (the modifier `decay.food`), so
     * the longest run of segments that is a key wins at each level.
     * @param array<array-key,mixed> $node
     * @param list<string> $segments
     * @return ?list<string>
     */
    private static function keysOf(array $node, array $segments): ?array
    {
        for ($n = count($segments); $n >= 1; $n--) {
            $key = implode('.', array_slice($segments, 0, $n));
            if (!array_key_exists($key, $node)) {
                continue;
            }
            $rest = array_slice($segments, $n);
            if ($rest === []) {
                return [$key];
            }
            if (is_array($node[$key]) && ($deeper = self::keysOf($node[$key], $rest)) !== null) {
                return [$key, ...$deeper];
            }
        }
        return null;
    }

    /** @param array<array-key,mixed> $c @param list<string> $keys */
    private static function read(array $c, array $keys): mixed
    {
        foreach ($keys as $k) {
            $c = $c[$k];
        }
        return $c;
    }

    /** @param array<array-key,mixed> $c @param list<string> $keys */
    private static function write(array &$c, array $keys, mixed $value): void
    {
        $node = &$c;
        foreach ($keys as $k) {
            $node = &$node[$k];
        }
        $node = $value;
    }

    /** @param array<array-key,mixed> $c @param list<string> $keys */
    private static function remove(array &$c, array $keys): void
    {
        $last = array_pop($keys);
        $node = &$c;
        foreach ($keys as $k) {
            $node = &$node[$k];
        }
        $wasList = array_is_list($node);
        unset($node[$last]);
        if ($wasList) {
            $node = array_values($node);
        }
    }

    /**
     * What is wrong with the item keys: those of an item section that the modifiers added or removed.
     * @param array<string,mixed> $before @param array<string,mixed> $after
     * @return list<string>
     */
    private static function itemProblems(array $before, array $after): array
    {
        $problems = [];
        foreach (self::ITEM_SECTIONS as $path) {
            $a = self::itemKeys($before, $path);
            $b = self::itemKeys($after, $path);
            foreach (array_diff($b, $a) as $k) {
                $problems[] = "$path.$k is a new item key: a modifier may not add one";
            }
            foreach (array_diff($a, $b) as $k) {
                $problems[] = "$path.$k is gone: a modifier may not remove an item key";
            }
        }
        return $problems;
    }

    /** @param array<string,mixed> $c @return list<string> */
    private static function itemKeys(array $c, string $path): array
    {
        foreach (explode('.', $path) as $part) {
            $c = is_array($c[$part] ?? null) ? $c[$part] : [];
        }
        return array_map('strval', array_keys($c));
    }

    /**
     * Take the pictures of an attack type or an op out of the `images` section once the section that had it is gone or
     * smaller (`peaceful` takes both away), so the schema, which refuses a picture for something the ruleset does not
     * define, still passes.
     * @param array<string,mixed> $after
     * @return array<string,mixed>
     */
    private static function pruneImages(array $after): array
    {
        if (!is_array($after['images'] ?? null)) {
            return $after;
        }
        foreach (['attack_types', 'ops'] as $section) {
            if (is_array($after['images'][$section] ?? null)) {
                $kept = array_intersect_key($after['images'][$section], is_array($after[$section] ?? null) ? $after[$section] : []);
                if ($kept === []) {
                    unset($after['images'][$section]);
                } else {
                    $after['images'][$section] = $kept;
                }
            }
        }
        return $after;
    }

    /**
     * Take the `map.rules` ranges of an attack type or an op out once that section is gone or smaller (`peaceful` takes both away),
     * as for the pictures: the schema refuses a range for something the ruleset does not define.
     * @param array<string,mixed> $after
     * @return array<string,mixed>
     */
    private static function pruneMapRanges(array $after): array
    {
        foreach (['attack' => 'attack_types', 'op' => 'ops'] as $group => $section) {
            if (is_array($after['map']['rules'][$group]['range'] ?? null)) {
                $kept = array_intersect_key($after['map']['rules'][$group]['range'], is_array($after[$section] ?? null) ? $after[$section] : []);
                if ($kept === []) {
                    unset($after['map']['rules'][$group]['range']);
                } else {
                    $after['map']['rules'][$group]['range'] = $kept;
                }
            }
        }
        return $after;
    }

    /**
     * Take the modifiers that named an attack type or an op group out of the config once the section that had it is
     * gone or smaller: `against.<type>`, `covert.<group>` and `magic.<group>`, in every `modifiers` and `boost` list and
     * every timed effect.
     * @param array<string,mixed> $before @param array<string,mixed> $after
     * @return array<string,mixed>
     */
    private static function prune(array $before, array $after): array
    {
        $types = array_map('strval', array_keys(is_array($after['attack_types'] ?? null) ? $after['attack_types'] : []));
        $groups = array_map('strval', array_keys(is_array($after['op_groups']['groups'] ?? null) ? $after['op_groups']['groups'] : []));
        $changed = $types !== array_map('strval', array_keys(is_array($before['attack_types'] ?? null) ? $before['attack_types'] : []))
            || $groups !== array_map('strval', array_keys(is_array($before['op_groups']['groups'] ?? null) ? $before['op_groups']['groups'] : []));
        if (!$changed) {
            return $after;
        }
        $dangling = static function (string $name) use ($types, $groups): bool {
            [$prefix, $rest] = array_pad(explode('.', ltrim($name, '+'), 2), 2, null);
            return $rest !== null && match ($prefix) {
                'against' => !in_array($rest, $types, true),
                'covert', 'magic' => !in_array($rest, $groups, true),
                default => false,
            };
        };
        $own = $after['round_modifiers'] ?? null;
        $walk = static function (array $node) use (&$walk, $dangling): array {
            $out = [];
            foreach ($node as $key => $value) {
                if (!is_array($value)) {
                    $out[$key] = $value;
                } elseif (($key === 'modifiers' || $key === 'boost') && !array_is_list($value)) {
                    $out[$key] = array_filter($value, static fn(mixed $v, int|string $name): bool => !$dangling((string)$name),
                        ARRAY_FILTER_USE_BOTH);
                } elseif ($key === 'effects' && array_is_list($value)) {
                    $out[$key] = array_values(array_filter($value, static fn(mixed $e): bool => !is_array($e)
                        || !is_string($e['modifier'] ?? null) || !$dangling($e['modifier'])));
                } else {
                    $out[$key] = $walk($value);
                }
            }
            return $out;
        };
        $pruned = $walk($after);
        if ($own !== null) {
            $pruned['round_modifiers'] = $own;
        }
        return $pruned;
    }
}
