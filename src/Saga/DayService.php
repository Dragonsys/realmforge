<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\Hooks;
use RealmForge\Core\Random;
use RealmForge\Core\RoundService;
use RealmForge\Saga\Rulesets\SagaRulesetInterface;

/**
 * The new day of every character (docs/SAGA_PLAN.md#turns-and-time). A game day begins at the ruleset's hour and again every
 * `length_hours` after it (DayClock), and each character keeps the index of the day it last began. The scheduler's task finds the
 * characters of the running rounds that owe a day and gives each its day in a transaction of its own, so one character's trouble never
 * holds up another's and a failure leaves that character just as it was, owing the day for the next run. What a new day does is the
 * ruleset's `daily()` hook: this class takes the character's row, passes the plain values in, stores what comes back and keeps its notes.
 *
 * A character that is several days behind (the server was down, or the day is only a few hours long) is given each day in turn, so
 * budgets that carry over and interest that is paid count every day and not only the last. Once a round's characters are all up to date
 * the module hook `round.daily` is told, and the ruleset's `roundEnd()` hook is asked whether the round is over.
 */
final class DayService
{
    /** The most characters one run looks at, and the most days it gives one of them (a server down for months catches up over several runs). */
    private const BATCH = 500;
    private const MOST_DAYS = 60;

    private readonly DayClock $days;

    public function __construct(
        private Database $db,
        private Clock $clock,
        private SagaRulesetInterface $ruleset,
        private CharacterStore $characters,
        private RoundService $rounds,
        private Random $random,
        private ?Hooks $hooks = null,
    ) {
        $this->days = DayClock::fromDay($ruleset->day());
    }

    public function clock(): DayClock
    {
        return $this->days;
    }

    /**
     * The scheduler's task: give every character that owes one its new day or days, tell the modules and the round's rules of every round
     * that moved on, and end a round the ruleset says is over. A failure is logged and the rest go on; the first one is thrown at the end
     * for the scheduler's log, and the character that failed simply owes the day again at the next run.
     * @return int the new days given
     */
    public function run(): int
    {
        $now = $this->clock->now();
        $given = 0;
        $rounds = [];
        $failed = null;
        foreach ($this->characters->owed($this->ruleset->key(), $this->days->index($now), $now, self::BATCH) as $owed) {
            try {
                $days = $this->catchUp($owed['character_id']);
            } catch (\Throwable $e) {
                error_log("RealmForge: the new day of character {$owed['character_id']} failed: " . $e->getMessage());
                $failed ??= $e;
                continue;
            }
            if ($days > 0) {
                $given += $days;
                $rounds[$owed['round_id']] = true;
            }
        }
        $closed = false;
        foreach (array_keys($rounds) as $roundId) {
            $closed = $this->finish($roundId, $now) || $closed;
        }
        if ($closed) {
            $this->rounds->endDue();
        }
        if ($failed !== null) {
            throw $failed;
        }
        return $given;
    }

    /**
     * Give one character the days it owes, one transaction each.
     * @return int how many days it was given
     */
    public function catchUp(int $characterId): int
    {
        $given = 0;
        while ($given < self::MOST_DAYS && $this->begin($characterId)) {
            $given++;
        }
        return $given;
    }

    /**
     * Give one character the next game day it owes, in one transaction: the ruleset's daily() hook is given the character and the day's
     * number, and what it returns is stored with the notes it left. False when the character owes nothing, or its round is not running.
     */
    public function begin(int $characterId): bool
    {
        return $this->db->transaction(function () use ($characterId): bool {
            $c = $this->characters->find($characterId, true);
            $now = $this->clock->now();
            if ($c === null || $c->dayIdx >= $this->days->index($now)) {
                return false;
            }
            $round = $this->rounds->details($c->roundId);
            if ($round === null || $this->characters->roundOpen($c->roundId, $now) !== true) {
                return false;
            }
            $next = $c->dayIdx + 1;
            $number = $this->days->number($this->days->begins($next), $round['starts_at']);
            $report = $this->ruleset->daily($c->state, new DayContext($number, $this->random));
            $this->characters->save($c->id, $report->state, $this->ruleset->score($report->state), $next);
            $this->characters->saveDay($c->id, $number, $now, $report->notes);
            return true;
        });
    }

    /**
     * What follows the new days of a round whose characters have all been given theirs: the modules are told (`round.daily`), and the
     * ruleset's roundEnd() hook decides whether the round is over, which closes it (RoundService::close()).
     * @return bool whether the round was closed
     */
    private function finish(int $roundId, int $now): bool
    {
        $idx = $this->days->index($now);
        $owing = (int)$this->db->fetchValue('SELECT COUNT(*) FROM saga_characters WHERE round_id = :r AND day_idx < :i', ['r' => $roundId, 'i' => $idx]);
        $round = $this->rounds->details($roundId);
        if ($owing > 0 || $round === null || $round['status'] !== 'active') {
            return false;
        }
        $everyone = $this->characters->inRound($roundId);
        $this->hooks?->fire('round.daily', ['round_id' => $roundId, 'day' => $this->days->number($now, $round['starts_at']), 'empires' => array_keys($everyone)]);
        $outcome = $this->ruleset->roundEnd(array_map(static fn(StoredCharacter $c): CharacterState => $c->state, $everyone));
        return $outcome !== null && $this->rounds->close($roundId, $outcome->winnerCharacterId, $outcome->reason);
    }
}
