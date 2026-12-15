<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Database;
use RealmForge\Core\Lang;
use RealmForge\Core\Messages;
use RealmForge\Core\PlayerSettings;

/**
 * Warns a player before their stored turns reach the cap, so new turns are not lost unseen: a note on the empire page
 * and in the page header from the warning mark on (turns.warn_percent of the cap, 90% by default), with the time
 * until full, and "your turns are full" at the cap. A player may switch on a reminder in their inbox, sent once each
 * time their turns pass the mark. Only for turn models that bank turns (not WorldCalendar), and not with a daily clock
 * whose `bank` is false: nothing is stored there, so there is nothing to overflow.
 */
final class TurnsWarning
{
    /** The player setting that switches the inbox reminder on. */
    public const REMINDER = 'turns.reminder';

    public function __construct(
        private Database $db,
        private TurnService $turns,
        private PlayerSettings $settings,
        private Messages $messages,
        private Lang $lang,
        private string $ruleset,
        private int $percent = 90,
    ) {
        $this->percent = max(1, min(100, $percent));
    }

    /** Whether this turn model banks turns up to a cap. */
    public function applies(): bool
    {
        return $this->turns->banks() && $this->turns->maxTurns() > 0;
    }

    /** The number of turns from which a player is warned. */
    public function warnAt(): int
    {
        return max(1, (int)ceil($this->turns->maxTurns() * $this->percent / 100));
    }

    /**
     * An empire's stored turns against the cap: `max`, the warning mark `warn_at`, `near` (at or past the mark, not full),
     * `full`, and `full_in`, the seconds until full (0 when full). Null when the turn model banks no turns.
     * @return ?array{max:int, warn_at:int, near:bool, full:bool, full_in:int}
     */
    public function status(int $turns): ?array
    {
        if (!$this->applies()) {
            return null;
        }
        $max = $this->turns->maxTurns();
        $full = $turns >= $max;
        return ['max' => $max, 'warn_at' => $this->warnAt(), 'near' => !$full && $turns >= $this->warnAt(),
            'full' => $full, 'full_in' => $full ? 0 : $this->nextIn() + ((int)ceil(($max - $turns) / $this->turns->turnsPerHandOut()) - 1) * $this->interval()];
    }

    /** The note for an empire with these stored turns, or null while they are below the mark. */
    public function note(int $turns): ?string
    {
        $s = $this->status($turns);
        if ($s === null || (!$s['near'] && !$s['full'])) {
            return null;
        }
        return $s['full'] ? $this->lang->t('turns.full', ['max' => $s['max']])
            : $this->lang->t('turns.near', ['turns' => $turns, 'max' => $s['max']]) . ' '
                . strtr($this->lang->t('turns.full_in'), ['{time}' => $this->lang->span($s['full_in'])]);
    }

    public function reminderOn(int $userId): bool
    {
        return (bool)$this->settings->get($userId, self::REMINDER, false);
    }

    public function setReminder(int $userId, bool $on): void
    {
        $this->settings->set($userId, self::REMINDER, $on);
    }

    /**
     * After turns are handed out: send the reminder to each player who switched it on and whose empire, in this
     * ruleset's running round, reached the mark since the last one; and clear the mark of empires below it again.
     * Runs inside the turns task's transaction. @return int reminders sent
     */
    public function remind(): int
    {
        if (!$this->applies()) {
            return 0;
        }
        $mark = $this->warnAt();
        $round = "JOIN rounds r ON r.round_id = e.round_id AND r.status = 'active' AND r.ruleset = :ruleset";
        $this->db->execute("UPDATE empires e $round SET e.turns_warned = 0 WHERE e.turns_warned = 1 AND e.turns < :mark",
            ['ruleset' => $this->ruleset, 'mark' => $mark]);
        $due = $this->db->fetchAll(
            "SELECT e.empire_id, e.user_id, e.turns FROM empires e $round
             JOIN player_settings p ON p.user_id = e.user_id AND p.name = :setting AND p.value = 'true'
             WHERE e.status = 'active' AND e.turns_warned = 0 AND e.turns >= :mark",
            ['ruleset' => $this->ruleset, 'setting' => self::REMINDER, 'mark' => $mark]
        );
        foreach ($due as $row) {
            $this->messages->notify((int)$row['user_id'], (string)$this->note((int)$row['turns']));
            $this->db->execute('UPDATE empires SET turns_warned = 1 WHERE empire_id = :e', ['e' => $row['empire_id']]);
        }
        return count($due);
    }

    /** Seconds between two turns handed out. */
    private function interval(): int
    {
        return $this->turns->accrualMinutes() * 60;
    }

    /**
     * Seconds until turns are next handed out: with a daily clock, until its next refill; otherwise until the turns
     * task next runs, from its clock (a full interval before its first run).
     */
    private function nextIn(): int
    {
        $refill = $this->turns->refillIn();
        if ($refill !== null) {
            return $refill;
        }
        $row = $this->db->fetchOne(
            "SELECT last_run, UNIX_TIMESTAMP() AS now FROM scheduler_tasks WHERE task_name = 'turns'");
        $interval = $this->interval();
        return $row === null ? $interval : max(0, min($interval, (int)$row['last_run'] + $interval - (int)$row['now']));
    }
}
