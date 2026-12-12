<?php

declare(strict_types=1);

namespace RealmForge\Rulesets;

use RealmForge\Core\ModuleRoutes;
use RealmForge\Core\Web;

/**
 * Optional, for a ruleset class with pages that are not actions (a research status page, a bond market) or with
 * timed tasks of its own. Everything a player does on such a page is still one of the ruleset's actions
 * (RulesetInterface::rulesetActions()), posted to /empire/act/act.
 *
 * Pages go under /r/<ruleset key>/; their templates are found in rulesets/<key>/views/ first. Timed tasks are named
 * <ruleset key>_<name> on the admin page.
 */
interface RulesetPages
{
    /** Add the ruleset's pages, all under /r/<key>/. */
    public function routes(ModuleRoutes $routes, Web $web): void;

    /** Add the ruleset's timed tasks. */
    public function tasks(RulesetTasks $tasks): void;
}
