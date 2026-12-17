<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\Hooks;
use RealmForge\Core\ModuleError;
use RealmForge\Core\Modules;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;

require_once __DIR__ . '/CombatTest.php'; // FixedRandom
require_once __DIR__ . '/ModuleImagesTest.php'; // copy() and remove() for a folder

/**
 * The `footer.links` hook (docs/MODULES.md, #188), with the fixtures tests/modules/footera and footerb: the links modules add,
 * the context (the signed-in player, or null for a visitor), the owner each link keeps, a module on API 1 refused, a module
 * switched off, and a handler that removes a link. The page itself is in FooterLinksPageTest.
 */
final class FooterLinksTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const FIXTURES = __DIR__ . '/../modules';
    private const ANN = ['user_id' => 7, 'username' => 'ann'];

    private Clock $clock;
    /** One folder for the whole class: a module's class is declared once per process, from the first path it loads from. */
    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$dir = sys_get_temp_dir() . '/rf_footer_' . bin2hex(random_bytes(4));
    }

    public static function tearDownAfterClass(): void
    {
        ModuleImagesTest::remove(self::$dir);
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        $db = $this->db();
        foreach (['rounds', 'users', 'modules'] as $table) {
            $db->execute("DELETE FROM $table");
        }
        $db->execute("DELETE FROM schema_migrations WHERE name LIKE 'module/%'");
        $this->clock = new Clock(self::T0);
        foreach (['footera', 'footerb'] as $name) {
            ModuleImagesTest::copy(self::FIXTURES . "/$name", self::$dir . "/$name");
        }
    }

    private function modules(): Modules
    {
        return new Modules($this->db(), $this->clock, ['modules' => ['dir' => self::$dir, 'verify' => false]], 'empire', 'test');
    }

    private function game(): Game
    {
        return new Game($this->db(), new ConfigRuleset(require __DIR__ . '/../rulesets/test.php'), static::$config, $this->clock, new FixedRandom());
    }

    /** Install and switch on the fixtures. @param list<string> $names */
    private function enable(array $names = ['footera', 'footerb']): void
    {
        $m = $this->modules();
        foreach ($names as $name) {
            $m->install($name);
            $m->enable($name);
        }
    }

    /** The footer links the game's hooks give, as [path, label, owner]. @param ?array<string,mixed> $player @return list<array{0:string,1:string,2:string}> */
    private function links(Game $game, ?array $player): array
    {
        return array_map(static fn(array $o): array => [$o[0][0], $o[0][1], $o[1]], $game->hooks()->applyOwned('footer.links', [], ['player' => $player]));
    }

    public function testTheHookIsAFilterThatCameInModuleApi2(): void
    {
        $this->assertSame('filter', Hooks::CORE['footer.links'] ?? null);
        $this->assertSame(2, Hooks::since('footer.links'));
        $this->assertSame(1, Hooks::since('nav.links'), 'the bar\'s hook is unchanged');
        $this->assertTrue(isset($this->game()->hooks()->points()['footer.links']), 'the game has the point');
        $this->assertSame([], $this->links($this->game(), null), 'no module, no links');
    }

    public function testModulesAddFootersLinksWithTheContextAndKeepTheirOwnerKey(): void
    {
        $this->enable();
        $game = $this->game();
        $this->assertSame(['footera', 'footerb'], array_keys($this->modules()->boot($game)));
        $this->assertSame([['/m/footera', 'Rules & <terms>', 'footera'], ['/m/footera/visitor', 'Visitor', 'footera'], ['/m/footerb', 'Second', 'footerb']],
            $this->links($game, null), 'a visitor: the context\'s player is null');
        $this->assertSame([['/m/footera', 'Rules & <terms>', 'footera'], ['/m/footera/player', 'Player ann', 'footera'], ['/m/footerb', 'Second', 'footerb']],
            $this->links($game, self::ANN), 'a signed-in player');
        $this->assertSame(['footera', 'footerb'], $game->hooks()->owners('footer.links'));
        $this->assertSame([['/m/footera/menu', 'Menu A']], $game->hooks()->apply('nav.links', []), 'the bar\'s hook does not see the footer\'s links');
        $this->assertSame(['footera'], $game->hooks()->owners('nav.links'));
    }

    public function testAnApi1ModuleNamingTheHookIsRefusedAndNotLoaded(): void
    {
        $this->enable();
        $file = self::$dir . '/footerb/module.json';
        $manifest = json_decode((string)file_get_contents($file), true);
        file_put_contents($file, json_encode(['api' => 1] + $manifest, JSON_PRETTY_PRINT));
        $m = $this->modules();
        $this->assertSame(['hooks[0]: footer.links came in module API 2, so the module must say "api": 2 to use it'], $m->manifest('footerb')[1]);
        $game = $this->game();
        $log = ini_set('error_log', '/dev/null');
        $this->assertSame(['footera'], array_keys($m->boot($game)), 'footerb is not loaded');
        ini_set('error_log', (string)$log);
        $this->assertSame([['/m/footera', 'Rules & <terms>', 'footera'], ['/m/footera/visitor', 'Visitor', 'footera']], $this->links($game, null));
        $this->assertSame(['footera'], $game->hooks()->owners('footer.links'));

        $m->disable('footerb');
        $m->uninstall('footerb', true);
        $e = $this->assertThrows(ModuleError::class, fn() => $m->install('footerb'));
        $this->assertContains('footer.links came in module API 2', $e->getMessage());
    }

    public function testASwitchedOffModulesLinksAreGone(): void
    {
        $this->enable();
        $this->modules()->disable('footerb');
        $game = $this->game();
        $this->assertSame(['footera'], array_keys($this->modules()->boot($game)));
        $this->assertSame(['/m/footera', '/m/footera/visitor'], array_column($this->links($game, null), 0));
        $this->assertSame(['footera'], $game->hooks()->owners('footer.links'), 'its key leaves the admin\'s page too');

        $this->modules()->disable('footera');
        $game = $this->game();
        $this->assertSame([], $this->modules()->boot($game));
        $this->assertSame([], $this->links($game, null));
        $this->assertSame([], $game->hooks()->owners('footer.links'));
    }

    public function testAHandlerThatRemovesALinkTakesItOutAndAnotherOneOwnsWhatItChanged(): void
    {
        $hooks = new Hooks();
        $hooks->add('footer.links', static fn(array $l): array => [...$l, ['/m/a', 'A'], ['/m/b', 'B']], 10, 'a');
        $hooks->add('footer.links', static fn(array $l): array => array_values(array_filter($l, static fn(array $x): bool => $x[0] !== '/m/b')), 20, 'filter');
        $hooks->add('footer.links', static fn(array $l): array => [...$l, ['/m/c', 'C']], 30, 'c');
        $this->assertSame([[['/m/a', 'A'], 'a'], [['/m/c', 'C'], 'c']], $hooks->applyOwned('footer.links', []), 'B is gone');
        $hooks->add('footer.links', static function (): never { throw new \RuntimeException('broken'); }, 40, 'broken');
        $log = ini_set('error_log', '/dev/null');
        $this->assertSame([[['/m/a', 'A'], 'a'], [['/m/c', 'C'], 'c']], $hooks->applyOwned('footer.links', []), 'a broken handler is skipped');
        ini_set('error_log', (string)$log);
    }
}
