<?php

declare(strict_types=1);

namespace RealmForge\Rulesets;

use RealmForge\Core\Scheduler;

/** A ruleset's timed tasks (RulesetPages::tasks()): each is named <ruleset key>_<name>, so none takes an engine task's name. */
final class RulesetTasks
{
    public function __construct(private Scheduler $scheduler, private string $key) {}

    /**
     * @param callable(int $cycles): mixed $handler gets how many intervals are due and returns a short result
     * @param bool $ownTransactions run outside the scheduler's transaction, for a task that works in batches
     */
    public function add(string $name, callable $handler, int $intervalMinutes, bool $ownTransactions = false): void
    {
        $this->scheduler->register($this->key . '_' . $name, $handler, $intervalMinutes, $ownTransactions);
    }
}
