<?php

declare(strict_types=1);

namespace RealmForge\Shared;

use RealmForge\Shared\Contracts\Boons;
use RealmForge\Shared\Contracts\Owner;
use RealmForge\Shared\Contracts\Wallet;

/**
 * What a shared feature hands an owner: resources and a timed effect, written the same way in every feature that
 * gives things (offers now, round-wide events next), checked once and applied once.
 *
 *     'gives' => [
 *         'resources' => ['food' => 800],                                  // resource => amount (1 or more)
 *         'effects' => ['modifiers' => ['growth' => 1.2], 'hours' => 12],  // modifier => multiplier, for 12 hours
 *     ],
 *
 * Resources go in through the owner's Wallet (so inside Purse::change(), with the owner locked); the effect goes
 * through Boons with the feature's own source, such as `offer:merchant`, which replaces what the same source gave
 * before. A resource the ruleset keeps off the market (`trade: false`) may still be given. The family's own
 * schema checks the modifier names.
 */
final class Grant
{
    /** The longest a timed effect may last, in hours. */
    public const MAX_HOURS = 720;

    /**
     * Problems in a `gives` map, each "<path> <message>".
     * @param list<string> $resources the resource keys the family's owners hold
     * @return list<string>
     */
    public static function check(mixed $gives, string $path, array $resources): array
    {
        if (!is_array($gives) || ($gives !== [] && array_is_list($gives))) {
            return ["$path must be a list of settings (resources, effects)"];
        }
        $errors = [];
        foreach ($gives as $key => $part) {
            if ($key === 'resources') {
                array_push($errors, ...self::checkAmounts($part, "$path.resources", $resources));
            } elseif ($key === 'effects') {
                array_push($errors, ...self::checkEffects($part, "$path.effects"));
            } else {
                $errors[] = "$path.$key is not a known setting";
            }
        }
        return $errors;
    }

    /**
     * Problems in a map of resource => whole amount of 1 or more.
     * @param list<string> $resources
     * @return list<string>
     */
    public static function checkAmounts(mixed $map, string $path, array $resources): array
    {
        if (!is_array($map) || ($map !== [] && array_is_list($map))) {
            return ["$path must be a list of resource => amount"];
        }
        $errors = [];
        foreach ($map as $key => $n) {
            if (!in_array((string)$key, $resources, true)) {
                $errors[] = "$path.$key is not a known resource";
            } elseif (!is_int($n) || $n < 1) {
                $errors[] = "$path.$key must be a whole number from 1 up";
            }
        }
        return $errors;
    }

    /** @return list<string> */
    private static function checkEffects(mixed $effects, string $path): array
    {
        if (!is_array($effects) || array_is_list($effects)) {
            return ["$path must be a list of settings (modifiers, hours)"];
        }
        $errors = [];
        $mods = $effects['modifiers'] ?? null;
        if (!is_array($mods) || $mods === [] || array_is_list($mods)) {
            $errors[] = "$path.modifiers must be a list of modifier => value";
        } else {
            foreach ($mods as $name => $v) {
                if (!is_int($v) && !is_float($v)) {
                    $errors[] = "$path.modifiers.$name must be a number";
                }
            }
        }
        $hours = $effects['hours'] ?? null;
        if (!is_int($hours) || $hours < 1 || $hours > self::MAX_HOURS) {
            $errors[] = "$path.hours must be a whole number of hours, 1 to " . self::MAX_HOURS;
        }
        foreach (array_keys($effects) as $k) {
            if (!in_array($k, ['modifiers', 'hours'], true)) {
                $errors[] = "$path.$k is not a known setting";
            }
        }
        return $errors;
    }

    /**
     * A checked `gives` map in the form that is stored and applied: whole amounts, floats, no empty parts.
     * @param array<mixed> $gives
     * @return array{resources?:array<string,int>, effects?:array{modifiers:array<string,float>, hours:int}}
     */
    public static function clean(array $gives): array
    {
        $out = [];
        $resources = [];
        foreach ((array)($gives['resources'] ?? []) as $key => $n) {
            if ((int)$n > 0) {
                $resources[(string)$key] = (int)$n;
            }
        }
        if ($resources !== []) {
            $out['resources'] = $resources;
        }
        $effects = $gives['effects'] ?? null;
        if (is_array($effects) && is_array($effects['modifiers'] ?? null) && $effects['modifiers'] !== []) {
            $out['effects'] = ['modifiers' => array_map('floatval', $effects['modifiers']), 'hours' => max(1, (int)($effects['hours'] ?? 1))];
        }
        return $out;
    }

    /**
     * Hand a cleaned `gives` map to an owner: the resources into its wallet, the effect through Boons under $source,
     * lasting from $now.
     * @param array{resources?:array<string,int>, effects?:array{modifiers:array<string,float>, hours:int}} $gives
     */
    public static function apply(Owner $owner, Wallet $wallet, Boons $boons, string $source, array $gives, int $now): void
    {
        foreach ($gives['resources'] ?? [] as $resource => $n) {
            $wallet->add($resource, $n);
        }
        if (isset($gives['effects'])) {
            $boons->grant($owner, $source, $gives['effects']['modifiers'], $now + $gives['effects']['hours'] * 3600);
        }
    }
}
