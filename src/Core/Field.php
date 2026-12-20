<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * One typed form value: the admin panel's settings, module settings and player preferences all check their fields
 * here. A type is bool, int (min and max are the range), string (min and max are lengths) or choice (one key of the
 * field's options, a map of key => label).
 */
final class Field
{
    public const TYPES = ['bool', 'int', 'string', 'choice'];

    /**
     * The value a form sent, checked: [value, null] when it is good, [null, problem] when it is not. A bool missing
     * from the form (an unticked box) is false.
     * @param array<string,string> $options for a choice, the keys that may be chosen, with their labels
     * @return array{0:bool|int|string|null, 1:?string}
     */
    public static function parse(string $type, int $min, int $max, mixed $raw, array $options = []): array
    {
        if ($type === 'bool') {
            return [in_array($raw, ['1', 'on', 'true', true, 1], true), null];
        }
        $text = trim(is_scalar($raw) ? (string)$raw : '');
        if ($type === 'choice') {
            return array_key_exists($text, $options) ? [$text, null] : [null, 'must be one of the listed choices'];
        }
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

    /**
     * True when $value already has the type and fits (for stored and default values).
     * @param array<string,string> $options for a choice, the keys that may be chosen
     */
    public static function fits(string $type, int $min, int $max, mixed $value, array $options = []): bool
    {
        return match ($type) {
            'bool' => is_bool($value),
            'int' => is_int($value) && $value >= $min && $value <= $max,
            'string' => is_string($value) && mb_strlen($value) >= $min && mb_strlen($value) <= $max,
            'choice' => is_string($value) && array_key_exists($value, $options),
            default => false,
        };
    }

    /**
     * Why a manifest's `options` cannot be a choice's list, or null when it can: an object of at least two
     * "key": "label" pairs, keys like a field's key and labels that are not empty.
     */
    public static function optionsProblem(mixed $options): ?string
    {
        if (!is_array($options) || count($options) < 2 || array_is_list($options)) {
            return 'options must be an object of at least two "key": "label" pairs';
        }
        foreach ($options as $key => $label) {
            if (preg_match('/^[a-z][a-z0-9_]{0,63}$/', (string)$key) !== 1) {
                return "option \"$key\" is not a key of lower-case letters, digits and _, starting with a letter";
            }
            if (!is_string($label) || trim($label) === '') {
                return "the label of option \"$key\" must be text";
            }
        }
        return null;
    }
}
