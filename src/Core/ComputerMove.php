<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * One move a computer player's strategy asks for: the name of a game action (a key of FamilyGame::apiActions()), its
 * parameters as that action reads them, and a short note on why, for the admin's log.
 *
 * A move may name parameters that do not decide what it is: a hint that is rewritten from one pass to the next (the places an Orders
 * unit would fall back to, say) is listed in `loose` and left out of the signature, so a move the game refused is still the same move
 * when it comes back with a different hint.
 */
final class ComputerMove
{
    /**
     * @param array<string,mixed> $params
     * @param list<string> $loose names of parameters that are left out of the signature
     */
    public function __construct(public readonly string $action, public readonly array $params = [], public readonly string $note = '',
        public readonly array $loose = []) {}

    /** A short text that names the move, so a refused one is not tried twice in a session. */
    public function signature(): string
    {
        return $this->action . ':' . json_encode($this->loose === [] ? $this->params : array_diff_key($this->params, array_flip($this->loose)));
    }
}
