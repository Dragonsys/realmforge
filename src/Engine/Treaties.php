<?php

declare(strict_types=1);

namespace RealmForge\Engine;

/**
 * Reading a treaty type's terms for one side. A type may set `proposer` and `acceptor` apart: a side's `defend`,
 * `covert` and `tribute` stand in place of the shared ones, and its `modifiers` add to them.
 */
final class Treaties
{
    public const ROLES = ['proposer', 'acceptor'];

    /**
     * A term for one side: its role's own value, or else the shared one.
     * @param array<string,mixed> $def the treaty type
     */
    public static function term(array $def, string $role, string $key): mixed
    {
        return $def[$role][$key] ?? $def[$key] ?? null;
    }

    /**
     * A side's tribute as resource => share: a single share applies to every resource.
     * @param array<string,mixed> $def
     * @param list<string> $resources the ruleset's resource keys
     * @return array<string,float> only shares above 0
     */
    public static function tribute(array $def, string $role, array $resources): array
    {
        $t = self::term($def, $role, 'tribute');
        $out = [];
        foreach ($resources as $res) {
            $share = is_array($t) ? (float)($t[$res] ?? 0) : (float)($t ?? 0);
            if ($share > 0) {
                $out[$res] = $share;
            }
        }
        return $out;
    }

    /** @param array<string,array<string,mixed>> $treaties Does any type, for either side, pay tribute? */
    public static function hasTribute(array $treaties): bool
    {
        foreach ($treaties as $def) {
            foreach (self::ROLES as $role) {
                if (self::term($def, $role, 'tribute') !== null) {
                    return true;
                }
            }
        }
        return false;
    }
}
