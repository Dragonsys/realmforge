<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * One move a computer player's strategy asks for: the name of a game action (a key of FamilyGame::apiActions()), its
 * parameters as that action reads them, and a short note on why, for the admin's log.
 */
final class ComputerMove
{
    /** @param array<string,mixed> $params */
    public function __construct(public readonly string $action, public readonly array $params = [], public readonly string $note = '') {}

    /** A short text that names the move, so a refused one is not tried twice in a session. */
    public function signature(): string
    {
        return $this->action . ':' . json_encode($this->params);
    }
}
