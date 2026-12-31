<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\ApiParams;
use RealmForge\Core\GameError;

/**
 * The Saga family's side of the JSON API (docs/API.md): what GET /api/v1/me shows, the lists (`character`, `place`, `inventory`, `fight`,
 * `fights` and `fights/{id}`) and the actions a player can take (`create_character`, `spend_points`, `move`, the shop and bank counters,
 * the gear, and fights), each one service call and so one transaction. Every read here is of the caller's own character: it is found from
 * the caller's account, never from a parameter, so no call can ask for another player's.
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
        $g = $this->game;
        return [
            'character' => fn(int $userId, array $query): array => ['character' => $g->mine($userId)],
            'place' => fn(int $userId, array $query): array => $g->scene($userId),
            'inventory' => fn(int $userId, array $query): array => $g->inventory->things($g->characterOf($userId)->id),
            'fight' => fn(int $userId, array $query): array => ['fight' => $g->fightStore->open($g->characterOf($userId)->id)],
            'fights' => fn(int $userId, array $query): array => ['fights' => $g->fighting->recent($g->characterOf($userId)->id, 50)],
            'fights/{id}' => function (int $userId, array $query, string ...$path) use ($g): array {
                if (preg_match('/^\d{1,9}$/', $path[0] ?? '') !== 1) {
                    throw new GameError('no_such_fight');
                }
                return ['fight' => $g->fighting->show($g->characterOf($userId)->id, (int)$path[0])];
            },
        ];
    }

    /** @return array<string,array{params:list<string>, run:callable(int,array<string,mixed>):mixed}> */
    public function actions(): array
    {
        $g = $this->game;
        // the answer of a service call, with the character as it is after it
        $with = static fn(int $u, array $result): array => $result + ['character' => $g->mine($u)];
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
            'buy' => ['params' => ['item', 'quantity'], 'run' => fn(int $u, array $p): array => $with($u,
                $g->economy->buy($g->characterOf($u)->id, ApiParams::text($p, 'item'), self::quantity($p)))],
            'sell' => ['params' => ['item', 'quantity'], 'run' => fn(int $u, array $p): array => $with($u,
                $g->economy->sell($g->characterOf($u)->id, ApiParams::text($p, 'item'), self::quantity($p)))],
            'deposit' => ['params' => ['amount'], 'run' => fn(int $u, array $p): array => $with($u, $g->economy->deposit($g->characterOf($u)->id, ApiParams::int($p, 'amount')))],
            'withdraw' => ['params' => ['amount'], 'run' => fn(int $u, array $p): array => $with($u, $g->economy->withdraw($g->characterOf($u)->id, ApiParams::int($p, 'amount')))],
            'equip' => ['params' => ['item'], 'run' => fn(int $u, array $p): array => $with($u, $g->inventory->equip($g->characterOf($u)->id, ApiParams::text($p, 'item')))],
            'unequip' => ['params' => ['slot'], 'run' => fn(int $u, array $p): array => $with($u, $g->inventory->unequip($g->characterOf($u)->id, ApiParams::text($p, 'slot')))],
            'use_item' => ['params' => ['item'], 'run' => fn(int $u, array $p): array => $with($u, $g->inventory->use($g->characterOf($u)->id, ApiParams::text($p, 'item')))],
            'fight' => ['params' => ['monster'], 'run' => fn(int $u, array $p): array => $with($u,
                ['fight' => $g->fighting->start($g->characterOf($u)->id, ApiParams::optional($p, 'monster'))])],
            'attack' => ['params' => [], 'run' => fn(int $u, array $p): array => $with($u, $g->fighting->act($g->characterOf($u)->id, CombatAction::ATTACK))],
            'flee' => ['params' => [], 'run' => fn(int $u, array $p): array => $with($u, $g->fighting->act($g->characterOf($u)->id, FightRound::FLEE))],
            'pvp' => ['params' => ['target'], 'run' => fn(int $u, array $p): array => $with($u,
                ['fight' => $g->duels->challenge($g->characterOf($u)->id, ApiParams::int($p, 'target'))])],
        ];
    }

    /** How many a call asks for: one when it says nothing. @param array<string,mixed> $p */
    private static function quantity(array $p): int
    {
        return array_key_exists('quantity', $p) ? ApiParams::int($p, 'quantity') : 1;
    }
}
