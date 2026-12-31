<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Reading the parameters of a JSON API action (docs/API.md): the core's ApiController hands over the request's JSON object as it came,
 * so every action checks the types itself, and refuses with `bad_param` naming the parameter.
 */
final class ApiParams
{
    /** A whole number: a JSON integer or digits in a string (a form sends text). @param array<string,mixed> $p */
    public static function int(array $p, string $name): int
    {
        $v = $p[$name] ?? null;
        if (is_string($v) && preg_match('/^\d{1,18}$/', $v) === 1) {
            return (int)$v;
        }
        if (!is_int($v) || $v < 0) {
            throw new GameError('bad_param', ['param' => $name]);
        }
        return $v;
    }

    /** Text; with $required false a missing parameter is an empty string. @param array<string,mixed> $p */
    public static function text(array $p, string $name, bool $required = true): string
    {
        $v = $p[$name] ?? null;
        if ($v === null && !$required) {
            return '';
        }
        if (!is_string($v) || ($required && trim($v) === '')) {
            throw new GameError('bad_param', ['param' => $name]);
        }
        return trim($v);
    }

    /** Text that may be left out: null for a missing or empty parameter. @param array<string,mixed> $p */
    public static function optional(array $p, string $name): ?string
    {
        $v = $p[$name] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_string($v)) {
            throw new GameError('bad_param', ['param' => $name]);
        }
        return trim($v) === '' ? null : trim($v);
    }

    /** A JSON object; a missing parameter is an empty one. @param array<string,mixed> $p @return array<string,mixed> */
    public static function map(array $p, string $name): array
    {
        $v = $p[$name] ?? [];
        if (!is_array($v) || ($v !== [] && array_is_list($v))) {
            throw new GameError('bad_param', ['param' => $name]);
        }
        return $v;
    }
}
