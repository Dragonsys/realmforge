<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Core\Clock;
use RealmForge\Core\GameListRegistrar;
use RealmForge\Core\GameListSettings;
use RealmForge\Core\Rulesets;
use RealmForge\Core\RulesetSwitch;
use RealmForge\Core\Settings;
use RealmForge\Services\Migrator;

require_once __DIR__ . '/CombatTest.php';

/**
 * The Empire demo's ruleset key moved from `demo` to `hearthvale` (#318). The old key still works wherever a server may say it
 * (the environment, config/local.php, a stored setting, a caller of the Migrator or of the Ruleset page's form), and the
 * 0021 core migration moves the values a database stored. Needs the test database server.
 */
final class HearthvaleKeyTest extends DbTestCase
{
    private const MIGRATION = __DIR__ . '/../../database/migrations/core/0021_hearthvale_key.sql';

    private function switcher(): RulesetSwitch
    {
        $db = $this->db();
        $clock = new Clock(1_800_000_000);
        return new RulesetSwitch($db, $clock, ['rulesets' => ['verify' => false]], null, null,
            new GameListRegistrar($db, $clock, new ProbeListTransport($db), new GameListSettings($db, $clock), 'https://rf.dragonroost.org'));
    }

    /** Run the migration's statements again, as a server that still held the old values would. */
    private function runMigration(): void
    {
        foreach (Migrator::statements((string)file_get_contents(self::MIGRATION)) as $statement) {
            $this->db()->connection()->exec($statement);
        }
    }

    private function storeRuleset(?string $json): void
    {
        $this->db()->execute("DELETE FROM settings WHERE name = 'game.ruleset'");
        if ($json !== null) {
            $this->db()->execute("INSERT INTO settings (name, value, updated_at) VALUES ('game.ruleset', :v, 1)", ['v' => $json]);
        }
    }

    public function testTheMigrationMovesTheStoredRulesetAndTheRounds(): void
    {
        $db = $this->db();
        $this->storeRuleset('"demo"');
        $db->execute('DELETE FROM rounds');
        foreach ([['One', 'demo'], ['Two', 'demo'], ['Three', 'baronies'], ['Four', 'hearthvale']] as [$name, $ruleset]) {
            $db->execute("INSERT INTO rounds (name, ruleset, status, starts_at, ends_at, settings) VALUES (:n, :r, 'ended', 1, 2, '{}')",
                ['n' => $name, 'r' => $ruleset]);
        }

        $this->runMigration();

        $this->assertSame('"hearthvale"', $db->fetchValue("SELECT value FROM settings WHERE name = 'game.ruleset'"));
        $this->assertSame((new Settings($db, new Clock()))->ruleset(), 'hearthvale');
        $rounds = array_column($db->fetchAll('SELECT name, ruleset FROM rounds ORDER BY round_id'), 'ruleset', 'name');
        $this->assertSame(['One' => 'hearthvale', 'Two' => 'hearthvale', 'Three' => 'baronies', 'Four' => 'hearthvale'], $rounds,
            'only the demo\'s rounds move; another game\'s stay');

        $this->runMigration();
        $this->assertSame('"hearthvale"', $db->fetchValue("SELECT value FROM settings WHERE name = 'game.ruleset'"), 'a second run changes nothing');
        $db->execute('DELETE FROM rounds');
    }

    public function testTheMigrationLeavesAnotherStoredRulesetAndAnEmptyServerAlone(): void
    {
        $db = $this->db();
        $db->execute('DELETE FROM rounds');
        $this->storeRuleset('"baronies"');
        $this->runMigration();
        $this->assertSame('"baronies"', $db->fetchValue("SELECT value FROM settings WHERE name = 'game.ruleset'"));
        $this->storeRuleset(null);
        $this->runMigration();
        $this->assertNull($db->fetchValue("SELECT value FROM settings WHERE name = 'game.ruleset'"), 'nothing stored, nothing made up');
        $this->assertSame(0, (int)$db->fetchValue('SELECT COUNT(*) FROM rounds'));
    }

    public function testTheMigrationIsRecordedAndNothingIsPending(): void
    {
        $migrator = new Migrator($this->db(), 'hearthvale');
        $this->assertSame([], $migrator->pending());
        $this->assertTrue(in_array('core/0021_hearthvale_key', array_column($migrator->status(), 'name'), true));
        $this->assertSame(1, (int)$this->db()->fetchValue("SELECT COUNT(*) FROM schema_migrations WHERE name = 'core/0021_hearthvale_key'"));
    }

    public function testASettingsRowSayingDemoReadsAsHearthvale(): void
    {
        $db = $this->db();
        $settings = new Settings($db, new Clock());
        $this->storeRuleset('"demo"');
        $this->assertSame('hearthvale', $settings->ruleset(), 'the stored setting, read before the migration has run');
        $this->assertSame('hearthvale', Settings::serverRuleset($db, ['game' => ['ruleset' => 'test']]), 'and it wins over the config, as before');
        $this->storeRuleset(null);
        $settings->setRuleset('demo');
        $this->assertSame('"hearthvale"', $db->fetchValue("SELECT value FROM settings WHERE name = 'game.ruleset'"), 'a caller saying demo stores the new key');
        $this->storeRuleset(null);
    }

    public function testTheConfigAndTheEnvironmentMayStillSayDemo(): void
    {
        $db = $this->db();
        $this->storeRuleset(null);
        $this->assertSame('hearthvale', Settings::serverRuleset($db, ['game' => ['ruleset' => 'demo']]), 'game.ruleset in config/local.php');
        $this->assertSame('hearthvale', Settings::serverRuleset($db, ['game' => ['ruleset' => 'hearthvale']]));
        $this->assertSame('test', Settings::serverRuleset($db, ['game' => ['ruleset' => 'test']]), 'any other key is left alone');

        // REALMFORGE_RULESET reaches the engine as the config value (Config::load()), and the stored setting is then ignored
        $this->storeRuleset('"baronies"');
        $before = getenv('REALMFORGE_RULESET');
        putenv('REALMFORGE_RULESET=demo');
        try {
            $this->assertSame('hearthvale', Settings::serverRuleset($db, ['game' => ['ruleset' => (string)getenv('REALMFORGE_RULESET')]]));
        } finally {
            putenv($before === false ? 'REALMFORGE_RULESET' : "REALMFORGE_RULESET=$before");
            $this->storeRuleset(null);
        }
    }

    public function testTheMigratorTakesTheOldKey(): void
    {
        $old = new Migrator($this->db(), 'demo');
        $this->assertSame([], $old->pending(), 'it is the same ruleset, whose migrations are all applied');
        $this->assertSame(array_keys((new Migrator($this->db(), 'hearthvale'))->files()), array_keys($old->files()));
    }

    public function testThePostedOldKeyReachesHearthvale(): void
    {
        $sw = $this->switcher();
        $this->assertSame('hearthvale', $sw->installedKey('demo'));
        $this->assertSame('hearthvale', $sw->targetKey('demo'));
        $this->assertSame(['the server already runs that ruleset'], $sw->problems('demo', 'hearthvale'), 'demo and hearthvale are one game');
        $this->assertSame(['the server already runs that ruleset'], $sw->problems('hearthvale', 'demo'));
        $this->assertSame([], $sw->problems('test', 'demo'), 'a switch to demo is a switch to hearthvale');
        $this->assertSame('hearthvale', Rulesets::canonical('demo'));
    }
}
