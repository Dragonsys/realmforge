<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\GameError;
use RealmForge\Core\ModuleError;
use RealmForge\Core\ModuleLimits;
use RealmForge\Core\ModuleState;
use RealmForge\Core\Play;
use RealmForge\Core\Random;
use RealmForge\Engine\Adapters\EmpirePurse;

/**
 * One move of a module on the empire family's host (EmpireModuleHost): it works on the locked empire of the move's
 * transaction, so the stake, the turn cost, the state and what the move settles are saved together or not at all.
 */
final class EmpirePlay implements Play
{
    /** The kind and the name of an event a notice may post. */
    private const EVENT = '/^[a-z][a-z0-9_]{0,23}$/';

    private int $net = 0;

    public function __construct(
        private readonly Game $game,
        private readonly Empire $empire,
        private readonly ModuleLimits $limits,
        private readonly ModuleState $state,
        private readonly string $kind,
        private readonly int $stake,
    ) {}

    public function kind(): string
    {
        return $this->kind;
    }

    public function stake(): int
    {
        return $this->stake;
    }

    public function resource(): string
    {
        return $this->limits->resource
            ?? throw new ModuleError("The ruleset's modules.{$this->limits->module} names no resource.");
    }

    public function balance(?string $resource = null): int
    {
        $resource ??= $this->resource();
        if (!isset($this->game->ruleset->resources()[$resource])) {
            throw new \InvalidArgumentException("There is no resource '$resource'");
        }
        return $this->empire->state->resource($resource);
    }

    public function random(): Random
    {
        return $this->game->turns->random;
    }

    public function state(): array
    {
        return $this->state->all($this->limits->module, $this->owner(), $this->empire->roundId);
    }

    public function keep(array $values): void
    {
        $this->state->keep($this->limits->module, $this->owner(), $this->empire->roundId, $values);
    }

    public function settle(int $net, array $notice = []): void
    {
        $resource = $this->resource();
        $have = $this->empire->state->resource($resource);
        if ($net < 0 && $have + $net < 0) {
            throw new GameError('not_enough', ['resource' => $resource, 'need' => -$net, 'have' => $have]);
        }
        $this->empire->state = Costs::receive($this->empire->state, [$resource => $net]);
        $this->net += $net;
        $event = $notice['event'] ?? null;
        if ($event === null) {
            return;
        }
        if (!is_string($event) || preg_match(self::EVENT, $event) !== 1) {
            throw new \InvalidArgumentException('A notice event is a short lower-case word (letters, digits and _)');
        }
        $params = (array)($notice['params'] ?? []) + ['net' => $net, 'stake' => $this->stake, 'kind' => $this->kind,
            'resource' => $resource];
        $this->game->news->post($this->empire->roundId, $this->empire->id, "module.{$this->limits->module}.$event", $params,
            (bool)($notice['public'] ?? false), $this->empire->name);
    }

    public function pool(string $key, int $amount): int
    {
        $pools = $this->game->pools ?? throw new ModuleError('This game has no round pools.');
        if (!$this->limits->allowsPool($key)) {
            throw new GameError('module_not_allowed', ['detail' => "pool.$key"]);
        }
        $resource = $pools->resource($key);
        $round = $this->empire->roundId;
        if ($amount > 0) {
            $this->empire->state = Costs::pay($this->empire->state, [$resource => $amount]);
            $pools->add($round, $key, $amount);
        } elseif ($amount < 0) {
            $taken = $pools->take($round, $key, -$amount);
            if ($taken < -$amount) {
                throw new GameError('pool_short', ['pool' => $key, 'need' => -$amount, 'have' => $taken]);
            }
            $this->empire->state = Costs::receive($this->empire->state, [$resource => $taken]);
        }
        return $pools->amount($round, $key);
    }

    /** What the move has settled so far: the host reports it. */
    public function net(): int
    {
        return $this->net;
    }

    private function owner(): string
    {
        return EmpirePurse::owner($this->empire)->key();
    }
}
