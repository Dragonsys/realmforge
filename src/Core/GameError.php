<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * A refusal the player should read: not enough gold, no turns left, a name already taken. It carries a language key
 * (error.<key>) and its parameters rather than English, so each game words it in its own voice. Throwing it inside a
 * transaction rolls the whole action back.
 */
final class GameError extends \RuntimeException
{
    /** @param array<string,int|float|string|array<int|string,mixed>> $params lists and maps are worded by Lang */
    public function __construct(public readonly string $key, public readonly array $params = [])
    {
        parent::__construct($key . ($params === [] ? '' : ' ' . json_encode($params)));
    }
}
