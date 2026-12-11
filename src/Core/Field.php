<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * One typed form value: the admin panel's settings, module settings and player preferences all check their fields
 * here. A type is bool, int (min and max are the range) or string (min and max are lengths).
 */
final class Field
{
    public const TYPES = ['bool', 'int', 'string'];

    /**
     * The value a form sent, checked: [value, null] when it is good, [null, problem] when it is not. A bool missing
     * from the form (an unticked box) is false.
     * @return array{0:bool|int|string|null, 1:?string}
     */
    public static function parse(string $type, int $min, int $max, mixed $raw): array
    {
        if ($type === 'bool') {
            return [in_array($raw, ['1', 'on', 'true', true, 1], true), null];
        }
        $text = trim(is_scalar($raw) ? (string)$raw : '');
        if ($type === 'int') {
            if (preg_match('/^-?\d{1,9}$/', $text) !== 1 || (int)$text < $min || (int)$text > $max) {
                return [null, "must be a whole number from $min to $max"];
            }
            return [(int)$text, null];
        }
        if (mb_strlen($text) < $min || mb_strlen($text) > $max) {
            return [null, "must be $min to $max characters"];
        }
        return [$text, null];
    }

    /** True when $value already has the type and fits (for stored and default values). */
    public static function fits(string $type, int $min, int $max, mixed $value): bool
    {
        return match ($type) {
            'bool' => is_bool($value),
            'int' => is_int($value) && $value >= $min && $value <= $max,
            'string' => is_string($value) && mb_strlen($value) >= $min && mb_strlen($value) <= $max,
            default => false,
        };
    }
}
