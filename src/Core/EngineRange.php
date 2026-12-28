<?php

declare(strict_types=1);

namespace RealmForge\Core;

use RealmForge\Version;

/**
 * The engine range a ruleset.json or module.json names in its `engine` setting: the engine versions the package runs on. The
 * engine keeps no list of packages it approves, so this range is the package's own say on whether it suits the engine.
 *
 * A range is a caret range, ^MAJOR.MINOR or ^MAJOR.MINOR.PATCH, as in Composer. A package tested on several engine versions
 * joins up to MAX_RANGES of them with "||". Before 1.0 a minor release may break, so ^0.1 takes only 0.1.x.
 */
final class EngineRange
{
    private const RANGE_PATTERN = '/^\^(\d{1,4})\.(\d{1,4})(?:\.(\d{1,4}))?$/';
    /** The most ranges an engine setting may join with "||". */
    public const MAX_RANGES = 8;

    /**
     * The ranges in an engine setting: one caret range or up to MAX_RANGES of them joined by "||". Null when it is malformed.
     *
     * @return list<string>|null
     */
    public static function ranges(string $engine): ?array
    {
        $ranges = array_map('trim', explode('||', $engine));
        if (count($ranges) > self::MAX_RANGES) {
            return null;
        }
        foreach ($ranges as $range) {
            if (preg_match(self::RANGE_PATTERN, $range) !== 1) {
                return null;
            }
        }
        return $ranges;
    }

    /** Does the engine setting take this engine version? With several ranges, any one of them is enough. */
    public static function fits(string $engine, string $version = Version::VERSION): bool
    {
        foreach (self::ranges($engine) ?? [] as $range) {
            if (self::rangeFits($range, $version)) {
                return true;
            }
        }
        return false;
    }

    /**
     * What is wrong with a package's `engine` setting, in words, or null when it is a range that takes this engine. $engine is
     * whatever the manifest holds, and a value that is not a string is malformed like any other: a package that leaves it
     * out is told so by the caller.
     */
    public static function problem(mixed $engine, string $version = Version::VERSION): ?string
    {
        if (!is_string($engine) || self::ranges($engine) === null) {
            return 'engine must be a version range such as ^' . preg_replace('/^(\d+\.\d+).*/', '$1', $version)
                . ', or up to ' . self::MAX_RANGES . ' of them joined by ||';
        }
        return self::fits($engine, $version) ? null : "it needs engine $engine, and this engine is $version";
    }

    /** Does one caret range take this engine version? Before 1.0 a minor release may break, so ^0.1 takes only 0.1.x. */
    private static function rangeFits(string $range, string $version): bool
    {
        if (preg_match(self::RANGE_PATTERN, $range, $r) !== 1
            || preg_match('/^(\d+)\.(\d+)\.(\d+)/', $version, $v) !== 1) {
            return false;
        }
        [$major, $minor, $patch] = [(int)$r[1], (int)$r[2], (int)($r[3] ?? 0)];
        [$vMajor, $vMinor, $vPatch] = [(int)$v[1], (int)$v[2], (int)$v[3]];
        if ($vMajor !== $major) {
            return false;
        }
        if ($major === 0) {
            return $vMinor === $minor && $vPatch >= $patch;
        }
        return $vMinor > $minor || ($vMinor === $minor && $vPatch >= $patch);
    }
}
