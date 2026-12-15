<?php

declare(strict_types=1);

namespace RealmForge\Engine\Adapters;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Engine\DayClock;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Rulesets\TurnModel;
use RealmForge\Shared\Contracts\Owner;
use RealmForge\Shared\Contracts\Roster;

/**
 * The empire family's Roster: the empires of a round whose `status` is active, an empire's status, and the round's
 * day (UTC days since it started, or in-game days with a WorldCalendar).
 */
final class EmpireRoster implements Roster
{
    public function __construct(private Database $db, private RulesetInterface $ruleset, private Clock $clock) {}

    public function inPlay(int $roundId): array
    {
        return array_map(static fn(array $r): Owner => new Owner(EmpirePurse::KIND, (int)$r['empire_id'], $roundId, (string)$r['name']),
            $this->db->fetchAll("SELECT empire_id, name FROM empires WHERE round_id = :r AND status = 'active' ORDER BY empire_id",
                ['r' => $roundId]));
    }

    public function state(Owner $owner): ?string
    {
        if ($owner->kind !== EmpirePurse::KIND) {
            return null;
        }
        $status = $this->db->fetchValue('SELECT status FROM empires WHERE empire_id = :id', ['id' => $owner->id]);
        return $status === null ? null : (string)$status;
    }

    public function day(int $roundId): int
    {
        $start = $this->db->fetchValue('SELECT starts_at FROM rounds WHERE round_id = :r', ['r' => $roundId]);
        if ($start === null) {
            return 1;
        }
        $now = $this->clock->now();
        if ($this->ruleset->turnModel() === TurnModel::WorldCalendar) {
            $length = max(1, (int)$this->ruleset->pace()['day_minutes'] * 60);
            return max(0, intdiv($now - (int)$start, $length)) + 1;
        }
        return max(0, DayClock::utcDay($now) - DayClock::utcDay((int)$start)) + 1;
    }
}
