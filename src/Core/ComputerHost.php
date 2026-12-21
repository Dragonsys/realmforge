<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * What a game family gives the computer players service (ComputerPlayers): its strategy, its view of a player, the actions
 * a player may play, and how a player joins and leaves a round. The empire family's Game implements it.
 */
interface ComputerHost
{
    /** The strategy for a personality and difficulty: the ruleset's own class when it names one, else the family's built-in one. */
    public function computerStrategy(string $personality, string $difficulty): ComputerStrategy;

    /** The personalities the family's strategy knows, with the weight each has when the admin sets no mix. @return array<string,float> */
    public function computerPersonalities(): array;

    /** The player's state as the strategy reads it (for the empire family, what GET /api/v1/me gives). @return array<string,mixed> */
    public function computerView(int $userId): array;

    /** How many turns the player has to spend in this view. @param array<string,mixed> $view */
    public function computerTurns(array $view): int;

    /** The other players the player may act on now, as the family lists them. @return list<array<string,mixed>> */
    public function computerTargets(int $userId): array;

    /** The actions a player may play: name => the parameters it reads. @return array<string,list<string>> */
    public function computerActions(): array;

    /**
     * Play one move for the player through the game's action entry point: the same checks, transaction and news as a person's.
     * @param array<string,mixed> $params
     * @throws GameError when the game refuses the move
     */
    public function computerPlay(int $userId, string $action, array $params): mixed;

    /** The player is in play in the running round (has an empire, a character...). */
    public function computerInPlay(int $userId): bool;

    /** The player has a place in the running round, in play or fallen. */
    public function computerInRound(int $userId): bool;

    /**
     * Found the player in the running round; the name of what they founded.
     * @throws GameError no_round, round_closed, join_closed, has_empire, ...
     */
    public function computerFound(int $userId, string $personality): string;

    /**
     * The player leaves the running round (an empire abdicates). False when they had nothing in it.
     * @throws GameError
     */
    public function computerLeave(int $userId): bool;

    /**
     * What the players have in the running round, for the admin's list: the name of what they founded, its status (`active`, or
     * how it fell) and score. A player with nothing in the round has no entry.
     * @param list<int> $userIds
     * @return array<int,array{name:string, status:string, score:?int}>
     */
    public function computerSummary(array $userIds): array;

    /**
     * Extra words for made-up names that the running ruleset adds to the engine's lists: `players` for account names and
     * `empires` for what a player founds.
     * @return array{players:list<string>, empires:list<string>}
     */
    public function computerWords(): array;

    /**
     * The actions a language model may call (the optional LLM driver): name => what it does and the parameters it must give. Only
     * actions the family's own strategy plays belong here; nothing that gives to, writes to or changes another player or an account.
     * @return array<string,array{description:string, required:list<string>}>
     */
    public function computerLlmActions(): array;

    /** The name of the game the model is told it plays (the ruleset's name). */
    public function computerGameName(): string;
}
