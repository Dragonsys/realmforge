<?php

declare(strict_types=1);

namespace RealmForge\Orders;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\NewsService;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;

/**
 * Joining a round (docs/ORDERS_PLAN.md#api, the `join` action): a player becomes a side, takes a seat when the ruleset has seats,
 * and the ruleset's `startSide()` says which units the side begins with and where they stand. The side is scored as it joins, so the rankings never show it at 0 for want of a settled turn. All of it happens in one transaction,
 * so a side is never left without its units.
 */
final class SideService
{
    /** The same rule as an empire's name: 3 to 32 letters, digits, spaces, dots, dashes or apostrophes. */
    public const NAME_PATTERN = "/^[\\p{L}\\p{N}][\\p{L}\\p{N} .'\\-]{1,30}[\\p{L}\\p{N}.]$/u";

    public function __construct(
        private Database $db,
        private Clock $clock,
        private OrdersRulesetInterface $ruleset,
        private SideStore $sides,
        private UnitService $units,
        private NewsService $news,
        private Lang $lang,
        private SideScorer $scorer,
    ) {}

    /**
     * Make the player's side in the round, with the units the ruleset starts it with.
     * @param ?string $seat the seat to take (a ruleset with seats needs one), null for a ruleset whose sides are spawned
     * @param ?string $name what the side is called; a seat has its own name when none is given
     * @param array<string,mixed> $choices what the player chose, for the ruleset's startSide()
     * @return array{side_id:int, name:string, seat:?string, units:list<int>}
     * @throws GameError already_joined, join_closed, no_such_seat, seat_taken, bad_side_name, side_name_taken, map_full
     */
    public function join(int $roundId, int $userId, ?string $seat, ?string $name, array $choices = []): array
    {
        $sides = $this->ruleset->sides();
        return $this->db->transaction(function () use ($roundId, $userId, $seat, $name, $choices, $sides): array {
            // the round's row serialises joins, so the seat, the name and the limit are checked against the sides there really are
            $round = $this->db->fetchOne('SELECT status, starts_at, ends_at FROM rounds WHERE round_id = :r FOR UPDATE', ['r' => $roundId]);
            if ($round === null) {
                throw new GameError('no_round');
            }
            if ($this->db->fetchValue('SELECT 1 FROM ord_sides WHERE round_id = :r AND user_id = :u', ['r' => $roundId, 'u' => $userId]) !== null) {
                throw new GameError('already_joined');
            }
            $bySeat = $sides['mode'] === 'seats';
            if ($bySeat ? ($seat === null || !isset($sides['seats'][$seat])) : ($seat !== null && $seat !== '')) {
                throw new GameError('no_such_seat', ['seat' => (string)$seat]);
            }
            $seat = $bySeat ? $seat : null;
            $name = trim((string)$name);
            if ($name === '' && $seat !== null) {
                $name = $this->lang->name($seat, 'seat');
            }
            if (preg_match(self::NAME_PATTERN, $name) !== 1 || str_contains($name, '  ')) {
                throw new GameError('bad_side_name');
            }
            $now = $this->clock->now();
            $turn =$this->db->fetchOne("SELECT turn_no FROM ord_turns WHERE round_id = :r AND status = 'open' ORDER BY turn_no DESC LIMIT 1", ['r' => $roundId]);
            if ($round['status'] !== 'active' || (int)$round['starts_at'] > $now || (int)$round['ends_at'] <= $now || $turn === null) {
                throw new GameError('join_closed', ['why' => 'over']);
            }
            if ($seat !== null && in_array($seat, $this->sides->seatsTaken($roundId), true)) {
                throw new GameError('seat_taken', ['seat' => $seat]);
            }
            if ($sides['max'] !== null && $this->sides->countAll($roundId) >= $sides['max']) {
                throw new GameError('join_closed', ['why' => 'full']);
            }
            if ($this->sides->nameTaken($roundId, $name)) {
                throw new GameError('side_name_taken');
            }
            $start = $this->ruleset->startSide(new SideSeat($seat, $name, $userId, $seat === null ? [] : $sides['seats'][$seat]['start']), $choices);
            $sideId = $this->sides->insert($roundId, $userId, $seat, $name, $now);
            $ids = [];
            foreach ($start->units as $unit) {
                $ids[] = $this->units->create($roundId, $sideId, $unit['type'], $unit['place'], (int)$turn['turn_no']);
            }
            $this->scorer->joined($roundId, $sideId); // the rankings show the ruleset's score from the start, not 0 until a turn settles
            $this->news->post($roundId, $sideId, 'orders_joined', ['name' => $name], true, $name);
            return ['side_id' => $sideId, 'name' => $name, 'seat' => $seat, 'units' => $ids];
        });
    }
}
