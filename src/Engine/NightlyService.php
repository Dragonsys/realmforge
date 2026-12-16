<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Rulesets\RulesetInterface;

/**
 * The nightly run (rulesets with RulesetInterface::nightlyHour()): once a day, at that hour (UTC), every empire in an
 * active round of this ruleset resolves its actions queued for the night and then runs the ruleset's nightly() step
 * (overnight earnings, resets). What happened is kept as a report the player sees once, at the next visit.
 *
 * The timed task `nightly` checks every minute and takes the empires that are due in batches, each empire (with the
 * empires its queued actions aim at) locked in its own transaction. An empire founded after the last nightly hour
 * waits for the next one.
 */
final class NightlyService
{
    /** Most empires one run takes; the rest wait for the next minute. */
    public const BATCH = 100;

    public function __construct(
        private Database $db,
        private RulesetInterface $ruleset,
        private EmpireService $empires,
        private ActionService $actions,
        private TurnService $turns,
        private Clock $clock,
    ) {}

    public function enabled(): bool
    {
        return $this->ruleset->nightlyHour() !== null;
    }

    /** The last time the nightly hour struck, at or before $now. */
    public function lastRun(int $now): int
    {
        $hour = (int)$this->ruleset->nightlyHour();
        $at = intdiv($now, 86400) * 86400 + $hour * 3600;
        return $at > $now ? $at - 86400 : $at;
    }

    /**
     * Run the nightly step for every empire that is due, up to $limit of them.
     * @return int empires run
     */
    public function run(int $limit = self::BATCH): int
    {
        if (!$this->enabled()) {
            return 0;
        }
        $now = $this->clock->now();
        $since = $this->lastRun($now);
        $rows = $this->db->fetchAll(
            "SELECT e.empire_id FROM empires e JOIN rounds r ON r.round_id = e.round_id
             WHERE r.status = 'active' AND r.ruleset = :ruleset AND r.starts_at <= :now AND r.ends_at > :now2
               AND e.status = 'active' AND (e.nightly_at IS NULL OR e.nightly_at < :since)
             ORDER BY e.empire_id LIMIT " . max(1, $limit),
            ['ruleset' => $this->ruleset->key(), 'now' => $now, 'now2' => $now, 'since' => $since]
        );
        $done = 0;
        foreach ($rows as $row) {
            $id = (int)$row['empire_id'];
            $this->empires->changeAll([$id, ...$this->actions->nightlyTargets($id)],
                function (array $locked) use ($id, $now, $since, &$done): void {
                    $e = $locked[$id];
                    if ($e->nightlyAt !== null && $e->nightlyAt >= $since) {
                        return;
                    }
                    $this->runOne($e, $locked, $now);
                    $done++;
                });
        }
        return $done;
    }

    /**
     * The reports the player has not seen yet, oldest first, marked seen as they are read.
     * @return list<array{created_at:int, events:list<array{event:string, params:array<string,mixed>}>}>
     */
    public function unseen(int $empireId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT report_id, created_at, events FROM empire_reports WHERE empire_id = :e AND seen = 0 ORDER BY report_id',
            ['e' => $empireId]
        );
        if ($rows !== []) {
            $this->db->execute('UPDATE empire_reports SET seen = 1 WHERE empire_id = :e AND report_id <= :last',
                ['e' => $empireId, 'last' => (int)end($rows)['report_id']]);
        }
        return array_map(static fn(array $r): array => ['created_at' => (int)$r['created_at'],
            'events' => (array)json_decode((string)$r['events'], true)], $rows);
    }

    /** @param array<int,Empire> $locked */
    private function runOne(Empire $e, array $locked, int $now): void
    {
        $this->actions->resolveNightly($e, $locked);
        $base = $this->turns->context(null, 1.0, $e, $now);
        $context = new TickContext(null, 1.0, $base->protected, $now, $base->random, $base->world, true, $base->partners);
        $report = $this->ruleset->nightly($e->state, $context);
        $this->turns->apply($e, $report, 'nightly');
        $e->nightlyAt = $now;
        $this->db->execute('DELETE FROM empire_reports WHERE empire_id = :e AND seen = 1', ['e' => $e->id]);
        if ($report->events() !== []) {
            $this->db->execute(
                'INSERT INTO empire_reports (empire_id, created_at, events) VALUES (:e, :now, :events)',
                ['e' => $e->id, 'now' => $now, 'events' => (string)json_encode($report->events(), JSON_THROW_ON_ERROR)]
            );
        }
    }
}
