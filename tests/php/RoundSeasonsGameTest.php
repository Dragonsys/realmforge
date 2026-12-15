<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * Seasons and tournaments in play (docs/ENGINE_PLAN.md 0.4.0 part 3, batch 4), against a real database, on copies of the
 * `test` ruleset with a round modifier of its own (`rich`: twice the starting gold) and two seasons: `plain` (20 days, a
 * best-net-worth goal) and `cup`, a tournament (10 days, `rich`, first to 100 acres, six hours of sign-up). A new human
 * empire has 60 acres, 1000 gold, 500 food and 10 soldiers. T0 is 2027-01-15 08:00 UTC.
 */
final class RoundSeasonsGameTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const HOUR = 3600;
    private const DAY = 86400;

    private Clock $clock;
    private FixedRandom $dice;
    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
        $this->dice = new FixedRandom();
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The test ruleset with a net worth, a modifier, two seasons, no land as a fall (one new start allowed) and the changes.
     * @param array<string,mixed> $changes
     * @return array<string,mixed>
     */
    private static function config(array $changes = []): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['networth'] = ['resources' => ['gold' => 1]];
        $c['round_modifiers'] = ['rich' => ['name' => 'Rich', 'description' => 'Twice the gold.', 'scale' => ['resources.gold.start' => 2]]];
        $c['seasons'] = [
            'plain' => ['name' => 'Plain season', 'description' => 'Twenty quiet days.', 'days' => 20, 'goal' => ['key' => 'best_networth']],
            'cup' => ['name' => 'The cup', 'description' => 'A short tournament.', 'days' => 10, 'modifiers' => ['rich'],
                'goal' => ['key' => 'first_land', 'target' => 100], 'tournament' => true, 'signup_hours' => 6],
        ];
        $c['defeat'] = ['when' => [['measure' => 'land', 'at_most' => 0, 'state' => 'dead', 'reason' => 'no_land']],
            'restart' => ['allowed' => true, 'max' => 1, 'cooldown_hours' => 0, 'keeps' => [], 'protection' => true]];
        return array_replace($c, $changes);
    }

    /** @return array<string,mixed> the config as a ContinuousWithActions game with 12 hours of protection */
    private static function flow(): array
    {
        return self::config(['key' => 'flow', 'turn_model' => 'ContinuousWithActions', 'pace' => ['tick_minutes' => 10, 'turn_minutes' => 60,
            'action_turns_per_day' => 24, 'max_action_turns' => 10, 'start_action_turns' => 5, 'protection_hours' => 12]]);
    }

    /** @param ConfigRuleset|array<string,mixed> $ruleset @param array<string,mixed> $settings the server's rounds section */
    private function build(ConfigRuleset|array $ruleset, array $settings = []): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $ruleset = is_array($ruleset) ? new ConfigRuleset($ruleset) : $ruleset;
        $this->game = new Game($this->db(), $ruleset, ['rounds' => $settings + (static::$config['rounds'] ?? [])] + static::$config, $this->clock, $this->dice);
    }

    /** Build the game and start the tournament (or another season) in it. @param ConfigRuleset|array<string,mixed> $ruleset */
    private function tournament(ConfigRuleset|array|null $ruleset = null, string $season = 'cup'): void
    {
        $this->build($ruleset ?? self::config());
        $this->round = $this->game->rounds->start('Cup round', null, [], null, $season);
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        $e = $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function grow(Empire $e, int $acres): void
    {
        $this->game->empires->change($e->id, static function (Empire $x) use ($acres): void {
            $x->state = $x->state->with(['land' => ['plains' => ($x->state->land['plains'] ?? 0) + $acres] + $x->state->land]);
        });
    }

    private function refusal(string $key, callable $fn): GameError
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
        return $e;
    }

    private function row(): array
    {
        return $this->db()->fetchOne('SELECT * FROM rounds WHERE round_id = :id', ['id' => $this->round]) ?? [];
    }

    // ------------------------------------------------------------------ choosing a season

    public function testASeasonFillsTheRoundsChoicesAndLabelsIt(): void
    {
        $this->build(self::config());
        $this->assertSame(['plain', 'cup'], array_column($this->game->roundSeasons(), 'key'));
        $this->assertSame(['Plain season', 'Twenty quiet days.', 20, [], 'Best net worth', false],
            array_values(array_intersect_key($this->game->roundSeasons()[0], array_flip(['name', 'description', 'days', 'modifiers', 'goal', 'tournament']))));
        $cup = $this->game->roundSeasons()[1];
        $this->assertSame([10, ['Rich'], 'First to the land (100)', true, 6], [$cup['days'], $cup['modifiers'], $cup['goal'], $cup['tournament'], $cup['signup_hours']]);

        // the season's own length, modifiers and goal replace what the admin gave; an empty name takes the season's
        $this->round = $this->game->rounds->start('', 3, ['peaceful'], ['key' => 'first_land', 'target' => 5], 'plain');
        $row = $this->row();
        $this->assertSame(['Plain season', self::T0, self::T0 + 20 * self::DAY], [$row['name'], (int)$row['starts_at'], (int)$row['ends_at']]);
        $this->assertSame('{"goal":{"key":"best_networth","measure":"networth","kind":"best","target":null},'
            . '"season":{"key":"plain","name":"Plain season","tournament":false,"signup_hours":0}}', $row['settings']);
        $this->assertSame([], $this->game->rounds->modifiers($this->round));
        $this->assertSame(['plain', 'Plain season', 'Twenty quiet days.', false], array_values($this->game->roundSeasonOf($this->round) ?? []) === [] ? [] :
            [$this->game->roundSeasonOf($this->round)['key'], $this->game->roundSeasonOf($this->round)['name'],
                $this->game->roundSeasonOf($this->round)['description'], $this->game->roundSeasonOf($this->round)['tournament']]);
        $this->assertFalse($this->game->rounds->tournament($this->round));
        $this->assertFalse($this->game->rounds->signingUp($this->game->rounds->current() ?? []) , 'not a tournament');

        // a name the admin typed stays the round's name
        $this->game->rounds->end($this->round);
        $this->round = $this->game->rounds->start('Spring', null, [], null, 'cup');
        $this->assertSame('Spring', $this->row()['name']);
        $this->assertSame(['rich'], $this->game->rounds->modifiers($this->round));
        $this->assertSame(100, $this->game->rounds->goal($this->round)['target']);
    }

    public function testASeasonThatDoesNotWorkIsRefusedBeforeTheRoundBegins(): void
    {
        $this->build(self::config());
        $this->refusal('bad_round_season', fn() => $this->game->rounds->start('Round', 30, [], null, 'nope'));
        // a ruleset class that needs attacks refuses a season whose modifier removes them (#153, for seasons)
        $strict = new class (self::config(['seasons' => ['calm' => ['name' => 'Calm', 'days' => 7, 'modifiers' => ['peaceful']],
            'busy' => ['name' => 'Busy', 'days' => 7, 'modifiers' => ['fast']]]])) extends ConfigRuleset {
            public function __construct(array $config)
            {
                if (empty($config['attack_types'])) {
                    throw new \InvalidArgumentException('this game needs its attack types');
                }
                parent::__construct($config);
            }
        };
        $this->build($strict);
        $this->assertSame(['busy'], array_column($this->game->roundSeasons(), 'key'), 'only the seasons the class accepts are offered');
        $e = $this->refusal('bad_round_modifiers', fn() => $this->game->rounds->start('Round', 30, [], null, 'calm'));
        $this->assertContains('this game needs its attack types', (string)$e->params['detail']);
        $this->assertNull($this->db()->fetchValue('SELECT round_id FROM rounds'), 'no round was made');
        $this->assertTrue($this->game->rounds->start('Round', 30, [], null, 'busy') > 0);
    }

    // ------------------------------------------------------------------ the sign-up window

    public function testATournamentIsCreatedWithItsStartInTheFuture(): void
    {
        $this->tournament();
        $row = $this->row();
        $start = self::T0 + 6 * self::HOUR;
        $this->assertSame([$start, $start + 10 * self::DAY, 'active'], [(int)$row['starts_at'], (int)$row['ends_at'], $row['status']]);
        $round = $this->game->rounds->current();
        $this->assertTrue($round !== null);
        $this->assertFalse($this->game->rounds->isOpen($round), 'not open for play');
        $this->assertTrue($this->game->rounds->signingUp($round));
        $this->assertTrue($this->game->rounds->pending($round));
        $this->assertSame(['key' => 'cup', 'name' => 'The cup', 'tournament' => true, 'signup_hours' => 6], $this->game->rounds->season($this->round));
        $this->assertSame(['rich'], $this->game->rounds->modifiers($this->round));
        // the markets are set up for the start
        $this->assertSame($start, (int)$this->db()->fetchValue('SELECT updated_at FROM land_market WHERE round_id = :r', ['r' => $this->round]));
        $this->assertSame(0, $this->game->rounds->endDue(), 'a round that has not started is not over');
        $this->clock->set($start);
        $round = $this->game->rounds->current() ?? throw new \LogicException('gone');
        $this->assertTrue($this->game->rounds->isOpen($round));
        $this->assertFalse($this->game->rounds->signingUp($round));
    }

    public function testEmpiresAreFoundedInTheWindowAndNothingRunsForThemUntilTheStart(): void
    {
        $this->tournament();
        $start = self::T0 + 6 * self::HOUR;
        $a = $this->newEmpire('alice');
        $this->clock->advance(2 * self::HOUR);
        $b = $this->newEmpire('bob');
        $this->assertSame([$start, $start], [$a->createdAt, $b->createdAt], 'their clocks start with the round');
        $this->assertSame([50, 50], [$a->turns, $b->turns]);
        $this->assertSame(['Aliceria', 'Bobria'], array_column($this->game->rankings($this->round, 10), 'name'), 'they show in the rankings');
        // an empire is as the round gives it: equal start, the modifier included (rich is applied by the family; here the plain ruleset)
        $this->assertSame([$a->state->resources, $a->state->land], [$b->state->resources, $b->state->land]);

        // nothing ticks before the start, however long the window is
        $this->clock->set($start - 1);
        $this->assertSame(0, $this->game->turns->accrue(3));
        $this->assertSame(0, $this->game->turns->dailyBonus());
        $this->assertSame(0, $this->game->daily(), 'the daily run leaves a round that has not started alone');
        $stock = (int)$this->db()->fetchValue('SELECT stock FROM land_market WHERE round_id = :r', ['r' => $this->round]);
        $this->assertSame(0, $this->game->land->refill(24, $this->clock->now()), 'the land market does not refill');
        $this->assertSame($stock, (int)$this->db()->fetchValue('SELECT stock FROM land_market WHERE round_id = :r', ['r' => $this->round]));
        $this->assertSame(0, $this->game->market->refill(24, $this->clock->now()), 'neither does the world market');
        $this->assertSame([50, 50], [$this->reload($a)->turns, $this->reload($b)->turns]);
        // players cannot act yet: the round is not open
        $this->assertFalse($this->game->rounds->isOpen($this->game->rounds->current() ?? []));

        // the start: it runs as it does for any round
        $this->clock->set($start + 1);
        $this->assertSame(2, $this->game->turns->accrue(3));
        $this->assertSame(53, $this->reload($a)->turns);
        $this->assertSame(2, $this->game->land->refill(24, $this->clock->now()) + 1, 'the land market refills from the start');
    }

    public function testAContinuousRoundsClocksAndProtectionStartWithTheRound(): void
    {
        $this->tournament(self::flow());
        $start = self::T0 + 6 * self::HOUR;
        $a = $this->newEmpire('alice');
        $this->assertSame([$start, $start], [$a->createdAt, $a->tickedAt]);
        $this->assertSame(18 * self::HOUR, $this->game->protection->remaining($a), 'six hours of sign-up, then all 12 of protection');
        $this->clock->set($start - 60);
        $this->assertSame(0, $this->game->turns->economy(), 'no tick before the start');
        $this->assertSame(12 * self::HOUR + 60, $this->game->protection->remaining($this->reload($a)), 'the whole protection is still ahead');
        $this->clock->set($start + 20 * 60);
        $this->assertSame(1, $this->game->turns->economy(), 'ticks from the start');
        $this->assertSame($start + 20 * 60, $this->reload($a)->tickedAt, 'two ticks have passed');
        $this->assertSame(12 * self::HOUR - 20 * 60, $this->game->protection->remaining($this->reload($a)));
    }

    public function testACalendarRoundsDayCountStartsWithTheRound(): void
    {
        $days = self::config(['key' => 'days', 'turn_model' => 'WorldCalendar',
            'pace' => ['day_minutes' => 120, 'actions_per_day' => 1, 'queue_days' => 3, 'protection_days' => 2]]);
        unset($days['actions'], $days['orders'], $days['autoplay']);
        $days['autoplay'] = [['action' => 'tax']];
        $days['actions'] = ['tax' => ['turns' => 1, 'boost' => ['income' => 2]]];
        $this->tournament($days);
        $a = $this->newEmpire('alice');
        $this->assertSame(-1, $a->worldDay, 'its first day is the round\'s first');
        $this->clock->set(self::T0 + 6 * self::HOUR - 1);
        $this->assertSame(0, $this->game->calendar->advance(), 'no day passes before the start');
        $this->assertSame(-1, $this->reload($a)->worldDay);
    }

    // ------------------------------------------------------------------ after the start

    public function testNobodyJoinsAfterTheStart(): void
    {
        $this->tournament();
        $a = $this->newEmpire('alice');
        $this->clock->set(self::T0 + 6 * self::HOUR - 1);
        $this->newEmpire('bob');                   // the last second of the window
        $this->clock->set(self::T0 + 6 * self::HOUR);
        $user = $this->game->players->register('carol', 'carol@example.test', 'password-123');
        $e = $this->refusal('join_closed', fn() => $this->game->empires->create($this->round, $user, 'Carolria', ['race' => 'human']));
        $this->assertSame(['why' => 'started', 'n' => 0], $e->params);
        $this->assertSame('New empires can no longer join this round: the tournament has started.', (new Lang('test'))->t('error.join_closed', $e->params));
        $this->assertSame(['why' => 'started', 'n' => 0], $this->game->roundEnd->joinClosed($this->round));
        $this->assertSame(2, (int)$this->db()->fetchValue('SELECT COUNT(*) FROM empires WHERE round_id = :r', ['r' => $this->round]));
        $this->assertSame('Aliceria', $a->name);
    }

    public function testNobodyStartsAgainInATournament(): void
    {
        $this->tournament();
        $a = $this->newEmpire('alice');
        $this->newEmpire('bob');
        $this->clock->set(self::T0 + 6 * self::HOUR);
        $this->game->empires->change($a->id, static function (Empire $x): void {
            $x->state = $x->state->with(['land' => []]);
        });
        $fallen = $this->reload($a);
        $this->assertFalse($fallen->inPlay());
        $info = $this->game->defeat->restartInfo($fallen);
        $this->assertSame([false, 'restart_off'], [$info['allowed'], $info['reason']]);
        $this->refusal('restart_off', fn() => $this->game->defeat->restart($a->id, ['race' => 'human']));
        $this->assertFalse($this->game->roundEnd->restartAllowed($this->round));

        // the same game in an ordinary season may start again once
        $this->game->rounds->end($this->round);
        $this->round = $this->game->rounds->start('Plain', null, [], null, 'plain');
        $c = $this->newEmpire('carol');
        $this->game->empires->change($c->id, static function (Empire $x): void {
            $x->state = $x->state->with(['land' => []]);
        });
        $this->assertTrue($this->game->defeat->restartInfo($this->reload($c))['allowed']);
        $this->assertTrue($this->game->defeat->restart($c->id, ['race' => 'human'])->inPlay());
    }

    public function testEveryoneStartsEqualWhateverTheRulesetDoesForLateJoiners(): void
    {
        // a ruleset whose late start halves the gold, whenever it is asked
        $stingy = new class (self::config()) extends ConfigRuleset {
            public function lateStart(EmpireState $state, int $day): EmpireState
            {
                return $state->with(['resources' => ['gold' => intdiv($state->resources['gold'] ?? 0, 2)] + $state->resources]);
            }
        };
        $this->build($stingy);
        $this->round = $this->game->rounds->start('Open round', 30);
        $this->assertSame(500, $this->newEmpire('alice')->state->resources['gold'], 'an ordinary round asks for the late start');
        $this->game->rounds->end($this->round);
        $this->round = $this->game->rounds->start('', null, [], null, 'cup');
        $this->assertSame(1000, $this->newEmpire('bob')->state->resources['gold'], 'a tournament never does');
        $this->clock->advance(self::HOUR);
        $this->assertSame(1000, $this->newEmpire('carol')->state->resources['gold']);
    }

    public function testTheGoalOfATournamentEndsItAndNamesTheWinner(): void
    {
        $this->tournament();
        $a = $this->newEmpire('alice');
        $b = $this->newEmpire('bob');
        $this->clock->set(self::T0 + 6 * self::HOUR + 600);
        $this->grow($a, 39);
        $this->assertTrue($this->game->rounds->current() !== null);
        $this->grow($b, 40);                       // 100 acres
        $this->assertNull($this->game->rounds->current());
        $past = $this->game->rounds->past()[0];
        $this->assertSame(['goal', self::T0 + 6 * self::HOUR + 600], [$past['end_reason'], $past['ended_at']]);
        $this->assertSame(['Bobria', 'Aliceria'], array_column($this->game->rounds->results($this->round), 'name'));
        $this->assertSame('first_land', $this->game->rounds->hallOfFame($this->round)['winner'][0]['details']['goal']['key']);
    }

    public function testTheEndCountsFromTheStartEvenWithASetEndDay(): void
    {
        $this->tournament(self::config(['round' => ['ends_on_day' => 28, 'min_days' => 10],
            'seasons' => ['cup' => ['name' => 'The cup', 'tournament' => true, 'signup_hours' => 48]]]));
        $start = self::T0 + 48 * self::HOUR;
        $expect = gmmktime(0, 0, 0, 1, 29, 2027);   // the end of day 28, January: at least 10 days after the start
        $this->assertSame([$start, $expect], [(int)$this->row()['starts_at'], (int)$this->row()['ends_at']]);
        $this->assertTrue($expect - $start >= 10 * self::DAY);
    }

    // ------------------------------------------------------------------ rounds that start on their own

    public function testRoundsThatStartOnTheirOwnTakeTheirSeasonAndGoalFromTheSettings(): void
    {
        $settings = ['auto_start' => true, 'pause_hours' => 0, 'name' => 'Auto {n}', 'days' => 9, 'modifiers' => 'rich', 'season' => 'cup'];
        $this->build(self::config(), $settings);
        $this->round = $this->game->rounds->start('First', 5);
        $this->game->rounds->end($this->round);
        $this->clock->advance(60);
        $id = $this->game->rounds->startDue();
        $this->assertTrue($id !== null);
        $this->round = (int)$id;
        $this->assertSame('Auto 2', $this->row()['name']);
        $this->assertSame([true, 'cup', self::T0 + 60 + 6 * self::HOUR + 10 * self::DAY], [$this->game->rounds->tournament($this->round),
            $this->game->rounds->season($this->round)['key'], (int)$this->row()['ends_at']], 'the season replaces rounds.days');

        // a goal alone
        $this->build(self::config(), ['goal' => 'first_land:150'] + $settings);
        $this->build(self::config(), ['auto_start' => true, 'pause_hours' => 0, 'goal' => 'first_land:150', 'days' => 9]);
        $this->round = $this->game->rounds->start('First', 5);
        $this->game->rounds->end($this->round);
        $this->clock->advance(60);
        $this->round = (int)$this->game->rounds->startDue();
        $this->assertSame(['key' => 'first_land', 'measure' => 'land', 'kind' => 'first_to', 'target' => 150], $this->game->rounds->goal($this->round));
        $this->assertNull($this->game->rounds->season($this->round));

        // a choice the ruleset refuses stops the round from starting
        $this->build(self::config(), ['auto_start' => true, 'pause_hours' => 0, 'season' => 'gone']);
        $this->round = $this->game->rounds->start('First', 5);
        $this->game->rounds->end($this->round);
        $this->clock->advance(60);
        $this->refusal('bad_round_season', fn() => $this->game->rounds->startDue());
        $this->assertNull($this->game->rounds->current());
    }

    // ------------------------------------------------------------------ the checks the admin's settings make

    public function testTheGameChecksAGoalAndASeasonWithoutStartingARound(): void
    {
        $this->build(self::config());
        $this->assertSame(['key' => 'first_land', 'measure' => 'land', 'kind' => 'first_to', 'target' => 12], $this->game->rounds->checkGoal('first_land', '12'));
        $this->refusal('bad_round_goal', fn() => $this->game->rounds->checkGoal('first_land', null));
        $this->assertSame('cup', $this->game->rounds->checkSeason('cup')['key']);
        $this->refusal('bad_round_season', fn() => $this->game->rounds->checkSeason('nope'));
        $this->assertNull($this->db()->fetchValue('SELECT round_id FROM rounds'));
        $this->assertSame(['key' => 'first_land', 'target' => '5000'], \RealmForge\Core\RoundService::parseGoal(' first_land : 5000 '));
        $this->assertSame(['key' => 'best_networth', 'target' => null], \RealmForge\Core\RoundService::parseGoal('best_networth'));
        $this->assertNull(\RealmForge\Core\RoundService::parseGoal('  '));
        $this->assertNull(\RealmForge\Core\RoundService::parseGoal(null));
    }
}
