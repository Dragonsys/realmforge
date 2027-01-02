<?php

declare(strict_types=1);

namespace RealmForge\Traders;

/**
 * The four kinds of space a sector belongs to (docs/TRADERS_PLAN.md, docs/TRADERS_PARITY.md rows U-07 to U-09): open space, which
 * is where a sector is unless one of the others claims it, Concord Space around sector 1, and the free-port and conflict zones.
 * The value is the key a ruleset words in its lang file (`terrain.<key>`) and the terrain key of the core's map, so a zone is
 * drawn as a terrain of the galaxy map.
 */
enum Zone: string
{
    case Open = 'open';
    case Concord = 'concord';
    case FreePort = 'free_port';
    case Conflict = 'conflict';

    /** The zones a ruleset sizes itself (`zones` section): the rest are where they are by rule. */
    public const SIZED = ['free_port', 'conflict'];

    /** What the galaxy map colours the zone, unless the ruleset's `zones.colors` says otherwise. */
    public function color(): string
    {
        return match ($this) {
            self::Open => '#3b4a63',
            self::Concord => '#4d9b6e',
            self::FreePort => '#c8a23a',
            self::Conflict => '#b8483f',
        };
    }

    /** @return list<string> every zone's key, open space first */
    public static function keys(): array
    {
        return array_map(static fn(self $z): string => $z->value, self::cases());
    }
}
