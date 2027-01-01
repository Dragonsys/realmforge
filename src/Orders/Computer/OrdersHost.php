<?php

declare(strict_types=1);

namespace RealmForge\Orders\Computer;

use RealmForge\Core\ComputerHost;
use RealmForge\Core\ComputerNames;
use RealmForge\Core\ComputerStrategy;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\MapTopology;
use RealmForge\Core\Random;
use RealmForge\Orders\Game;

/**
 * What the computer players service (Core\ComputerPlayers) needs of the Orders family: a player's view of the game, the actions it may
 * take, how a computer joins a round and leaves it, and the one door every move passes through (computerPlay()), which takes back a move
 * that would close the round.
 *
 * The view is exactly what the player's own pages and API show: the open turn, the side with its units and its written orders, the map
 * as that side sees it through the fog (OrdersGame::mapSubject()), the public rankings, and the summary of its newest report. Another
 * side's orders are not in it, because they are not anywhere a player can read, and a unit out of sight is not on the map it gets.
 */
final class OrdersHost implements ComputerHost
{
    /** @var ?array<string,array{params:list<string>, run:callable(int,array<string,mixed>):mixed}> the actions, built once */
    private ?array $runners = null;

    public function __construct(private Game $game, private Lang $lang, private Random $random) {}

    /** The ruleset's own strategy class when `computer.strategy` names one, else the engine's. */
    public function computerStrategy(string $personality, string $difficulty): ComputerStrategy
    {
        $name = $this->game->ruleset->computer()['strategy'];
        if ($name !== null) {
            $class = 'RealmForge\\Rulesets\\' . ucfirst($this->game->ruleset->key()) . '\\' . $name;
            if (class_exists($class) && is_subclass_of($class, ComputerStrategy::class)) {
                return new $class($this->game->ruleset);
            }
            error_log("RealmForge: the {$this->game->ruleset->key()} ruleset's computer strategy $name is not a ComputerStrategy class; the engine's plays");
        }
        return new OrdersStrategy($this->game->ruleset);
    }

    public function computerPersonalities(): array
    {
        return array_fill_keys(OrdersStrategy::personalities(), 1.0);
    }

    /**
     * What the player's side sees: `round`, `turn` (with `orders_open`), `side` (its units with the places each may reach, its orders and the
     * orders it gave as a whole), `map` (the places it may see, each with its terrain, whether it is in sight, the units on it and who holds it; and who
     * is next to whom), `order_places` (the places the ruleset narrows an order of its own to, by order type; a type that is not there may name
     * any place), `rankings` (public) and `last_report` (the counts of its newest report).
     */
    public function computerView(int $userId): array
    {
        $view = $this->game->overview($userId);
        $out = ['round' => $view['round'], 'turn' => $view['turn'], 'side' => $view['side']];
        if ($view['round'] === null || $view['side'] === null) {
            return $out;
        }
        $roundId = (int)$view['round']['round_id'];
        $out['map'] = $this->mapOf($roundId, $userId);
        $out['order_places'] = $view['side']['status'] === 'out' ? [] : $this->game->orderPlaces($roundId, (int)$view['side']['side_id']);
        $out['rankings'] = array_map(static fn(array $r): array => ['rank' => $r['rank'], 'side_id' => $r['side_id'], 'name' => $r['name'],
            'score' => $r['score'], 'units' => $r['columns']['units'] ?? 0], $this->game->sides->rankings($roundId, 50));
        $reports = $this->game->reports->list($roundId, (int)$view['side']['side_id']);
        $out['last_report'] = $reports[0] ?? null;
        return $out;
    }

    /**
     * The map as the side sees it, flattened for a strategy: `places` (key => terrain, x, y, `visible`, `owner` and the `units` on it, each with its
     * `side` id, `mine` and `name`, and its `type` when the name is exactly the one a unit of that type has), `adjacent` and the map's shape.
     * A place's `owner` is the id of the side the ruleset says holds it, or null; holding is public, so it is there for a place out of sight too.
     * @return array<string,mixed>
     */
    private function mapOf(int $roundId, int $userId): array
    {
        $viewer = $this->game->mapSubject($userId);
        $map = $this->game->map->view($roundId, $viewer);
        if ($map === null) {
            return ['places' => [], 'adjacent' => []];
        }
        $kinds = [];
        foreach ($this->game->ruleset->unitTypes() as $type => $_) {
            $kinds[$this->lang->name((string)$type, 'unit')][] = (string)$type;
        }
        $places = [];
        $known = [];
        foreach ($map['places'] as $p) {
            $units = [];
            foreach ($p['occupants'] as $o) {
                if ($o['kind'] !== 'unit') {
                    continue;
                }
                $name = (string)$o['name'];
                $unit = ['side' => $o['owner'] !== null && $o['owner']['kind'] === 'side' ? $o['owner']['ref'] : 0, 'mine' => (bool)$o['mine'], 'name' => $name];
                if (count($kinds[$name] ?? []) === 1) {
                    $unit['type'] = $kinds[$name][0];
                }
                $units[] = $unit;
            }
            $holder = $p['holder'] ?? null;
            $places[(string)$p['key']] = ['terrain' => (string)$p['terrain'], 'x' => (int)$p['x'], 'y' => (int)$p['y'], 'visible' => (bool)$p['visible'], 'units' => $units,
                'owner' => is_array($holder) && $holder['kind'] === 'side' ? $holder['ref'] : null];
            $known[] = ['key' => (string)$p['key'], 'x' => (int)$p['x'], 'y' => (int)$p['y']];
        }
        $adjacent = [];
        foreach (MapTopology::adjacency($map['kind'], $map['neighbours'], $known, $map['links']) as $place => $near) {
            $adjacent[(string)$place] = array_map('strval', array_keys($near));
        }
        return ['kind' => $map['kind'], 'width' => $map['width'], 'height' => $map['height'], 'places' => $places, 'adjacent' => $adjacent];
    }

    /** The side's own values (`ord_sides.state`, which a ruleset's own orders may read): the player's own and nobody else's. */
    public function computerExtra(int $userId): array
    {
        $round = $this->game->rounds->current();
        $side = $round === null ? null : $this->game->sides->forPlayer((int)$round['round_id'], $userId);
        return $round === null || $side === null ? [] : ($this->game->sides->stateOf((int)$round['round_id'], $side['side_id'])['state'] ?? []);
    }

    /** Orders cost no turns, so a session is not limited by any budget but its own caps. */
    public function computerTurns(array $view): int
    {
        return 0;
    }

    /** The other sides as the rankings show them. */
    public function computerTargets(int $userId): array
    {
        $round = $this->game->rounds->current();
        $side = $round === null ? null : $this->game->sides->forPlayer((int)$round['round_id'], $userId);
        if ($round === null || $side === null) {
            return [];
        }
        return array_values(array_filter($this->game->sides->rankings((int)$round['round_id'], 50),
            static fn(array $r): bool => $r['side_id'] !== $side['side_id']));
    }

    public function computerActions(): array
    {
        return array_map(static fn(array $a): array => $a['params'], $this->runners());
    }

    /** @return array<string,array{params:list<string>, run:callable(int,array<string,mixed>):mixed}> */
    private function runners(): array
    {
        return $this->runners ??= $this->game->apiActions();
    }

    /**
     * Play one action as the player: the same checks and the same transaction as a person's call, and a move that would close the round is
     * taken back whole with `computer_ends_round` (docs/CORE_SPEC.md#computer-players). Nothing in an Orders player's own calls closes a
     * round (only the turn settlement does), but the contract holds for any ruleset class that listens to the family's hooks.
     */
    public function computerPlay(int $userId, string $action, array $params): mixed
    {
        $runner = $this->runners()[$action] ?? throw new GameError('unknown', ['item' => $action]);
        return $this->keepingTheRound(static fn(): mixed => ($runner['run'])($userId, $params));
    }

    /**
     * @template T
     * @param callable(): T $play
     * @return T
     * @throws GameError computer_ends_round
     */
    private function keepingTheRound(callable $play): mixed
    {
        $round = $this->game->rounds->current();
        $roundId = $round === null ? null : (int)$round['round_id'];
        if ($roundId === null || $this->game->db->inTransaction() || $this->game->rounds->endReason($roundId) !== null) {
            return $play();
        }
        return $this->game->db->transaction(function () use ($play, $roundId): mixed {
            $out = $play();
            if ($this->game->rounds->endReason($roundId) !== null) {
                throw new GameError('computer_ends_round');
            }
            return $out;
        });
    }

    public function computerInPlay(int $userId): bool
    {
        $side = $this->sideOf($userId);
        return $side !== null && $side['status'] !== 'out';
    }

    public function computerInRound(int $userId): bool
    {
        return $this->sideOf($userId) !== null;
    }

    /** @return ?array{side_id:int, name:string, seat:?string, status:string, score:int} the player's side in the running round */
    private function sideOf(int $userId): ?array
    {
        $round = $this->game->rounds->current();
        return $round === null ? null : $this->game->sides->forPlayer((int)$round['round_id'], $userId);
    }

    /**
     * Join the running round the way a person does, through the `join` action: in a seats ruleset the computer takes a free seat it picks
     * by chance (the seat's own name is its side's name), in a spawned one it gives its side a made-up name. A round that is over or full
     * refuses it as it would a person (`join_closed`), and a seat a person holds is never taken: a seat taken in between is skipped.
     */
    public function computerFound(int $userId, string $personality): string
    {
        $round = $this->game->rounds->current() ?? throw new GameError('no_round');
        $roundId = (int)$round['round_id'];
        $sides = $this->game->ruleset->sides();
        if ($sides['mode'] === 'seats') {
            $free = array_values(array_diff(array_map('strval', array_keys($sides['seats'])), $this->game->sides->seatsTaken($roundId)));
            while ($free !== []) {
                $at = min(count($free) - 1, (int)floor($this->random->between(0.0, count($free) - 0.001)));
                $seat = $free[$at];
                try {
                    $made = $this->computerPlay($userId, 'join', ['seat' => $seat]);
                    return (string)(is_array($made) ? ($made['name'] ?? $seat) : $seat);
                } catch (GameError $e) {
                    if ($e->key !== 'seat_taken') {
                        throw $e;
                    }
                    array_splice($free, $at, 1);
                }
            }
            throw new GameError('join_closed', ['why' => 'full']);
        }
        $names = new ComputerNames($this->random, [], $this->game->ruleset->computer()['names']['sides']);
        for ($try = 0; $try < 10; $try++) {
            $name = $names->empire();
            try {
                $this->computerPlay($userId, 'join', ['name' => $name]);
                return $name;
            } catch (GameError $e) {
                if ($e->key !== 'side_name_taken' && $e->key !== 'bad_side_name') {
                    throw $e;
                }
            }
        }
        throw new GameError('no_name');
    }

    /** The side steps out of play (SideStore::retire()): its units stay and its seat stays taken, as when a side has been silent for good. */
    public function computerLeave(int $userId, bool $keepRound = false): bool
    {
        $round = $this->game->rounds->current();
        $side = $round === null ? null : $this->game->sides->forPlayer((int)$round['round_id'], $userId);
        if ($round === null || $side === null || $side['status'] === 'out') {
            return false;
        }
        $leave = fn(): bool => $this->game->sides->retire((int)$round['round_id'], $side['side_id']);
        return $keepRound ? (bool)$this->keepingTheRound($leave) : $this->game->db->transaction($leave);
    }

    public function computerSummary(array $userIds): array
    {
        $round = $this->game->rounds->current();
        if ($round === null || $userIds === []) {
            return [];
        }
        $out = [];
        foreach ($userIds as $id) {
            $side = $this->game->sides->forPlayer((int)$round['round_id'], $id);
            if ($side !== null) {
                $out[$id] = ['name' => $side['name'], 'status' => $side['status'], 'score' => $side['score']];
            }
        }
        return $out;
    }

    public function computerWords(): array
    {
        $names = $this->game->ruleset->computer()['names'];
        return ['players' => $names['players'], 'empires' => $names['sides']];
    }

    public function computerLlmActions(): array
    {
        return OrdersStrategy::LLM_ACTIONS;
    }

    public function computerGameName(): string
    {
        return $this->game->ruleset->name();
    }
}
