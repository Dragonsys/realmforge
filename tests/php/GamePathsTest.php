<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\GamePaths;
use RealmForge\Core\Navigation;
use RealmForge\Engine\EmpirePaths;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/**
 * A ruleset's own web paths for the game's pages (#206, docs/RULESETS.md#paths): the mapping of an engine path to the ruleset's
 * (the longest prefix wins, placeholders and the query string are carried over), the checks the ruleset schema makes on the
 * `paths` section, and that the top navigation links the mapped pages. The pages themselves are in RulesetPathsPageTest.
 */
final class GamePathsTest extends TestCase
{
    public function testNoMapLeavesEveryPathAsItIs(): void
    {
        $none = GamePaths::none();
        $this->assertFalse($none->mapped());
        foreach (['/empire', '/empire/bank?x=1', '/messages/3', '/rankings', '/', 'https://example.test/empire', 'empire'] as $path) {
            $this->assertSame($path, $none->url($path));
            $this->assertSame($path, $none->engine($path));
        }
        $this->assertSame([], (new ConfigRuleset(require __DIR__ . '/../rulesets/test.php'))->paths(), 'the test ruleset renames nothing');
        $this->assertSame([], (new ConfigRuleset(['paths' => ['empire' => 'empire']] + require __DIR__ . '/../rulesets/test.php'))->paths(),
            'a path mapped to itself is no rename');
    }

    public function testAPrefixIsReplacedAndTheRestFollows(): void
    {
        $p = new GamePaths(['empire' => 'cart']);
        $this->assertTrue($p->mapped());
        $this->assertSame('/cart', $p->url('/empire'));
        $this->assertSame('/cart/bank', $p->url('/empire/bank'));
        $this->assertSame('/cart/offers/12/accept', $p->url('/empire/offers/12/accept'));
        $this->assertSame('/cart/act/send_aid', $p->url('/empire/act/send_aid'));
        $this->assertSame('/cart/bank?a=1&b=2#top', $p->url('/empire/bank?a=1&b=2#top'));
        $this->assertSame('/cart?x=/empire', $p->url('/empire?x=/empire'), 'only the path is changed, not the query');
        $this->assertSame('/cart/', $p->url('/empire/'), 'a trailing slash stays');
        // only whole segments count; other paths are left alone
        foreach (['/empires', '/empire-x/bank', '/messages', '/messages/3', '/rankings', '/admin/empire', '/api/v1/me', '/'] as $path) {
            $this->assertSame($path, $p->url($path), $path);
        }
        // not a path of this site
        foreach (['empire/bank', 'https://example.test/empire', '//empire/bank', ''] as $other) {
            $this->assertSame($other, $p->url($other), "'$other'");
        }
    }

    public function testTheLongestKeyWinsAndPlaceholdersAreCarried(): void
    {
        $p = new GamePaths(['empire' => 'cart', 'empire/actions' => 'cart/street', 'messages' => 'inbox/mail']);
        $this->assertSame('/cart/street', $p->url('/empire/actions'));
        $this->assertSame('/cart/street/foo', $p->url('/empire/actions/foo'));
        $this->assertSame('/cart/street/{page}', $p->url('/empire/actions/{page}'));
        $this->assertSame('/cart/act/{action}', $p->url('/empire/act/{action}'), 'empire/act is no "empire/actions"');
        $this->assertSame('/cart/offers/{id}/accept', $p->url('/empire/offers/{id}/accept'));
        $this->assertSame('/inbox/mail/{id}', $p->url('/messages/{id}'));
        // the order the map is written in does not matter
        $reversed = new GamePaths(['empire/actions' => 'cart/street', 'empire' => 'cart']);
        $this->assertSame('/cart/street/foo', $reversed->url('/empire/actions/foo'));
        $this->assertSame('/cart/war', $reversed->url('/empire/war'));
    }

    public function testEngineIsTheWayBack(): void
    {
        $p = new GamePaths(['empire' => 'cart', 'empire/actions' => 'cart/street', 'messages' => 'inbox']);
        $this->assertSame('/empire', $p->engine('/cart'));
        $this->assertSame('/empire/actions/foo', $p->engine('/cart/street/foo'));
        $this->assertSame('/empire/war', $p->engine('/cart/war'));
        $this->assertSame('/messages/7', $p->engine('/inbox/7'));
        $this->assertSame('/empire/war', $p->engine('/empire/war'), 'an engine path that was not renamed back is taken as it is');
        $this->assertSame('/r/test/page', $p->engine('/r/test/page'));
    }

    public function testRoutePatternsThatMeet(): void
    {
        $this->assertTrue(GamePaths::collides('/a/b', '/a/b'));
        $this->assertTrue(GamePaths::collides('/messages/{id}', '/messages/war'));
        $this->assertTrue(GamePaths::collides('/a/{x}', '/a/{y}'));
        $this->assertFalse(GamePaths::collides('/a/b', '/a/c'));
        $this->assertFalse(GamePaths::collides('/a/b', '/a/b/c'), 'a different number of segments never meets');
        $this->assertFalse(GamePaths::collides('/a/{x}', '/a'));
    }

    public function testTheNavigationLinksTheMappedPages(): void
    {
        $nav = new Navigation(['links' => [['key' => 'war_room', 'label' => 'nav.war_room', 'path' => '/empire/war', 'audience' => 'all']]],
            null, ['/empire/market'], false, new GamePaths(['empire' => 'cart', 'messages' => 'inbox']));
        $links = $nav->links(new \RealmForge\Core\Lang('test'), ['user_id' => 1, 'username' => 'x'], static fn(): bool => true, false,
            [['/empire/bank', 'Bank', 'bankmod'], ['/messages', 'Mail', 'mailmod'], ['/rankings', 'Ranks', 'rankmod']]);
        $by = array_column($links, 'href', 'key');
        $this->assertSame('/cart', $by['empire'], 'the empire link follows the map');
        $this->assertSame('/cart/war', $by['war_room'], 'so does a link the ruleset adds to a game page');
        $this->assertSame('/cart/bank', $by['module:bankmod'], 'and a module link');
        $this->assertSame('/inbox', $by['module:mailmod']);
        $this->assertSame('/rankings', $by['module:rankmod'], 'a page that is not the game\'s stays');
        $this->assertSame('/rankings', $by['rankings']);
        $this->assertSame('/account/tokens', $by['tokens']);
        $off = new Navigation([], null, ['/empire/market'], false, new GamePaths(['empire' => 'cart']));
        $this->assertSame('/cart/war', array_column($off->links(new \RealmForge\Core\Lang('test'), null, static fn(): bool => false, false,
            [['/empire/war', 'War', 'war'], ['/empire/market', 'Market', 'market']]), 'href', 'key')['module:war']);
        $this->assertSame(false, isset(array_column($off->links(new \RealmForge\Core\Lang('test'), null, static fn(): bool => false, false,
            [['/empire/market', 'Market', 'market']]), 'href', 'key')['module:market']), 'a page the ruleset does not use is still left out');
        $this->assertSame([['key' => 'module:mailmod', 'href' => '/inbox', 'label' => 'Mail']],
            $nav->footerLinks([['/messages', 'Mail', 'mailmod']]));
    }

    // ------------------------------------------------------------------ the ruleset's checks

    /** @return list<string> the problems the schema finds when the test ruleset has this `paths` section */
    private static function problems(mixed $paths): array
    {
        $c = require __DIR__ . '/../rulesets/test.php';
        $c['paths'] = $paths;
        return (new RulesetSchema())->validate($c);
    }

    private function refused(string $expected, mixed $paths): void
    {
        $found = self::problems($paths);
        $this->assertTrue($found !== [], 'refused: ' . json_encode($paths));
        $this->assertContains($expected, implode("\n", $found), json_encode($paths) ?: '');
    }

    public function testGoodPathsPassTheSchema(): void
    {
        $this->assertSame([], self::problems(null));
        $this->assertSame([], self::problems([]));
        $this->assertSame([], self::problems(['empire' => 'cart']));
        $this->assertSame([], self::problems(['empire' => 'cart', 'empire/actions' => 'cart/street', 'messages' => 'cart/mail']));
        $this->assertSame([], self::problems(['empire' => 'the-cart-2', 'empire/war' => 'fights/war-room']));
        $this->assertSame([], self::problems(['empire/war' => 'empire/plans', 'empire/plans' => 'empire/war']), 'two pages may swap places');
        $this->assertSame([], self::problems(['empire' => 'empire']), 'a path may be mapped to itself');
    }

    public function testBadPathsAreRefused(): void
    {
        $this->refused('paths must be a list', 'cart');
        $this->refused('paths must be a list', ['cart']);
        // values
        $this->refused('paths.empire must have no slash at either end', ['empire' => '/cart']);
        $this->refused('paths.empire must have no slash at either end', ['empire' => 'cart/']);
        $this->refused('paths.empire must be one or more words of lowercase letters, digits and dashes', ['empire' => 'Cart']);
        $this->refused('paths.empire must be one or more words of lowercase letters, digits and dashes', ['empire' => 'ca_rt']);
        $this->refused('paths.empire must be one or more words of lowercase letters, digits and dashes', ['empire' => 'car t']);
        $this->refused('paths.empire must be one or more words of lowercase letters, digits and dashes', ['empire' => 'cart//street']);
        $this->refused('paths.empire must be one or more words of lowercase letters, digits and dashes', ['empire' => 'cart/{id}']);
        $this->refused('paths.empire must be one or more words of lowercase letters, digits and dashes', ['empire' => 'cart.html']);
        $this->refused('paths.empire must be a path as text', ['empire' => '']);
        $this->refused('paths.empire must be a path as text', ['empire' => 5]);
        // keys
        $this->refused('paths.rankings is not the start of a game page', ['rankings' => 'top']);
        $this->refused('paths.empire/nope is not the start of a game page', ['empire/nope' => 'x']);
        $this->refused('paths.emp is not the start of a game page', ['emp' => 'x']);
        $this->refused('paths./empire must be an engine path without a slash', ['/empire' => 'cart']);
        $this->refused('paths.empire/ must be an engine path without a slash', ['empire/' => 'cart']);
        $this->refused('paths.empire/offers/{id} must not hold a placeholder', ['empire/offers/{id}' => 'x']);
        $this->refused('paths.messages/{id} must not hold a placeholder', ['messages/{id}' => 'x']);
    }

    public function testReservedFirstSegmentsAreRefused(): void
    {
        foreach (['admin', 'api', 'setup', 'assets', 'ruleset', 'module', 'modules', 'login', 'logout', 'register', 'rankings', 'round',
            'news', 'map', 'privacy', 'm', 'r', 'account', 'hall-of-fame', 'signup', 'cron'] as $word) {
            $this->refused("paths.empire starts with '$word', which the engine uses", ['empire' => $word]);
            $this->refused("paths.empire starts with '$word'", ['empire' => "$word/cart"]);
        }
        $this->assertSame([], self::problems(['empire' => 'cart/admin']), 'only the first segment is reserved');
    }

    public function testPathsThatWouldMeetAreRefused(): void
    {
        $this->refused('would serve /empire/plans and /empire/war at the same address (/cart)',
            ['empire/war' => 'cart', 'empire/plans' => 'cart']);
        $this->refused('/empire/bank and /empire/offers at the same address', ['empire/bank' => 'shop', 'empire/offers' => 'shop']);
        $this->refused('/empire/plans and /empire/war at the same address (/empire/plans)', ['empire/war' => 'empire/plans']);
        $this->refused('/empire and /messages at the same address (/messages)', ['empire' => 'messages']);
        // a mapped path under /messages/{id} would be taken for a message
        $this->refused('/empire/war and /messages/{id} at the same address', ['empire/war' => 'messages/war']);
        // a mapped path under /empire/act/{action} the same
        $this->refused('/empire/act/{action} and /empire/war at the same address', ['empire/war' => 'empire/act/war']);
        $this->assertSame([], self::problems(['empire/war' => 'cart/war', 'empire/plans' => 'cart/plans']));
    }

    /** No engine template writes a game path by hand: a link, form action or back field goes through `$paths->url()`. */
    public function testNoTemplateWritesAGamePathByHand(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src/Views'));
        $seen = 0;
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $seen++;
            foreach (file($file->getPathname()) ?: [] as $n => $line) {
                $this->assertSame(0, preg_match('~(?:href|action|formaction|value)=["\']\s*["\']?/(?:empire|messages)|\'back\'\s*=>\s*\'/(?:empire|messages)~', $line),
                    $file->getFilename() . ':' . ($n + 1) . ' writes a game path by hand: ' . trim($line));
            }
        }
        $this->assertTrue($seen > 20, 'found the templates');
    }

    /** The guard behind GamePaths::RESERVED: every first segment the core registers, and the engine's own links, are in it. */
    public function testEveryCorePathIsReserved(): void
    {
        $code = (string)file_get_contents(dirname(__DIR__, 2) . '/src/Core/App.php');
        $this->assertTrue(preg_match_all('~\$router->(?:get|post)\(\'/([^/\'{]*)~', $code, $m) > 20, 'found the core routes');
        $first = array_values(array_unique(array_filter($m[1], static fn(string $s): bool => $s !== '')));
        foreach ($first as $segment) {
            $this->assertTrue(in_array($segment, GamePaths::RESERVED, true), "/$segment is a core path and must be in GamePaths::RESERVED");
        }
        foreach (Navigation::ENGINE as $key => [$path]) {
            if ($key !== 'empire') {
                $this->assertTrue(in_array(GamePaths::segments($path)[0], GamePaths::RESERVED, true), $path);
            }
        }
        foreach ([\RealmForge\Core\Modules::ASSET_ROUTE, \RealmForge\Core\RulesetAssets::ROUTE, \RealmForge\Core\Themes::ROUTE,
            \RealmForge\Core\GameListing::PATH, '/m/x', '/r/x', '/webcron.php', '/cron'] as $path) {
            $this->assertTrue(in_array(GamePaths::segments($path)[0], GamePaths::RESERVED, true), $path);
        }
        // no game path starts with a reserved word, so the default paths are never refused
        foreach (EmpirePaths::paths() as $path) {
            $this->assertFalse(in_array(GamePaths::segments($path)[0], GamePaths::RESERVED, true), $path);
        }
    }
}
