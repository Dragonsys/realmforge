<?php

declare(strict_types=1);

namespace RealmForge\Traders;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\MapStore;
use RealmForge\Core\Messages;
use RealmForge\Core\NewsService;
use RealmForge\Core\PlayerSettings;
use RealmForge\Traders\Rulesets\TradersRulesetInterface;

/**
 * Signing up for a round and what goes with a ship's turns (docs/TRADERS_PLAN.md, phase 2 part 2): a player's one ship is made in sector 1
 * with the turns the ruleset starts it with, and the player may ask for a reminder in their inbox when the ship's turns are full.
 *
 * Signing up is one transaction that takes the round's row first, so the one-ship rule and the names are checked against the ships there
 * really are. What a player sees of it goes to the news: a new ship is a public line, worded from `news.traders_joined`.
 */
final class ShipService
{
    /** A ship's name: the rule of the Saga family's characters and the Orders family's sides, 3 to 32 letters, digits, spaces, dots, dashes or apostrophes. */
    public const NAME_PATTERN = "/^[\\p{L}\\p{N}][\\p{L}\\p{N} .'\\-]{1,30}[\\p{L}\\p{N}.]$/u";

    /** The player setting that switches the inbox reminder for full turns on. */
    public const REMINDER = 'traders.turns_reminder';

    public function __construct(
        private Database $db,
        private Clock $clock,
        private TradersRulesetInterface $ruleset,
        private ShipStore $ships,
        private ExploredStore $explored,
        private SectorMap $sectors,
        private NewsService $news,
        private PlayerSettings $settings,
        private Messages $messages,
        private Lang $lang,
        private Turns $turns,
    ) {}

    /**
     * Make the player's ship in the round: in sector 1, with the turns a new ship starts with, and having explored the sector it stands in.
     * @return array{ship_id:int, name:string, sector:int}
     * @throws GameError no_round, ship_signup_closed, no_universe_yet, has_ship, bad_ship_name, ship_name_taken
     */
    public function create(int $roundId, int $userId, string $name): array
    {
        $name = trim($name);
        return $this->db->transaction(function () use ($roundId, $userId, $name): array {
            // the round's row serialises sign-ups, so the name and the one-ship rule are checked against the ships there really are
            $now = $this->clock->now();
            $open = $this->ships->roundOpen($roundId, $now, true);
            if ($open === null) {
                throw new GameError('no_round');
            }
            if (!$open) {
                throw new GameError('ship_signup_closed');
            }
            // and the round's map row, the one the admin's regenerate takes, so a universe is never made again under a ship being made
            // (regenerate takes the map only, so round then map cannot deadlock)
            (new MapStore($this->db))->lock($roundId);
            if (!$this->sectors->exists($roundId, 1)) {
                throw new GameError('no_universe_yet');
            }
            if ($this->ships->forPlayer($roundId, $userId) !== null) {
                throw new GameError('has_ship');
            }
            if (preg_match(self::NAME_PATTERN, $name) !== 1 || str_contains($name, '  ')) {
                throw new GameError('bad_ship_name');
            }
            if ($this->ships->nameTaken($roundId, $name)) {
                throw new GameError('ship_name_taken');
            }
            $start = $this->ruleset->ship();
            // the ship has explored the sector it stands in, which is its first point
            $id = $this->ships->insert($roundId, $userId, $name, 1, min($start['start_turns'], $this->turns->cap()),
                Turns::hundredths($start['turn_multiplier']), 1, $now);
            $this->explored->mark($id, [1], true, $now);
            $this->sectors->stand($roundId, $id, 1, $now);
            $this->sectors->see($roundId, $id, [1], $now);
            $this->news->post($roundId, $id, 'traders_joined', ['name' => $name], true, $name);
            return ['ship_id' => $id, 'name' => $name, 'sector' => 1];
        });
    }

    public function reminderOn(int $userId): bool
    {
        return (bool)$this->settings->get($userId, self::REMINDER, false);
    }

    public function setReminder(int $userId, bool $on): void
    {
        $this->settings->set($userId, self::REMINDER, $on);
    }

    /**
     * Tell the captains who asked for it that their ship's turns are full, once each time it fills. Runs inside the scheduler's transaction.
     * @return int reminders sent
     */
    public function remind(): int
    {
        $now = $this->clock->now();
        $sent = 0;
        foreach ($this->ships->toRemind($this->ruleset->key(), self::REMINDER) as $candidate) {
            // the list was read without a lock, so each ship is taken again with its row held: an action that spent turns in between
            // has moved it off the cap, and then it is neither marked nor told
            $sent += $this->db->transaction(function () use ($candidate, $now): int {
                $ship = $this->ships->find($candidate->id, true);
                if ($ship === null || $ship->warned) {
                    return 0;
                }
                $held = $this->turns->accrue($ship->turns, $ship->turnsAt, $ship->actedAt, $now);
                if ($held['turns'] < $this->turns->cap() || !$this->ships->markWarned($ship->id)) {
                    return 0;
                }
                $this->messages->notify($ship->userId, $this->lang->t('turns.full', ['max' => $this->turns->cap()]));
                return 1;
            });
        }
        return $sent;
    }
}
