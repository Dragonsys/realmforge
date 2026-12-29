<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\Database;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;

/**
 * Works out the sides' scores with the ruleset's `score()` hook and keeps them in `ord_sides`, which the rankings, the final standings and
 * the Hall of Fame read. A turn's settlement scores every side (Settlement::conclude()); a side that joins is scored on the spot, and a
 * round that ends before its first turn has settled is scored once more before its results are cut. Always inside the caller's transaction.
 */
final class SideScorer
{
    public function __construct(
        private readonly Database $db,
        private readonly OrdersRulesetInterface $ruleset,
        private readonly SideStore $sides,
    ) {}

    /**
     * Every side of the round as the ruleset's hooks read it, each with its score worked out and kept. A hook that fails fails the caller,
     * so a turn is never settled on scores that could not be worked out.
     * @return list<SideState>
     */
    public function all(int $roundId): array
    {
        $kept = [];
        foreach ($this->db->fetchAll('SELECT side_id, score FROM ord_sides WHERE round_id = :r', ['r' => $roundId]) as $r) {
            $kept[(int)$r['side_id']] = (int)$r['score'];
        }
        $out = $this->sides->states($roundId);
        foreach ($out as $side) {
            $this->keep($side->sideId, $this->ruleset->score($side), $kept[$side->sideId] ?? null);
        }
        return $out;
    }

    /**
     * Score one side that has just joined, units and values in place. A `score()` hook that fails is logged and the side keeps its 0, so
     * it can still join; the first settlement scores it again.
     */
    public function joined(int $roundId, int $sideId): void
    {
        foreach ($this->sides->states($roundId, $sideId) as $side) {
            $this->tryKeep($side);
        }
    }

    /**
     * Before a round's results are cut: when no turn has settled yet, nothing has scored the sides since they joined, so score them now.
     * A `score()` hook that fails is logged and that side keeps the score it has.
     */
    public function beforeResults(int $roundId): void
    {
        if ($this->db->fetchValue("SELECT 1 FROM ord_turns WHERE round_id = :r AND status = 'resolved' LIMIT 1", ['r' => $roundId]) !== null) {
            return;
        }
        foreach ($this->sides->states($roundId) as $side) {
            $this->tryKeep($side);
        }
    }

    private function tryKeep(SideState $side): void
    {
        try {
            $score = $this->ruleset->score($side);
        } catch (\Throwable $e) {
            error_log("RealmForge: the score hook of '{$this->ruleset->key()}' failed for side {$side->sideId}: " . $e->getMessage());
            return;
        }
        $this->keep($side->sideId, $score, null);
    }

    /** Store a side's score, unless it is the one already kept. */
    private function keep(int $sideId, int $score, ?int $kept): void
    {
        if ($score !== $kept) {
            $this->db->execute('UPDATE ord_sides SET score = :score WHERE side_id = :s', ['score' => $score, 's' => $sideId]);
        }
    }
}
