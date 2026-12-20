<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Csrf;
use RealmForge\Core\Hooks;
use RealmForge\Core\Lang;
use RealmForge\Core\Navigation;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Rulesets\RulesetSchema;

/**
 * The top navigation (docs/ENGINE_PLAN.md 0.4.0 part 7, batch 2, #71) without a database: the bar as it always was, hide,
 * order, audience, an external link, a module's links, the admin's override over the ruleset's, a page the ruleset turned
 * off, what the layout prints, and the schema's refusals.
 */
final class NavigationTest extends TestCase
{
    private const PLAYER = ['user_id' => 7, 'username' => 'ann'];

    private Lang $lang;

    public function setUp(): void
    {
        $this->lang = new Lang('norename');
    }

    /**
     * The bar as [href, label] pairs.
     * @param array<string,mixed> $section
     * @return list<array{0:string,1:string}>
     */
    private function bar(array $section = [], ?array $override = null, array $off = [], ?array $player = null, bool $empire = false,
        bool $admin = false, array $modules = []): array
    {
        $nav = new Navigation($section, $override, $off);
        return array_map(static fn(array $l): array => [$l['href'], $l['label']],
            $nav->links($this->lang, $player, static fn(): bool => $empire, $admin, $modules));
    }

    public function testASetOfNothingIsTheBarTheEngineAlwaysHad(): void
    {
        $public = [['/rankings', 'Rankings'], ['/news', 'News'], ['/round', 'Round'], ['/hall-of-fame', 'Hall of Fame']];
        $this->assertSame($public, $this->bar());
        $this->assertSame([...$public, ['/empire', 'My empire'], ['/account/tokens', 'API tokens'], ['/account/preferences', 'Preferences']],
            $this->bar(player: self::PLAYER));
        $this->assertSame($this->bar(player: self::PLAYER), $this->bar(['hide' => [], 'order' => [], 'links' => []], null, [], self::PLAYER),
            'a ruleset that sets nothing');
        $withModule = [['/m/chronicle', 'War chronicle', 'chronicle']];
        $this->assertSame([...$public, ['/m/chronicle', 'War chronicle'], ['/empire', 'My empire'], ['/account/tokens', 'API tokens'],
            ['/account/preferences', 'Preferences']], $this->bar(player: self::PLAYER, modules: $withModule), 'module links sit before My empire');
    }

    public function testTheRulesetHidesAndOrdersLinks(): void
    {
        $this->assertSame([['/rankings', 'Rankings'], ['/round', 'Round'], ['/empire', 'My empire'], ['/account/preferences', 'Preferences']],
            $this->bar(['hide' => ['news', 'hall_of_fame', 'tokens', 'privacy', 'nonsense']], player: self::PLAYER), 'unknown keys are ignored');
        $this->assertSame([['/hall-of-fame', 'Hall of Fame'], ['/empire', 'My empire'], ['/rankings', 'Rankings'], ['/news', 'News'],
            ['/round', 'Round'], ['/account/tokens', 'API tokens'], ['/account/preferences', 'Preferences']],
            $this->bar(['order' => ['hall_of_fame', 'empire', 'nothing', 'hall_of_fame']], player: self::PLAYER),
            'the listed keys first, the rest in the engine\'s order');
        $this->assertSame([['/empire', 'My empire'], ['/rankings', 'Rankings'], ['/news', 'News'], ['/round', 'Round'], ['/hall-of-fame', 'Hall of Fame']],
            $this->bar(['hide' => ['tokens', 'preferences'], 'order' => ['empire']], player: self::PLAYER), 'hide and order together');
        $this->assertSame([['/rankings', 'Rankings'], ['/news', 'News'], ['/round', 'Round'], ['/hall-of-fame', 'Hall of Fame']],
            $this->bar(['hide' => ['empire', 'tokens', 'preferences']], player: self::PLAYER));
    }

    public function testARulesetsOwnLinksAndWhoSeesThem(): void
    {
        $this->lang = $this->langWith(['nav.guide' => 'Guide', 'nav.staff' => 'Staff room']);
        $section = ['links' => [
            ['key' => 'guide', 'label' => 'nav.guide', 'path' => 'https://example.org/guide', 'audience' => 'all'],
            ['key' => 'lounge', 'label' => 'nav.lounge', 'path' => '/r/lounge', 'audience' => 'players'],
            ['key' => 'war_room', 'label' => 'nav.war_room', 'path' => '/empire/war', 'audience' => 'empire'],
            ['key' => 'staff', 'label' => 'nav.staff', 'path' => '/admin/navigation', 'audience' => 'admin'],
        ]];
        $keys = static fn(array $bar): array => array_column($bar, 0);
        $this->assertSame(['/rankings', '/news', '/round', '/hall-of-fame', 'https://example.org/guide'], $keys($this->bar($section)),
            'signed out: the link for everyone, after the engine\'s public links');
        $this->assertSame(['/rankings', '/news', '/round', '/hall-of-fame', 'https://example.org/guide', '/r/lounge', '/empire',
            '/account/tokens', '/account/preferences'], $keys($this->bar($section, player: self::PLAYER)), 'a player with no empire yet');
        $this->assertSame(['/rankings', '/news', '/round', '/hall-of-fame', 'https://example.org/guide', '/r/lounge', '/empire/war',
            '/empire', '/account/tokens', '/account/preferences'], $keys($this->bar($section, player: self::PLAYER, empire: true)), 'with an empire');
        $this->assertSame(['/rankings', '/news', '/round', '/hall-of-fame', 'https://example.org/guide', '/admin/navigation'],
            $keys($this->bar($section, admin: true)), 'the admin\'s link, whether or not anyone is signed in');
        $labels = array_column($this->bar($section, admin: true), 1);
        $this->assertSame(['Guide', 'Staff room'], [$labels[4], $labels[5]], 'the label comes from the language file');
        $this->assertSame('Lounge', array_column($this->bar($section, player: self::PLAYER), 1)[5], 'a label the language file lacks is the key, capitalised');

        // a ruleset's link may be hidden and ordered like the engine's
        $this->assertSame(['/r/lounge', '/rankings', '/news', '/round', '/hall-of-fame', '/empire', '/account/tokens', '/account/preferences'],
            $keys($this->bar($section + ['hide' => ['guide'], 'order' => ['lounge']], player: self::PLAYER)));

        // who has an empire is asked only when a link needs it
        $asked = 0;
        $nav = new Navigation(['links' => [$section['links'][2]]]);
        $nav->links($this->lang, self::PLAYER, static function () use (&$asked): bool { $asked++; return true; }, false);
        $nav->links($this->lang, null, static function () use (&$asked): bool { $asked++; return true; }, false);
        (new Navigation())->links($this->lang, self::PLAYER, static function () use (&$asked): bool { $asked++; return true; }, false);
        $this->assertSame(1, $asked, 'once, for a signed-in player and a link for players with an empire');
    }

    public function testAModulesLinksAreKeyedByTheModule(): void
    {
        $hooks = new Hooks();
        $hooks->add('nav.links', static fn(array $l): array => [...$l, ['/m/chronicle', 'War chronicle'], ['/m/chronicle/all', 'All wars']], 10, 'chronicle');
        $hooks->add('nav.links', static fn(array $l): array => [...$l, ['/m/shop', 'Shop']], 20, 'shop');
        $hooks->add('nav.links', static fn(array $l): array => [['/m/first', 'First'], ...array_slice($l, 0, 1)], 30, 'rewriter');
        $hooks->add('nav.links', static function (): never { throw new \RuntimeException('broken'); }, 40, 'broken');
        $this->assertSame([['/m/first', 'rewriter'], ['/m/chronicle', 'chronicle']],
            array_map(static fn(array $o): array => [$o[0][0], $o[1]], $hooks->applyOwned('nav.links', [])),
            'a handler that rewrites the list owns what it added, and keeps what it left');
        $this->assertSame(['chronicle', 'shop', 'rewriter', 'broken'], $hooks->owners('nav.links'));
        $this->assertSame($hooks->apply('nav.links', []), array_column($hooks->applyOwned('nav.links', []), 0), 'the same list as apply()');

        $hooks = new Hooks();
        $hooks->add('nav.links', static fn(array $l): array => [...$l, ['/m/chronicle', 'War chronicle'], ['/m/chronicle/all', 'All wars']], 10, 'chronicle');
        $hooks->add('nav.links', static fn(array $l): array => [...$l, ['/m/shop', 'Shop']], 20, 'shop');
        $links = array_map(static fn(array $o): array => [$o[0][0], $o[0][1], $o[1]], $hooks->applyOwned('nav.links', []));
        $this->assertSame([['/m/chronicle', 'War chronicle'], ['/m/chronicle/all', 'All wars'], ['/m/shop', 'Shop']],
            array_map(static fn(array $l): array => [$l[0], $l[1]], $this->bar(modules: $links, player: self::PLAYER, section: ['hide' => ['tokens', 'preferences',
                'empire', 'rankings', 'news', 'round', 'hall_of_fame']])));
        $this->assertSame([['/m/shop', 'Shop']], $this->bar(['hide' => ['module:chronicle', 'tokens', 'preferences', 'empire', 'rankings', 'news',
            'round', 'hall_of_fame']], modules: $links), 'hiding module:chronicle hides all its links');
        $this->assertSame([['/m/shop', 'Shop'], ['/rankings', 'Rankings'], ['/news', 'News']],
            array_slice($this->bar(['order' => ['module:shop']], modules: $links), 0, 3), 'a module key may be ordered');
        $this->assertSame([['/m/chronicle', 'War chronicle'], ['/m/chronicle/all', 'All wars'], ['/m/shop', 'Shop']],
            array_slice($this->bar(modules: $links), 4), 'by default the modules\' links keep the order the hooks gave');
        $nav = new Navigation();
        $catalog = $nav->catalog($this->lang, ['chronicle', 'shop']);
        $this->assertSame(['rankings', 'news', 'round', 'hall_of_fame', 'module:chronicle', 'module:shop', 'empire', 'tokens', 'preferences'],
            array_column($catalog, 'key'), 'the admin\'s page lists a module even without a link to show');
    }

    public function testTheFootersLinksAreKeyedByTheModuleHiddenAndOrderedApartFromTheBar(): void
    {
        $links = [['/m/a', 'A one', 'a'], ['/m/a/two', 'A two', 'a'], ['/m/b', 'B', 'b']];
        $foot = static fn(Navigation $n, array $l): array => array_map(static fn(array $f): array => [$f['key'], $f['href'], $f['label']],
            $n->footerLinks($l));
        $all = [['module:a', '/m/a', 'A one'], ['module:a', '/m/a/two', 'A two'], ['module:b', '/m/b', 'B']];
        $this->assertSame([], (new Navigation())->footerLinks([]), 'no module, no footer links');
        $this->assertSame($all, $foot(new Navigation(), $links), 'by default in the order the hooks gave, under the module\'s key');
        $this->assertSame($all, $foot(new Navigation([], ['hide' => [], 'order' => []]), $links), 'an override with nothing for the footer');
        $this->assertSame([$all[2]], $foot(new Navigation([], ['hide' => [], 'order' => [], 'footer_hide' => ['module:a']]), $links),
            'hiding module:a hides all its links');
        $this->assertSame([$all[2], $all[0], $all[1]], $foot(new Navigation([], ['hide' => [], 'order' => [], 'footer_order' => ['module:b', 'nothing']]), $links),
            'an ordered key comes first and the rest keep their order');
        $this->assertSame([$all[2]], $foot(new Navigation([], ['hide' => [], 'order' => [], 'footer_hide' => ['module:a', 'module:a'],
            'footer_order' => ['module:b']]), $links), 'hide and order together');

        // the two lists are apart: the bar's choices leave the footer alone, and the footer's the bar
        $this->assertSame($all, $foot(new Navigation(['hide' => ['module:a'], 'order' => ['module:b']], ['hide' => ['module:a'], 'order' => ['module:b']]), $links));
        $override = ['hide' => [], 'order' => [], 'footer_hide' => ['module:a'], 'footer_order' => ['module:b']];
        $this->assertSame(['/rankings', '/news', '/round', '/hall-of-fame', '/m/a', '/m/a/two', '/m/b'],
            array_column($this->bar(override: $override, modules: $links), 0), 'the footer\'s choices leave the bar alone');

        // a link to a page the ruleset does not use is left out, as in the bar
        $this->assertSame([$all[2]], $foot(new Navigation([], null, ['/m/a']), $links));

        $nav = new Navigation([], ['hide' => [], 'order' => [], 'footer_hide' => ['module:a'], 'footer_order' => ['module:b']]);
        $rows = $nav->footerCatalog(['a', 'b']);
        $this->assertSame(['module:b', 'module:a'], array_column($rows, 'key'), 'the admin\'s page lists a module even without a link');
        $this->assertSame([true, false], array_column($rows, 'shown'));
        $this->assertSame(['module', 'module'], array_column($rows, 'source'));
        $this->assertSame(['module:a', 'module:b'], array_column((new Navigation())->footerCatalog(['a', 'b']), 'key'));
        $this->assertSame([], (new Navigation())->footerCatalog([]));
    }

    public function testTheAdminsChoicesWinOverTheRulesets(): void
    {
        $section = ['hide' => ['news'], 'order' => ['hall_of_fame'], 'links' => [
            ['key' => 'guide', 'label' => 'nav.guide', 'path' => '/r/guide', 'audience' => 'all']]];
        $this->assertSame(['/hall-of-fame', '/rankings', '/round', '/r/guide'], array_column($this->bar($section), 0), 'the ruleset\'s own');
        $override = ['hide' => ['rankings'], 'order' => ['round', 'guide']];
        $this->assertSame(['/round', '/r/guide', '/news', '/hall-of-fame'], array_column($this->bar($section, $override), 0),
            'the override replaces hide and order, and keeps the ruleset\'s links');
        $this->assertSame(['/rankings', '/news', '/round', '/hall-of-fame', '/r/guide'], array_column($this->bar($section, ['hide' => [], 'order' => []]), 0),
            'an override that hides and orders nothing is the engine\'s order, not the ruleset\'s');
        $nav = new Navigation($section, $override);
        $this->assertTrue($nav->overridden());
        $this->assertFalse((new Navigation($section))->overridden());
        $rows = $nav->catalog($this->lang, []);
        $this->assertSame(['round', 'guide', 'rankings', 'news', 'hall_of_fame', 'empire', 'tokens', 'preferences'], array_column($rows, 'key'));
        $this->assertSame([false, true], [$rows[2]['shown'], $rows[0]['shown']], 'rankings is hidden, round is shown');
        $this->assertSame(['ruleset', 'engine'], [$rows[1]['source'], $rows[0]['source']]);
    }

    public function testALinkToAPageTheRulesetDoesNotUseIsLeftOut(): void
    {
        $section = ['links' => [
            ['key' => 'market', 'label' => 'nav.market', 'path' => '/empire/market', 'audience' => 'players'],
            ['key' => 'deals', 'label' => 'nav.deals', 'path' => '/empire/market?tab=deals#top', 'audience' => 'all'],
            ['key' => 'markets', 'label' => 'nav.markets', 'path' => '/empire/marketplace', 'audience' => 'all'],
            ['key' => 'actions', 'label' => 'nav.actions', 'path' => '/empire/actions/', 'audience' => 'all'],
            ['key' => 'sub', 'label' => 'nav.sub', 'path' => '/empire/actions/rituals', 'audience' => 'all'],
            ['key' => 'away', 'label' => 'nav.away', 'path' => 'https://example.org/empire/market', 'audience' => 'all'],
        ]];
        $on = array_column($this->bar($section, player: self::PLAYER), 0);
        $this->assertSame(['/empire/market', '/empire/market?tab=deals#top', '/empire/marketplace', '/empire/actions/', '/empire/actions/rituals',
            'https://example.org/empire/market'], array_slice($on, 4, 6), 'every page is on');
        $off = array_column($this->bar($section, off: ['/empire/market', '/empire/actions'], player: self::PLAYER), 0);
        $this->assertSame(['/empire/marketplace', 'https://example.org/empire/market'], array_slice($off, 4, 2),
            'the page, its query and its sub-pages go; another page and another site stay');
        $this->assertSame(9, count($off), 'nothing else changes');
    }

    public function testThePrivacyLinkIsTheFootersAndCanBeHidden(): void
    {
        $this->assertTrue((new Navigation())->showsPrivacy());
        $this->assertFalse((new Navigation(['hide' => ['privacy']]))->showsPrivacy());
        $this->assertFalse((new Navigation([], ['hide' => ['privacy'], 'order' => []]))->showsPrivacy());
        $this->assertTrue((new Navigation(['hide' => ['privacy']], ['hide' => [], 'order' => []]))->showsPrivacy(), 'the override wins');
        $this->assertSame(['rankings', 'news', 'round', 'hall_of_fame', 'empire', 'tokens', 'preferences'],
            array_column((new Navigation())->catalog($this->lang, []), 'key'), 'it is not a link of the bar');
    }

    public function testTheLayoutPrintsTheBarAndTheLinksOfAnotherSiteAreSafe(): void
    {
        $this->lang = $this->langWith(['nav.guide' => 'Guide & rules']);
        $nav = new Navigation(['hide' => ['news'], 'order' => ['round'], 'links' => [
            ['key' => 'guide', 'label' => 'nav.guide', 'path' => 'https://example.org/a?b=1&c=2', 'audience' => 'all'],
            ['key' => 'lounge', 'label' => 'nav.lounge', 'path' => '/r/lounge', 'audience' => 'all']]]);
        $shared = ['gameName' => 'Nav Realm', 'admin' => false, 'csrf' => new Csrf(new Session()), 'lang' => $this->lang, 'gameOpen' => true,
            'player' => null, 'navigation' => $nav, 'moduleLinks' => [['/m/x', 'Module <x>', 'x']], 'privacyPage' => true,
            'footerClock' => new \RealmForge\Core\Clock(1_800_000_000)];
        $html = (new View($shared))->render('error', ['title' => 't', 'message' => 'm']);
        $this->assertSame(1, preg_match('#<nav>(.*?)</nav>#s', $html, $m));
        $bar = trim((string)preg_replace('/\s+/', ' ', $m[1]));
        $this->assertSame('<a href="/round">Round</a> <a href="/rankings">Rankings</a> <a href="/hall-of-fame">Hall of Fame</a> '
            . '<a href="/m/x">Module &lt;x&gt;</a> <a href="https://example.org/a?b=1&amp;c=2" rel="noopener noreferrer">Guide &amp; rules</a> '
            . '<a href="/r/lounge">Lounge</a> <a href="/login">Sign in</a> <a href="/signup">Sign up</a>', $bar);
        $this->assertNotContains('target=', $html);
        $this->assertContains('<a href="/privacy">Privacy</a>', $html);

        $hidden = (new View(['navigation' => new Navigation(['hide' => ['privacy']])] + $shared))->render('error', ['title' => 't', 'message' => 'm']);
        $this->assertNotContains('/privacy', $hidden, 'a ruleset may hide the footer\'s link');
        $closed = (new View(['gameOpen' => false] + $shared))->render('error', ['title' => 't', 'message' => 'm']);
        $this->assertNotContains('/rankings', $closed, 'no game, no bar');

        // signed in, with no navigation given at all: the engine's bar
        $plain = (new View(['navigation' => null, 'player' => self::PLAYER] + $shared))->render('error', ['title' => 't', 'message' => 'm']);
        $this->assertContains('<a href="/rankings">Rankings</a>', $plain);
        $this->assertContains('<a href="/empire">My empire</a>', $plain);
        $this->assertContains('<a href="/account/tokens">API tokens</a>', $plain);
        $this->assertContains('<span class="muted">ann</span>', $plain);
        $admin = (new View(['admin' => true] + $shared))->render('error', ['title' => 't', 'message' => 'm']);
        $this->assertContains('<a href="/admin">Admin</a>', $admin, 'the admin\'s controls follow the bar');
    }

    public function testTheLayoutPrintsTheFootersLinksAfterPrivacyAndEscapesThem(): void
    {
        $shared = ['gameName' => 'Nav Realm', 'admin' => false, 'csrf' => new Csrf(new Session()), 'lang' => $this->lang, 'gameOpen' => true,
            'player' => null, 'navigation' => new Navigation(), 'moduleLinks' => [], 'privacyPage' => true,
            'footerLinks' => [['/m/x?a=1&b="2"', 'Rules & <b>terms</b>', 'x'], ['/m/y', 'Second', 'y']],
            'footerClock' => new \RealmForge\Core\Clock(1_800_000_000)];
        $footer = function (array $changes) use ($shared): string {
            $html = (new View($changes + $shared))->render('error', ['title' => 't', 'message' => 'm']);
            $this->assertSame(1, preg_match('#<footer class="site-footer">(.*?)</footer>#s', $html, $m));
            return trim((string)preg_replace('/\s+/', ' ', $m[1]));
        };
        $bar = '<span class="bar" aria-hidden="true">|</span>';
        $this->assertContains("$bar <a href=\"/privacy\">Privacy</a> $bar <a href=\"/m/x?a=1&amp;b=&quot;2&quot;\">Rules &amp; &lt;b&gt;terms&lt;/b&gt;</a> "
            . "$bar <a href=\"/m/y\">Second</a> </p>", $footer([]), 'after Privacy, separated the same way, escaped');
        $this->assertNotContains('<b>', $footer([]));

        $admin = (new Navigation([], ['hide' => ['privacy'], 'order' => [], 'footer_hide' => ['module:x']]));
        $this->assertContains("$bar <a href=\"/m/y\">Second</a> </p>", $footer(['navigation' => $admin]), 'Privacy hidden, one link hidden');
        $this->assertNotContains('/privacy', $footer(['navigation' => $admin]));
        $this->assertNotContains('/m/x', $footer(['navigation' => $admin]));
        $this->assertNotContains('/m/', $footer(['footerLinks' => []]), 'no links, no change');
        $this->assertNotContains('/m/', $footer(['gameOpen' => false]), 'no game open, no module links');
        $plain = $footer(['footerLinks' => [], 'privacyPage' => false]);
        $this->assertNotContains('/privacy', $plain);
        $this->assertSame(2, substr_count($plain, $bar), 'the footer as it was: version, year and source');
        $none = (new View(array_diff_key($shared, ['footerLinks' => 1])))->render('error', ['title' => 't', 'message' => 'm']);
        $this->assertNotContains('/m/', $none, 'a page given no footer links at all');
    }

    public function testThePathsAndAudiencesAreChecked(): void
    {
        foreach (['/', '/r/guide', '/empire/war?x=1', 'https://example.org', 'https://example.org/a/b?c=d#e', 'https://wiki.example.org:8443/x'] as $ok) {
            $this->assertTrue(Navigation::validPath($ok), $ok);
        }
        foreach (['', 'guide', 'javascript:alert(1)', 'http://example.org', '//example.org', '/\\example.org', 'https://', 'https:///x',
            'https://user:pw@example.org/', '/a b', "/a\nb", '/a"b', "/a'b", '/a<b', 'ftp://example.org', 'HTTPS://example.org',
            '/' . str_repeat('a', 300)] as $bad) {
            $this->assertFalse(Navigation::validPath($bad), $bad);
        }
    }

    // -------------------------------------------------------------------- the schema

    private function problems(mixed $navigation): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['navigation'] = $navigation;
        return (new RulesetSchema())->validate($c);
    }

    private function assertRefused(string $path, mixed $navigation): void
    {
        $problems = $this->problems($navigation);
        $this->assertTrue($problems !== [], "expected a problem at $path");
        $this->assertContains($path . ' ', implode("\n", $problems) . ' ');
    }

    public function testTheSchemaTakesAGoodSectionAndRefusesABadOne(): void
    {
        $link = ['key' => 'guide', 'label' => 'nav.guide', 'path' => 'https://example.org/guide', 'audience' => 'players'];
        $this->assertSame([], $this->problems(null), 'no section');
        $this->assertSame([], $this->problems([]), 'an empty section');
        $this->assertSame([], $this->problems(['hide' => ['news', 'privacy', 'module:chronicle', 'guide'], 'order' => ['guide', 'round', 'module:shop'],
            'links' => [$link, ['key' => 'lounge', 'label' => 'nav.lounge', 'path' => '/r/lounge']]]));

        $this->assertRefused('navigation', 'rankings');
        $this->assertRefused('navigation', ['news']);
        $this->assertRefused('navigation.colour', ['colour' => 'red']);
        $this->assertRefused('navigation.hide', ['hide' => 'news']);
        $this->assertRefused('navigation.hide', ['hide' => ['news', 'nothing']]);
        $this->assertRefused('navigation.hide', ['hide' => ['module:Chronicle']]);
        $this->assertRefused('navigation.hide', ['hide' => ['guide']]);   // no such link of its own
        $this->assertRefused('navigation.order', ['order' => ['news', 7]]);
        $this->assertRefused('navigation.order', ['order' => ['privacy']]);
        $this->assertRefused('navigation.order', ['order' => ['empire' => 1]]);
        $this->assertRefused('navigation.links', ['links' => 'guide']);
        $this->assertRefused('navigation.links', ['links' => ['a' => $link]]);
        $this->assertRefused('navigation.links', ['links' => array_fill(0, 13, $link)]);
        $this->assertRefused('navigation.links.0', ['links' => ['guide']]);
        $this->assertRefused('navigation.links.0.colour', ['links' => [$link + ['colour' => 'red']]]);
        $this->assertRefused('navigation.links.0.key', ['links' => [['key' => 'Guide'] + $link]]);
        $this->assertRefused('navigation.links.0.key', ['links' => [['key' => 'news'] + $link]]);
        $this->assertRefused('navigation.links.0.key', ['links' => [['key' => 'privacy'] + $link]]);
        $this->assertRefused('navigation.links.1.key', ['links' => [$link, $link]]);
        $this->assertRefused('navigation.links.0.label', ['links' => [['label' => 'Guide'] + $link]]);
        $this->assertRefused('navigation.links.0.label', ['links' => [array_diff_key($link, ['label' => 1])]]);
        $this->assertRefused('navigation.links.0.path', ['links' => [array_diff_key($link, ['path' => 1])]]);
        foreach (['javascript:alert(1)', 'http://example.org/guide', '//example.org', 'guide', 'https://user:pw@example.org/', '/a b', ''] as $path) {
            $this->assertRefused('navigation.links.0.path', ['links' => [['path' => $path] + $link]]);
        }
        $this->assertRefused('navigation.links.0.audience', ['links' => [['audience' => 'everyone'] + $link]]);
        $this->assertRefused('navigation.links.0.audience', ['links' => [['audience' => ['all']] + $link]]);
    }

    public function testEveryAudienceIsAccepted(): void
    {
        foreach (Navigation::AUDIENCES as $audience) {
            $this->assertSame([], $this->problems(['links' => [['key' => 'guide', 'label' => 'nav.guide', 'path' => '/r/guide', 'audience' => $audience]]]), $audience);
        }
    }

    /** A language with the engine's words and $extra. */
    private function langWith(array $extra): Lang
    {
        $dir = sys_get_temp_dir() . '/rf_nav_' . bin2hex(random_bytes(4));
        mkdir("$dir/engine", 0777, true);
        mkdir("$dir/navrealm");
        copy(dirname(__DIR__, 2) . '/lang/engine/en.php', "$dir/engine/en.php");
        file_put_contents("$dir/navrealm/en.php", '<?php return ' . var_export($extra, true) . ';');
        $lang = new Lang('navrealm', 'en', $dir);
        foreach (["$dir/engine/en.php", "$dir/navrealm/en.php"] as $f) {
            unlink($f);
        }
        rmdir("$dir/engine");
        rmdir("$dir/navrealm");
        rmdir($dir);
        return $lang;
    }
}
