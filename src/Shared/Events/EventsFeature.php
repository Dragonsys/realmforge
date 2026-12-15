<?php

declare(strict_types=1);

namespace RealmForge\Shared\Events;

use RealmForge\Shared\Contracts\Boons;
use RealmForge\Shared\Contracts\Purse;
use RealmForge\Shared\Contracts\Ranked;
use RealmForge\Shared\Contracts\Roster;
use RealmForge\Shared\Contracts\Strike;
use RealmForge\Shared\Feature;
use RealmForge\Shared\Grant;

/**
 * Round-wide random events (EventsService). A ruleset's `events` section sets the game year and lists the events:
 *
 *     'events' => [
 *         'year_days' => 30,                 // a game year's length in round days (UTC days, in-game days in a calendar game)
 *         'per_year' => 1,                   // events drawn each year (default 1)
 *         'list' => [
 *             'harvest' => [
 *                 'weight' => 3,                                       // how likely it is drawn (default 1)
 *                 'scope' => 'all',                                    // who it hits (below; default all)
 *                 'resources' => ['food' => 500, 'gold' => ['percent' => -10]],   // given (+) or taken (-): a number or a percent
 *                 'effects' => ['modifiers' => ['growth' => 1.1], 'hours' => 24], // a timed effect, as offers give
 *                 'offer' => 'merchant',                               // an offer kind to post to each owner hit
 *                 'hook' => true,                                      // also hand it to the ruleset's worldEvent()
 *             ],
 *         ],
 *     ],
 *
 * A scope is `'all'` (every owner in play), `['share' => 0.3]` (that share of them, drawn at random: at least one),
 * `['top' => 3]` or `['bottom' => 3]` (the leaders or the laggards, ranked through Ranked by `by`, default `score`).
 * An event needs `resources`, `effects`, `offer` or `hook`. Its wording is in the language file: `event.<key>` (its
 * name) and, for the news, `headline.<key>` (public) and `outcome.<key>` (to each owner hit).
 */
final class EventsFeature implements Feature
{
    public const KEY = 'events';
    public const DEFAULT_YEAR_DAYS = 30;
    public const MAX_YEAR_DAYS = 3650;
    public const MAX_PER_YEAR = 20;
    public const KEYS = ['year_days', 'per_year', 'list'];
    public const EVENT_KEYS = ['weight', 'scope', 'resources', 'effects', 'offer', 'hook'];
    public const SCOPE_KEYS = ['share', 'top', 'bottom', 'by'];

    public function key(): string
    {
        return self::KEY;
    }

    public function needs(): array
    {
        return [Purse::class, Boons::class, Roster::class, Ranked::class, Strike::class];
    }

    /**
     * An event's scope in the form the service uses.
     * @return array{kind:string, share:float, count:int, by:string}
     */
    public static function scope(mixed $scope): array
    {
        $scope = is_array($scope) ? $scope : [];
        $by = is_string($scope['by'] ?? null) ? $scope['by'] : 'score';
        return match (true) {
            isset($scope['share']) => ['kind' => 'share', 'share' => (float)$scope['share'], 'count' => 0, 'by' => $by],
            isset($scope['top']) => ['kind' => 'top', 'share' => 0.0, 'count' => (int)$scope['top'], 'by' => $by],
            isset($scope['bottom']) => ['kind' => 'bottom', 'share' => 0.0, 'count' => (int)$scope['bottom'], 'by' => $by],
            default => ['kind' => 'all', 'share' => 1.0, 'count' => 0, 'by' => $by],
        };
    }

    public function check(mixed $section, array $resources, array $config = []): array
    {
        if (!is_array($section) || $section === [] || array_is_list($section)) {
            return ['events must be a list of settings (year_days, per_year, list)'];
        }
        $errors = [];
        foreach (['year_days' => [1, self::MAX_YEAR_DAYS], 'per_year' => [1, self::MAX_PER_YEAR]] as $k => [$min, $max]) {
            if (array_key_exists($k, $section) && (!is_int($section[$k]) || $section[$k] < $min || $section[$k] > $max)) {
                $errors[] = "events.$k must be a whole number from $min to $max";
            }
        }
        foreach (array_keys($section) as $k) {
            if (!in_array($k, self::KEYS, true)) {
                $errors[] = "events.$k is not a known setting";
            }
        }
        $list = $section['list'] ?? null;
        if (!is_array($list) || $list === [] || array_is_list($list)) {
            return [...$errors, 'events.list must be a list of events, key => settings'];
        }
        $offers = is_array($config['offers'] ?? null) ? $config['offers'] : [];
        foreach ($list as $key => $def) {
            array_push($errors, ...$this->checkEvent((string)$key, $def, $resources, $offers));
        }
        return $errors;
    }

    /**
     * @param list<string> $resources
     * @param array<mixed> $offers
     * @return list<string>
     */
    private function checkEvent(string $key, mixed $def, array $resources, array $offers): array
    {
        $p = "events.list.$key";
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $key) !== 1) {
            return ["$p must be a key of lower-case letters, digits and _"];
        }
        if (!is_array($def) || array_is_list($def)) {
            return ["$p must be a list of settings"];
        }
        $errors = [];
        foreach (array_keys($def) as $k) {
            if (!in_array($k, self::EVENT_KEYS, true)) {
                $errors[] = "$p.$k is not a known setting";
            }
        }
        if (array_key_exists('weight', $def) && (!is_int($def['weight']) || $def['weight'] < 1 || $def['weight'] > 1000)) {
            $errors[] = "$p.weight must be a whole number from 1 to 1000";
        }
        if (array_key_exists('scope', $def)) {
            array_push($errors, ...$this->checkScope($def['scope'], "$p.scope"));
        }
        if (array_key_exists('resources', $def)) {
            array_push($errors, ...$this->checkResources($def['resources'], "$p.resources", $resources));
        }
        if (array_key_exists('effects', $def)) {
            array_push($errors, ...Grant::check(['effects' => $def['effects']], $p, $resources));
        }
        if (array_key_exists('hook', $def) && !is_bool($def['hook'])) {
            $errors[] = "$p.hook must be true or false";
        }
        if (array_key_exists('offer', $def)) {
            if (!is_string($def['offer']) || !isset($offers[$def['offer']])) {
                $errors[] = "$p.offer must be a kind of the offers section";
            }
        }
        if (($def['resources'] ?? []) === [] && !isset($def['effects']) && !isset($def['offer']) && ($def['hook'] ?? false) !== true) {
            $errors[] = "$p must do something (resources, effects, offer or hook)";
        }
        return $errors;
    }

    /** @return list<string> */
    private function checkScope(mixed $scope, string $path): array
    {
        if ($scope === 'all') {
            return [];
        }
        if (!is_array($scope) || array_is_list($scope)) {
            return ["$path must be 'all' or a list with share, top or bottom"];
        }
        $errors = [];
        $which = array_values(array_intersect(['share', 'top', 'bottom'], array_keys($scope)));
        if (count($which) !== 1) {
            $errors[] = "$path must have one of share, top or bottom";
        }
        foreach (array_keys($scope) as $k) {
            if (!in_array($k, self::SCOPE_KEYS, true)) {
                $errors[] = "$path.$k is not a known setting";
            }
        }
        if (array_key_exists('share', $scope) && ((!is_int($scope['share']) && !is_float($scope['share'])) || $scope['share'] <= 0 || $scope['share'] > 1)) {
            $errors[] = "$path.share must be a number above 0, up to 1";
        }
        foreach (['top', 'bottom'] as $k) {
            if (array_key_exists($k, $scope) && (!is_int($scope[$k]) || $scope[$k] < 1 || $scope[$k] > 1000)) {
                $errors[] = "$path.$k must be a whole number from 1 to 1000";
            }
        }
        if (array_key_exists('by', $scope)) {
            if (!is_string($scope['by']) || $scope['by'] === '') {
                $errors[] = "$path.by must name a ranking";
            } elseif (!isset($scope['top']) && !isset($scope['bottom'])) {
                $errors[] = "$path.by goes with top or bottom";
            }
        }
        return $errors;
    }

    /**
     * Problems in a map of resource => a whole number (more than none gives, less takes) or ['percent' => n] of what the
     * owner holds (more than none gives, down to -100 takes).
     * @param list<string> $resources
     * @return list<string>
     */
    private function checkResources(mixed $map, string $path, array $resources): array
    {
        if (!is_array($map) || ($map !== [] && array_is_list($map))) {
            return ["$path must be a list of resource => amount"];
        }
        $errors = [];
        foreach ($map as $key => $n) {
            if (!in_array((string)$key, $resources, true)) {
                $errors[] = "$path.$key is not a known resource";
            } elseif (is_array($n)) {
                $pct = $n['percent'] ?? null;
                if (array_keys($n) !== ['percent'] || (!is_int($pct) && !is_float($pct)) || $pct == 0 || $pct < -100 || $pct > 1000) {
                    $errors[] = "$path.$key must be a number or a list with percent, from -100 to 1000 and not 0";
                }
            } elseif (!is_int($n) || $n === 0) {
                $errors[] = "$path.$key must be a whole number, not 0 (below 0 takes), or a percent";
            }
        }
        return $errors;
    }
}
