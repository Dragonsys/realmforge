<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The core's services a family's Game hands out the same way: its players, hooks, round service and news, the dice, the limits a module
 * has and a module host that refuses every play. The using class has the public properties `players`, `hooks`, `rounds` and `news`, the
 * `random` it got at construction and a `ruleset` with `modules()`; a family whose modules can do something overrides moduleHost().
 */
trait FamilyGameServices
{
    public function players(): Players
    {
        return $this->players;
    }

    public function hooks(): Hooks
    {
        return $this->hooks;
    }

    public function moduleHost(string $module): ModuleHost
    {
        return new ClosedModuleHost($module);
    }

    public function random(): Random
    {
        return $this->random ?? throw new \LogicException('The game has its dice from the constructor on');
    }

    public function moduleLimits(string $module): ?ModuleLimits
    {
        return ModuleLimits::of($module, $this->ruleset->modules());
    }

    public function rounds(): RoundService
    {
        return $this->rounds;
    }

    public function news(): NewsService
    {
        return $this->news;
    }
}
