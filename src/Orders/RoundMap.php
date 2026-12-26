<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\Database;
use RealmForge\Core\MapStore;
use RealmForge\Core\MapTopology;

/**
 * What an order is checked against that is the same for everyone: the places of a round's map, their terrain and who is next to
 * whom. A map does not change once it is made, so each round is read once. Nothing here says what stands where; that is what
 * a writer of orders may not learn about a place they cannot see (docs/ORDERS_PLAN.md#orders-are-checked-in-two-steps).
 */
final class RoundMap
{
    private MapStore $store;

    /** @var array<int,array{terrain:array<string,string>, adjacent:array<string,list<string>>}> */
    private array $facts = [];

    public function __construct(Database $db)
    {
        $this->store = new MapStore($db);
    }

    /**
     * The round's places: `terrain` (place key => terrain key) and `adjacent` (place key => the keys next to it, in a fixed order).
     * Both are empty when the round has no map.
     * @return array{terrain:array<string,string>, adjacent:array<string,list<string>>}
     */
    public function of(int $roundId): array
    {
        if (isset($this->facts[$roundId])) {
            return $this->facts[$roundId];
        }
        $info = $this->store->info($roundId);
        if ($info === null) {
            return ['terrain' => [], 'adjacent' => []];
        }
        $places = $this->store->places($roundId);
        $adjacent = [];
        foreach (MapTopology::adjacency($info['kind'], $info['neighbours'], $places, $this->store->links($roundId)) as $key => $next) {
            $adjacent[(string)$key] = array_map('strval', array_keys($next));
            sort($adjacent[(string)$key], SORT_STRING);
        }
        return $this->facts[$roundId] = ['terrain' => array_column($places, 'terrain', 'key'), 'adjacent' => $adjacent];
    }

    /**
     * The places a unit of a type with the given terrain may enter from a place: its neighbours on terrain it may stand on.
     * @param list<string> $terrain the terrain keys the unit type may enter
     * @return list<string>
     */
    public function reachable(int $roundId, string $from, array $terrain): array
    {
        $facts = $this->of($roundId);
        return array_values(array_filter($facts['adjacent'][$from] ?? [],
            static fn(string $key): bool => in_array($facts['terrain'][$key] ?? '', $terrain, true)));
    }
}
