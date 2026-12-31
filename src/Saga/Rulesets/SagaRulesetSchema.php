<?php

declare(strict_types=1);

namespace RealmForge\Saga\Rulesets;

use RealmForge\Core\MapSpec;
use RealmForge\Core\Rulesets;
use RealmForge\Saga\SagaFamily;

/**
 * The shape of a Saga ruleset's config (rulesets/<key>/config.php), and the checks that catch a bad file before a game runs on it
 * (docs/SAGA_PLAN.md#sagarulesetinterface). validate() returns a list of problems, each naming the config path ("stats.strength.start
 * must be ..."), so a mistake in a balance change shows up as one clear line rather than a broken round; an empty list means the file
 * is good.
 *
 * The family's own sections and the core's `map` are checked in full, and so are the cross-references between them: a class adds to
 * stats and budgets that exist, an item is of a kind that exists, a place sells items and fights monsters that exist, and every place
 * can be reached from where a new character starts. The core's page sections (`navigation`, `layout`, `theme`, `themes`, `images`,
 * `messages`, `modules`, `round`) are checked for their shape only for now, and so are the `paths`, until the family has pages to
 * check them against.
 */
final class SagaRulesetSchema
{
    /** The top-level settings a config may have. */
    public const SECTIONS = ['key', 'name', 'tagline', 'family', 'version', 'class', 'day', 'budgets', 'stats', 'health', 'classes',
        'origins', 'levels', 'item_types', 'items', 'monsters', 'buffs', 'places', 'characters', 'combat', 'economy', 'death', 'cycle',
        'groups', 'score', 'map', 'round', 'messages', 'navigation', 'paths', 'layout', 'theme', 'themes', 'default_theme', 'images',
        'modules'];

    /** The sections that make it a game and not only an identity. */
    public const GAME_SECTIONS = ['day', 'budgets', 'stats', 'health', 'classes', 'origins', 'levels', 'item_types', 'items', 'monsters',
        'buffs', 'places', 'characters', 'combat', 'economy', 'death', 'cycle', 'groups', 'score', 'map'];

    /** A game day is a whole number of hours that divides the day, so it begins at the same hours every day. */
    public const LENGTHS = [1, 2, 3, 4, 6, 8, 12, 24];

    /** What a place may offer. */
    public const ACTIONS = ['fight', 'shop', 'rest', 'bank', 'train'];

    /** Whom a place is for: the living, the dead (a graveyard), or both. */
    public const PLACE_FOR = ['living', 'dead', 'both'];

    /** The kinds of group a ruleset may have. */
    public const GROUP_KINDS = ['team', 'gang', 'clan'];

    /** What a buff may change: multipliers, and the hit points restored (or taken) at the start of each round. */
    public const BUFF_MULTIPLIERS = ['attack', 'defense', 'damage', 'enemy_attack', 'enemy_defense', 'enemy_damage'];
    public const BUFF_MODS = ['attack', 'defense', 'damage', 'enemy_attack', 'enemy_defense', 'enemy_damage', 'regen'];

    /** Keys inside a section: short lowercase words. */
    public const ITEM_KEY = '/^[a-z][a-z0-9_]{0,31}$/';

    private const MAX_LEVELS = 100;
    private const BIG = 1_000_000_000;

    /** @var list<string> */
    private array $errors = [];

    /** @return list<string> problems with the identity part, which every ruleset file must have */
    public function identity(array $c): array
    {
        $this->errors = [];
        $this->checkIdentity($c);
        return $this->errors;
    }

    /** Whether the config is still only an identity (a ruleset whose game is not written yet). */
    public function identityOnly(array $c): bool
    {
        return array_intersect(self::GAME_SECTIONS, array_keys($c)) === [];
    }

    /** @return list<string> every problem in a whole ruleset; empty when it is playable */
    public function validate(array $c): array
    {
        $this->errors = [];
        $this->checkIdentity($c);
        foreach (array_keys($c) as $k) {
            if (!in_array($k, self::SECTIONS, true)) {
                $this->error((string)$k, 'is not a setting of a Saga ruleset (' . implode(', ', self::SECTIONS) . ')');
            }
        }
        $this->checkDay($c['day'] ?? null);
        $budgets = $this->checkBudgets($c['budgets'] ?? null);
        $stats = $this->checkStats($c['stats'] ?? null);
        $this->checkHealth($c['health'] ?? null, $stats);
        $this->checkChoices($c, $stats, $budgets);
        $levels = $this->checkLevels($c['levels'] ?? null);
        $types = $this->checkItemTypes($c['item_types'] ?? null);
        $items = $this->checkItems($c['items'] ?? null, $types, $stats, $levels);
        $monsters = $this->checkMonsters($c['monsters'] ?? null, $stats, $levels);
        $this->checkBuffs($c['buffs'] ?? null);
        $bank = is_array($c['economy'] ?? null) && array_key_exists('bank', $c['economy']);
        $places = $this->checkPlaces($c['places'] ?? null, $monsters, $items, $bank);
        $this->checkCharacters($c['characters'] ?? null, $places);
        $this->checkCombat($c['combat'] ?? null, $stats);
        $this->checkEconomy($c['economy'] ?? null, $budgets);
        $this->checkDeath($c['death'] ?? null);
        $this->checkCycle($c['cycle'] ?? null);
        $this->checkGroups($c['groups'] ?? null);
        $this->checkScore($c['score'] ?? null);
        $this->checkMap($c['map'] ?? null);
        $this->checkCore($c);
        return $this->errors;
    }

    // ------------------------------------------------------------------ identity

    private function checkIdentity(array $c): void
    {
        if (!is_string($c['key'] ?? null) || preg_match(Rulesets::KEY_PATTERN, $c['key']) !== 1) {
            $this->error('key', 'must be a short lowercase word');
        }
        foreach (['name', 'tagline'] as $field) {
            if (!is_string($c[$field] ?? null) || trim($c[$field]) === '') {
                $this->error($field, 'must be text');
            }
        }
        if (($c['family'] ?? null) !== SagaFamily::KEY) {
            $this->error('family', 'must be ' . SagaFamily::KEY . ' (this schema checks Saga rulesets)');
        }
    }

    // ------------------------------------------------------------------ the day, budgets and stats

    private function checkDay(mixed $day): void
    {
        if (!$this->settings($day, 'day', ['hour', 'length_hours', 'heal_percent', 'revive'], true)) {
            return;
        }
        $this->int($day, 'hour', 'day', 0, true, 23);
        if (array_key_exists('length_hours', $day) && (!is_int($day['length_hours']) || !in_array($day['length_hours'], self::LENGTHS, true))) {
            $this->error('day.length_hours', 'must be one of ' . implode(', ', self::LENGTHS) . ' (a day must divide 24 hours, so it begins at the same hours every day)');
        }
        $this->int($day, 'heal_percent', 'day', 0, false, 100);
        $this->bool($day, 'revive', 'day');
    }

    /** @return array<string,array<string,mixed>> the budgets as written (those that are well formed) */
    private function checkBudgets(mixed $budgets): array
    {
        if (!$this->keyed($budgets, 'budgets', 'budget key => settings (per_day, carry, max)')) {
            return [];
        }
        $ok = [];
        foreach ($budgets as $key => $def) {
            $p = "budgets.$key";
            if (preg_match(self::ITEM_KEY, (string)$key) !== 1) {
                $this->error($p, 'is not a short lowercase key');
                continue;
            }
            if (!$this->settings($def, $p, ['per_day', 'carry', 'max'], true)) {
                continue;
            }
            $this->int($def, 'per_day', $p, 0, true, 10000);
            $this->bool($def, 'carry', $p);
            if (array_key_exists('max', $def)) {
                if (!($def['carry'] ?? false)) {
                    $this->error("$p.max", 'is only for a budget that carries over (carry => true)');
                } elseif (!is_int($def['per_day'] ?? null) || !is_int($def['max']) || $def['max'] < $def['per_day'] || $def['max'] > 100000) {
                    $this->error("$p.max", 'must be a whole number from per_day to 100000');
                }
            }
            $ok[(string)$key] = $def;
        }
        return $ok;
    }

    /** @return array<string,array<string,mixed>> the stats as written (those that are well formed) */
    private function checkStats(mixed $stats): array
    {
        if (!$this->keyed($stats, 'stats', 'stat key => settings (min, max, start)')) {
            return [];
        }
        $ok = [];
        foreach ($stats as $key => $def) {
            $p = "stats.$key";
            if (preg_match(self::ITEM_KEY, (string)$key) !== 1) {
                $this->error($p, 'is not a short lowercase key');
                continue;
            }
            if (!$this->settings($def, $p, ['min', 'max', 'start'], true)) {
                continue;
            }
            $this->int($def, 'min', $p, 0, false, 9999);
            $this->int($def, 'max', $p, 1, false, 9999);
            $this->int($def, 'start', $p, 0, true, 9999);
            $min = is_int($def['min'] ?? 1) ? ($def['min'] ?? 1) : 1;
            $max = is_int($def['max'] ?? 99) ? ($def['max'] ?? 99) : 99;
            if ($min > $max) {
                $this->error($p, "has a min of $min above its max of $max");
            } elseif (is_int($def['start'] ?? null) && ($def['start'] < $min || $def['start'] > $max)) {
                $this->error("$p.start", "must be from the stat's min, $min, to its max, $max");
            }
            $ok[(string)$key] = $def;
        }
        return $ok;
    }

    /** @param array<string,array<string,mixed>> $stats */
    private function checkHealth(mixed $health, array $stats): void
    {
        if (!$this->settings($health, 'health', ['base', 'per_level', 'per_stat'], true)) {
            return;
        }
        $this->int($health, 'base', 'health', 1, true, 99999);
        $this->int($health, 'per_level', 'health', 0, false, 9999);
        if (array_key_exists('per_stat', $health)) {
            $this->statMap($health['per_stat'], 'health.per_stat', $stats, 0, 999);
        }
    }

    // ------------------------------------------------------------------ choices at the start: classes and origins

    /**
     * @param array<string,array<string,mixed>> $stats
     * @param array<string,array<string,mixed>> $budgets
     */
    private function checkChoices(array $c, array $stats, array $budgets): void
    {
        if (($c['classes'] ?? null) !== null) {
            $this->checkOptions($c['classes'], 'classes', $stats, $budgets);
        }
        if (($c['origins'] ?? null) === null) {
            return;
        }
        if (!$this->keyed($c['origins'], 'origins', 'choice group => option => settings (stats, budgets), such as a race or a specialty')) {
            return;
        }
        foreach ($c['origins'] as $group => $options) {
            if (preg_match(self::ITEM_KEY, (string)$group) !== 1) {
                $this->error("origins.$group", 'is not a short lowercase key');
            } elseif ($group === 'class') {
                $this->error("origins.$group", "cannot be called class, which is the name of the classes' own choice (use the classes section)");
            } else {
                $this->checkOptions($options, "origins.$group", $stats, $budgets);
            }
        }
    }

    /**
     * One group of options, each adding to stats and to the day's budgets.
     * @param array<string,array<string,mixed>> $stats
     * @param array<string,array<string,mixed>> $budgets
     */
    private function checkOptions(mixed $options, string $path, array $stats, array $budgets): void
    {
        if (!$this->keyed($options, $path, 'option key => settings (stats, budgets)')) {
            return;
        }
        foreach ($options as $key => $def) {
            $p = "$path.$key";
            if (preg_match(self::ITEM_KEY, (string)$key) !== 1) {
                $this->error($p, 'is not a short lowercase key');
                continue;
            }
            if (!$this->settings($def, $p, ['stats', 'budgets'], false)) {
                if ($def !== null) {
                    continue;
                }
                $this->error($p, 'must be a list of settings (stats, budgets)');
                continue;
            }
            if (array_key_exists('stats', $def)) {
                $this->statMap($def['stats'], "$p.stats", $stats, -999, 999);
            }
            if (array_key_exists('budgets', $def)) {
                $this->keyMap($def['budgets'], "$p.budgets", $budgets, 'a budget of the ruleset', -1000, 1000);
            }
        }
    }

    // ------------------------------------------------------------------ levels

    /** @return int the highest level (0 when the table is not usable) */
    private function checkLevels(mixed $levels): int
    {
        if (!$this->settings($levels, 'levels', ['xp', 'points'], true)) {
            return 0;
        }
        $this->int($levels, 'points', 'levels', 0, false, 99);
        $xp = $levels['xp'] ?? null;
        if (!is_array($xp) || !array_is_list($xp) || count($xp) < 2 || count($xp) > self::MAX_LEVELS) {
            $this->error('levels.xp', 'must be a list of the experience each level needs, from 2 to ' . self::MAX_LEVELS . ' levels');
            return 0;
        }
        $last = -1;
        foreach ($xp as $i => $value) {
            if (!is_int($value) || $value < 0 || $value > self::BIG) {
                $this->error("levels.xp.$i", 'must be a whole number of experience points');
                return 0;
            }
            if ($i === 0 && $value !== 0) {
                $this->error('levels.xp.0', 'must be 0, since a character starts at the first level');
            } elseif ($value <= $last) {
                $this->error("levels.xp.$i", 'must be more than the level before it needs');
            }
            $last = $value;
        }
        return count($xp);
    }

    // ------------------------------------------------------------------ items and monsters

    /** @return array<string,array<string,mixed>> */
    private function checkItemTypes(mixed $types): array
    {
        if ($types === null) {
            return [];
        }
        if (!$this->keyed($types, 'item_types', 'item type => settings (slot, stack, limit)')) {
            return [];
        }
        $ok = [];
        foreach ($types as $key => $def) {
            $p = "item_types.$key";
            if (preg_match(self::ITEM_KEY, (string)$key) !== 1) {
                $this->error($p, 'is not a short lowercase key');
                continue;
            }
            if (!$this->settings($def, $p, ['slot', 'stack', 'limit'], true)) {
                continue;
            }
            if (array_key_exists('slot', $def) && $def['slot'] !== null && (!is_string($def['slot']) || preg_match(self::ITEM_KEY, $def['slot']) !== 1)) {
                $this->error("$p.slot", 'must be a short lowercase key, or null for an item that is not worn');
            }
            $this->int($def, 'stack', $p, 1, false, 999);
            if (array_key_exists('limit', $def) && $def['limit'] !== null) {
                $this->int($def, 'limit', $p, 1, true, 999);
            }
            $ok[(string)$key] = $def;
        }
        return $ok;
    }

    /**
     * @param array<string,array<string,mixed>> $types
     * @param array<string,array<string,mixed>> $stats
     * @return array<string,array<string,mixed>>
     */
    private function checkItems(mixed $items, array $types, array $stats, int $topLevel): array
    {
        if ($items === null) {
            return [];
        }
        if (!$this->keyed($items, 'items', 'item key => settings (type, price, min_level, bonus, heal)')) {
            return [];
        }
        $ok = [];
        foreach ($items as $key => $def) {
            $p = "items.$key";
            if (preg_match(self::ITEM_KEY, (string)$key) !== 1) {
                $this->error($p, 'is not a short lowercase key');
                continue;
            }
            if (!$this->settings($def, $p, ['type', 'price', 'min_level', 'bonus', 'heal'], true)) {
                continue;
            }
            if (!is_string($def['type'] ?? null) || !isset($types[$def['type']])) {
                $this->error("$p.type", $types === [] ? 'is missing, or the ruleset has no item_types for it to name'
                    : 'must be one of the item types (' . implode(', ', array_keys($types)) . ')');
            }
            $this->int($def, 'price', $p, 0, true, self::BIG);
            $this->int($def, 'min_level', $p, 1, false, max(1, $topLevel));
            $this->int($def, 'heal', $p, 0, false, 99999);
            if (array_key_exists('bonus', $def)) {
                $this->statMap($def['bonus'], "$p.bonus", $stats, -999, 999);
            }
            $ok[(string)$key] = $def;
        }
        return $ok;
    }

    /**
     * @param array<string,array<string,mixed>> $stats
     * @return array<string,array<string,mixed>>
     */
    private function checkMonsters(mixed $monsters, array $stats, int $topLevel): array
    {
        if ($monsters === null) {
            return [];
        }
        if (!$this->keyed($monsters, 'monsters', 'monster key => settings (level, hp, stats, xp, gold)')) {
            return [];
        }
        $ok = [];
        foreach ($monsters as $key => $def) {
            $p = "monsters.$key";
            if (preg_match(self::ITEM_KEY, (string)$key) !== 1) {
                $this->error($p, 'is not a short lowercase key');
                continue;
            }
            if (!$this->settings($def, $p, ['level', 'hp', 'stats', 'xp', 'gold'], true)) {
                continue;
            }
            $this->int($def, 'level', $p, 1, true, max(1, $topLevel));
            $this->int($def, 'hp', $p, 1, true, 999999);
            $this->int($def, 'xp', $p, 0, false, self::BIG);
            if (array_key_exists('stats', $def)) {
                $this->statMap($def['stats'], "$p.stats", $stats, 0, 99999);
            }
            if (array_key_exists('gold', $def)) {
                $gold = $def['gold'];
                if (!is_array($gold) || !array_is_list($gold) || count($gold) !== 2 || !is_int($gold[0]) || !is_int($gold[1])
                    || $gold[0] < 0 || $gold[1] < $gold[0] || $gold[1] > self::BIG) {
                    $this->error("$p.gold", 'must be a low and a high amount, as [low, high] whole numbers with low from 0 and no higher than high');
                }
            }
            $ok[(string)$key] = $def;
        }
        return $ok;
    }

    private function checkBuffs(mixed $buffs): void
    {
        if ($buffs === null) {
            return;
        }
        if (!$this->keyed($buffs, 'buffs', 'buff key => settings (rounds, mods, survives_day)')) {
            return;
        }
        foreach ($buffs as $key => $def) {
            $p = "buffs.$key";
            if (preg_match(self::ITEM_KEY, (string)$key) !== 1) {
                $this->error($p, 'is not a short lowercase key');
                continue;
            }
            if (!$this->settings($def, $p, ['rounds', 'mods', 'survives_day'], true)) {
                continue;
            }
            if (array_key_exists('rounds', $def) && $def['rounds'] !== -1) {
                $this->int($def, 'rounds', $p, 1, true, 100000);
            }
            $this->bool($def, 'survives_day', $p);
            if (!array_key_exists('mods', $def)) {
                continue;
            }
            if (!is_array($def['mods']) || ($def['mods'] !== [] && array_is_list($def['mods']))) {
                $this->error("$p.mods", 'must map what the buff changes to a number (' . implode(', ', self::BUFF_MODS) . ')');
                continue;
            }
            foreach ($def['mods'] as $name => $value) {
                if (!in_array($name, self::BUFF_MODS, true)) {
                    $this->error("$p.mods.$name", 'is not something a buff changes (' . implode(', ', self::BUFF_MODS) . ')');
                } elseif (!is_int($value) && !is_float($value)) {
                    $this->error("$p.mods.$name", 'must be a number');
                } elseif ($name === 'regen' ? ($value != (int)$value || abs($value) > 9999) : ($value < 0 || $value > 10)) {
                    $this->error("$p.mods.$name", $name === 'regen' ? 'must be a whole number of hit points from -9999 to 9999' : 'must be a multiplier from 0 to 10');
                }
            }
        }
    }

    // ------------------------------------------------------------------ places

    /**
     * @param array<string,array<string,mixed>> $monsters
     * @param array<string,array<string,mixed>> $items
     * @return array<string,array<string,mixed>> the places as written (those that are well formed)
     */
    private function checkPlaces(mixed $places, array $monsters, array $items, bool $hasBank): array
    {
        if (!$this->keyed($places, 'places', 'place key => settings (actions, links, monsters, sells, for)')) {
            return [];
        }
        $ok = [];
        foreach ($places as $key => $def) {
            $p = "places.$key";
            if (preg_match(self::ITEM_KEY, (string)$key) !== 1) {
                $this->error($p, 'is not a short lowercase key');
                continue;
            }
            if (!$this->settings($def, $p, ['actions', 'links', 'monsters', 'sells', 'for'], true)) {
                continue;
            }
            if (array_key_exists('for', $def) && !in_array($def['for'], self::PLACE_FOR, true)) {
                $this->error("$p.for", 'must be one of ' . implode(', ', self::PLACE_FOR));
            }
            $actions = $this->keyList($def['actions'] ?? [], "$p.actions", self::ACTIONS, 'an action (' . implode(', ', self::ACTIONS) . ')');
            $this->keyList($def['monsters'] ?? [], "$p.monsters", array_keys($monsters), 'a monster of the ruleset');
            $this->keyList($def['sells'] ?? [], "$p.sells", array_keys($items), 'an item of the ruleset');
            $has = static fn(string $name): bool => !empty($def[$name]) && is_array($def[$name]);
            if (in_array('fight', $actions, true) && !$has('monsters')) {
                $this->error("$p.monsters", 'is needed with the fight action, which has to have something to fight');
            }
            if ($has('monsters') && !in_array('fight', $actions, true)) {
                $this->error("$p.monsters", 'is for a place with the fight action');
            }
            if (in_array('shop', $actions, true) && !$has('sells')) {
                $this->error("$p.sells", 'is needed with the shop action, which has to have something to sell');
            }
            if ($has('sells') && !in_array('shop', $actions, true)) {
                $this->error("$p.sells", 'is for a place with the shop action');
            }
            if (in_array('bank', $actions, true) && !$hasBank) {
                $this->error("$p.actions", 'names the bank action, and the ruleset has no economy.bank');
            }
            $ok[(string)$key] = $def;
        }
        foreach ($ok as $key => $def) {
            $links = $this->keyList($def['links'] ?? [], "places.$key.links", array_keys($ok), 'a place of the ruleset');
            if (in_array((string)$key, $links, true)) {
                $this->error("places.$key.links", 'names the place itself');
            }
        }
        return $ok;
    }

    /** @param array<string,array<string,mixed>> $places */
    private function checkCharacters(mixed $characters, array $places): void
    {
        if (!$this->settings($characters, 'characters', ['place', 'gold'], true)) {
            return;
        }
        $this->int($characters, 'gold', 'characters', 0, false, self::BIG);
        $place = $characters['place'] ?? null;
        if (!is_string($place) || ($places !== [] && !isset($places[$place]))) {
            $this->error('characters.place', $places === [] ? 'must name the place a new character starts in'
                : 'must be a place of the ruleset (' . implode(', ', array_keys($places)) . ')');
            return;
        }
        if ($places === []) {
            return;
        }
        // every place must be reachable from the start by following links, or a player could never go there
        $seen = [$place => true];
        $queue = [$place];
        while ($queue !== []) {
            $at = array_shift($queue);
            foreach (is_array($places[$at]['links'] ?? null) ? $places[$at]['links'] : [] as $next) {
                if (is_string($next) && isset($places[$next]) && !isset($seen[$next])) {
                    $seen[$next] = true;
                    $queue[] = $next;
                }
            }
        }
        foreach (array_keys($places) as $key) {
            if (!isset($seen[(string)$key])) {
                $this->error("places.$key", "cannot be reached from the starting place '$place' by following links");
            }
        }
    }

    // ------------------------------------------------------------------ combat

    /** @param array<string,array<string,mixed>> $stats */
    private function checkCombat(mixed $combat, array $stats): void
    {
        if (!$this->settings($combat, 'combat', ['hit', 'damage'], true)) {
            return;
        }
        $names = array_keys($stats);
        if ($this->settings($combat['hit'] ?? null, 'combat.hit', ['base', 'stat', 'per_point', 'min', 'max'], true)) {
            $h = $combat['hit'];
            $this->int($h, 'base', 'combat.hit', 0, true, 100);
            $this->int($h, 'per_point', 'combat.hit', 0, false, 100);
            $this->int($h, 'min', 'combat.hit', 0, false, 100);
            $this->int($h, 'max', 'combat.hit', 0, false, 100);
            if (is_int($h['min'] ?? 5) && is_int($h['max'] ?? 95) && ($h['min'] ?? 5) > ($h['max'] ?? 95)) {
                $this->error('combat.hit', 'has a min chance above its max chance');
            }
            if (array_key_exists('stat', $h)) {
                $this->oneOf($h['stat'], 'combat.hit.stat', $names, 'a stat of the ruleset');
            } elseif (($h['per_point'] ?? 0) !== 0) {
                $this->error('combat.hit.per_point', 'needs a stat to follow (combat.hit.stat)');
            }
        }
        if ($this->settings($combat['damage'] ?? null, 'combat.damage', ['stat', 'low', 'high', 'guard_stat', 'guard', 'least'], true)) {
            $d = $combat['damage'];
            if (!array_key_exists('stat', $d)) {
                $this->error('combat.damage.stat', 'is missing');
            } else {
                $this->oneOf($d['stat'], 'combat.damage.stat', $names, 'a stat of the ruleset');
            }
            $this->int($d, 'low', 'combat.damage', 0, false, 1000);
            $this->int($d, 'high', 'combat.damage', 0, false, 1000);
            if (is_int($d['low'] ?? 100) && is_int($d['high'] ?? 100) && ($d['low'] ?? 100) > ($d['high'] ?? 100)) {
                $this->error('combat.damage', 'has a low roll above its high roll');
            }
            $this->int($d, 'guard', 'combat.damage', 0, false, 1000);
            $this->int($d, 'least', 'combat.damage', 0, false, 9999);
            if (array_key_exists('guard_stat', $d)) {
                $this->oneOf($d['guard_stat'], 'combat.damage.guard_stat', $names, 'a stat of the ruleset');
            } elseif (($d['guard'] ?? 0) !== 0) {
                $this->error('combat.damage.guard', 'needs a stat to guard with (combat.damage.guard_stat)');
            }
        }
    }

    // ------------------------------------------------------------------ economy, death, cycle, groups, score

    /** @param array<string,array<string,mixed>> $budgets */
    private function checkEconomy(mixed $economy, array $budgets): void
    {
        if (!$this->settings($economy, 'economy', ['shop', 'bank', 'loans', 'lottery'], false)) {
            return;
        }
        if ($this->settings($economy['shop'] ?? null, 'economy.shop', ['sell_percent'], false)) {
            $this->int($economy['shop'], 'sell_percent', 'economy.shop', 0, false, 100);
        }
        if ($this->settings($economy['bank'] ?? null, 'economy.bank', ['interest_min', 'interest_max', 'cap', 'debt', 'needs_spent'], false)) {
            $b = $economy['bank'];
            $this->int($b, 'interest_min', 'economy.bank', 0, false, 100);
            $this->int($b, 'interest_max', 'economy.bank', 0, false, 100);
            if (is_int($b['interest_min'] ?? 0) && is_int($b['interest_max'] ?? $b['interest_min'] ?? 0) && ($b['interest_min'] ?? 0) > ($b['interest_max'] ?? $b['interest_min'] ?? 0)) {
                $this->error('economy.bank', 'has a lowest interest above its highest');
            }
            if (array_key_exists('cap', $b) && $b['cap'] !== null) {
                $this->int($b, 'cap', 'economy.bank', 1, true, self::BIG);
            }
            $this->bool($b, 'debt', 'economy.bank');
            if ($this->settings($b['needs_spent'] ?? null, 'economy.bank.needs_spent', ['budget', 'left'], false)) {
                $n = $b['needs_spent'];
                $this->oneOf($n['budget'] ?? null, 'economy.bank.needs_spent.budget', array_keys($budgets), 'a budget of the ruleset');
                $this->int($n, 'left', 'economy.bank.needs_spent', 0, true, 100000);
            }
        }
        if ($this->settings($economy['loans'] ?? null, 'economy.loans', ['max', 'interest_percent'], false)) {
            $this->int($economy['loans'], 'max', 'economy.loans', 1, true, self::BIG);
            $this->int($economy['loans'], 'interest_percent', 'economy.loans', 0, false, 100);
        }
        if ($this->settings($economy['lottery'] ?? null, 'economy.lottery', ['ticket', 'prize_percent'], false)) {
            $this->int($economy['lottery'], 'ticket', 'economy.lottery', 1, true, self::BIG);
            $this->int($economy['lottery'], 'prize_percent', 'economy.lottery', 0, false, 100);
        }
    }

    private function checkDeath(mixed $death): void
    {
        if ($this->settings($death, 'death', ['gold_lost_percent', 'xp_lost_percent'], false)) {
            $this->int($death, 'gold_lost_percent', 'death', 0, false, 100);
            $this->int($death, 'xp_lost_percent', 'death', 0, false, 100);
        }
    }

    private function checkCycle(mixed $cycle): void
    {
        if ($this->settings($cycle, 'cycle', ['points'], false)) {
            $this->int($cycle, 'points', 'cycle', 0, false, 1000);
        }
    }

    private function checkGroups(mixed $groups): void
    {
        if (!$this->settings($groups, 'groups', ['kind', 'max_size'], false)) {
            return;
        }
        if (!in_array($groups['kind'] ?? null, self::GROUP_KINDS, true)) {
            $this->error('groups.kind', 'must be one of ' . implode(', ', self::GROUP_KINDS));
        }
        $this->int($groups, 'max_size', 'groups', 2, false, 100);
    }

    private function checkScore(mixed $score): void
    {
        if (!$this->settings($score, 'score', ['level', 'gold_per_point'], false)) {
            return;
        }
        $this->int($score, 'level', 'score', 0, false, 100000);
        if (array_key_exists('gold_per_point', $score) && $score['gold_per_point'] !== null) {
            $this->int($score, 'gold_per_point', 'score', 1, true, self::BIG);
        }
    }

    /** The `map` section, when there is one: the core's checks. What a map holds for a Saga game (places on it, monsters in its cells) is settled with the map phase. */
    private function checkMap(mixed $map): void
    {
        if ($map === null) {
            return;
        }
        foreach (MapSpec::problems($map) as [$path, $message]) {
            $this->error($path, $message);
        }
    }

    // ------------------------------------------------------------------ the core's sections

    /** The core's page sections: their shape only (see the class comment). */
    private function checkCore(array $c): void
    {
        foreach (['round', 'messages', 'navigation', 'layout', 'theme', 'themes', 'images', 'modules'] as $name) {
            if (array_key_exists($name, $c) && !is_array($c[$name])) {
                $this->error($name, 'must be a list of settings');
            }
        }
        if (is_array($c['messages'] ?? null) && array_key_exists('players', $c['messages']) && !is_bool($c['messages']['players'])) {
            $this->error('messages.players', 'must be true or false');
        }
        if (array_key_exists('default_theme', $c) && $c['default_theme'] !== null && !is_string($c['default_theme'])) {
            $this->error('default_theme', 'must be the key of a theme');
        }
        if (is_array($c['round'] ?? null) && array_key_exists('names', $c['round']) && !is_array($c['round']['names']) && !is_string($c['round']['names'])) {
            $this->error('round.names', 'must be a list of names');
        }
        $paths = $c['paths'] ?? null;
        if ($paths !== null && (!is_array($paths) || ($paths !== [] && array_is_list($paths)))) {
            $this->error('paths', 'must be a list of engine path => path');
        } elseif (is_array($paths)) {
            foreach ($paths as $from => $to) {
                if (!is_string($to) || $to === '') {
                    $this->error("paths.$from", 'must be the ruleset\'s own path for the page');
                }
            }
        }
    }

    // ------------------------------------------------------------------ small checks

    /**
     * Whether $value is a non-empty map of key => settings; reports the problem if not.
     * @phpstan-assert-if-true array<mixed> $value
     */
    private function keyed(mixed $value, string $path, string $shape): bool
    {
        if (!is_array($value) || $value === [] || array_is_list($value)) {
            $this->error($path, $value === null ? 'is missing' : "must be a list of $shape");
            return false;
        }
        return true;
    }

    /**
     * Whether $value is a list of settings (an array that is not a list) with only $allowed keys; reports the problem if not.
     * @param list<string> $allowed
     * @phpstan-assert-if-true array<mixed> $value
     */
    private function settings(mixed $value, string $path, array $allowed, bool $required): bool
    {
        if ($value === null && !$required) {
            return false;
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->error($path, $value === null ? 'is missing' : 'must be a list of settings (' . implode(', ', $allowed) . ')');
            return false;
        }
        foreach (array_keys($value) as $k) {
            if (!in_array($k, $allowed, true)) {
                $this->error("$path.$k", 'is not a setting here (' . implode(', ', $allowed) . ')');
            }
        }
        return true;
    }

    /** @param array<mixed> $a */
    private function int(array $a, string $key, string $path, int $min, bool $required, int $max): void
    {
        if (!array_key_exists($key, $a)) {
            if ($required) {
                $this->error("$path.$key", 'is missing');
            }
            return;
        }
        if (!is_int($a[$key]) || $a[$key] < $min || $a[$key] > $max) {
            $this->error("$path.$key", "must be a whole number from $min to $max");
        }
    }

    /** @param array<mixed> $a */
    private function bool(array $a, string $key, string $path): void
    {
        if (array_key_exists($key, $a) && !is_bool($a[$key])) {
            $this->error("$path.$key", 'must be true or false');
        }
    }

    /**
     * A map of stat key => whole number.
     * @param array<string,array<string,mixed>> $stats
     */
    private function statMap(mixed $map, string $path, array $stats, int $min, int $max): void
    {
        $this->keyMap($map, $path, $stats, 'a stat of the ruleset', $min, $max);
    }

    /**
     * A map of key => whole number, where each key must be one of $known.
     * @param array<string,mixed> $known
     */
    private function keyMap(mixed $map, string $path, array $known, string $what, int $min, int $max): void
    {
        if (!is_array($map) || ($map !== [] && array_is_list($map))) {
            $this->error($path, "must map $what to a whole number");
            return;
        }
        foreach ($map as $key => $value) {
            if ($known !== [] && !isset($known[(string)$key])) {
                $this->error("$path.$key", "is not $what (" . implode(', ', array_map('strval', array_keys($known))) . ')');
            } elseif (!is_int($value) || $value < $min || $value > $max) {
                $this->error("$path.$key", "must be a whole number from $min to $max");
            }
        }
    }

    /**
     * A list of keys, each one of $allowed and none twice. Returns those that are good.
     * @param list<string> $allowed
     * @return list<string>
     */
    private function keyList(mixed $list, string $path, array $allowed, string $what): array
    {
        if (!is_array($list) || !array_is_list($list)) {
            $this->error($path, "must be a list of keys, each $what");
            return [];
        }
        $good = [];
        foreach ($list as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                $this->error($path, "names '" . (is_scalar($key) ? (string)$key : '?') . "', which is not $what");
            } elseif (in_array($key, $good, true)) {
                $this->error($path, "names '$key' twice");
            } else {
                $good[] = $key;
            }
        }
        return $good;
    }

    /** @param list<int|string> $allowed */
    private function oneOf(mixed $value, string $path, array $allowed, string $what): void
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            $this->error($path, 'must be ' . $what . ($allowed === [] ? '' : ' (' . implode(', ', $allowed) . ')'));
        }
    }

    private function error(string $path, string $message): void
    {
        $this->errors[] = "$path $message";
    }
}
