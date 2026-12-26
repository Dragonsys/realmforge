<?php

declare(strict_types=1);

namespace RealmForge\Core;

use RealmForge\Services\Migrator;

/**
 * Moves the server to another ruleset and recreates the game world (docs/RULESETS.md#switching-rulesets).
 *
 * Kept: player accounts, messages, admin settings, announcements, the Privacy Policy, API tokens, and the past rounds
 * with their results and Hall of Fame (each round names its ruleset). Deleted: every round's play data (the old game's
 * roundPurge()), the rounds' news, the admin's navigation choices (their keys belong to the old ruleset), and the old
 * ruleset's own tables and migration records. Then the new ruleset's migrations run, it is
 * stored as the server's ruleset (Settings::RULESET), and modules that do not support it are switched off. A game that is
 * listed on the game list then tells the list about the new game at once (GameListRegistrar::changed()).
 *
 * It may switch to any ruleset Rulesets::switchable() offers: the installed packages, and the made-up test ruleset of a family
 * that has no package (targets()). Any other key is refused.
 *
 * The switch is refused while a round is running, so no round is ever thrown away without its results.
 */
final class RulesetSwitch
{
    private GameListRegistrar $gameList;

    /**
     * @param array<string,mixed> $config the server settings (rulesets.verify, modules.*)
     * @param ?GameListRegistrar $gameList who tells the game list after a switch (the server's own, built from $config, when null)
     */
    public function __construct(
        private Database $db,
        private Clock $clock,
        private array $config,
        private ?string $dir = null,
        private ?string $root = null,
        ?GameListRegistrar $gameList = null,
    ) {
        $this->gameList = $gameList ?? GameListRegistrar::forServer($db, $clock, $config);
    }

    /**
     * Why the server cannot switch from $from to $to (none when it can).
     * @param ?array<string,array<string,array<string,string>>> $tested defaults to config/rulesets.php
     * @return list<string>
     */
    public function problems(string $from, string $to, ?array $tested = null): array
    {
        [$from, $to] = [Rulesets::canonical($from), Rulesets::canonical($to)];
        if ($to === $from) {
            return ['the server already runs that ruleset'];
        }
        if (!isset($this->targets($tested)[$to])) {
            return Rulesets::offered((bool)($this->config['rulesets']['verify'] ?? true), $tested, $this->dir)[1][$to]
                ?? ['there is no ruleset package with that key'];
        }
        $running = $this->db->fetchValue("SELECT name FROM rounds WHERE status = 'active' LIMIT 1");
        if ($running !== null) {
            return ["the round \"$running\" is still running: end it first, so its results are kept"];
        }
        return [];
    }

    /**
     * Switch, after problems() found none. $old is the running game's round hooks, which clear each round's play
     * data; null when the old ruleset never ran a game.
     *
     * @param ?array<string,array<string,array<string,string>>> $tested defaults to config/rulesets.php
     * @return array{applied:list<string>, dropped:list<string>, modules_off:list<string>}
     * @throws GameError ruleset_switch, with the reason, when the switch is not allowed
     * @throws \RuntimeException when the new ruleset's migrations fail (the old world is cleared by then)
     */
    public function run(string $from, string $to, ?RoundHooks $old, ?array $tested = null): array
    {
        [$from, $to] = [Rulesets::canonical($from), Rulesets::canonical($to)];
        $problems = $this->problems($from, $to, $tested);
        if ($problems !== []) {
            throw new GameError('ruleset_switch', ['reason' => implode('; ', $problems)]);
        }
        // the key used for the folders is the offered ruleset's own, never the text the caller passed
        $to = $this->targetKey($to, $tested) ?? throw new GameError('ruleset_switch', ['reason' => 'there is no ruleset package with that key']);
        $this->db->transaction(function (Database $db) use ($old): void {
            foreach ($db->fetchAll('SELECT round_id FROM rounds ORDER BY round_id') as $r) {
                $old?->roundPurge($db, (int)$r['round_id']);
                ModuleState::purgeRound($db, (int)$r['round_id']);
                MapStore::purgeRound($db, (int)$r['round_id']);
            }
            $db->execute('DELETE FROM news');
        });
        $dropped = $this->dropTablesOf($from);

        $family = (string)$this->targets($tested)[$to]['family'];
        $result = (new Migrator($this->db, $to, $this->root, $family))->migrate();
        if (!$result['success']) {
            throw new \RuntimeException("The $to migrations failed: " . (string)($result['error'] ?? 'unknown error'));
        }
        (new Settings($this->db, $this->clock))->setRuleset($to);
        (new NavigationSettings($this->db, $this->clock))->clear();

        $modules = new Modules($this->db, $this->clock, $this->config, $family, $to);
        $off = [];
        foreach ($modules->installed() as $name => $m) {
            if ($m['enabled'] && $modules->manifest($name)[0] === null) {
                $modules->disable($name);
                $off[] = $name;
            }
        }
        $this->gameList->changed();
        return ['applied' => $result['applied'], 'dropped' => $dropped, 'modules_off' => $off];
    }

    /**
     * Every ruleset the server may switch to, key => config: the offered packages, and the made-up test ruleset of a family
     * that has no offered package (Rulesets::switchable()).
     * @param ?array<string,array<string,array<string,string>>> $tested defaults to config/rulesets.php
     * @return array<string,array<string,mixed>>
     */
    public function targets(?array $tested = null): array
    {
        return array_merge(...array_values(
            Rulesets::switchable((bool)($this->config['rulesets']['verify'] ?? true), $tested, $this->dir)));
    }

    /**
     * The own spelling of $key among the rulesets the server may switch to (targets()), so what reaches a folder path is never
     * the caller's text; null when none matches.
     * @param ?array<string,array<string,array<string,string>>> $tested defaults to config/rulesets.php
     */
    public function targetKey(string $key, ?array $tested = null): ?string
    {
        $key = Rulesets::canonical($key);
        foreach (array_keys($this->targets($tested)) as $target) {
            if ((string)$target === $key) {
                return (string)$target;
            }
        }
        return null;
    }

    /**
     * The key of the game a switch to $family starts with (Rulesets::starting()); null when the family has nothing to start with.
     * @param ?array<string,array<string,array<string,string>>> $tested defaults to config/rulesets.php
     */
    public function startingKey(string $family, ?array $tested = null): ?string
    {
        $start = Rulesets::starting($family, (bool)($this->config['rulesets']['verify'] ?? true), $tested, $this->dir);
        return $start === null ? null : (string)$start['key'];
    }

    /**
     * The families of two rulesets when they differ, [family of $from, family of $to]; null when they are one family (or the
     * server does not know $to). Moving between families is the Game family card's switch, never the Ruleset page's.
     * @param ?array<string,array<string,array<string,string>>> $tested defaults to config/rulesets.php
     * @return ?array{0:string,1:string}
     */
    public function otherFamily(string $from, string $to, ?array $tested = null): ?array
    {
        $target = $this->targets($tested)[$to]['family'] ?? null;
        try {
            $current = (string)Rulesets::family($from, $this->dir);
        } catch (\RuntimeException) {
            return null;
        }
        return $target !== null && (string)$target !== $current ? [$current, (string)$target] : null;
    }

    /** The installed package's own spelling of $key (a key from the package list, not the caller's text); null when none matches. */
    public function installedKey(string $key): ?string
    {
        $key = Rulesets::canonical($key);
        foreach (array_keys(Rulesets::all($this->dir)) as $installed) {
            if ((string)$installed === $key) {
                return (string)$installed;
            }
        }
        return null;
    }

    /**
     * Drop a ruleset's own tables (named <key>_...) and forget its migrations, so switching back starts it afresh.
     * @return list<string> the tables dropped
     */
    private function dropTablesOf(string $key): array
    {
        if (preg_match(Rulesets::KEY_PATTERN, $key) !== 1) {
            return [];
        }
        $tables = array_map(static fn(array $r): string => (string)$r['t'], $this->db->fetchAll(
            "SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE :p",
            ['p' => $key . '\\_%']
        ));
        if ($tables !== []) {
            $this->db->execute('SET FOREIGN_KEY_CHECKS = 0');
            try {
                foreach ($tables as $t) {
                    $this->db->execute('DROP TABLE IF EXISTS `' . str_replace('`', '', $t) . '`');
                }
            } finally {
                $this->db->execute('SET FOREIGN_KEY_CHECKS = 1');
            }
        }
        $this->db->execute('DELETE FROM schema_migrations WHERE name LIKE :p', ['p' => $key . '/%']);
        return $tables;
    }
}
