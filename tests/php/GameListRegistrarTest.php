<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\CurlListTransport;
use RealmForge\Core\GameListRegistrar;
use RealmForge\Core\GameListSettings;
use RealmForge\Core\ListReply;
use RealmForge\Core\ListTransport;
use RealmForge\Core\Settings;
use RealmForge\Core\StreamListTransport;
use RealmForge\Version;

/** A ListTransport that sends nothing: it records each call and answers from a queue (or one fixed reply). */
final class FakeListTransport implements ListTransport
{
    /** @var list<array{url:string, body:string, headers:list<string>, timeout:int}> */
    public array $calls = [];
    /** @var list<ListReply|\Throwable> */
    public array $replies = [];
    public ListReply $default;

    public function __construct()
    {
        $this->default = new ListReply(200, '{"ok":true,"status":"updated","name":"Hearthvale"}');
    }

    public function answer(int $status, string $body): void
    {
        $this->replies[] = new ListReply($status, $body);
    }

    public function post(string $url, string $body, array $headers, int $timeout): ListReply
    {
        $this->calls[] = ['url' => $url, 'body' => $body, 'headers' => $headers, 'timeout' => $timeout];
        $reply = array_shift($this->replies) ?? $this->default;
        if ($reply instanceof \Throwable) {
            throw $reply;
        }
        return $reply;
    }
}

/**
 * The game telling the game list about itself (docs/GAME_LIST.md, #199): when it registers and unregisters, what it sends, how it reads
 * each kind of answer, what it keeps, and the two real transports against a local stand-in list. Needs the test database server.
 */
final class GameListRegistrarTest extends DbTestCase
{
    private const LIST = 'https://games.dragonsys.org';
    private const GAME = 'https://rf.dragonroost.org';
    private const OFF = ['enabled' => false, 'description' => 'D', 'show_players' => true, 'address' => self::LIST];
    private const ON = ['enabled' => true, 'description' => 'D', 'show_players' => true, 'address' => self::LIST];

    private function registrar(FakeListTransport $transport, string $appUrl = self::GAME, int $now = 1_800_000_000): GameListRegistrar
    {
        $clock = new Clock($now);
        return new GameListRegistrar($this->db(), $clock, $transport, new GameListSettings($this->db(), $clock), $appUrl);
    }

    /** What the admin is told about the last result. */
    private function said(GameListRegistrar $r): string
    {
        $last = $r->last();
        $this->assertTrue($last !== null, 'a result is kept');
        return $last === null ? '' : GameListRegistrar::describe($last);
    }

    public function testItRegistersWhenTheListingIsOnAndUnregistersWhenItIsOff(): void
    {
        $t = new FakeListTransport();
        $r = $this->registrar($t);

        $this->assertSame(null, $r->afterSave(self::OFF, self::OFF), 'off to off: nothing');
        $this->assertSame([], $t->calls);

        $this->assertSame('register', $r->afterSave(self::OFF, self::ON)['action'] ?? null, 'turned on: register');
        $this->assertSame('register', $r->afterSave(self::ON, self::ON)['action'] ?? null, 'saved while on: register');
        $this->assertSame(['https://games.dragonsys.org/register', 'https://games.dragonsys.org/register'], array_column($t->calls, 'url'));

        $this->assertSame('unregister', $r->afterSave(self::ON, self::OFF)['action'] ?? null, 'turned off: unregister');
        $this->assertSame('https://games.dragonsys.org/unregister', $t->calls[2]['url']);
        $this->assertCount(3, $t->calls);

        // turned off and moved to another list at once: it leaves the list it was on
        $other = ['address' => 'https://other.example.org'] + self::OFF;
        $r->afterSave(self::ON, $other);
        $this->assertSame('https://games.dragonsys.org/unregister', $t->calls[3]['url']);

        // moved to another list while on: it registers there
        $r->afterSave(self::ON, ['address' => 'https://other.example.org'] + self::ON);
        $this->assertSame('https://other.example.org/register', $t->calls[4]['url']);

        // "on" with no description is not listed (the form never saves that, but the rule is the listing's)
        $this->assertSame(null, $r->afterSave(self::OFF, ['description' => ''] + self::ON));
        $this->assertCount(5, $t->calls);
    }

    public function testTheRequestHasOnlyTheGamesAddress(): void
    {
        $t = new FakeListTransport();
        $this->registrar($t, 'https://rf.dragonroost.org/')->register(self::LIST . '/');
        $this->assertCount(1, $t->calls);
        $call = $t->calls[0];
        $this->assertSame('https://games.dragonsys.org/register', $call['url'], 'no double slash');
        $this->assertSame('url=https%3A%2F%2Frf.dragonroost.org', $call['body'], 'the address with no closing slash, and nothing else');
        $this->assertSame(10, $call['timeout']);
        $this->assertSame(['User-Agent: RealmForge/' . Version::VERSION . ' (+https://rf.dragonroost.org)', 'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded'], $call['headers'], 'no cookie, no token, no key');

        $this->registrar($t)->unregister(self::LIST);
        $this->assertSame('https://games.dragonsys.org/unregister', $t->calls[1]['url']);
        $this->assertSame('url=https%3A%2F%2Frf.dragonroost.org', $t->calls[1]['body']);
    }

    public function testNothingIsSentWithoutAGoodAddressOrOverPlainHttp(): void
    {
        $t = new FakeListTransport();
        foreach (['' => 'app.url is set', 'http://rf.dragonroost.org' => 'app.url is not an https', 'rf.dragonroost.org' => 'app.url is not an https',
            'https://rf.dragonroost.org/play' => 'app.url is not an https'] as $appUrl => $why) {
            $result = $this->registrar($t, (string)$appUrl)->register(self::LIST);
            $this->assertSame(['skipped', false], [$result['kind'], $result['ok']], "app.url '$appUrl'");
            $this->assertContains($why, (string)$result['error']);
        }
        $this->assertSame([], $t->calls, 'nothing was sent');
        $this->assertContains('app.url', (string)$this->registrar($t, '')->skipReason());
        $this->assertSame(null, $this->registrar($t)->skipReason());
        $this->assertSame(self::GAME, $this->registrar($t, self::GAME . '/')->gameUrl());

        // plain http only to a list on this computer
        foreach (['http://games.dragonsys.org', 'http://lists.example.org:8080', 'ftp://games.dragonsys.org', 'games.dragonsys.org'] as $list) {
            $result = $this->registrar($t)->register($list);
            $this->assertSame('skipped', $result['kind'], "refused: $list");
            $this->assertContains('https://', (string)$result['error']);
        }
        $this->assertSame([], $t->calls);
        foreach (['http://127.0.0.1:8080', 'http://localhost:3000', 'http://list.localhost', 'http://games.test'] as $list) {
            $this->registrar($t)->register($list);
        }
        $this->assertSame(['http://127.0.0.1:8080/register', 'http://localhost:3000/register', 'http://list.localhost/register',
            'http://games.test/register'], array_column($t->calls, 'url'), 'a list on this computer may be plain http');
    }

    public function testEachKindOfAnswerIsReadAndKept(): void
    {
        $t = new FakeListTransport();
        $r = $this->registrar($t);
        $when = gmdate('Y-m-d H:i', 1_800_000_000) . ' UTC';

        $t->answer(201, '{"ok":true,"status":"added","name":"Hearthvale"}');
        $added = $r->register(self::LIST);
        $this->assertSame(['register', true, 'answered', 'added', 'Hearthvale', null], [$added['action'], $added['ok'], $added['kind'],
            $added['status'], $added['name'], $added['error']]);
        $this->assertSame($added, $r->last() ?? [], 'kept as it was');
        $this->assertSame("Listed on games.dragonsys.org (added $when).", $this->said($r));

        $t->answer(200, '{"ok":true,"status":"updated","name":"Hearthvale"}');
        $r->register(self::LIST);
        $this->assertSame("Listed on games.dragonsys.org (updated $when).", $this->said($r));

        foreach ([[422, 'The listing is not valid: "name" is missing.'], [404, 'The game\'s listing answers 404.'], [429, 'Too many requests. Try again in a few minutes.'],
            [400, 'That is not an address the list can read.'], [502, 'The game could not be read.'], [503, 'The list is full.']] as [$status, $why]) {
            $t->answer($status, json_encode(['ok' => false, 'error' => $why], JSON_THROW_ON_ERROR));
            $refused = $r->register(self::LIST);
            $this->assertSame([false, 'refused', null, $why], [$refused['ok'], $refused['kind'], $refused['status'], $refused['error']], "HTTP $status");
            $this->assertSame("The list refused it: $why ($when).", $this->said($r));
        }

        // an ok:false with no reason says the HTTP status
        $t->answer(422, '{"ok":false}');
        $this->assertSame('HTTP 422', $r->register(self::LIST)['error']);

        // no answer at all, or one that is not what the list says
        $t->replies[] = new ListReply(0, '', 'it did not answer within 10 seconds');
        $gone = $r->register(self::LIST);
        $this->assertSame(['unreachable', false, 'it did not answer within 10 seconds'], [$gone['kind'], $gone['ok'], $gone['error']]);
        $this->assertSame("Could not reach the list: it did not answer within 10 seconds ($when).", $this->said($r));
        $t->replies[] = new \RuntimeException('transport broke');
        $this->assertSame('transport broke', $r->register(self::LIST)['error'], 'a transport that throws is an unreachable list');
        foreach ([[200, '<html>Welcome</html>'], [200, ''], [502, 'Bad gateway'], [200, '[1,2]'], [200, '{"ok":"yes"}'], [200, '"ok"'],
            [200, '{"ok":true}'], [200, '{"ok":true,"status":"removed"}'], [204, '{"ok":true,"status":"added"}'], [500, '{"ok":true,"status":"added"}']] as [$status, $body]) {
            $t->answer($status, $body);
            $odd = $r->register(self::LIST);
            $this->assertSame(['unreachable', false], [$odd['kind'], $odd['ok']], "HTTP $status $body");
            $this->assertContains('HTTP ' . $status, (string)$odd['error']);
        }

        // unregister has its own statuses
        foreach (['removed' => "Removed from games.dragonsys.org ($when).",
            'still-listed' => "games.dragonsys.org still lists the game, because its listing still answers ($when).",
            'not-listed' => "The game was not on games.dragonsys.org ($when)."] as $status => $text) {
            $t->answer(200, json_encode(['ok' => true, 'status' => $status], JSON_THROW_ON_ERROR));
            $done = $r->unregister(self::LIST);
            $this->assertSame([true, 'unregister', $status], [$done['ok'], $done['action'], $done['status']]);
            $this->assertSame($text, $this->said($r));
        }
        $t->answer(200, '{"ok":true,"status":"added"}');
        $this->assertSame('unreachable', $r->unregister(self::LIST)['kind'], 'a register status is not an unregister answer');
        $t->answer(502, '{"ok":false,"error":"The game could not be read."}');
        $this->assertSame('refused', $r->unregister(self::LIST)['kind']);
    }

    public function testTheListsTextIsCleanedAndCut(): void
    {
        $t = new FakeListTransport();
        $r = $this->registrar($t);
        $t->answer(422, json_encode(['ok' => false, 'error' => "  Line one\r\n\tline two \u{202E}reversed\x07 <b>bold</b> \xC3\x28  "], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        $this->assertSame("Line one line two reversed <b>bold</b> \u{FFFD}(", $r->register(self::LIST)['error'], 'one line, no control or direction characters');
        $t->replies[] = new ListReply(0, '', "bad \xC3\x28 bytes");
        $this->assertContains('bad ', (string)$r->register(self::LIST)['error'], 'bad UTF-8 is made safe');
        $t->answer(422, json_encode(['ok' => false, 'error' => str_repeat('é', 400)], JSON_THROW_ON_ERROR));
        $this->assertSame(300, mb_strlen($r->register(self::LIST)['error']), 'cut to 300 characters');
        $t->answer(201, json_encode(['ok' => true, 'status' => 'added', 'name' => str_repeat('n', 200)], JSON_THROW_ON_ERROR));
        $this->assertSame(80, mb_strlen($r->register(self::LIST)['name']));
        $t->answer(201, json_encode(['ok' => true, 'status' => 'added', 'name' => ['x']], JSON_THROW_ON_ERROR));
        $this->assertSame(null, $r->register(self::LIST)['name'], 'a name that is not text is dropped');
    }

    public function testTheResultIsKeptApartFromTheChoicesAndSurvivesAReset(): void
    {
        $this->db()->execute('DELETE FROM settings WHERE name IN (:a, :b)', ['a' => GameListRegistrar::NAME, 'b' => GameListSettings::NAME]);
        $t = new FakeListTransport();
        $r = $this->registrar($t);
        $this->assertSame(null, $r->last(), 'nothing yet');

        $settings = new GameListSettings($this->db(), new Clock(1_700_000_000));
        $settings->save(['enabled' => '1', 'description' => 'Kept']);
        $r->register(self::LIST);
        $this->assertSame(1_700_000_000, $settings->updatedAt(), 'the listing\'s updated_at moves only with the choices');
        $this->assertSame(1_800_000_000, $r->last()['at'] ?? null);

        (new Settings($this->db(), new Clock(1_800_000_000)))->reset();
        $this->assertSame('register', $r->last()['action'] ?? null, 'the Settings reset keeps it');

        foreach (['not json', '[]', '{"action":"register"}', '{"action":"dance","at":1,"list":"x","ok":true,"kind":"answered"}',
            '{"action":"register","at":"1","list":"x","ok":true,"kind":"answered"}', '{"action":"register","at":1,"list":"x","ok":true,"kind":"magic"}'] as $junk) {
            $this->db()->execute('UPDATE settings SET value = :v WHERE name = :n', ['n' => GameListRegistrar::NAME, 'v' => $junk]);
            $this->assertSame(null, $r->last(), "not whole: $junk");
        }
    }

    public function testTheTransportsPostAndReadTheAnswerFromALocalList(): void
    {
        $list = new FakeList();
        $list->start();
        try {
            $transports = [new StreamListTransport()];
            if (extension_loaded('curl')) {
                $transports[] = new CurlListTransport();
            }
            $this->assertSame($transports[count($transports) - 1]::class, GameListRegistrar::defaultTransport()::class, 'curl when it is loaded');
            foreach ($transports as $transport) {
                $name = $transport::class;
                $list->forget();
                $list->answer(201, '{"ok":true,"status":"added","name":"X"}');
                $reply = $transport->post($list->address() . '/register', 'url=https%3A%2F%2Fa.org', ['User-Agent: T/1 (+https://a.org)', 'Accept: application/json',
                    'Content-Type: application/x-www-form-urlencoded'], 5);
                $this->assertSame([201, '{"ok":true,"status":"added","name":"X"}', null], [$reply->status, $reply->body, $reply->error], $name);
                $got = $list->requests();
                $this->assertCount(1, $got, $name);
                $this->assertSame(['POST', '/register', 'url=https%3A%2F%2Fa.org'], [$got[0]['method'], $got[0]['path'], $got[0]['body']], $name);
                $this->assertSame('T/1 (+https://a.org)', $got[0]['headers']['user-agent'] ?? '', $name);
                $this->assertSame('application/x-www-form-urlencoded', $got[0]['headers']['content-type'] ?? '', $name);
                $this->assertFalse(isset($got[0]['headers']['cookie']), "$name: no cookie");

                // a refusal is an answer, with its body
                $list->answer(422, '{"ok":false,"error":"No."}');
                $reply = $transport->post($list->address() . '/register', 'url=x', [], 5);
                $this->assertSame([422, '{"ok":false,"error":"No."}'], [$reply->status, $reply->body], $name);

                // no redirect is followed
                $list->forget();
                $list->answer(302, 'moved', ['location' => $list->address() . '/elsewhere']);
                $reply = $transport->post($list->address() . '/register', 'url=x', [], 5);
                $this->assertSame([302, null], [$reply->status, $reply->error], $name);
                $this->assertCount(1, $list->requests(), "$name: the redirect was not followed");

                // a very long answer is cut
                $list->answer(200, str_repeat('a', 100_000), ['type' => 'text/plain']);
                $reply = $transport->post($list->address() . '/register', 'url=x', [], 5);
                $this->assertTrue(strlen($reply->body) <= ListTransport::MAX_BODY, "$name: cut");

                // a list that does not answer in time, and one that is not there
                $list->answer(200, '{}', ['sleep' => 3]);
                $reply = $transport->post($list->address() . '/register', 'url=x', [], 1);
                $this->assertSame(0, $reply->status, $name);
                $this->assertContains('did not answer within 1 seconds', (string)$reply->error, $name);
                $gone = $transport->post(FakeList::deadAddress() . '/register', 'url=x', [], 5);
                $this->assertSame(0, $gone->status, $name);
                $this->assertTrue($gone->error !== null && $gone->error !== '', "$name: says why");
                usleep(2_200_000);   // the slow answer above is still being served; let it finish
            }
        } finally {
            $list->stop();
        }
    }
}
