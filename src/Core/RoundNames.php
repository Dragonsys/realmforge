<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * What a round is called (docs/CORE_SPEC.md#round-names). A round has a name and a number (its place among the rounds of
 * its ruleset); pages show the name alone, so a renamed round shows only its new name.
 *
 * A round that starts on its own is named from the first source that has a name left (RoundService::chooseName()):
 *
 * 1. the name the admin set for the next round (consumed when a round starts);
 * 2. the admin's list (`rounds.names`, one per line), in order or at random (`rounds.name_order`);
 * 3. the ruleset's list (`round.names`), used the same way;
 * 4. the pattern (`rounds.name`, `Round {n}` by default), which always has a name.
 *
 * A name in a list is "used" once a round of this server carries it (the rounds table is the record, so a renamed round
 * frees its old name and takes the new one), and a list is never used past its end. Whatever the source, a name an
 * earlier round already has gets the round's number added.
 */
final class RoundNames
{
    /** The longest name: the size of rounds.name. */
    public const MAX = 64;

    /** The way a list is used: the order it is written in, or at random. */
    public const IN_ORDER = 'in_order';
    public const RANDOM = 'random';

    /** The most names a list keeps. */
    public const MAX_LIST = 200;

    /** A name as it is kept: trimmed and with runs of white space made one space. */
    public static function clean(string $name): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $name));
    }

    /** Why a name will not do, or null when it will: 1 to MAX characters, and no control characters. */
    public static function problem(string $name): ?string
    {
        $name = self::clean($name);
        if ($name === '' || mb_strlen($name) > self::MAX) {
            return 'a round name is 1 to ' . self::MAX . ' characters';
        }
        return preg_match('/[\x00-\x1F\x7F]/', $name) === 1 ? 'a round name has no control characters' : null;
    }

    /**
     * A list as typed (one name per line) or as a ruleset gives it, cleaned: blank lines and names that are too long are
     * dropped, a name that repeats an earlier one (in any case) is dropped, and no more than MAX_LIST are kept.
     * @param string|list<mixed> $source
     * @return list<string>
     */
    public static function parseList(string|array $source): array
    {
        $lines = is_array($source) ? $source : (preg_split('/\R/u', $source) ?: []);
        $out = [];
        $seen = [];
        foreach ($lines as $line) {
            $name = is_string($line) ? self::clean($line) : '';
            $key = mb_strtolower($name);
            if ($name === '' || self::problem($name) !== null || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $name;
            if (count($out) >= self::MAX_LIST) {
                break;
            }
        }
        return $out;
    }

    /**
     * The problems with a list as typed: a line that is too long or has control characters (a blank line is no problem; a
     * repeated name is only dropped), or more than MAX_LIST names.
     */
    public static function listProblem(string $text): ?string
    {
        $count = 0;
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (self::clean($line) === '') {
                continue;
            }
            if (($problem = self::problem($line)) !== null) {
                return $problem . ' (' . mb_substr(self::clean($line), 0, 24) . '...)';
            }
            $count++;
        }
        return $count > self::MAX_LIST ? 'keep at most ' . self::MAX_LIST . ' names' : null;
    }

    /** The order setting, as one of the two modes (anything but `random` is the written order). */
    public static function order(mixed $value): string
    {
        return $value === self::RANDOM ? self::RANDOM : self::IN_ORDER;
    }

    /**
     * The next name of a list that no round has used, or null when it has none left.
     * @param list<string> $list
     * @param array<string,true> $used the names taken, lower-cased
     */
    public static function pick(array $list, array $used, string $order, ?Random $random): ?string
    {
        $free = array_values(array_filter($list, static fn(string $n): bool => !isset($used[mb_strtolower($n)])));
        if ($free === []) {
            return null;
        }
        if ($order !== self::RANDOM || $random === null || count($free) === 1) {
            return $free[0];
        }
        return $free[max(0, min(count($free) - 1, (int)floor($random->between(0, count($free)))))];
    }

    /** The pattern with {n} the round's number. */
    public static function fromPattern(string $pattern, int $number): string
    {
        return str_replace('{n}', (string)$number, $pattern);
    }

    /**
     * The name, or the name with the number added when a round has it already: "The Long Winter 4", and "The Long Winter
     * 4-2" if that is taken too. Cut to MAX characters.
     * @param array<string,true> $taken the names taken, lower-cased
     */
    public static function unique(string $name, int $number, array $taken): string
    {
        $name = self::clean($name);
        if (!isset($taken[mb_strtolower(mb_substr($name, 0, self::MAX))])) {
            return mb_substr($name, 0, self::MAX);
        }
        for ($try = 1;; $try++) {
            $tail = ' ' . $number . ($try > 1 ? '-' . $try : '');
            $candidate = rtrim(mb_substr($name, 0, self::MAX - mb_strlen($tail))) . $tail;
            if (!isset($taken[mb_strtolower($candidate)])) {
                return $candidate;
            }
        }
    }
}
