<?php

declare(strict_types=1);

namespace RealmForge\Traders;

use RealmForge\Core\ApiParams;
use RealmForge\Core\GameError;

/**
 * The Traders family's side of the JSON API (docs/API.md): what GET /api/v1/me shows, the lists (`ship`, `plot` and `explored`) and the
 * actions a player can take (`create_ship`, `move`, `free_flight`, `autopilot`, `local_scan`, `long_range_scan` and `turns_reminder`), each
 * one service call and so one transaction, with the refusals the pages give because the pages run these same actions. Every read here is of
 * the caller's own ship: it is found from the caller's account, never from a parameter, so no call can ask for another player's.
 */
final class TradersApi
{
    public function __construct(private Game $game) {}

    /**
     * @return array<string,mixed> the `universe` of the running round (null with none), the `round`, whether it is `open`, the galactic date
     *     (`gsd`) and the caller's `ship` (null before it is made)
     */
    public function state(int $userId): array
    {
        $round = $this->game->rounds->current();
        return ['universe' => $round === null ? null : $this->game->universe->summary($round['round_id'])] + $this->game->overview($userId);
    }

    /** @return array<string,callable(int,array<string,mixed>,string...):array<string,mixed>> */
    public function lists(): array
    {
        $g = $this->game;
        return [
            'ship' => fn(int $userId, array $query): array => ['ship' => $g->mine($userId)],
            'plot' => fn(int $userId, array $query): array => $g->travel->plot($g->shipOf($userId)->id, ApiParams::int($query, 'to')),
            'explored' => fn(int $userId, array $query): array => ['explored' => $g->explored->all($g->shipOf($userId)->id)],
        ];
    }

    /** @return array<string,array{params:list<string>, run:callable(int,array<string,mixed>):mixed}> */
    public function actions(): array
    {
        $g = $this->game;
        // the answer of a call, with the ship as it is after it
        $with = static fn(int $u, array $result): array => $result + ['ship' => $g->mine($u)];
        return [
            'create_ship' => ['params' => ['name'], 'run' => function (int $u, array $p) use ($g): array {
                $round = $g->rounds->current() ?? throw new GameError('no_round');
                return $g->ships->create($round['round_id'], $u, ApiParams::text($p, 'name'));
            }],
            'move' => ['params' => ['to'], 'run' => fn(int $u, array $p): array => $with($u, $g->travel->jump($g->shipOf($u)->id, ApiParams::int($p, 'to')))],
            'free_flight' => ['params' => ['to'], 'run' => fn(int $u, array $p): array => $with($u, $g->travel->fly($g->shipOf($u)->id, ApiParams::int($p, 'to')))],
            'autopilot' => ['params' => ['to'], 'run' => fn(int $u, array $p): array => $with($u, $g->travel->autopilot($g->shipOf($u)->id, ApiParams::int($p, 'to')))],
            'local_scan' => ['params' => [], 'run' => fn(int $u, array $p): array => $with($u, $g->scans->local($g->shipOf($u)->id))],
            'long_range_scan' => ['params' => [], 'run' => fn(int $u, array $p): array => $with($u, $g->scans->long($g->shipOf($u)->id))],
            'turns_reminder' => ['params' => ['on'], 'run' => function (int $u, array $p) use ($g): array {
                $g->shipOf($u);
                $g->ships->setReminder($u, ApiParams::int($p, 'on') === 1);
                return ['ship' => $g->mine($u)];
            }],
        ];
    }
}
