<?php

declare(strict_types=1);

namespace RealmForge\Shared;

/**
 * The shared features this checkout ships, from config/features.php: which ones a family may use, which ones a
 * ruleset switches on, and the start-up check that the family has an adapter for every contract they need.
 */
final class Features
{
    /** @var ?array<string,array{class:class-string<Feature>, families:list<string>}> */
    private static ?array $list = null;

    /** @return array<string,array{class:class-string<Feature>, families:list<string>}> feature key => class and families */
    public static function all(): array
    {
        return self::$list ??= require dirname(__DIR__, 2) . '/config/features.php';
    }

    /** @return array<string,Feature> the features a family may use, by key */
    public static function allowed(string $family): array
    {
        $out = [];
        foreach (self::all() as $key => $def) {
            if (in_array($family, $def['families'], true)) {
                $out[$key] = new $def['class']();
            }
        }
        return $out;
    }

    /**
     * The features a ruleset of this family switches on (it has their config section), checked against the family's
     * adapters: contract interface => the object that implements it.
     * @param callable(string):mixed $section the ruleset's config section by key (null when it has none)
     * @param array<class-string,object> $adapters
     * @return array<string,Feature>
     * @throws \LogicException when the family lacks an adapter a switched-on feature needs
     */
    public static function start(string $family, callable $section, array $adapters): array
    {
        $on = [];
        foreach (self::allowed($family) as $key => $feature) {
            if ($section($key) === null) {
                continue;
            }
            self::checkAdapters($family, $feature, $adapters);
            $on[$key] = $feature;
        }
        return $on;
    }

    /**
     * @param array<class-string,object> $adapters
     * @throws \LogicException when an adapter is missing or does not implement its contract
     */
    public static function checkAdapters(string $family, Feature $feature, array $adapters): void
    {
        foreach ($feature->needs() as $contract) {
            if (!isset($adapters[$contract]) || !$adapters[$contract] instanceof $contract) {
                throw new \LogicException("The $family family has no adapter for $contract, which the shared feature "
                    . "'{$feature->key()}' needs");
            }
        }
    }

    /**
     * Problems in a ruleset's shared-feature sections: the sections of features its family may use go to the
     * feature's own check; a section named after a feature the family may not use is refused.
     * @param array<string,mixed> $config the ruleset's config
     * @param list<string> $resources the resource keys the family's owners hold
     * @return list<string>
     */
    public static function check(string $family, array $config, array $resources): array
    {
        $allowed = self::allowed($family);
        $errors = [];
        foreach (array_keys(self::all()) as $key) {
            if (!array_key_exists($key, $config)) {
                continue;
            }
            if (!isset($allowed[$key])) {
                $errors[] = "$key is a shared feature the $family family may not use";
                continue;
            }
            array_push($errors, ...$allowed[$key]->check($config[$key], $resources, $config));
        }
        return $errors;
    }
}
