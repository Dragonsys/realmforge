<?php

declare(strict_types=1);

namespace RealmForge\Engine;

/**
 * Reading a treaty type's terms for one side. A type may set `proposer` and `acceptor` apart: a side's `defend`,
 * `covert`, `shares` and `tribute` stand in place of the shared ones, and its `modifiers` add to them.
 */
final class Treaties
{
    public const ROLES = ['proposer', 'acceptor'];

    /** @return array<string,int|float>|null a treaty's stored terms */
    public static function decode(mixed $json): ?array
    {
        $terms = is_string($json) ? json_decode($json, true) : null;
        return is_array($terms) ? $terms : null;
    }

    /** What a type's `custom` bounds may cover: shared defend and covert shares, the acceptor's tribute, the length. */
    public const CUSTOM = ['defend', 'covert', 'tribute', 'binding_hours'];

    /**
     * A treaty type with the terms its proposer set (a type with `custom` bounds): `defend` and `covert` become the
     * shared shares for both sides (no side keeps its own), `tribute` a share of every resource the acceptor pays the
     * proposer, and `binding_hours` the length.
     * @param array<string,mixed> $def
     * @param array<string,int|float>|null $terms
     * @return array<string,mixed>
     */
    public static function apply(array $def, ?array $terms): array
    {
        foreach ($terms ?? [] as $key => $value) {
            if ($key === 'tribute') {
                $def['acceptor']['tribute'] = (float)$value;
            } elseif ($key === 'binding_hours') {
                $def['binding_hours'] = (int)$value;
            } elseif (in_array($key, ['defend', 'covert'], true)) {
                $def[$key] = (float)$value;
                unset($def['proposer'][$key], $def['acceptor'][$key]);
            }
        }
        return $def;
    }

    /**
     * The terms a proposer asks for, checked against the type's `custom` bounds ([lowest, highest] per term); a term
     * left out takes the type's own value, kept within the bounds. Null for a type without bounds.
     * @param array<string,mixed> $def
     * @param array<string,mixed> $asked
     * @return array<string,int|float>|null
     * @throws \RealmForge\Core\GameError bad_terms
     */
    public static function terms(array $def, array $asked): ?array
    {
        $bounds = $def['custom'] ?? null;
        if (!is_array($bounds)) {
            if ($asked !== []) {
                throw new \RealmForge\Core\GameError('bad_terms');
            }
            return null;
        }
        if (array_diff(array_keys($asked), array_keys($bounds)) !== []) {
            throw new \RealmForge\Core\GameError('bad_terms');
        }
        $out = [];
        foreach ($bounds as $key => [$low, $high]) {
            $given = $asked[$key] ?? null;
            if ($given !== null && (!is_numeric($given) || (float)$given < $low || (float)$given > $high)) {
                throw new \RealmForge\Core\GameError('bad_terms', ['term' => (string)$key, 'low' => $low, 'high' => $high]);
            }
            $own = $key === 'tribute' ? ($def['acceptor']['tribute'] ?? $low) : ($def[$key] ?? $low);
            $value = $given ?? (is_numeric($own) ? max($low, min($high, $own)) : $low);
            $out[(string)$key] = $key === 'binding_hours' ? (int)$value : round((float)$value, 4);
        }
        return $out;
    }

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

    /**
     * What a side gains from a partner's ruleset action of a kind: its `shares` for that kind (0 for none).
     * @param array<string,mixed> $def
     */
    public static function share(array $def, string $role, string $kind): float
    {
        $shares = self::term($def, $role, 'shares');
        return is_array($shares) ? (float)($shares[$kind] ?? 0) : 0.0;
    }

    /**
     * Does any type deliver goods to a partner (tribute, or shares of its work)? Then empires collect them
     * (tribute_due) at each change.
     * @param array<string,array<string,mixed>> $treaties
     */
    public static function delivers(array $treaties): bool
    {
        foreach ($treaties as $def) {
            foreach (self::ROLES as $role) {
                if (self::term($def, $role, 'shares') !== null) {
                    return true;
                }
            }
        }
        return self::hasTribute($treaties);
    }

    /** @param array<string,array<string,mixed>> $treaties Does any type, for either side, pay tribute? */
    public static function hasTribute(array $treaties): bool
    {
        foreach ($treaties as $def) {
            if (isset($def['custom']['tribute'])) {
                return true;
            }
            foreach (self::ROLES as $role) {
                if (self::term($def, $role, 'tribute') !== null) {
                    return true;
                }
            }
        }
        return false;
    }
}
