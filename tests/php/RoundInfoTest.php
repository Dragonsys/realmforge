<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Engine\EmpireFamily;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * The rows of the Round settings page (docs/ENGINE_PLAN.md 0.4.0 part 3, batch 2, `Engine\RoundInfo`), against a real
 * database: every section is shown only when the ruleset uses its feature, and the numbers are the ruleset's. Runs on
 * copies of the `test` ruleset, on the made-up `bare` and `clock` rulesets, and on the demo ruleset. T0 is 2027-01-15
 * 08:00 UTC.
 */
final class RoundInfoTest extends DbTestCase
{
    private const T0 = 1_800_000_000;
    private const DAY = 86400;

    private Clock $clock;
    private Game $game;
    private int $round;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The test ruleset with changes: a key set to null is removed.
     * @param array<string,mixed> $changes
     * @return array<string,mixed>
     */
    private static function config(array $changes = []): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        foreach ($changes as $key => $value) {
            if ($value === null) {
                unset($c[$key]);
            } else {
                $c[$key] = $value;
            }
        }
        return $c;
    }

    /** Start a round of $days days on a game of the ruleset. @param ConfigRuleset|array<string,mixed> $ruleset */
    private function play(ConfigRuleset|array $ruleset, int $days = 30): void
    {
        $this->db()->execute('DELETE FROM rounds');
        $this->db()->execute('DELETE FROM users');
        $ruleset = is_array($ruleset) ? new ConfigRuleset($ruleset) : $ruleset;
        $this->game = new Game($this->db(), $ruleset, static::$config, $this->clock, new FixedRandom());
        $this->round = $this->game->rounds->start('Round 1', $days);
    }

    /** @return array<string,array<string,array{label:string, value:string, data:mixed}>> section key => row key => row */
    private function info(): array
    {
        $out = [];
        foreach ($this->game->roundInfo($this->round) as $section) {
            foreach ($section['rows'] as $row) {
                $out[$section['key']][$row['key']] = $row;
            }
        }
        return $out;
    }

    /** @return list<string> */
    private function keys(): array
    {
        return array_column($this->game->roundInfo($this->round), 'key');
    }

    private function newEmpire(string $player): int
    {
        $user = $this->game->players->register($player, "$player@example.test", 'password-123');
        return $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human'])->id;
    }

    // ------------------------------------------------------------------ the sections

    public function testASectionsRowsAreTheRulesetsNumbers(): void
    {
        $this->play(self::config());
        $info = $this->info();
        $this->assertSame(['round', 'pace', 'limits', 'features'], $this->keys(), 'no join rule, no end rule and no way to fall');
        $this->assertSame(['Round 1', 'Running'], [$info['round']['name']['value'], $info['round']['status']['value']]);
        $this->assertSame('15 Jan 2027 08:00 UTC', $info['round']['starts']['value']);
        $this->assertSame(self::T0 + 30 * self::DAY, $info['round']['ends']['data']);
        $this->assertSame('14 Feb 2027 08:00 UTC (in 30 days)', $info['round']['ends']['value']);
        $this->assertSame(['24 a day', '100', '50', 'Your first 20 turns'],
            [$info['pace']['turns_per_day']['value'], $info['pace']['max_turns']['value'], $info['pace']['start_turns']['value'],
                $info['pace']['protection']['value']]);
        $this->assertSame('attacks, ops', $info['pace']['protection_blocks']['value']);
        $this->assertSame(['5 a day', '3 a day', 'Raid, Volley', 'At least 25% of your score'],
            [$info['limits']['attacks_sent']['value'], $info['limits']['attacks_received']['value'],
                $info['limits']['attack_types']['value'], $info['limits']['score_ratio']['value']]);
        $this->assertSame(['raid', 'volley'], $info['limits']['attack_types']['data']);
        $this->assertSame('Scout, Pilfer, Bless, Blight', $info['limits']['op_types']['value']);
        $this->assertSame('Up to 3 empires', $info['limits']['alliance_size']['value']);
        $this->assertFalse(isset($info['limits']['ops_per_day']), 'no daily cap on ops');
        $this->assertFalse(isset($info['limits']['max_wars']));
        $this->assertSame('On', $info['features']['attacks']['value']);
        $this->assertSame([true, true, true, true, false, true, false, false],
            array_map(static fn(string $k): mixed => $info['features'][$k]['data'], ['attacks', 'ops', 'orders', 'market', 'raiders',
                'land_market', 'bank', 'debt']));
        $this->assertFalse(isset($info['pace']['nightly']), 'no nightly run');
        $this->assertFalse(isset($info['pace']['clock']));
    }

    public function testTheRoundSectionNamesTheRulesetAndTheEngine(): void
    {
        $this->play(EmpireFamily::ruleset('hearthvale'));
        $round = $this->info()['round'];
        $this->assertSame('Hearthvale 1.25.0', $round['ruleset']['value']);
        $this->assertSame(['key' => 'hearthvale', 'name' => 'Hearthvale', 'version' => '1.25.0'], $round['ruleset']['data']);
        $this->assertSame('RealmForge ' . \RealmForge\Version::VERSION, $round['engine']['value']);
        $this->play(self::config());
        $this->assertSame('Test Realm', $this->info()['round']['ruleset']['value'], 'a ruleset without a package has no version');
    }

    public function testARulesetWithNothingOptionalShowsOnlyWhatItHas(): void
    {
        $this->play(new ConfigRuleset(require __DIR__ . '/../rulesets/bare.php'));
        $info = $this->info();
        $this->assertSame(['round', 'pace', 'features'], $this->keys(), 'no attacks or ops: no limits; no round rules: no join, end or fall');
        $this->assertSame(['10 a day', '10', '10'],
            [$info['pace']['turns_per_day']['value'], $info['pace']['max_turns']['value'], $info['pace']['start_turns']['value']]);
        $this->assertFalse(isset($info['pace']['protection']), 'protection of 0 turns is not shown');
        $this->assertFalse(isset($info['pace']['protection_blocks']));
        foreach ($info['features'] as $key => $row) {
            // alliances and messages are on unless a ruleset switches them off; aid needs a treaty that allows it
            $on = in_array($key, ['alliances', 'messages'], true);
            $this->assertSame([$on ? 'On' : 'Off', $on], [$row['value'], $row['data']], "$key is " . ($on ? 'on' : 'off'));
        }
    }

    public function testTheDailyClockAndTheNightlyHour(): void
    {
        $this->play(new ConfigRuleset(require __DIR__ . '/../rulesets/clock.php'));
        $pace = $this->info()['pace'];
        $this->assertSame('At 05:00 UTC every day 540 new turns arrive at once; turns left over are lost.', $pace['clock']['value']);
        $this->assertSame(['refill_hour' => 5, 'per_day' => 540, 'bank' => false, 'max_turns' => null], $pace['clock']['data']);
        $this->assertSame(['It does not run an economy tick.', 'counted as minutes of the story\'s day.'],
            [$pace['clock_tick']['value'], $pace['clock_unit']['value']]);
        $this->assertFalse(isset($pace['turns_per_day']), 'the clock words the turns a day');
        $this->assertFalse(isset($pace['max_turns']), 'nothing is kept overnight');
        $this->assertSame('Every day at 05:00 UTC', $pace['nightly']['value']);
        $banked = self::config(['pace' => ['turns_per_day' => 24, 'max_turns' => 100, 'start_turns' => 50, 'protection_turns' => 0,
            'clock' => ['refill_hour' => 5]]]);
        $this->play($banked);
        $pace = $this->info()['pace'];
        $this->assertSame('At 05:00 UTC every day the day\'s 24 turns arrive at once and join the turns kept, up to 100.', $pace['clock']['value']);
        $this->assertFalse(isset($pace['clock_tick']), 'a clock that ticks says nothing about it');
        $this->assertFalse(isset($pace['clock_unit']));
    }

    public function testThePaceFollowsTheTurnModel(): void
    {
        $this->play(self::config(['turn_model' => 'WorldCalendar',
            'pace' => ['day_minutes' => 120, 'actions_per_day' => 2, 'queue_days' => 3, 'protection_days' => 2]]));
        $pace = $this->info()['pace'];
        $this->assertSame(['2 h', '2 a day', '3 days', '2 days'],
            [$pace['day_length']['value'], $pace['actions_per_day']['value'], $pace['queue_days']['value'], $pace['protection']['value']]);
        $this->assertFalse(isset($pace['turns_per_day']));
        $this->play(self::config(['turn_model' => 'ContinuousWithActions', 'pace' => ['tick_minutes' => 10, 'turn_minutes' => 60,
            'action_turns_per_day' => 24, 'max_action_turns' => 10, 'start_action_turns' => 5, 'protection_hours' => 6]]));
        $pace = $this->info()['pace'];
        $this->assertSame(['every 10 minutes', '1 h', '24 a day', '10', '5', '6 h'],
            [$pace['tick']['value'], $pace['turn_length']['value'], $pace['action_turns_per_day']['value'],
                $pace['max_action_turns']['value'], $pace['start_action_turns']['value'], $pace['protection']['value']]);
        $this->play(self::config(['turn_model' => 'ContinuousWithActions', 'pace' => ['tick_minutes' => 60, 'turn_minutes' => 60,
            'action_turns_per_day' => 24, 'max_action_turns' => 10, 'start_action_turns' => 5, 'protection_hours' => 0]]));
        $this->assertFalse(isset($this->info()['pace']['turn_length']), 'a turn that is a tick says nothing more');
    }

    public function testTheLimitsShowOnlyWhatIsLimited(): void
    {
        $this->play(self::config(['combat' => ['turns' => 2], 'op_limits' => ['per_day' => 6, 'exempt' => ['scout']],
            'diplomacy' => ['max_wars' => 2]]));
        $limits = $this->info()['limits'];
        $this->assertFalse(isset($limits['attacks_sent']), 'no cap on attacks');
        $this->assertFalse(isset($limits['attacks_received']));
        $this->assertFalse(isset($limits['score_ratio']), 'no score ratio');
        $this->assertFalse(isset($limits['alliance_size']));
        $this->assertSame('Raid, Volley', $limits['attack_types']['value']);
        $this->assertSame('6 a day (not counted: Scout)', $limits['ops_per_day']['value']);
        $this->assertSame(['per_day' => 6, 'exempt' => ['scout']], $limits['ops_per_day']['data']);
        $this->assertSame('2 at once', $limits['max_wars']['value']);
        $this->play(self::config(['attack_types' => null, 'ops' => null, 'op_limits' => null, 'diplomacy' => null]));
        $this->assertFalse(in_array('limits', $this->keys(), true), 'nothing to limit: no section');
    }

    public function testTheFeaturesAreOnOrOffByTheRuleset(): void
    {
        $this->play(self::config(['attack_types' => null, 'ops' => null, 'market' => null, 'trade' => null, 'orders' => null,
            'treaties' => null, 'upkeep' => ['due_share' => 0.5, 'interest' => 0.1]]));
        $f = $this->info()['features'];
        $this->assertSame(['Off', 'Off', 'Off', 'Off', 'Off', 'Off', 'On'],
            array_map(static fn(string $k): string => $f[$k]['value'], ['attacks', 'ops', 'market', 'trade', 'orders', 'treaties', 'debt']));
        $demo = EmpireFamily::ruleset('hearthvale');
        $this->play($demo);
        $f = $this->info()['features'];
        $this->assertSame(['On'], array_unique(array_column($f, 'value')), 'the demo ruleset uses every one');
        $this->assertSame('Daily titles', $f['daily_titles']['label']);
    }

    public function testTheSwitchesForAlliancesAidAndMessages(): void
    {
        $this->play(self::config());
        $f = $this->info()['features'];
        $this->assertSame(['On', 'On', 'On'], [$f['alliances']['value'], $f['aid']['value'], $f['messages']['value']]);
        $this->assertSame(['Alliances', 'Aid between partners', 'Messages between players'],
            [$f['alliances']['label'], $f['aid']['label'], $f['messages']['label']]);
        $this->assertSame('Up to 3 empires', $this->info()['limits']['alliance_size']['value']);
        // each one off on its own
        $off = [['alliances', ['diplomacy' => ['alliance_size' => 3, 'alliances' => false]]],
            ['aid', ['diplomacy' => ['alliance_size' => 3, 'aid' => false]]], ['messages', ['messages' => ['players' => false]]]];
        foreach ($off as [$which, $changes]) {
            $this->play(self::config($changes));
            $f = $this->info()['features'];
            foreach (['alliances', 'aid', 'messages'] as $key) {
                $this->assertSame([$key === $which ? 'Off' : 'On', $key !== $which], [$f[$key]['value'], $f[$key]['data']], "$which off: $key");
            }
        }
        $this->play(self::config(['diplomacy' => ['alliance_size' => 3, 'alliances' => false]]));
        $this->assertFalse(isset($this->info()['limits']['alliance_size']), 'the size of an alliance is ignored without alliances');
        // aid is on only where a treaty allows it
        $c = self::config();
        foreach (array_keys($c['treaties']) as $k) {
            unset($c['treaties'][$k]['aid']);
        }
        $this->play($c);
        $this->assertSame('Off', $this->info()['features']['aid']['value']);
    }

    public function testJoiningRulesShowOnlyWhenTheRulesetHasThem(): void
    {
        $this->play(self::config(['round' => ['join' => ['close_below' => 3, 'close_days_left' => 5,
            'late' => ['after_day' => 7, 'scale' => ['gold' => 0.98, 'food' => 0.9], 'floor' => 0.75]]]]));
        $join = $this->info()['join'];
        $this->assertSame(['Open', true], [$join['joining']['value'], $join['joining']['data']]);
        $this->assertSame('No new empire joins once 3 have joined and fewer than 3 are still in play.', $join['close_below']['value']);
        $this->assertSame('No new empire joins in the last 5 days of the round.', $join['close_days_left']['value']);
        $this->assertSame('After day 7, a new empire\'s start amounts shrink by these factors for each day: Gold x0.98, Food x0.90 '
            . '(never below 75% of the start).', $join['late']['value']);
        $this->assertSame(['Day 1 of the round', 1], [$join['round_day']['value'], $join['round_day']['data']]);
        // the days left close it
        $this->clock->advance(26 * self::DAY);
        $this->assertSame('Closed: it has 5 days or fewer left.', $this->info()['join']['joining']['value']);
        $this->clock->set(self::T0);
        // too few left in play close it
        foreach (['ann', 'bob', 'cat'] as $name) {
            $this->newEmpire($name);
        }
        $this->assertSame('Open', $this->info()['join']['joining']['value']);
        $this->db()->execute("UPDATE empires SET status = 'dead' WHERE round_id = :r AND name = 'Annria'", ['r' => $this->round]);
        $this->assertSame('Closed: fewer than 3 empires are still in play.', $this->info()['join']['joining']['value']);
        // once the round is over nobody joins
        $this->game->rounds->close($this->round, null, 'first');
        $this->assertSame(['Closed: the round is over.', false], [$this->info()['join']['joining']['value'], $this->info()['join']['joining']['data']]);

        $this->play(self::config(['round' => ['join' => ['close_days_left' => 2]]]));
        $this->assertSame(['joining', 'close_days_left'], array_keys($this->info()['join']), 'no late rule: no late rows');
    }

    public function testHowTheRoundEnds(): void
    {
        $this->play(self::config(['round' => ['ends_on_day' => 20, 'min_days' => 10, 'end' => ['remaining' => 2, 'min_started' => 4]]]));
        $end = $this->info()['end'];
        $this->assertSame('The round ends at the end of day 20 of a month (UTC) and lasts at least 10 days.', $end['ends_on_day']['value']);
        $this->assertSame('The round ends at once when 2 or fewer empires are in play, unless it began with fewer than 4.', $end['remaining']['value']);
        $this->assertSame(['remaining' => 2, 'min_started' => 4], $end['remaining']['data']);
        $this->assertSame(strtotime('2027-02-21 00:00:00 UTC'), $this->info()['round']['ends']['data'], 'the end is the set day');
        $this->play(self::config(['round' => ['end' => ['remaining' => 2]]]));
        $this->assertSame(['remaining'], array_keys($this->info()['end']));
        $this->play(self::config(['round' => ['end' => ['days_left' => 3]]]));
        $days = $this->info()['end']['days_left'];
        $this->assertSame(['days_left'], array_keys($this->info()['end']), 'the last-days check alone shows its own row');
        $this->assertSame('In the last 3 days of the round, the game checks whether it should end early, however many empires are still in play.', $days['value']);
        $this->assertSame('Decided near the end', $days['label']);
        $this->assertSame(3, $days['data']);
    }

    public function testWhatBringsAnEmpireDown(): void
    {
        $this->play(self::config(['defeat' => ['when' => [['measure' => 'land', 'at_most' => 0, 'state' => 'dead', 'reason' => 'no_land'],
            ['measure' => 'resource.gold', 'at_most' => 5, 'state' => 'out']], 'abdicate' => 'dead', 'idle_days' => 9,
            'restart' => ['allowed' => true, 'max' => 2, 'cooldown_hours' => 6]]]));
        $d = $this->info()['defeat'];
        $this->assertSame('It runs out of land (Fallen). Gold drops to 5 or below (Out of the game).', $d['falls']['value'], 'each condition');
        $this->assertSame('May start again up to 2 times a round, 6 hours after it fell.', $d['restart']['value']);
        $this->assertSame('A player may give an empire up; it then becomes Fallen.', $d['abdicate']['value']);
        // a wait is worded in full inside a sentence, at any size
        foreach ([[1, 'May start again once a round, 1 hour after it fell.'], [24, 'May start again once a round, 1 day after it fell.'],
            [48, 'May start again once a round, 2 days after it fell.'], [90, 'May start again once a round, 90 hours after it fell.']] as [$hours, $text]) {
            $this->play(self::config(['defeat' => ['when' => [['measure' => 'land', 'at_most' => 0]],
                'restart' => ['allowed' => true, 'max' => 1, 'cooldown_hours' => $hours]]]));
            $this->assertSame($text, $this->info()['defeat']['restart']['value'], "$hours hours");
        }
        $this->play(self::config(['defeat' => ['when' => [['measure' => 'land', 'at_most' => 0, 'state' => 'dead', 'reason' => 'no_land'],
            ['measure' => 'resource.gold', 'at_most' => 5, 'state' => 'out']], 'abdicate' => 'dead', 'idle_days' => 9,
            'restart' => ['allowed' => true, 'max' => 2, 'cooldown_hours' => 6]]]));
        $this->assertSame('Taken out of play after 9 days unplayed.', $d['idle']['value']);
        $this->play(self::config(['defeat' => ['idle_days' => 3, 'idle_action' => 'delete']]));
        $d = $this->info()['defeat'];
        $this->assertSame(['restart', 'idle'], array_keys($d));
        $this->assertSame(['Cannot start again in this round.', 'Removed after 3 days unplayed.'], [$d['restart']['value'], $d['idle']['value']]);
    }

    public function testARoundThatIsOverSaysWhyAndWho(): void
    {
        $this->play(self::config());
        $a = $this->newEmpire('ann');
        $this->newEmpire('bob');
        $this->clock->advance(3600);
        $this->game->rounds->close($this->round, $a, 'claimed');   // closed, not yet ended: the empires still exist
        $round = $this->info()['round'];
        $this->assertSame(['Over', 'Claimed', 'Annria'], [$round['status']['value'], $round['reason']['value'], $round['winner']['value']]);
        $this->assertSame(self::T0 + 3600, $round['ended']['data']);
        $this->assertFalse(isset($round['ends']), 'a round that is over has no end to come');
        $this->game->rounds->endDue();
        $round = $this->info()['round'];
        $this->assertSame(['Over', 'Annria'], [$round['status']['value'], $round['winner']['value']], 'the winner from the final standings');
        $this->play(self::config());
        $this->clock->set(self::T0 - 60);
        $this->assertSame('Not started yet', $this->info()['round']['status']['value']);
    }

    public function testNoRoundHasNothingToShowAndTheChoicesAreReadSafely(): void
    {
        $this->play(self::config());
        $this->assertSame([], $this->game->roundInfo($this->round + 1000), 'there is no such round');
        $rounds = $this->game->rounds;
        $this->assertSame([], $rounds->settings($this->round), 'empty today');
        $this->assertSame([], $rounds->settings($this->round + 1000));
        foreach (['', 'not json', '[1,2]', '"text"', '7', 'null', '{"modifiers":'] as $broken) {
            $this->db()->execute('UPDATE rounds SET settings = :s WHERE round_id = :r', ['s' => $broken, 'r' => $this->round]);
            $this->assertSame([], $rounds->settings($this->round), "'$broken' is no choices");
            $this->assertTrue($this->game->roundInfo($this->round) !== [], 'the page still shows');
        }
        $this->db()->execute('UPDATE rounds SET settings = :s WHERE round_id = :r',
            ['s' => '{"modifiers":["fast"],"goal":{"kind":"first_to"}}', 'r' => $this->round]);
        $this->assertSame(['modifiers' => ['fast'], 'goal' => ['kind' => 'first_to']], $rounds->settings($this->round));
        $this->assertSame('Round 1', $rounds->details($this->round)['name']);
        $this->assertNull($rounds->details($this->round + 1000));
    }

    public function testEverySectionHasATitleAndEveryRowALabelAndValue(): void
    {
        $this->play(self::config(['round' => ['ends_on_day' => 20, 'end' => ['remaining' => 2], 'join' => ['close_below' => 3]],
            'defeat' => ['when' => [['measure' => 'land', 'at_most' => 0]], 'abdicate' => 'dead', 'idle_days' => 5]]));
        $sections = $this->game->roundInfo($this->round);
        $this->assertSame(['round', 'pace', 'limits', 'features', 'join', 'end', 'defeat'], array_column($sections, 'key'));
        foreach ($sections as $section) {
            $this->assertFalse(str_starts_with($section['title'], 'round.'), $section['key'] . ' title is worded');
            $this->assertNull($section['note']);
            foreach ($section['rows'] as $row) {
                $this->assertFalse(str_starts_with($row['label'], 'round.'), $section['key'] . '/' . $row['key'] . ' label is worded');
                $this->assertFalse(str_contains($row['value'], '{') || str_starts_with($row['value'], 'round.'),
                    $section['key'] . '/' . $row['key'] . " value is worded: {$row['value']}");
            }
        }
        $this->assertSame('Joining', $sections[4]['title']);
    }
}
