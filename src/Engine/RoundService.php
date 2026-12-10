<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Database;
use RealmForge\Rulesets\RulesetInterface;

/**
 * Rounds: a game from start to end. At most one is active. Phase 4 starts a round from the admin panel; ending,
 * archiving and the Hall of Fame come in phase 8.
 */
final class RoundService
{
    public function __construct(private Database $db, private RulesetInterface $ruleset, private Clock $clock) {}

    /** @return array{round_id:int, name:string, ruleset:string, starts_at:int, ends_at:int}|null the active round */
    public function current(): ?array
    {
        $row = $this->db->fetchOne(
            "SELECT round_id, name, ruleset, starts_at, ends_at FROM rounds
             WHERE status = 'active' AND ruleset = :ruleset ORDER BY round_id DESC LIMIT 1",
            ['ruleset' => $this->ruleset->key()]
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
     * Start a round now, lasting $days days, and stock the land market.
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
                ['name' => $name, 'ruleset' => $this->ruleset->key(), 'now' => $now, 'ends' => $now + $days * 86400]
            );
            $id = $db->lastInsertId();
            $market = $this->ruleset->landMarket();
            if ($market !== null) {
                $db->execute('INSERT INTO land_market (round_id, stock, updated_at) VALUES (:id, :stock, :now)',
                    ['id' => $id, 'stock' => (int)$market['stock'], 'now' => $now]);
            }
            return $id;
        });
    }
}
