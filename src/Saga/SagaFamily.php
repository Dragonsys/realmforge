<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\GameFamily;
use RealmForge\Rulesets\InvalidRulesetException;
use RealmForge\Rulesets\RulesetPackages;
use RealmForge\Saga\Rulesets\ConfigSagaRuleset;
use RealmForge\Saga\Rulesets\SagaRulesetInterface;
use RealmForge\Saga\Rulesets\SagaRulesetSchema;

/**
 * The Saga family: character role-playing games on a daily budget of fights and moves (docs/SAGA_PLAN.md). A ruleset names it with
 * `"family": "saga"` in its manifest.
 *
 * Phase 1 builds the contract only. The family loads and checks a ruleset, but there are no characters, places or fights to run yet, so
 * start() answers null, the core's word for a game that is not written yet: the front page says the realm is being forged and the admin
 * dashboard says no round can start. Phase 2 (characters and places) brings the Game and its saga_ tables.
 */
final class SagaFamily implements GameFamily
{
    use RulesetPackages;

    public const KEY = 'saga';

    public function key(): string
    {
        return self::KEY;
    }

    /**
     * Always null while the family has no game of its own to run (phase 2). A config that tries to be a game and is wrong is a mistake
     * that must be seen, so it is thrown, with every problem listed, and not hidden as "not ready".
     * @throws InvalidRulesetException
     */
    public function start(Database $db, array $ruleset, array $config, ?Clock $clock = null): ?FamilyGame
    {
        self::playable($ruleset);
        return null;
    }

    /**
     * The playable ruleset: the class its manifest names (rulesets/<key>/src/<Class>.php, namespace RealmForge\Rulesets\<Key>) when it
     * has one, otherwise ConfigSagaRuleset straight from its config.
     *
     * @param array<string,mixed> $config the ruleset's config (Rulesets::load())
     * @throws InvalidRulesetException when the config is not a whole, sound Saga game
     */
    public static function ruleset(array $config): SagaRulesetInterface
    {
        if (!is_string($config['class'] ?? null)) {
            return new ConfigSagaRuleset($config);
        }
        return self::packageRuleset($config, SagaRulesetInterface::class);
    }

    /**
     * The playable ruleset, or null while its config is only an identity.
     * @param array<string,mixed> $config
     * @throws InvalidRulesetException
     */
    public static function playable(array $config): ?SagaRulesetInterface
    {
        return (new SagaRulesetSchema())->identityOnly($config) ? null : self::ruleset($config);
    }
}
