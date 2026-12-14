<?php

declare(strict_types=1);

namespace RealmForge\Shared\Bank;

use RealmForge\Shared\Contracts\Purse;
use RealmForge\Shared\Feature;

/**
 * The bank: moving one resource into another and back (`accounts`), interest on what owners hold (`interest`, paid by
 * the bank's own timed task), and holdings bought for a term (`holdings`). Any of the three may be left out.
 *
 *     'bank' => [
 *         'accounts' => ['savings' => ['from' => 'gold', 'to' => 'deposits', 'rate' => 1, 'fee' => 0.02]],
 *         'interest' => ['deposits' => ['rate' => 0.01, 'every' => 24, 'cap' => 500]],
 *         'holdings' => ['bond' => ['resource' => 'gold', 'term' => 3, 'rate' => 0.1,
 *             'floats' => ['pool' => 'treasury', 'per' => 1000, 'step' => -0.01, 'min' => 0.02, 'max' => 0.1]]],
 *     ],
 */
final class BankFeature implements Feature
{
    public const KEY = 'bank';
    private const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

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
            return ['bank must be a list of settings: accounts, interest and holdings'];
        }
        $errors = [];
        foreach (array_keys($section) as $k) {
            if (!in_array($k, ['accounts', 'interest', 'holdings'], true)) {
                $errors[] = "bank.$k is not a known setting";
            }
        }
        $pools = is_array($config['pools'] ?? null) ? array_keys($config['pools']) : [];
        foreach (self::group($section, 'accounts', $errors) as $key => $a) {
            $p = "bank.accounts.$key";
            foreach (['from', 'to'] as $side) {
                if (!in_array($a[$side] ?? null, $resources, true)) {
                    $errors[] = "$p.$side must be one of the resources";
                }
            }
            if (($a['from'] ?? null) === ($a['to'] ?? 1)) {
                $errors[] = "$p.to must differ from from";
            }
            self::number($a, 'rate', $p, 0.0001, null, false, $errors);
            self::number($a, 'fee', $p, 0, 0.99, false, $errors);
            self::known($a, ['from', 'to', 'rate', 'fee'], $p, $errors);
        }
        foreach (self::group($section, 'interest', $errors) as $res => $i) {
            $p = "bank.interest.$res";
            if (!in_array($res, $resources, true)) {
                $errors[] = "$p must be one of the resources";
            }
            self::number($i, 'rate', $p, 0, 1, true, $errors);
            self::whole($i, 'every', $p, 1, true, $errors);
            self::whole($i, 'cap', $p, 1, false, $errors);
            self::known($i, ['rate', 'every', 'cap'], $p, $errors);
        }
        foreach (self::group($section, 'holdings', $errors) as $key => $h) {
            $p = "bank.holdings.$key";
            if (!in_array($h['resource'] ?? null, $resources, true)) {
                $errors[] = "$p.resource must be one of the resources";
            }
            self::whole($h, 'term', $p, 1, true, $errors);
            self::number($h, 'rate', $p, 0, 10, true, $errors);
            self::known($h, ['resource', 'term', 'rate', 'floats'], $p, $errors);
            if (array_key_exists('floats', $h)) {
                $f = $h['floats'];
                if (!is_array($f)) {
                    $errors[] = "$p.floats must be a list of settings";
                    continue;
                }
                if (!in_array($f['pool'] ?? null, $pools, true)) {
                    $errors[] = "$p.floats.pool must be one of the round pools";
                }
                self::whole($f, 'per', "$p.floats", 1, true, $errors);
                self::number($f, 'step', "$p.floats", -10, 10, true, $errors);
                self::number($f, 'min', "$p.floats", 0, 10, false, $errors);
                self::number($f, 'max', "$p.floats", 0, 10, false, $errors);
                self::known($f, ['pool', 'per', 'step', 'min', 'max'], "$p.floats", $errors);
            }
        }
        return $errors;
    }

    /**
     * @param array<string,mixed> $section @param list<string> $errors
     * @return array<string,array<string,mixed>>
     */
    private static function group(array $section, string $name, array &$errors): array
    {
        if (!array_key_exists($name, $section)) {
            return [];
        }
        $g = $section[$name];
        if (!is_array($g) || $g === [] || array_is_list($g)) {
            $errors[] = "bank.$name must be a list, key => settings";
            return [];
        }
        $out = [];
        foreach ($g as $key => $def) {
            if (preg_match(self::KEY_PATTERN, (string)$key) !== 1) {
                $errors[] = "bank.$name.$key must be a key of lower-case letters, digits and _";
            } elseif (!is_array($def)) {
                $errors[] = "bank.$name.$key must be a list of settings";
            } else {
                $out[(string)$key] = $def;
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $a @param list<string> $errors */
    private static function number(array $a, string $key, string $p, float $min, ?float $max, bool $required, array &$errors): void
    {
        if (!array_key_exists($key, $a)) {
            if ($required) {
                $errors[] = "$p.$key is missing";
            }
            return;
        }
        $v = $a[$key];
        if (!is_int($v) && !is_float($v) || $v < $min || ($max !== null && $v > $max)) {
            $errors[] = "$p.$key must be a number from $min" . ($max !== null ? " to $max" : ' up');
        }
    }

    /** @param array<string,mixed> $a @param list<string> $errors */
    private static function whole(array $a, string $key, string $p, int $min, bool $required, array &$errors): void
    {
        if (!array_key_exists($key, $a)) {
            if ($required) {
                $errors[] = "$p.$key is missing";
            }
            return;
        }
        if (!is_int($a[$key]) || $a[$key] < $min) {
            $errors[] = "$p.$key must be a whole number from $min up";
        }
    }

    /** @param array<string,mixed> $a @param list<string> $keys @param list<string> $errors */
    private static function known(array $a, array $keys, string $p, array &$errors): void
    {
        foreach (array_keys($a) as $k) {
            if (!in_array($k, $keys, true)) {
                $errors[] = "$p.$k is not a known setting";
            }
        }
    }
}
