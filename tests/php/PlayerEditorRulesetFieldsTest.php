<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\AdminLog;
use RealmForge\Core\AdminRoles;
use RealmForge\Core\ApiTokens;
use RealmForge\Core\Clock;
use RealmForge\Core\GameError;
use RealmForge\Core\PlayerAdmin;
use RealmForge\Core\View;
use RealmForge\Engine\EditorContext;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireState;
use RealmForge\Engine\Game;
use RealmForge\Rulesets\ConfigRuleset;
use RealmForge\Rulesets\RulesetInterface;

/**
 * The fields a ruleset adds to the admin's player editor (RulesetInterface::editorFields() and editorSet(), docs/RULESETS.md),
 * against a real database on a copy of the `test` ruleset that keeps a street, a style and a rating in the empire's `extra`
 * and a cook count in a table of its own (`rf_stand`): the fields show in their group with their current values, an unchanged
 * form changes nothing, a change is applied and logged with the reason (one row for each field), a refusal rolls back the
 * whole save (the table too), a moderator neither sees nor may post them, and a ruleset that adds none shows the form it always had.
 */
final class PlayerEditorRulesetFieldsTest extends DbTestCase
{
    protected const RULESET = 'test';
    private const T0 = 1_800_000_000;
    private const ADDRESS = '203.0.113.9';

    private Clock $clock;
    private Game $game;
    private PlayerAdmin $admin;
    private int $round = 0;

    public function setUp(): void
    {
        $db = $this->db();
        $db->execute('CREATE TABLE IF NOT EXISTS rf_stand (empire_id BIGINT NOT NULL PRIMARY KEY, cooks INT NOT NULL)');
        $db->execute('DELETE FROM rf_stand');
        $db->execute('DELETE FROM rounds');
        $db->execute('DELETE FROM users');
        $db->execute('DELETE FROM admin_log');
        $db->execute('DELETE FROM scheduler_tasks');
        $this->clock = new Clock(self::T0);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The test ruleset with fields of its own: `street` (a choice), `crew[cooks]` (a number kept in the table rf_stand),
     * `style` (text; "forbidden" is refused), `rating` (a decimal the ruleset keeps to 4.5) and `clear_tips` (a checkbox).
     */
    private static function standRuleset(): ConfigRuleset
    {
        $config = require __DIR__ . '/../rulesets/test.php';
        $config['defeat'] = ['when' => [['measure' => 'land', 'at_most' => 0, 'state' => 'dead', 'reason' => 'no_land']]];
        return new class ($config) extends ConfigRuleset {
            public function editorFields(EmpireState $state, EditorContext $context): array
            {
                $cooks = (int)$context->db->fetchValue('SELECT cooks FROM rf_stand WHERE empire_id = :id', ['id' => $context->empireId]);
                return [
                    ['name' => '', 'label' => 'The stand sells from one street.', 'type' => 'note', 'value' => '', 'group' => 'Stand'],
                    ['name' => 'street', 'label' => 'Street', 'type' => 'choice', 'group' => 'Stand',
                        'options' => ['main' => 'Main Street', 'dock' => 'Dock Street', 'market' => 'Market Street'],
                        'value' => (string)($state->extra['street'] ?? 'main')],
                    ['name' => 'crew[cooks]', 'label' => 'Cooks', 'type' => 'number', 'min' => '0', 'max' => '10', 'group' => 'Stand',
                        'value' => (string)$cooks],
                    ['name' => 'style', 'label' => 'Style', 'type' => 'text', 'max_length' => 12, 'group' => 'Stand',
                        'value' => (string)($state->extra['style'] ?? 'plain')],
                    ['name' => 'rating', 'label' => 'Rating', 'type' => 'decimal', 'min' => '0', 'max' => '5', 'note' => 'Stars',
                        'value' => (string)($state->extra['rating'] ?? 2.5)],
                    ['name' => 'clear_tips', 'label' => 'Clear the tip jar', 'type' => 'checkbox', 'value' => ''],
                ];
            }

            public function editorSet(string $field, string|int|float|bool $value, EmpireState $state, EditorContext $context): EmpireState
            {
                switch ($field) {
                    case 'street':
                    case 'rating':
                    case 'clear_tips':
                        $value = $field === 'rating' ? min(4.5, (float)$value) : ($field === 'clear_tips' ? 0 : $value);
                        $key = $field === 'clear_tips' ? 'tips' : $field;
                        return $state->with(['extra' => [$key => $value] + $state->extra]);
                    case 'style':
                        if ($value === 'forbidden') {
                            throw new GameError('bad_choice');
                        }
                        return $state->with(['extra' => ['style' => $value] + $state->extra]);
                    case 'crew[cooks]':
                        $context->db->execute('INSERT INTO rf_stand (empire_id, cooks) VALUES (:id, :n) ON DUPLICATE KEY UPDATE cooks = :n2',
                            ['id' => $context->empireId, 'n' => (int)$value, 'n2' => (int)$value]);
                        return $state;
                }
                throw new GameError('unknown_field', ['name' => $field]);
            }
        };
    }

    private function play(?RulesetInterface $ruleset = null): void
    {
        $this->game = new Game($this->db(), $ruleset ?? self::standRuleset(), static::$config, $this->clock, new FixedRandom());
        $this->admin = new PlayerAdmin($this->db(), $this->game->players(), new ApiTokens($this->db(), $this->clock),
            new AdminLog($this->db(), $this->clock), $this->game->playerEditor());
        $this->round = $this->game->rounds->start('Round 1', 30);
    }

    private function newEmpire(string $player): Empire
    {
        $user = $this->game->players()->register($player, "$player@example.test", 'password-123');
        return $this->game->empires->create($this->round, $user, ucfirst($player) . 'ria', ['race' => 'human']);
    }

    private function reload(Empire $e): Empire
    {
        return $this->game->store->load($e->id) ?? throw new \LogicException('gone');
    }

    private function refusal(string $key, callable $fn): void
    {
        $e = $this->assertThrows(GameError::class, $fn);
        $this->assertTrue($e instanceof GameError && $e->key === $key, "expected refusal $key, got " . $e->getMessage());
    }

    private function cooks(Empire $e): ?int
    {
        $n = $this->db()->fetchValue('SELECT cooks FROM rf_stand WHERE empire_id = :id', ['id' => $e->id]);
        return $n === null ? null : (int)$n;
    }

    /** @return list<array{action:string, changes:array<string,mixed>, reason:string}> the log, oldest first */
    private function logRows(): array
    {
        return array_map(static fn(array $r): array => ['action' => (string)$r['action'],
            'changes' => (array)json_decode((string)$r['changes'], true), 'reason' => (string)$r['reason']],
            $this->db()->fetchAll('SELECT * FROM admin_log ORDER BY log_id'));
    }

    /**
     * Save the player's game part of the form.
     * @param array<string,mixed> $game
     * @return list<string> what the admin is told
     */
    private function edit(Empire $e, array $game, string $reason = 'because', string $role = AdminRoles::ADMIN): array
    {
        return $this->admin->save($e->userId, ['game' => $game], $reason, self::ADDRESS, null, $role)['notices'];
    }

    /** @return array<string,array<string,mixed>> the game's fields by name (a note has no name: it is left out) */
    private function fields(Empire $e): array
    {
        $out = [];
        foreach ($this->game->playerEditor()->describe($e->userId)['fields'] ?? [] as $f) {
            if ($f['name'] !== '') {
                $out[$f['name']] = $f;
            }
        }
        return $out;
    }

    /**
     * What a browser posts when nothing is touched: every field with its current value, an unticked box left out.
     * @return array<string,mixed>
     */
    private function untouched(Empire $e): array
    {
        $pairs = [];
        foreach ($this->game->playerEditor()->describe($e->userId)['fields'] ?? [] as $f) {
            if ($f['type'] === 'note' || ($f['type'] === 'checkbox' && $f['value'] !== '1')) {
                continue;
            }
            $pairs[] = $f['name'] . '=' . ($f['type'] === 'checkbox' ? '1' : urlencode($f['value']));
        }
        parse_str(implode('&', $pairs), $game);
        return ['game' => $game];
    }

    // ------------------------------------------------------------------ the form

    public function testTheRulesetsFieldsShowFilledInUnderTheirOwnGroupAfterTheEnginesOwn(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $this->db()->execute('INSERT INTO rf_stand (empire_id, cooks) VALUES (:id, 3)', ['id' => $a->id]);
        $fields = $this->game->playerEditor()->describe($a->userId)['fields'];
        $names = array_column($fields, 'name');
        $this->assertSame(['ruleset[street]', 'ruleset[crew][cooks]', 'ruleset[style]', 'ruleset[rating]', 'ruleset[clear_tips]'],
            array_slice(array_values(array_filter($names)), -5), 'after the amounts, the ruleset\'s own, in its order, under ruleset[...]');
        $this->assertSame('amount[state][tax_rate]', array_values(array_filter($names))[count(array_filter($names)) - 6]);
        $by = $this->fields($a);
        $this->assertSame(['choice', 'main'], [$by['ruleset[street]']['type'], $by['ruleset[street]']['value']]);
        $this->assertSame(['main' => 'Main Street', 'dock' => 'Dock Street', 'market' => 'Market Street'], $by['ruleset[street]']['options']);
        $this->assertSame(['number', '3', '0', '10'], [$by['ruleset[crew][cooks]']['type'], $by['ruleset[crew][cooks]']['value'],
            $by['ruleset[crew][cooks]']['min'], $by['ruleset[crew][cooks]']['max']], 'the value comes from the ruleset\'s own table');
        $this->assertSame('plain', $by['ruleset[style]']['value']);
        $this->assertSame(['decimal', '2.5', 'Stars'], [$by['ruleset[rating]']['type'], $by['ruleset[rating]']['value'], $by['ruleset[rating]']['note']]);
        $this->assertSame(['Stand', 'Stand', 'Stand'], [$by['ruleset[street]']['group'], $by['ruleset[crew][cooks]']['group'], $by['ruleset[style]']['group']]);
        $this->assertSame($this->game->ruleset->name(), $by['ruleset[clear_tips]']['group'], 'a field with no group goes under the ruleset\'s name');
        $this->assertSame('checkbox', $by['ruleset[clear_tips]']['type']);
        $note = array_values(array_filter($fields, static fn(array $f): bool => $f['type'] === 'note' && $f['group'] === 'Stand'));
        $this->assertSame('The stand sells from one street.', $note[0]['label']);
    }

    public function testARulesetWithoutTheHookShowsTheFormItAlwaysHadAndRefusesAField(): void
    {
        $this->play(new ConfigRuleset(require __DIR__ . '/../rulesets/test.php'));
        $a = $this->newEmpire('alice');
        $names = array_column($this->game->playerEditor()->describe($a->userId)['fields'], 'name');
        $this->assertSame([], array_values(array_filter($names, static fn(string $n): bool => str_starts_with($n, 'ruleset'))));
        $this->refusal('unknown_field', fn() => $this->edit($a, ['ruleset' => ['street' => 'dock']]));
        $this->refusal('unknown_field', fn() => $this->edit($a, ['ruleset' => 'dock']));
        $this->assertSame([], $this->logRows());
    }

    public function testAnUnchangedFormChangesNothing(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $this->refusal('nothing_changed', fn() => $this->admin->save($a->userId, $this->untouched($a), 'because', self::ADDRESS));
        $this->edit($a, ['ruleset' => ['street' => 'dock', 'crew' => ['cooks' => '4'], 'style' => 'fancy', 'rating' => '3']]);
        $this->refusal('nothing_changed', fn() => $this->admin->save($a->userId, $this->untouched($a), 'because', self::ADDRESS));
        // fields left blank, and values equal to the current ones (however written), ask for nothing
        $this->refusal('nothing_changed', fn() => $this->edit($a, ['ruleset' => ['street' => 'dock', 'crew' => ['cooks' => ''],
            'style' => '  ', 'rating' => '3.0', 'clear_tips' => '0']]));
        $this->assertSame(4, count($this->logRows()), 'only the first save logged: street, cooks, style and rating');
    }

    // ------------------------------------------------------------------ saving

    public function testAChangeIsAppliedAndLoggedOneRowForEachFieldWithTheReason(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $notices = $this->edit($a, ['ruleset' => ['street' => 'dock', 'crew' => ['cooks' => '4'], 'style' => '  fancy ', 'rating' => '3.25',
            'clear_tips' => '1']], 'a gift for the event');
        $now = $this->reload($a);
        $this->assertSame(['dock', 'fancy', 3.25, 0], [$now->state->extra['street'], $now->state->extra['style'], $now->state->extra['rating'],
            $now->state->extra['tips']], 'what lives in the empire\'s extra');
        $this->assertSame(4, $this->cooks($a), 'and what lives in the ruleset\'s own table');
        $this->assertSame(['Street is now Dock Street.', 'Cooks is now 4.', 'Style is now fancy.', 'Rating is now 3.25.', 'Clear the tip jar: done.'],
            $notices);
        $rows = $this->logRows();
        $this->assertSame(['empire.test.street', 'empire.test.crew.cooks', 'empire.test.style', 'empire.test.rating', 'empire.test.clear_tips'],
            array_column($rows, 'action'));
        $this->assertSame(array_fill(0, 5, 'a gift for the event'), array_column($rows, 'reason'));
        $this->assertSame(['street' => ['from' => 'main', 'to' => 'dock']], $rows[0]['changes']);
        $this->assertSame(['crew[cooks]' => ['from' => 0, 'to' => 4]], $rows[1]['changes']);
        $this->assertSame(['style' => ['from' => 'plain', 'to' => 'fancy']], $rows[2]['changes']);
        $this->assertSame(['rating' => ['from' => 2.5, 'to' => 3.25]], $rows[3]['changes']);
        $this->assertSame(['clear_tips' => ['from' => false, 'to' => true]], $rows[4]['changes']);
        $fields = $this->fields($a);
        $this->assertSame(['dock', '4', 'fancy', '3.25'], [$fields['ruleset[street]']['value'], $fields['ruleset[crew][cooks]']['value'],
            $fields['ruleset[style]']['value'], $fields['ruleset[rating]']['value']], 'the form shows the new values');

        // only what changed is set and logged
        $this->edit($a, ['ruleset' => ['street' => 'dock', 'crew' => ['cooks' => '5'], 'rating' => '3.25']], 'one more cook');
        $this->assertSame(6, count($this->logRows()));
        $this->assertSame('empire.test.crew.cooks', $this->logRows()[5]['action']);
        $this->assertSame(['crew[cooks]' => ['from' => 4, 'to' => 5]], $this->logRows()[5]['changes']);
    }

    public function testTheEnginesFieldsAndTheRulesetsAreSavedTogetherAndTheScoreIsWorkedOutAgain(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $this->edit($a, ['name' => 'Aliceland', 'amount' => ['resources' => ['gold' => '5000']], 'ruleset' => ['street' => 'market']], 'both');
        $now = $this->reload($a);
        $this->assertSame(['Aliceland', 5000, 'market'], [$now->name, $now->state->resource('gold'), $now->state->extra['street']]);
        $this->assertSame(['empire.rename', 'empire.amounts', 'empire.test.street'], array_column($this->logRows(), 'action'));
    }

    public function testAValueTheRulesetKeepsInsideItsLimitsIsLoggedWithWhatWasAskedFor(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $notices = $this->edit($a, ['ruleset' => ['rating' => '5']]);
        $this->assertSame(4.5, $this->reload($a)->state->extra['rating']);
        $this->assertSame(['Rating is now 4.5 (asked for 5; the game\'s limits kept it there).'], $notices);
        $this->assertSame(['rating' => ['from' => 2.5, 'to' => 4.5, 'requested' => 5]], $this->logRows()[0]['changes']);
    }

    // ------------------------------------------------------------------ refusals

    public function testABadValueRefusesTheWholeSaveEvenAStandardFieldChangedWithIt(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $gold = $this->reload($a)->state->resource('gold');
        $bad = [
            ['crew' => ['cooks' => '11']], ['crew' => ['cooks' => '-1']], ['crew' => ['cooks' => 'many']], ['crew' => ['cooks' => '2.5']],
            ['rating' => '5.1'], ['rating' => 'high'], ['rating' => '-0.5'],
        ];
        foreach ($bad as $ruleset) {
            $this->refusal('bad_amount', fn() => $this->edit($a, ['amount' => ['resources' => ['gold' => '9999']], 'ruleset' => ['street' => 'dock'] + $ruleset]));
        }
        foreach ([['street' => 'harbour'], ['street' => 'toString'], ['style' => 'a style that is far too long']] as $ruleset) {
            $this->refusal('bad_value', fn() => $this->edit($a, ['amount' => ['resources' => ['gold' => '9999']], 'ruleset' => $ruleset]));
        }
        foreach ([['nothing' => '1'], ['crew' => ['waiters' => '1']], ['crew' => '1'], ['street' => ['x' => 'dock']]] as $ruleset) {
            $this->refusal('unknown_field', fn() => $this->edit($a, ['amount' => ['resources' => ['gold' => '9999']], 'ruleset' => $ruleset]));
        }
        $now = $this->reload($a);
        $this->assertSame($gold, $now->state->resource('gold'), 'the standard field changed in the same save is not kept');
        $this->assertSame([], $now->state->extra);
        $this->assertNull($this->cooks($a));
        $this->assertSame([], $this->logRows());
    }

    public function testARefusalFromTheRulesetRollsBackWhatWasWrittenBeforeIt(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        // in the form's order the cooks (a table of the ruleset's own) are written before the style is refused
        $this->refusal('bad_choice', fn() => $this->edit($a, ['amount' => ['resources' => ['gold' => '9999']],
            'ruleset' => ['street' => 'dock', 'crew' => ['cooks' => '6'], 'style' => 'forbidden']]));
        $now = $this->reload($a);
        $this->assertNull($this->cooks($a), 'the table row was rolled back');
        $this->assertSame([], $now->state->extra);
        $this->assertSame(1000, $now->state->resource('gold'));
        $this->assertSame([], $this->logRows());
        // and the same form without the refused value goes through
        $this->edit($a, ['ruleset' => ['street' => 'dock', 'crew' => ['cooks' => '6']]]);
        $this->assertSame(6, $this->cooks($a));
    }

    public function testAnEmpireOutOfPlayCanHaveItsFieldsEdited(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        $this->game->empires->change($a->id, static function (Empire $x): void {
            $x->state = $x->state->with(['land' => []]);
        });
        $this->assertSame('dead', $this->reload($a)->status);
        $this->edit($a, ['ruleset' => ['street' => 'market']]);
        $this->assertSame('market', $this->reload($a)->state->extra['street']);
    }

    // ------------------------------------------------------------------ roles

    public function testAModeratorNeitherSeesTheRulesetsFieldsNorMayPostThem(): void
    {
        $this->play();
        $a = $this->newEmpire('alice');
        foreach ([AdminRoles::MODERATOR] as $role) {
            $this->refusal('role_not_allowed', fn() => $this->edit($a, ['ruleset' => ['street' => 'dock']], 'crafted', $role));
        }
        $this->refusal('role_not_allowed', fn() => $this->admin->save($a->userId, ['username' => 'Renamed', 'game' => ['ruleset' => ['street' => 'dock']]],
            'crafted', self::ADDRESS, null, AdminRoles::MODERATOR));
        $this->assertSame([], $this->logRows());
        $this->assertSame([], $this->reload($a)->state->extra);
        $this->assertSame('alice', $this->game->players()->get($a->userId)['username'], 'nothing else was saved either');

        // a gamemaster may
        $this->edit($a, ['ruleset' => ['street' => 'dock']], 'ok', AdminRoles::GAMEMASTER);
        $this->assertSame('dock', $this->reload($a)->state->extra['street']);

        // and the page draws the fields for a gamemaster only
        $mod = $this->page($a, false);
        $gm = $this->page($a, true);
        $this->assertNotContains('game[ruleset]', $mod);
        $this->assertNotContains('Main Street', $mod);
        $this->assertContains("Editing the player's game is for a gamemaster", $mod);
        foreach (['<h3>Stand</h3>', 'name="game[ruleset][street]"', '<select id="g', '<option value="dock" selected>Dock Street</option>',
            '<option value="main">Main Street</option>', 'name="game[ruleset][crew][cooks]"', 'name="game[ruleset][style]"',
            'name="game[ruleset][rating]"', 'name="game[ruleset][clear_tips]" type="checkbox"', 'The stand sells from one street.'] as $text) {
            $this->assertContains($text, $gm);
        }
    }

    /** The editor page as the controller draws it (without the layout), for a gamemaster or a moderator. */
    private function page(Empire $e, bool $mayEditGame): string
    {
        $csrf = new class {
            public function field(): string
            {
                return '';
            }
        };
        return (new View(['csrf' => $csrf]))->render('admin/player', [
            'title' => 'Players', 'flash' => null, 'player' => $this->game->players()->get($e->userId), 'tokens' => 0,
            'game' => $this->game->playerEditor()->describe($e->userId), 'noGame' => '', 'newPassword' => null, 'history' => [], 'page' => 1,
            'pages' => 1, 'now' => self::T0, 'maxLockDays' => 30, 'roles' => AdminRoles::ALL,
            'can' => ['form' => true, 'password' => $mayEditGame, 'game' => $mayEditGame, 'role' => false],
        ], null);
    }
}
