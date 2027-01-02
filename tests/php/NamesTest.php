<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Lang;
use RealmForge\Core\Rulesets;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetSchema;

/**
 * Names for things and pages (docs/ENGINE_PLAN.md 0.4.0 part 7, batch 2, #59): `term.*` and `page.*` in the language files,
 * a ruleset's own words over the engine's, the engine's as the fallback, and the scan that keeps the player views from
 * hard-coding one of them. No database needed.
 */
final class NamesTest extends TestCase
{
    /**
     * Literals the view scan lets through, by view file (relative to src/Views): a text that has to say one of the engine's
     * names as it is. None today; add one here, with the reason, only where a term is not a name for the thing the
     * ruleset renames.
     * @var array<string,list<string>>
     */
    private const ALLOWED = [];

    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/rf_names_' . bin2hex(random_bytes(4));
        mkdir(self::$dir . '/engine', 0777, true);
        mkdir(self::$dir . '/realms');
        mkdir(self::$dir . '/pacts');
        mkdir(self::$dir . '/planets');
        copy(dirname(__DIR__, 2) . '/lang/engine/en.php', self::$dir . '/engine/en.php');
        file_put_contents(self::$dir . '/realms/en.php', "<?php return ['term.empire' => 'realm', 'term.empires' => 'realms',"
            . " 'term.alliance' => 'order', 'term.alliances' => 'orders', 'page.war' => 'Marches', 'page.diplomacy' => 'Embassy',"
            . " 'page.hall_of_fame' => 'Roll of honour', 'name.peace' => 'Peace treaty'];");
        // a ruleset that calls its treaties pacts and names each type in full
        file_put_contents(self::$dir . '/pacts/en.php', "<?php return ['term.treaty' => 'pact', 'term.treaties' => 'pacts',"
            . " 'name.peace' => 'Peace pact', 'name.pact' => 'Shield pact', 'name.league' => 'Valley league'];");
        // a space ruleset: the land is planets, and the unit is a planet
        file_put_contents(self::$dir . '/planets/en.php', "<?php return ['term.land' => 'planets', 'term.acre' => 'planet', 'term.acres' => 'planets'];");
    }

    public static function tearDownAfterClass(): void
    {
        foreach (['engine', 'realms', 'pacts', 'planets'] as $d) {
            @unlink(self::$dir . "/$d/en.php");
            @rmdir(self::$dir . "/$d");
        }
        @rmdir(self::$dir);
    }

    public function testARulesetThatNamesNothingSpeaksInTheEnginesWords(): void
    {
        $lang = new Lang('norename', 'en', self::$dir);
        $this->assertSame(['empire', 'Empire', 'an empire', 'empires', 'alliance', 'treaties'],
            [$lang->term('empire'), $lang->term('empire', true), $lang->aTerm('empire'), $lang->term('empires'), $lang->term('alliance'),
                $lang->term('treaties')]);
        $this->assertSame(['Empire', 'My empire', 'Your empire', 'Found your empire', 'War', 'Day plans', 'Diplomacy', 'Market', 'Bank',
            'Offers', 'Actions', 'Messages', 'Rankings', 'News', 'Round', 'Hall of Fame', 'API tokens', 'Preferences', 'Privacy'],
            array_map($lang->page(...), ['empire', 'my_empire', 'your_empire', 'found', 'war', 'plans', 'diplomacy', 'market', 'bank',
                'offers', 'actions', 'messages', 'rankings', 'news', 'round', 'hall_of_fame', 'tokens', 'preferences', 'privacy']));
        $this->assertSame('You have no empire in this round yet.', $lang->t('error.no_empire'));
        $this->assertSame('You already have an empire in this round.', $lang->t('error.has_empire'));
        $this->assertSame('An empire name is 3 to 32 letters, digits, spaces, dots, dashes or apostrophes.', $lang->t('error.bad_empire_name'));
        $this->assertSame('An alliance name is 3 to 32 letters, digits, spaces, dots, dashes or apostrophes, and a tag is 2 to 5 letters or digits.',
            $lang->t('error.bad_alliance_name'));
        $this->assertSame('Top empires', $lang->t('hall.empire'));
        $this->assertSame('Ann offers you a Peace. Answer on the Diplomacy page.', $lang->t('news.treaty_offered',
            ['empire' => 'Ann', 'type' => 'peace']), 'the engine adds no word after a treaty\'s name: a ruleset names it in full');
        $this->assertSame('Past rounds are in the Hall of Fame.', $lang->t('round.past_link'));
    }

    public function testARulesetRenamesThemAndTheEngineFillsTheRest(): void
    {
        $lang = new Lang('realms', 'en', self::$dir);
        $this->assertSame(['realm', 'Realm', 'a realm', 'realms', 'order', 'treaty'],
            [$lang->term('empire'), $lang->term('empire', true), $lang->aTerm('empire'), $lang->term('empires'), $lang->term('alliance'),
                $lang->term('treaty')], 'what it does not name stays the engine\'s');
        $this->assertSame(['Realm', 'My realm', 'Marches', 'Embassy', 'Roll of honour', 'Rankings'],
            array_map($lang->page(...), ['empire', 'my_empire', 'war', 'diplomacy', 'hall_of_fame', 'rankings']),
            'the pages that name a term follow it');
        $this->assertSame('You have no realm in this round yet.', $lang->t('error.no_empire'));
        $this->assertSame('You already have a realm in this round.', $lang->t('error.has_empire'), 'the article follows the word');
        $this->assertSame('A realm name is 3 to 32 letters, digits, spaces, dots, dashes or apostrophes.', $lang->t('error.bad_empire_name'));
        $this->assertSame('An order name is 3 to 32 letters, digits, spaces, dots, dashes or apostrophes, and a tag is 2 to 5 letters or digits.',
            $lang->t('error.bad_alliance_name'), 'an before a vowel');
        $this->assertSame('Top realms', $lang->t('hall.empire'));
        $this->assertSame('Ann offers you a Peace treaty. Answer on the Embassy page.', $lang->t('news.treaty_offered',
            ['empire' => 'Ann', 'type' => 'peace']), 'a page name in a sentence');
        $this->assertSame('Train some on the Realm page.', substr($lang->t('error.no_agent', ['op' => 'Scout', 'unit' => 'spy']), -29));
        $this->assertSame('Past rounds are in the Roll of honour.', $lang->t('round.past_link'));
        $this->assertSame('a realm reached the goal', $lang->name('goal', 'reason'), 'a name looked up through name() is filled too');
        $this->assertSame('Round settings', $lang->t('round.page_title'));
        $this->assertSame('{term.empire} is back in the game.', $lang->t('news.empire_returned', ['empire' => '{term.empire}']),
            'a name a player typed is never read as a term');
    }

    public function testAnArticleGoesBeforeAParametersWording(): void
    {
        $lang = new Lang('hearthvale');
        $this->assertSame('an Arrow storm', $lang->t('{a_type}', ['type' => 'volley']), 'an before a vowel, the name looked up');
        $this->assertSame('a Raid', $lang->t('{a_type}', ['type' => 'raid']));
        $this->assertSame('a Shield pact', $lang->t('{a_type}', ['type' => 'pact']), 'a type key becomes its name');
        $this->assertSame('An Arrow storm. A Raid.', $lang->t('{A_type}. {A_other}.', ['type' => 'volley', 'other' => 'Raid']),
            'a capital at the start of a sentence');
        $this->assertSame('an Oath of fealty and a pact', $lang->t('{a_first} and {a_second}',
            ['first' => 'Oath of fealty', 'second' => 'pact']), 'a name a player typed is printed as it is');
        $this->assertSame('a realm and a Raid; A fellowship and an Arrow storm', $lang->t(
            '{a_term.empire} and {a_type}; {A_term.alliance} and {a_op}', ['type' => 'raid', 'op' => 'volley']),
            '{a_term.x} and {A_term.x} work as before, beside the parameters');
        $this->assertSame('Zed Raid', $lang->t('{a_type} {type}', ['a_type' => 'Zed', 'type' => 'raid']),
            'a parameter that is itself called a_type is printed as it is');
        $this->assertSame('a {term.empire} and {a_none} {A_none} {Type}', $lang->t('{a_empire} and {a_none} {A_none} {Type}',
            ['empire' => '{term.empire}', 'type' => 'raid']), 'a name a player typed is never read as a term; the rest stays');
    }

    /** @return array<string,array{0:string,1:string}> the demo's treaty types, as they should read after "a" */
    public static function demoTreaties(): array
    {
        return [
            'peace' => ['peace', 'a Peace treaty'], 'pact' => ['pact', 'a Shield pact'], 'fealty' => ['fealty', 'an Oath of fealty'],
            'league' => ['league', 'a Valley league'], 'charter' => ['charter', 'a Charter'],
        ];
    }

    public function testEveryTreatySentenceReadsWellWithTheDemosNames(): void
    {
        $lang = new Lang('hearthvale');
        foreach (self::demoTreaties() as [$key, $a]) {
            $name = substr($a, strpos($a, ' ') + 1);
            $sentences = [
                'news.treaty_offered' => ["Ann offers you $a. Answer on the Embassy page.", ['empire' => 'Ann']],
                'news.treaty_signed' => ["Ann and Ben signed $a.", ['first' => 'Ann', 'second' => 'Ben']],
                'news.treaty_broken' => ["Ann ended its $name with Ben.", ['empire' => 'Ann', 'other' => 'Ben']],
                'news.treaty_accepted' => ["Ann accepted your $name; it is now in force.", ['empire' => 'Ann']],
                'news.treaty_declined' => ["Ann turned down your $name.", ['empire' => 'Ann']],
                'news.treaty_ended' => ["Ann ended its $name with you.", ['empire' => 'Ann']],
                'news.treaty_lapsed' => ["Ann has fallen: your $name with it is over.", ['empire' => 'Ann']],
                'error.treaty_peace' => ["Your $name with Ben forbids hostile acts. End the treaty first, on the Embassy page.", ['name' => 'Ben']],
                'error.treaty_limit' => ["Ben cannot take another $name: the most allowed is 2.", ['name' => 'Ben', 'max' => 2]],
                'done.propose_treaty' => ["You offered Ben $a.", ['target' => 'Ben']],
            ];
            foreach ($sentences as $k => [$want, $params]) {
                $got = $lang->t($k, $params + ['type' => $key]);
                $this->assertSame($want, $got, "$k with $key");
                $this->assertSame(0, preg_match('/\b(\w+) \1\b/i', $got), "$k with $key has a doubled word: $got");
            }
        }
        $this->assertSame('A Valley league with Ben needs a Peace treaty in force first; it then takes its place.',
            $lang->t('error.treaty_requires', ['name' => 'Ben', 'type' => 'league', 'needs' => 'peace']));
        $this->assertSame('An Oath of fealty with Ben needs a Shield pact in force first; it then takes its place.',
            $lang->t('error.treaty_requires', ['name' => 'Ben', 'type' => 'fealty', 'needs' => 'pact']));
    }

    public function testEveryBattleSentenceGetsTheRightArticle(): void
    {
        $lang = new Lang('hearthvale');
        foreach (['volley' => ['Arrow storm', 'an'], 'raid' => ['Raid', 'a'], 'fire_arrows' => ['Fire arrows', 'a'],
            'march' => ['March', 'a'], 'foray' => ['Foray', 'a']] as $key => [$name, $article]) {
            $p = ['type' => $key, 'attacker' => 'Ann', 'target' => 'Ben', 'units' => '3 Soldier', 'gains' => '1 Hills'];
            $this->assertSame("Ann struck Ben with $article $name.", $lang->t('news.battle', $p), "battle, $key");
            $this->assertSame("Ann attacked you with $article $name and broke through. You lost 3 Soldier; they took 1 Hills.",
                $lang->t('news.attacked', $p), "attacked, $key");
            $this->assertSame("Ann attacked you with $article $name, and your defences held. You lost 3 Soldier.",
                $lang->t('news.attack_held', $p), "held, $key");
        }
    }

    public function testARulesetThatCallsTreatiesPactsGetsNoDoubledWord(): void
    {
        $lang = new Lang('pacts', 'en', self::$dir);
        $this->assertSame('Ann and Ben signed a Shield pact.', $lang->t('news.treaty_signed', ['first' => 'Ann', 'second' => 'Ben', 'type' => 'pact']));
        $this->assertSame('Ann offers you a Peace pact. Answer on the Diplomacy page.', $lang->t('news.treaty_offered',
            ['empire' => 'Ann', 'type' => 'peace']));
        $this->assertSame('Your Shield pact with Ben forbids hostile acts. End the pact first, on the Diplomacy page.',
            $lang->t('error.treaty_peace', ['name' => 'Ben', 'type' => 'pact']));
        $this->assertSame('A Valley league with Ben needs a Peace pact in force first; it then takes its place.',
            $lang->t('error.treaty_requires', ['name' => 'Ben', 'type' => 'league', 'needs' => 'peace']));
        foreach (['news.treaty_offered', 'news.treaty_signed', 'news.treaty_broken', 'news.treaty_accepted', 'news.treaty_declined',
            'news.treaty_ended', 'news.treaty_lapsed', 'error.treaty_peace', 'error.treaty_limit', 'error.treaty_requires',
            'done.propose_treaty'] as $key) {
            $text = $lang->t($key, ['empire' => 'Ann', 'other' => 'Ben', 'first' => 'Ann', 'second' => 'Ben', 'name' => 'Ben',
                'target' => 'Ben', 'max' => 1, 'type' => 'pact', 'needs' => 'peace']);
            $this->assertSame(0, preg_match('/\bpact pact\b/i', $text), "$key says pact twice: $text");
        }
    }

    /**
     * The land and the acre (#171): a ruleset that sets none speaks exactly as the engine always has, one that sets
     * `term.land`, `term.acre` and `term.acres` says its own words, and a number picks the singular or the plural.
     * @return array<string,array{0:string,1:array<string,mixed>,2:string,3:string}> key => [lang key, params, default text, renamed text]
     */
    public static function landTexts(): array
    {
        return [
            'explored' => ['event.explored', ['acres' => 5, 'land_type' => 'plains'],
                'Your scouts claimed 5 acres of Plains.', 'Your scouts claimed 5 planets of Plains.'],
            'explored one' => ['event.explored', ['acres' => 1, 'land_type' => 'plains'],
                'Your scouts claimed 1 acre of Plains.', 'Your scouts claimed 1 planet of Plains.'],
            'order back' => ['news.order_back', ['order' => 'expedition', 'acres' => 12, 'lost' => 3],
                'Your Expedition returned: 12 acres claimed, 3 units lost.', 'Your Expedition returned: 12 planets claimed, 3 units lost.'],
            'order back one' => ['news.order_back', ['order' => 'expedition', 'acres' => 1, 'lost' => 0],
                'Your Expedition returned: 1 acre claimed, 0 units lost.', 'Your Expedition returned: 1 planet claimed, 0 units lost.'],
            'no room' => ['error.no_room', ['building' => 'farm', 'acres' => 4, 'free' => 2],
                'Farm needs 4 free acres and you have 2.', 'Farm needs 4 free planets and you have 2.'],
            'no room one' => ['error.no_room', ['building' => 'farm', 'acres' => 1, 'free' => 0],
                'Farm needs 1 free acre and you have 0.', 'Farm needs 1 free planet and you have 0.'],
            'too little' => ['error.too_little_land', ['land_type' => 'hills', 'have' => 3],
                'You only have 3 acres of Hills.', 'You only have 3 planets of Hills.'],
            'too little one' => ['error.too_little_land', ['land_type' => 'hills', 'have' => 1],
                'You only have 1 acre of Hills.', 'You only have 1 planet of Hills.'],
            'none' => ['error.too_little_land', ['land_type' => 'hills', 'have' => 0],
                'You only have 0 acres of Hills.', 'You only have 0 planets of Hills.'],
            'no market' => ['error.no_market', [], 'This game has no land market.', 'This game has no planets market.'],
            'limit' => ['error.market_limit', ['acres' => 10],
                'You may buy only 10 more acres before your next turn.', 'You may buy only 10 more planets before your next turn.'],
            'limit one' => ['error.market_limit', ['acres' => 1],
                'You may buy only 1 more acre before your next turn.', 'You may buy only 1 more planet before your next turn.'],
            'limit window' => ['error.market_limit_window', ['acres' => 2, 'until' => 1_800_000_000],
                'You may buy only 2 more acres until 15 Jan 08:00 UTC.', 'You may buy only 2 more planets until 15 Jan 08:00 UTC.'],
            'empty' => ['error.market_empty', ['acres' => 7], 'For sale: only 7 acres.', 'For sale: only 7 planets.'],
            'bad type' => ['error.bad_land_type', ['land_type' => 'marsh'],
                'Marsh is not a type you may settle.', 'Marsh is not a type you may settle.'],
            'unsettled' => ['error.not_enough_unsettled', ['have' => 7], 'You have only 7 acres to settle.', 'You have only 7 planets to settle.'],
            'unsettled one' => ['error.not_enough_unsettled', ['have' => 1], 'You have only 1 acre to settle.', 'You have only 1 planet to settle.'],
            'convert' => ['error.nothing_to_convert', ['land_type' => 'hills'],
                'You have no Hills land to change.', 'You have no Hills planets to change.'],
            'settled' => ['done.settle', [], 'You settled your new land.', 'You settled your new planets.'],
            'bought' => ['done.buy_land', [], 'You bought the land.', 'You bought the planets.'],
            'released' => ['done.release_land', [], 'You released the land.', 'You released the planets.'],
            'market feature' => ['round.feature.land_market', [], 'Land market', 'Planets market'],
            'goal name' => ['round_goal.first_land', [], 'First to the land', 'First to the planets'],
            'goal text' => ['round_goal_desc.first_land', [],
                'The first empire to hold the number of acres you set wins the round at once.',
                'The first empire to hold the number of planets you set wins the round at once.'],
            'unsettled name' => ['land_type.unsettled', [], 'Unsettled land', 'Unsettled planets'],
        ];
    }

    public function testARulesetThatNamesNoLandSpeaksAsTheEngineAlwaysHas(): void
    {
        $lang = new Lang('norename', 'en', self::$dir);
        $this->assertSame(['land', 'Land', 'acre', 'acres', 'Acres'], [$lang->term('land'), $lang->term('land', true), $lang->term('acre'),
            $lang->term('acres'), $lang->term('acres', true)]);
        $this->assertSame(['acre', 'acres', 'acres', 'acres', '1 acre', '0 acres', '1,500 acres', '2.50 acres'],
            [$lang->plural(1, 'acre'), $lang->plural(0, 'acre'), $lang->plural(2, 'acre'), $lang->plural(1.5, 'acre'),
                $lang->counted(1, 'acre'), $lang->counted(0, 'acre'), $lang->counted(1500, 'acre'), $lang->counted(2.5, 'acre')]);
        foreach (self::landTexts() as $name => [$key, $params, $default]) {
            $this->assertSame($default, str_starts_with($key, 'land_type.') ? $lang->name(substr($key, 10), 'land_type') : $lang->t($key, $params),
                "$name, as the engine words it");
        }
    }

    public function testARulesetThatRenamesTheLandAndTheAcreSaysItsOwnWords(): void
    {
        $lang = new Lang('planets', 'en', self::$dir);
        $this->assertSame(['planets', 'Planets', 'planet', 'planets', 'Planets'], [$lang->term('land'), $lang->term('land', true),
            $lang->term('acre'), $lang->term('acres'), $lang->term('acres', true)]);
        $this->assertSame(['planet', 'planets', '1 planet', '3 planets'], [$lang->plural(1, 'acre'), $lang->plural(0, 'acre'),
            $lang->counted(1, 'acre'), $lang->counted(3, 'acre')]);
        foreach (self::landTexts() as $name => [$key, $params, , $renamed]) {
            $this->assertSame($renamed, str_starts_with($key, 'land_type.') ? $lang->name(substr($key, 10), 'land_type') : $lang->t($key, $params),
                "$name, in a ruleset that calls the land planets");
        }
    }

    public function testAUnitsWordFollowsItsCountInAText(): void
    {
        $lang = new Lang('planets', 'en', self::$dir);
        $this->assertSame('1 planet, 2 planets, 0 planets', $lang->t('{one} {term.acre:one}, {two} {term.acre:two}, {none} {term.acre:none}',
            ['one' => 1, 'two' => 2, 'none' => 0]), 'the word follows the parameter it names');
        $this->assertSame('1 planet', $lang->t('{n} {term.acre:n}', ['n' => '1']), 'a number kept as text counts too');
        $this->assertSame('Many {term.acre:n} {term.acre:other}', $lang->t('{n} {term.acre:n} {term.acre:other}', ['n' => 'many']),
            'a parameter that is no number, or is missing, leaves the unit as it is');
        $this->assertSame('2 day clocks', (new Lang('norename', 'en', self::$dir))->counted(2, 'day_clock'),
            'a unit with no plural key takes an s');
        $this->assertSame('Unsettled planets', $lang->name('unsettled', 'land_type'), 'a name is filled with the terms');
    }

    public function testAnUnknownNameIsTheKeyAndAPageCannotNameItself(): void
    {
        $lang = new Lang('norename', 'en', self::$dir);
        $this->assertSame('day clock', $lang->term('day_clock'));
        $this->assertSame('Day clock', $lang->term('day_clock', true));
        $this->assertSame('Some page', $lang->page('some_page'));
        $loop = sys_get_temp_dir() . '/rf_names_loop_' . bin2hex(random_bytes(4));
        mkdir("$loop/engine", 0777, true);
        file_put_contents("$loop/engine/en.php", "<?php return ['page.a' => 'A {page.b}', 'page.b' => 'B {page.a}'];");
        try {
            $this->assertSame('A B A {page.b}', (new Lang('x', 'en', $loop))->page('a'), 'two pages naming each other stop after two steps');
        } finally {
            @unlink("$loop/engine/en.php");
            @rmdir("$loop/engine");
            @rmdir($loop);
        }
    }

    public function testEveryTermAndPageTheEngineTextsNameExists(): void
    {
        $strings = require dirname(__DIR__, 2) . '/lang/engine/en.php';
        $used = 0;
        foreach ($strings as $key => $text) {
            if (preg_match_all('/\{(?:a_term|A_term|term|Term|page)\.[a-z_]+\}/', (string)$text, $m) > 0) {
                foreach ($m[0] as $token) {
                    $used++;
                    preg_match('/\{(\w+)\.([a-z_]+)\}/', $token, $parts);
                    $want = ($parts[1] === 'page' ? 'page.' : 'term.') . $parts[2];
                    $this->assertTrue(isset($strings[$want]), "$key uses $token, so the engine's language file needs $want");
                }
            }
        }
        $this->assertTrue($used > 100, 'the engine texts use the names (' . $used . ')');
        $this->assertSame(16, count(array_filter(array_keys($strings), static fn(string $k): bool => str_starts_with($k, 'term.'))), 'the ten of the empire family, side and sides for the Orders family, character and characters for the Saga family, and captain and captains for the Traders family');
        $this->assertSame(28, count(array_filter(array_keys($strings), static fn(string $k): bool => str_starts_with($k, 'page.'))), 'the pages of the empire family, character, place, inventory, fight and fights for the Saga family, and galaxy, ship and navigate for the Traders family');
    }

    public function testTheDemoRenamesAFewThingsAndNamesItsLink(): void
    {
        $lang = new Lang('hearthvale');
        $this->assertSame(['realm', 'realms', 'fellowship', 'Realm', 'My realm', 'Marches', 'Embassy', 'Market square', 'Standings', 'Bank'],
            [$lang->term('empire'), $lang->term('empires'), $lang->term('alliance'), $lang->page('empire'), $lang->page('my_empire'),
                $lang->page('war'), $lang->page('diplomacy'), $lang->page('market'), $lang->page('rankings'), $lang->page('bank')]);
        $this->assertSame('Top realms', $lang->t('hall.empire'));
        $this->assertSame('You have no realm in this round yet.', $lang->t('error.no_empire'));
        $this->assertTrue($lang->has('nav.guide'), 'the label of the demo\'s own link is in its lang file');
        $nav = (new ConfigRuleset(Rulesets::load('hearthvale')))->navigation();
        $this->assertSame(['round'], $nav['order']);
        $this->assertSame(['guide'], array_column($nav['links'], 'key'));
        $this->assertSame([], (new RulesetSchema())->validate(Rulesets::load('hearthvale')), 'the demo is still a good ruleset');
    }

    /** Every literal in a player view that names one of the engine's own terms or pages is a violation. */
    public function testNoPlayerViewHardCodesTheEnginesTerms(): void
    {
        $found = self::scanViews();
        $this->assertSame([], $found, "A player view says one of the engine's names as plain text. Use \$lang->term(), ->aTerm() or ->page() "
            . "(see NamesTest::scanViews) or, for a text that must keep it, list it in NamesTest::ALLOWED:\n" . implode("\n", $found));
    }

    /** The scan catches what it should, so a clean result means something. */
    public function testTheScanSeesATermInHtmlAndInAPhpString(): void
    {
        [$terms, $pages] = self::words();
        $this->assertTrue(in_array('empire', $terms, true) && in_array('Hall of Fame', $pages, true) && in_array('War', $pages, true));
        $code = "<h1>Hall of Fame</h1>\n<a href=\"/empire/war\" class=\"empire\">Go</a>\n<p><?= \$x ? 'Choose an empire' : 'None' ?></p>\n"
            . "<?php \$k = 'empire'; \$p = '/empire/war'; \$t = \"Your empires: {\$n}\"; \$w = e(\$lang->page('war')); ?>\n"
            . "<p title=\"The War room\">fine</p><form action=\"/empire/act/\n";
        $texts = array_map(static fn(array $t): string => $t[1], self::texts($code));
        $hits = array_values(array_filter($texts, static fn(string $t): bool => self::mentions($t, $terms, $pages) !== []));
        $this->assertSame(['Hall of Fame', 'Choose an empire', 'Your empires:', 'The War room'], array_map(static fn(string $h): string => trim($h, " '\""), $hits),
            'the heading, the string, the interpolated string and the title attribute; not a path, a class, a key or a lang call');
    }

    /** The scan also keeps the land and the acre out of the views as bare words (#171), but not as keys or identifiers. */
    public function testTheScanSeesTheLandAndTheAcre(): void
    {
        [$terms, $pages] = self::words();
        $this->assertTrue(in_array('land', $terms, true) && in_array('acre', $terms, true) && in_array('acres', $terms, true));
        $hit = static fn(string $code): bool => array_filter(self::texts($code),
            static fn(array $t): bool => self::mentions($t[1], $terms, $pages) !== []) !== [];
        foreach (['<h2>Land</h2>', '<th class="num">Acres</th>', '<p><?= $n ?> acres for sale</p>', '<p>1 acre left</p>',
            "<?php \$x = 'Free land: ' . \$n; ?>", '<option>takes a tenth of the loot and land</option>', '<td title="Land won">x</td>'] as $code) {
            $this->assertTrue($hit($code), "the scan flags: $code");
        }
        foreach (['<input name="acres" id="release_acres" name="land[plains]">', "<?php \$ui->open('empire.land'); \$f = \$r['land']; ?>",
            "<?php \$k = 'land_type'; \$m = \$lang->term('land'); \$n = \$lang->term('acres', true); ?>", '<p>The landscape, a landing, the Highlands</p>',
            '<a href="/empire/land" class="land">x</a>', "<?php // the land is set here\n \$a = \$state->totalLand(); ?>"] as $code) {
            $this->assertFalse($hit($code), "the scan lets through: $code");
        }
    }

    // -------------------------------------------------------------------- the scan

    /**
     * The engine's words as the scan knows them: the values of `term.*` (found in any letter case, as whole words) and
     * of `page.*` (found as written, since a page name is a capitalised title; "war" in a sentence is no page name).
     * @return array{0:list<string>, 1:list<string>}
     */
    private static function words(): array
    {
        $lang = new Lang('norename', 'en', self::$dir);
        $strings = require dirname(__DIR__, 2) . '/lang/engine/en.php';
        $terms = [];
        $pages = [];
        foreach (array_keys($strings) as $key) {
            if (str_starts_with($key, 'term.')) {
                $terms[] = $lang->term(substr($key, 5));
            } elseif (str_starts_with($key, 'page.')) {
                $pages[] = $lang->page(substr($key, 5));
            }
        }
        return [array_values(array_unique($terms)), array_values(array_unique($pages))];
    }

    /** The words of the scan that $text mentions as text. @return list<string> */
    private static function mentions(string $text, array $terms, array $pages): array
    {
        $text = trim($text, " \t\r\n'\"");
        // a key, a path, a class name, a query: lower case with no spaces is no sentence
        if ($text === '' || preg_match('#^[a-z0-9_.:/\#?&=%\[\]-]*$#', $text) === 1) {
            return [];
        }
        $hit = [];
        foreach ($terms as $w) {
            if (preg_match('/(?<![\w])' . preg_quote($w, '/') . '(?![\w])/i', $text) === 1) {
                $hit[] = $w;
            }
        }
        foreach ($pages as $w) {
            if (preg_match('/(?<![\w])' . preg_quote($w, '/') . '(?![\w])/', $text) === 1) {
                $hit[] = $w;
            }
        }
        return $hit;
    }

    /**
     * What a view prints as text: the text between tags and the title, aria-label, placeholder and alt attributes, and the
     * string literals of its PHP, never its comments, variable names, paths or lang keys.
     * @return list<array{0:int, 1:string}> line and text
     */
    private static function texts(string $code): array
    {
        $out = [];
        $strip = static function (string $html): string {
            $html = (string)preg_replace('/<!--.*?-->/s', ' ', $html);
            $html = (string)preg_replace('/<[^<>]*>/s', ' ', $html);   // whole tags
            $html = (string)preg_replace('/<[^<>]*$/s', ' ', $html);   // a tag that goes on in PHP
            $html = (string)preg_replace('/\b(?:name|id|for|class)="[^"]*"?/', ' ', $html);   // a field or class name in the middle of such a tag
            return (string)preg_replace('/^[^<>]*>/s', ' ', $html);    // the end of a tag that began in PHP
        };
        foreach (token_get_all($code) as $t) {
            if (!is_array($t)) {
                continue;
            }
            [$id, $text, $line] = $t;
            if ($id === T_INLINE_HTML) {
                preg_match_all('/\b(?:title|aria-label|placeholder|alt)="([^"]*)"/', $text, $m);
                foreach ($m[1] as $v) {
                    $out[] = [$line, $v];
                }
                foreach (preg_split('/\R/', $strip($text)) ?: [] as $i => $l) {
                    $out[] = [$line + $i, $l];
                }
            } elseif ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) {
                $out[] = [$line, $strip($text)];
            }
        }
        return $out;
    }

    /**
     * Every player view (src/Views, but not admin/ or the installer, which keep the engine's own names) with a text that
     * says one of the engine's terms or pages.
     * @return list<string> "file:line [words] text"
     */
    private static function scanViews(): array
    {
        [$terms, $pages] = self::words();
        $root = dirname(__DIR__, 2) . '/src/Views';
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $rel = str_replace('\\', '/', substr((string)$file, strlen($root) + 1));
            if (!str_ends_with($rel, '.php') || str_starts_with($rel, 'admin/') || $rel === 'setup.php') {
                continue;
            }
            foreach (self::texts((string)file_get_contents((string)$file)) as [$line, $text]) {
                $hit = self::mentions($text, $terms, $pages);
                if ($hit !== [] && !in_array(trim($text, " \t\r\n'\""), self::ALLOWED[$rel] ?? [], true)) {
                    $found[] = "$rel:$line [" . implode(', ', $hit) . '] ' . substr((string)preg_replace('/\s+/', ' ', trim($text)), 0, 90);
                }
            }
        }
        sort($found);
        return $found;
    }
}
