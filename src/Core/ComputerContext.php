<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * What a strategy is told when it is asked for moves: who is playing, what the player sees (the family's own state view,
 * for the empire family what GET /api/v1/me answers), which actions exist and what they read, how many turns this session
 * may still spend, which moves the game already refused in this session and the ruleset's own state of the player's empire (`extra`).
 */
final class ComputerContext
{
    /** @var list<array<string,mixed>>|null */
    private ?array $cache = null;

    /**
     * @param array<string,mixed> $view the player's state as the family gives it (ComputerHost::computerView())
     * @param array<string,list<string>> $actions action name => the parameters it reads
     * @param list<string> $refused the signatures (ComputerMove::signature()) of moves refused in this session
     * @param \Closure():list<array<string,mixed>> $targets the other players the player may act on, as the family lists them (for the empire family each row has `uid`, the owning player's id, beside its `empire_id`)
     * @param array<string,mixed> $extra the ruleset's private state of the player's own empire (ComputerHost::computerExtra())
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $personality,
        public readonly string $difficulty,
        public readonly array $view,
        public readonly array $actions,
        public readonly int $now,
        public readonly int $turnBudget,
        public readonly int $step,
        public readonly array $refused,
        public readonly Random $random,
        private \Closure $targets,
        public readonly array $extra = [],
    ) {}

    /** Whether the game has this action. */
    public function has(string $action): bool
    {
        return isset($this->actions[$action]);
    }

    /** Whether the game refused this move earlier in the session. */
    public function wasRefused(ComputerMove $move): bool
    {
        return in_array($move->signature(), $this->refused, true);
    }

    /** @return list<array<string,mixed>> the other players the player may act on (asked for once, when first needed) */
    public function targets(): array
    {
        $this->cache ??= ($this->targets)();
        return $this->cache;
    }
}
