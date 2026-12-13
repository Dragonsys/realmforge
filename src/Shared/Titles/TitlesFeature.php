<?php

declare(strict_types=1);

namespace RealmForge\Shared\Titles;

use RealmForge\Shared\Contracts\Boons;
use RealmForge\Shared\Contracts\Ranked;
use RealmForge\Shared\Feature;

/**
 * Daily titles: each day a title goes to the leader of its category, if it has at least `min`, with `points` for the
 * day and `modifiers` while it holds the title (TitlesService). The categories are the family's own (Ranked); the
 * family's schema checks them and the modifier names.
 *
 *     'daily_titles' => [
 *         'richest' => ['category' => 'networth', 'min' => 1000, 'points' => 2, 'modifiers' => ['income' => 1.05]],
 *     ],
 */
final class TitlesFeature implements Feature
{
    public const KEY = 'daily_titles';
    private const KEYS = ['category', 'min', 'points', 'modifiers'];

    public function key(): string
    {
        return self::KEY;
    }

    public function needs(): array
    {
        return [Ranked::class, Boons::class];
    }

    public function check(mixed $section, array $resources, array $config = []): array
    {
        if (!is_array($section) || $section === [] || array_is_list($section)) {
            return ['daily_titles must be a list of titles, key => settings'];
        }
        $errors = [];
        foreach ($section as $key => $def) {
            $p = "daily_titles.$key";
            if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', (string)$key) !== 1) {
                $errors[] = "$p must be a key of lower-case letters, digits and _";
                continue;
            }
            if (!is_array($def)) {
                $errors[] = "$p must be a list of settings";
                continue;
            }
            if (!is_string($def['category'] ?? null) || $def['category'] === '') {
                $errors[] = "$p.category must name a category";
            }
            foreach (['min', 'points'] as $n) {
                if (array_key_exists($n, $def) && (!is_int($def[$n]) || $def[$n] < 0)) {
                    $errors[] = "$p.$n must be a whole number from 0 up";
                }
            }
            $mods = $def['modifiers'] ?? [];
            if (!is_array($mods) || ($mods !== [] && array_is_list($mods))) {
                $errors[] = "$p.modifiers must be a list of modifier => multiplier";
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
