<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\Lang;
use RealmForge\Core\Navigation;
use RealmForge\Core\NavigationSettings;
use RealmForge\Core\Settings;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

/**
 * What the top navigation asks of a running empire game (docs/ENGINE_PLAN.md 0.4.0 part 7, batch 2, #71), on the `test`
 * ruleset: who has an empire (`hasEmpire()`), which pages the ruleset does not use (`pagesOff()`, and that switching off
 * alliances, aid and player messages takes none of them off), the ruleset's `navigation` section as the game gives it, and
 * the stored choices of the admin.
 */
final class NavigationGameTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;

    private Clock $clock;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute("DELETE FROM settings WHERE name = 'navigation'");
        $this->clock = new Clock(self::T0);
    }

    /** @param array<string,mixed> $changes */
    private function game(array $changes = []): Game
    {
        return new Game($this->db(), new ConfigRuleset(array_replace(require __DIR__ . '/../rulesets/test.php', $changes)),
            static::$config, $this->clock);
    }

    public function testHasEmpireIsTrueOnlyForAPlayerWithAnEmpireInTheRunningRound(): void
    {
        $game = $this->game();
        $ann = $game->players->register('ann', 'ann@example.test', 'password-123');
        $bob = $game->players->register('bob', 'bob@example.test', 'password-123');
        $this->assertFalse($game->hasEmpire($ann), 'no round is running');
        $round = $game->rounds->start('Round 1', 30);
        $this->assertFalse($game->hasEmpire($ann), 'a round, and no empire yet');
        $game->empires->create($round, $ann, 'Annland', ['race' => 'human']);
        $this->assertTrue($game->hasEmpire($ann));
        $this->assertFalse($game->hasEmpire($bob), 'someone else\'s empire is not theirs');
        $this->assertFalse($game->hasEmpire(999_999), 'nobody');

        // the bar's audience `empire` follows it
        $nav = new Navigation(['links' => [['key' => 'war_room', 'label' => 'nav.war_room', 'path' => '/empire/war', 'audience' => 'empire']]]);
        $lang = new Lang('test');
        $has = static fn(int $user): array => array_column($nav->links($lang, ['user_id' => $user, 'username' => 'x'],
            static fn(): bool => $game->hasEmpire($user), false), 'key');
        $this->assertSame(true, in_array('war_room', $has($ann), true));
        $this->assertSame(false, in_array('war_room', $has($bob), true));
        $this->assertSame(['rankings', 'news', 'round', 'hall_of_fame', 'empire', 'tokens', 'preferences'], $has($bob), 'bob still has the rest');
    }

    public function testPagesTheRulesetDoesNotUse(): void
    {
        $this->assertSame(['/empire/plans', '/empire/bank', '/empire/offers', '/empire/actions'], $this->game()->pagesOff(),
            'the test ruleset fights, casts, sends orders and has a market, and nothing else');
        $this->assertSame(['/empire/plans', '/empire/market', '/empire/bank', '/empire/offers', '/empire/actions'],
            $this->game(['market' => [], 'trade' => null])->pagesOff(), 'no world market and no player trade');
        $this->assertSame(['/empire/war', '/empire/plans', '/empire/bank', '/empire/offers', '/empire/actions'],
            $this->game(['attack_types' => [], 'ops' => [], 'orders' => []])->pagesOff(), 'no attacks, ops or orders: no War page');
        $this->assertFalse(in_array('/empire/war', $this->game(['ops' => [], 'orders' => []])->pagesOff(), true), 'attacks alone give the War page');
        $calendar = ['turn_model' => 'WorldCalendar', 'pace' => ['day_minutes' => 30, 'actions_per_day' => 1, 'queue_days' => 3, 'protection_days' => 0]];
        $this->assertFalse(in_array('/empire/plans', $this->game($calendar)->pagesOff(), true), 'a calendar game has its Day plans');
    }

    public function testSwitchingOffAlliancesAidAndMessagesTakesNoPageOff(): void
    {
        $game = $this->game([
            'diplomacy' => ['alliances' => false, 'aid' => false] + (require __DIR__ . '/../rulesets/test.php')['diplomacy'],
            'messages' => ['players' => false],
        ]);
        $this->assertSame($this->game()->pagesOff(), $game->pagesOff(), 'part 6 turns off sections and forms, not pages');
        $this->assertFalse(in_array('/empire/diplomacy', $game->pagesOff(), true));
        $this->assertFalse(in_array('/messages', $game->pagesOff(), true));

        $section = ['links' => [
            ['key' => 'embassy', 'label' => 'nav.embassy', 'path' => '/empire/diplomacy', 'audience' => 'players'],
            ['key' => 'mail', 'label' => 'nav.mail', 'path' => '/messages', 'audience' => 'players'],
            ['key' => 'market', 'label' => 'nav.market', 'path' => '/empire/market', 'audience' => 'players'],
            ['key' => 'bank', 'label' => 'nav.bank', 'path' => '/empire/bank', 'audience' => 'players'],
        ]];
        $nav = new Navigation($section, null, $game->pagesOff());
        $keys = array_column($nav->links(new Lang('test'), ['user_id' => 1, 'username' => 'x'], static fn(): bool => false, false), 'key');
        $this->assertSame(['embassy', 'mail', 'market'], array_values(array_intersect($keys, ['embassy', 'mail', 'market', 'bank'])),
            'the Diplomacy, Messages and Market links stay; the Bank, which this ruleset lacks, is left out');
    }

    public function testTheRulesetsNavigationSectionComesWithItsDefaultsFilledIn(): void
    {
        $this->assertSame(['hide' => [], 'order' => [], 'links' => []], $this->game()->navigation(), 'a ruleset that sets nothing');
        $game = $this->game(['navigation' => ['hide' => ['news'], 'order' => ['round'], 'links' => [
            ['key' => 'guide', 'label' => 'nav.guide', 'path' => '/r/guide'],
            ['key' => 'staff', 'label' => 'nav.staff', 'path' => 'https://example.org/', 'audience' => 'admin']]]]);
        $this->assertSame(['hide' => ['news'], 'order' => ['round'], 'links' => [
            ['key' => 'guide', 'label' => 'nav.guide', 'path' => '/r/guide', 'audience' => 'all'],
            ['key' => 'staff', 'label' => 'nav.staff', 'path' => 'https://example.org/', 'audience' => 'admin']]], $game->navigation());
        $this->assertSame(['hide' => ['news'], 'order' => ['round'], 'links' => $game->navigation()['links']],
            $game->ruleset->navigation(), 'the game gives the ruleset\'s own');
    }

    public function testTheAdminsChoicesAreOneSettingThatResetLeavesAlone(): void
    {
        $settings = new NavigationSettings($this->db(), $this->clock);
        $this->assertNull($settings->get(), 'none yet');
        $settings->save(['news', 'news', 'privacy'], ['round', 'guide', 'round']);
        $this->assertSame(['hide' => ['news', 'privacy'], 'order' => ['round', 'guide'], 'footer_hide' => [], 'footer_order' => []],
            $settings->get(), 'repeats are dropped');
        $settings->save(['tokens'], [], ['module:a', 'module:a'], ['module:b', 'module:a', 'module:b']);
        $this->assertSame(['hide' => ['tokens'], 'order' => [], 'footer_hide' => ['module:a'], 'footer_order' => ['module:b', 'module:a']],
            $settings->get(), 'a second save replaces the first, and the footer has lists of its own');
        $this->db()->execute("UPDATE settings SET value = '{\"hide\":[\"news\"],\"order\":[\"round\"]}' WHERE name = 'navigation'");
        $this->assertSame(['hide' => ['news'], 'order' => ['round'], 'footer_hide' => [], 'footer_order' => []], $settings->get(),
            'a choice saved before the footer had lists reads as none for the footer');
        $settings->save(['tokens'], [], ['module:a'], []);
        $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM settings WHERE name = 'navigation'"));

        (new Settings($this->db(), $this->clock))->reset();
        $this->assertSame(['hide' => ['tokens'], 'order' => [], 'footer_hide' => ['module:a'], 'footer_order' => []], $settings->get(),
            'the Settings page\'s reset keeps it');
        $this->assertSame([], (new Settings($this->db(), $this->clock))->stored(), 'and it is no EDITABLE setting');

        $this->db()->execute("UPDATE settings SET value = 'not json' WHERE name = 'navigation'");
        $this->assertNull($settings->get(), 'a damaged value is no choice');
        $settings->clear();
        $this->assertNull($settings->get());
        $settings->clear();   // nothing to delete is no error
    }
}
