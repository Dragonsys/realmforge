<?php

declare(strict_types=1);

namespace RealmForge\Rulesets;

use RealmForge\Core\Rulesets;

/**
 * The check every ruleset schema makes of a config's identity: a key that is a short lowercase word, and a name and tagline that are
 * text. The using class has the error() that records a problem.
 */
trait IdentityChecks
{
    private function checkIdentityFields(array $c): void
    {
        if (!is_string($c['key'] ?? null) || preg_match(Rulesets::KEY_PATTERN, $c['key']) !== 1) {
            $this->error('key', 'must be a short lowercase word');
        }
        foreach (['name', 'tagline'] as $field) {
            if (!is_string($c[$field] ?? null) || trim($c[$field]) === '') {
                $this->error($field, 'must be text');
            }
        }
    }
}
