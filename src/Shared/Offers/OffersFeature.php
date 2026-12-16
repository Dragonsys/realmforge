<?php

declare(strict_types=1);

namespace RealmForge\Shared\Offers;

use RealmForge\Shared\Contracts\Boons;
use RealmForge\Shared\Contracts\Purse;
use RealmForge\Shared\Contracts\Roster;
use RealmForge\Shared\Feature;
use RealmForge\Shared\Grant;

/**
 * Offers: something an owner may take or leave while it lasts (OffersService). A ruleset's `offers` section names
 * each kind of offer:
 *
 *     'offers' => [
 *         'merchant' => [
 *             'price' => ['gold' => 200],                          // what taking it costs (resources; may be none)
 *             'gives' => ['resources' => ['food' => 800]],         // what it gives (Grant: resources, a timed effect)
 *             'hours' => 24,                                       // how long it stays open (default 24)
 *             'max_open' => 1,                                     // open at once per owner (default 1)
 *             'chance' => 0.4,                                     // each owner's chance a day of getting one (default 0)
 *             'action' => 'shrine_rite', 'params' => [...],        // a ruleset action run when it is taken (family)
 *         ],
 *     ],
 *
 * A kind needs `gives` or an `action`. Its wording (name, description) is in the language file as `offer.<kind>` and
 * `offer.<kind>.desc`. The family's schema checks what only the family knows: the action and the modifier names.
 */
final class OffersFeature implements Feature
{
    public const KEY = 'offers';
    public const DEFAULT_HOURS = 24;
    public const MAX_HOURS = 720;
    public const KEYS = ['price', 'gives', 'hours', 'max_open', 'chance', 'action', 'params'];

    public function key(): string
    {
        return self::KEY;
    }

    public function needs(): array
    {
        return [Purse::class, Boons::class, Roster::class];
    }

    public function check(mixed $section, array $resources, array $config = []): array
    {
        if (!is_array($section) || $section === [] || array_is_list($section)) {
            return ['offers must be a list of offer kinds, key => settings'];
        }
        $errors = [];
        foreach ($section as $key => $def) {
            $p = "offers.$key";
            if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', (string)$key) !== 1) {
                $errors[] = "$p must be a key of lower-case letters, digits and _";
                continue;
            }
            if (!is_array($def)) {
                $errors[] = "$p must be a list of settings";
                continue;
            }
            if (array_key_exists('price', $def)) {
                array_push($errors, ...Grant::checkAmounts($def['price'], "$p.price", $resources));
            }
            if (array_key_exists('gives', $def)) {
                array_push($errors, ...Grant::check($def['gives'], "$p.gives", $resources));
            }
            if (Grant::clean(is_array($def['gives'] ?? null) ? $def['gives'] : []) === [] && !isset($def['action'])) {
                $errors[] = "$p must give something (gives) or run an action (action)";
            }
            if (array_key_exists('hours', $def) && (!is_int($def['hours']) || $def['hours'] < 1 || $def['hours'] > self::MAX_HOURS)) {
                $errors[] = "$p.hours must be a whole number of hours, 1 to " . self::MAX_HOURS;
            }
            if (array_key_exists('max_open', $def) && (!is_int($def['max_open']) || $def['max_open'] < 1 || $def['max_open'] > 20)) {
                $errors[] = "$p.max_open must be a whole number from 1 to 20";
            }
            if (array_key_exists('chance', $def) && ((!is_int($def['chance']) && !is_float($def['chance'])) || $def['chance'] < 0 || $def['chance'] > 1)) {
                $errors[] = "$p.chance must be a number from 0 to 1";
            }
            if (array_key_exists('action', $def) && (!is_string($def['action']) || $def['action'] === '')) {
                $errors[] = "$p.action must name an action";
            }
            if (array_key_exists('params', $def) && (!is_array($def['params']) || ($def['params'] !== [] && array_is_list($def['params'])))) {
                $errors[] = "$p.params must be a list of settings";
            }
            foreach (array_keys($def) as $k) {
                if (!in_array($k, self::KEYS, true)) {
                    $errors[] = "$p.$k is not a known setting";
                }
            }
        }
        return $errors;
    }
}
