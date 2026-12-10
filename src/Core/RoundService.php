<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Rounds: a game from start to end, the same for every family. At most one is active. The admin panel starts one;
 * ending, archiving and the Hall of Fame come in phase 8. What a family must set up for a new round (the empire
 * family's land market, for one) happens in its RoundHooks, inside the same transaction.
 */
final class RoundService
{
    public function __construct(
        private Database $db,
        private string $ruleset,
        private Clock $clock,
        private ?RoundHooks $hooks = null,
    ) {}

    /** @return array{round_id:int, name:string, ruleset:string, starts_at:int, ends_at:int}|null the active round */
    public function current(): ?array
    {
        $row = $this->db->fetchOne(
            "SELECT round_id, name, ruleset, starts_at, ends_at FROM rounds
             WHERE status = 'active' AND ruleset = :ruleset ORDER BY round_id DESC LIMIT 1",
            ['ruleset' => $this->ruleset]
        );
        if ($row === null) {
            return null;
        }
        return ['round_id' => (int)$row['round_id'], 'name' => (string)$row['name'], 'ruleset' => (string)$row['ruleset'],
            'starts_at' => (int)$row['starts_at'], 'ends_at' => (int)$row['ends_at']];
    }

    /** True while the round is open for play: started and not yet over. */
    public function isOpen(array $round): bool
    {
        $now = $this->clock->now();
        return $round['starts_at'] <= $now && $now < $round['ends_at'];
    }

    /**
     * Start a round now, lasting $days days, and let the family set it up.
     * @throws GameError round_active, bad_round_name, bad_round_length
     */
    public function start(string $name, int $days): int
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 64) {
            throw new GameError('bad_round_name');
        }
        if ($days < 1 || $days > 365) {
            throw new GameError('bad_round_length');
        }
        return $this->db->transaction(function (Database $db) use ($name, $days): int {
            if ($db->fetchValue("SELECT round_id FROM rounds WHERE status = 'active' FOR UPDATE") !== null) {
                throw new GameError('round_active');
            }
            $now = $this->clock->now();
            $db->execute(
                "INSERT INTO rounds (name, ruleset, status, starts_at, ends_at, settings) VALUES (:name, :ruleset, 'active', :now, :ends, '{}')",
                ['name' => $name, 'ruleset' => $this->ruleset, 'now' => $now, 'ends' => $now + $days * 86400]
            );
            $id = $db->lastInsertId();
            $this->hooks?->roundStarted($db, $id, $now);
            return $id;
        });
    }
}
