<?php

declare(strict_types=1);

namespace RealmForge\Tests;

use RealmForge\Services\Migrator;

/**
 * The 0022 core migration (#327): the engine keeps no list of tested rulesets and modules any more, so the saved values of
 * the two settings that switched that check off, rulesets.verify and modules.verify, are deleted and nothing else is touched.
 * Needs the test database server.
 */
final class DropVerifySettingsTest extends DbTestCase
{
    private const MIGRATION = __DIR__ . '/../../database/migrations/core/0022_drop_verify_settings.sql';

    /** Run the migration's statements again, as a server that still held the old values would. */
    private function runMigration(): void
    {
        foreach (Migrator::statements((string)file_get_contents(self::MIGRATION)) as $statement) {
            $this->db()->connection()->exec($statement);
        }
    }

    private function store(string $name, string $json): void
    {
        $this->db()->execute('DELETE FROM settings WHERE name = :n', ['n' => $name]);
        $this->db()->execute('INSERT INTO settings (name, value, updated_at) VALUES (:n, :v, 1)', ['n' => $name, 'v' => $json]);
    }

    /** @return list<string> the names of the stored settings, in order */
    private function names(): array
    {
        return array_map('strval', array_column($this->db()->fetchAll('SELECT name FROM settings ORDER BY name'), 'name'));
    }

    public function testTheMigrationDeletesBothSavedChecksAndNothingElse(): void
    {
        $this->db()->execute('DELETE FROM settings');
        $this->store('rulesets.verify', 'false');
        $this->store('modules.verify', 'false');
        $this->store('backups.keep', '12');
        $this->store('game.ruleset', '"hearthvale"');

        $this->runMigration();
        $this->assertSame(['backups.keep', 'game.ruleset'], $this->names());
        $this->assertSame('12', $this->db()->fetchValue("SELECT value FROM settings WHERE name = 'backups.keep'"));

        $this->runMigration();
        $this->assertSame(['backups.keep', 'game.ruleset'], $this->names(), 'a second run changes nothing');
        $this->db()->execute('DELETE FROM settings');
    }

    public function testTheMigrationOnAServerThatNeverSavedThemChangesNothing(): void
    {
        $this->db()->execute('DELETE FROM settings');
        $this->runMigration();
        $this->assertSame([], $this->names());
    }

    public function testTheMigrationIsRecordedAndNothingIsPending(): void
    {
        $migrator = new Migrator($this->db(), 'hearthvale');
        $this->assertSame([], $migrator->pending());
        $this->assertTrue(in_array('core/0022_drop_verify_settings', array_column($migrator->status(), 'name'), true));
    }

    public function testTheTwoSettingsAreNoLongerEditable(): void
    {
        $this->assertFalse(isset(\RealmForge\Core\Settings::EDITABLE['rulesets.verify']));
        $this->assertFalse(isset(\RealmForge\Core\Settings::EDITABLE['modules.verify']));
    }
}
