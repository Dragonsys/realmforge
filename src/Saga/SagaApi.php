<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\ApiParams;
use RealmForge\Core\GameError;

/**
 * The Saga family's side of the JSON API (docs/API.md): what GET /api/v1/me shows, the lists (`character` and `place`) and the actions a
 * player can take (`create_character`, `spend_points` and `move`), each one service call and so one transaction. Every read here is of the
 * caller's own character: it is found from the caller's account, never from a parameter, so no call can ask for another player's.
 */
final class SagaApi
{
    public function __construct(private Game $game) {}

    /** @return array<string,mixed> `round`, whether it is `open`, and the caller's `character` (null before it is made) */
    public function state(int $userId): array
    {
        return $this->game->overview($userId);
    }

    /** @return array<string,callable(int,array<string,mixed>,string...):array<string,mixed>> */
    public function lists(): array
    {
        return [
            'character' => fn(int $userId, array $query): array => ['character' => $this->game->mine($userId)],
            'place' => fn(int $userId, array $query): array => ['here' => $this->game->mine($userId)['here']],
        ];
    }

    /** @return array<string,array{params:list<string>, run:callable(int,array<string,mixed>):mixed}> */
    public function actions(): array
    {
        $g = $this->game;
        return [
            'create_character' => ['params' => ['name', 'choices'], 'run' => function (int $u, array $p) use ($g): array {
                $round = $g->rounds->current() ?? throw new GameError('no_round');
                return $g->characters->create($round['round_id'], $u, ApiParams::text($p, 'name'), ApiParams::map($p, 'choices'));
            }],
            'spend_points' => ['params' => ['points'], 'run' => function (int $u, array $p) use ($g): array {
                $c = $g->characterOf($u);
                $g->characters->spend($c->id, ApiParams::map($p, 'points'));
                return ['character' => $g->mine($u)];
            }],
            'move' => ['params' => ['to'], 'run' => function (int $u, array $p) use ($g): array {
                return $g->places->move($g->characterOf($u)->id, ApiParams::text($p, 'to')) + ['here' => $g->mine($u)['here']];
            }],
        ];
    }
}
