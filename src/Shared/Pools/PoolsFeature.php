<?php

declare(strict_types=1);

namespace RealmForge\Shared\Pools;

use RealmForge\Shared\Contracts\Purse;
use RealmForge\Shared\Feature;

/**
 * Round pools: named stores per round, each holding one resource, with a start amount. Families pay into them and out
 * of them (PoolsService); `collects` names shares of a family's own payments that go in by themselves (the empire
 * family knows `upkeep` and `actions`).
 *
 *     'pools' => [
 *         'temple_fund' => ['resource' => 'gold', 'start' => 1000, 'collects' => ['upkeep' => 0.5]],
 *     ],
 */
final class PoolsFeature implements Feature
{
    public const KEY = 'pools';
    public const COLLECTS = ['upkeep', 'actions'];
    private const KEYS = ['resource', 'start', 'collects'];

    public function key(): string
    {
        return self::KEY;
    }

    public function needs(): array
    {
        return [Purse::class];
    }

    public function check(mixed $section, array $resources, array $config = []): array
    {
        if (!is_array($section) || $section === [] || array_is_list($section)) {
            return ['pools must be a list of pools, key => settings'];
        }
        $errors = [];
        foreach ($section as $key => $def) {
            $p = "pools.$key";
            if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', (string)$key) !== 1) {
                $errors[] = "$p must be a key of lower-case letters, digits and _";
                continue;
            }
            if (!is_array($def)) {
                $errors[] = "$p must be a list of settings";
                continue;
            }
            if (!in_array($def['resource'] ?? null, $resources, true)) {
                $errors[] = "$p.resource must be one of the resources";
            }
            if (array_key_exists('start', $def) && (!is_int($def['start']) || $def['start'] < 0)) {
                $errors[] = "$p.start must be a whole number from 0 up";
            }
            $collects = $def['collects'] ?? [];
            if (!is_array($collects)) {
                $errors[] = "$p.collects must be a list of shares";
                $collects = [];
            }
            foreach ($collects as $source => $share) {
                if (!in_array($source, self::COLLECTS, true)) {
                    $errors[] = "$p.collects.$source is not one of " . implode(', ', self::COLLECTS);
                } elseif (!is_int($share) && !is_float($share) || $share < 0 || $share > 1) {
                    $errors[] = "$p.collects.$source must be a share from 0 to 1";
                }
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
