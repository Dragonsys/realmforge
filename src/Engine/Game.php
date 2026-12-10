<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Database;
use RealmForge\Rulesets\RulesetInterface;

/**
 * The engine's services for one ruleset, built once per request (or test) and shared by the pages, the timed tasks
 * and, later, the JSON API.
 */
final class Game
{
    public readonly EmpireStore $store;
    public readonly NewsService $news;
    public readonly Players $players;
    public readonly RoundService $rounds;
    public readonly Protection $protection;
    public readonly EmpireService $empires;
    public readonly MilitaryService $military;
    public readonly LandService $land;
    public readonly TurnService $turns;

    /** @param array<string,mixed> $config the server settings (security.password_min_length, ...) */
    public function __construct(
        public readonly Database $db,
        public readonly RulesetInterface $ruleset,
        array $config = [],
        public readonly Clock $clock = new Clock(),
    ) {
        $this->store = new EmpireStore($db);
        $this->news = new NewsService($db, $clock);
        $this->players = new Players($db, $clock,
            (int)($config['security']['password_min_length'] ?? 8), (int)($config['security']['password_max_length'] ?? 72));
        $this->rounds = new RoundService($db, $ruleset, $clock);
        $this->protection = new Protection($ruleset, $clock);
        $this->empires = new EmpireService($db, $ruleset, $this->store, $this->news, $clock);
        $this->military = new MilitaryService($ruleset, $this->empires);
        $this->land = new LandService($db, $ruleset, $this->empires, $this->protection);
        $this->turns = new TurnService($db, $ruleset, $this->empires, $this->news, $this->protection, $clock);
    }
}
