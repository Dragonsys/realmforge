<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Csrf;
use RealmForge\Core\Lang;
use RealmForge\Core\Session;
use RealmForge\Core\View;

/**
 * The words around founding an empire, the game's notices and the front page are language lines (#369), not text in the
 * templates. With the engine's own wording the pages read as they always did ("realm"); a ruleset whose empires are food
 * stands words them in its own lang file. Renders the templates without a database or a layout.
 */
final class EmpireWordsTest extends TestCase
{
    private const START = 1_800_000_000;

    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/rf_empirewords_' . bin2hex(random_bytes(4));
        mkdir(self::$dir . '/engine', 0777, true);
        mkdir(self::$dir . '/vendor');
        copy(dirname(__DIR__, 2) . '/lang/engine/en.php', self::$dir . '/engine/en.php');
        file_put_contents(self::$dir . '/vendor/en.php', "<?php return ['term.empire' => 'vendor', 'term.empires' => 'vendors',"
            . " 'done.found' => '{name} opens for business. Get cooking.',"
            . " 'found.intro' => 'Pick a name for your stand in {round}. It stays that way all round.',"
            . " 'found.submit' => 'Open my stand',"
            . " 'found.waiting' => 'Your stand is set up in {round}. It opens {starts}, in {wait}.',"
            . " 'messages.realm' => 'City Hall',"
            . " 'messages.empty_notices' => 'City Hall has not written to you yet.',"
            . " 'messages.notices_only' => 'Vendors cannot write to each other; City Hall\\'s notices come here.',"
            . " 'supply.left' => '{left} left at the market today',"
            . " 'home.forging' => 'This city is still being built.',"
            . " 'home.signup' => 'Sign up and open a stand'];");
    }

    public static function tearDownAfterClass(): void
    {
        foreach (['engine', 'vendor'] as $d) {
            @unlink(self::$dir . "/$d/en.php");
            @rmdir(self::$dir . "/$d");
        }
        @rmdir(self::$dir);
    }

    private function view(Lang $lang): View
    {
        return new View(['csrf' => new Csrf(new Session()), 'lang' => $lang, 'player' => null, 'gameName' => 'Test']);
    }

    private function round(): array
    {
        return ['name' => 'Round 7', 'starts_at' => self::START];
    }

    /** @return array<string,mixed> */
    private function foundingData(): array
    {
        return ['flash' => null, 'round' => $this->round(), 'choices' => [], 'closed' => null, 'signup' => false];
    }

    /** @return array<string,mixed> */
    private function noticeData(): array
    {
        $thread = ['thread_id' => 1, 'other_id' => null, 'other' => 'realm', 'subject' => 'Notices', 'last_at' => self::START,
            'count' => 1, 'unread' => 0, 'notices' => true];
        return ['threads' => [$thread], 'names' => [], 'recipients' => [], 'canWrite' => false,
            'thread' => $thread + ['messages' => [['message_id' => 1, 'mine' => false, 'body' => 'Hello', 'sent_at' => self::START]]], 'me' => 'ann'];
    }

    public function testTheEnginesWordsReadAsTheyAlwaysDid(): void
    {
        $lang = new Lang('other', 'en', self::$dir);
        $view = $this->view($lang);

        $this->assertSame('The realm of Annwood is founded. Spend your turns well.', $lang->t('done.found', ['name' => 'Annwood']));
        $this->assertSame('1,200 left in the realm today', $lang->t('supply.left', ['left' => 1200]));

        $found = $view->render('empire/new', $this->foundingData(), null);
        $this->assertContains('<p>Choose a name for your realm in Round 7. You cannot change it later in this round.</p>', $found);
        $this->assertContains('<label for="name">Empire name</label>', $found);
        $this->assertContains('<button type="submit">Found my empire</button>', $found);

        $tournament = $view->render('empire/new', ['signup' => true] + $this->foundingData(), null);
        $this->assertContains('Round 7 is a tournament and starts 15 Jan 2027, 08:00 UTC. Found your empire now: nobody joins after the start, and everyone starts equal.',
            $tournament);

        $waiting = $view->render('empire/waiting', ['flash' => null, 'round' => $this->round(), 'empire' => (object)['name' => 'Annwood'],
            'now' => self::START - 3600], null);
        $this->assertContains('<p>Your realm is founded in Round 7, a tournament. It starts 15 Jan 2027, 08:00 UTC, in 1 hour. Until then nothing runs:'
            . ' your turns, protection and clocks begin with the round, and every empire starts equal.</p>', $waiting);

        $messages = $view->render('empire/messages', $this->noticeData(), null);
        $empty = $view->render('empire/messages', ['threads' => []] + $this->noticeData(), null);
        $this->assertContains('<p>Nothing has come from the realm yet.</p>', $empty);
        $this->assertContains('<td>The realm</td>', $messages);
        $this->assertContains('Players cannot write to each other in this game; what the realm tells you comes here.', $messages);

        $thread = $view->render('empire/message', $this->noticeData(), null);
        $this->assertContains('<h1>Notices</h1>', $thread);
        $this->assertContains('The realm, 15 Jan 2027 08:00 UTC', $thread);

        $home = $view->render('home', ['ruleset' => [], 'playable' => false, 'round' => null, 'pending' => false, 'top' => [],
            'hideColumns' => [], 'titles' => []], null);
        $this->assertContains('<p class="muted">This realm is being forged. Sign-up opens once the first round is ready.</p>', $home);
    }

    public function testARulesetCanWordThemItsOwnWay(): void
    {
        $lang = new Lang('vendor', 'en', self::$dir);
        $view = $this->view($lang);

        $this->assertSame('Annwood opens for business. Get cooking.', $lang->t('done.found', ['name' => 'Annwood']));
        $this->assertSame('1,200 left at the market today', $lang->t('supply.left', ['left' => 1200]));

        $found = $view->render('empire/new', $this->foundingData(), null);
        $this->assertContains('<p>Pick a name for your stand in Round 7. It stays that way all round.</p>', $found);
        $this->assertContains('<button type="submit">Open my stand</button>', $found);
        $this->assertContains('<label for="name">Vendor name</label>', $found, 'a line left alone follows the ruleset\'s term');
        $this->assertNotContains('realm', $found);

        $tournament = $view->render('empire/new', ['signup' => true] + $this->foundingData(), null);
        $this->assertContains('Found your vendor now:', $tournament, 'a line left alone follows the ruleset\'s term');

        $waiting = $view->render('empire/waiting', ['flash' => null, 'round' => $this->round(), 'empire' => (object)['name' => 'Stand'],
            'now' => self::START - 7200], null);
        $this->assertContains('<p>Your stand is set up in Round 7. It opens 15 Jan 2027, 08:00 UTC, in 2 hours.</p>', $waiting);

        $messages = $view->render('empire/messages', $this->noticeData(), null);
        $empty = $view->render('empire/messages', ['threads' => []] + $this->noticeData(), null);
        $this->assertContains('<p>City Hall has not written to you yet.</p>', $empty);
        $this->assertContains('<td>City Hall</td>', $messages);
        $this->assertContains('Vendors cannot write to each other; City Hall&#039;s notices come here.', $messages);
        $this->assertNotContains('realm', $messages);

        $thread = $view->render('empire/message', $this->noticeData(), null);
        $this->assertContains('City Hall, 15 Jan 2027 08:00 UTC', $thread);
        $this->assertNotContains('realm', $thread);
    }

    public function testTheFrontPageOfAGameNotBuiltYetAndOfOneThatIs(): void
    {
        $lang = new Lang('vendor', 'en', self::$dir);
        $view = $this->view($lang);
        $data = ['ruleset' => [], 'round' => null, 'pending' => false, 'top' => [], 'hideColumns' => [], 'titles' => []];

        $this->assertContains('<p class="muted">This city is still being built.</p>', $view->render('home', ['playable' => false] + $data, null));

        $open = $view->render('home', ['playable' => true, 'round' => ['name' => 'Round 7', 'starts_at' => self::START, 'ends_at' => self::START + 86400]]
            + $data, null);
        $this->assertContains('>Sign up and open a stand</a>', $open);

        $plain = $this->view(new Lang('other', 'en', self::$dir))->render('home',
            ['playable' => true, 'round' => ['name' => 'Round 7', 'starts_at' => self::START, 'ends_at' => self::START + 86400]] + $data, null);
        $this->assertContains('>Sign up and found an empire</a>', $plain);
    }
}
