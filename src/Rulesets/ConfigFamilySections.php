<?php

declare(strict_types=1);

namespace RealmForge\Rulesets;

use RealmForge\Core\RoundNames;

/**
 * What the Orders, Saga and Traders config rulesets share beyond the core's page sections (ConfigSections): no rankings column to hide, the
 * round names, and the modules as the config lists them.
 */
trait ConfigFamilySections
{
    use ConfigSections;

    public function rankingsHide(): array
    {
        return [];
    }

    public function roundNames(): array
    {
        $names = $this->config['round']['names'] ?? [];
        return RoundNames::parseList(is_array($names) || is_string($names) ? $names : []);
    }

    public function modules(): mixed
    {
        return $this->config['modules'] ?? null;
    }
}
