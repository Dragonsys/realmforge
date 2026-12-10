<?php

declare(strict_types=1);

namespace Realmforge\Rulesets;

/** A ruleset file that fails RulesetSchema; the message lists every problem, one per line. */
final class InvalidRulesetException extends \RuntimeException
{
    /** @param list<string> $problems */
    public function __construct(string $key, public readonly array $problems)
    {
        parent::__construct("Ruleset '$key' is not valid:\n- " . implode("\n- ", $problems));
    }
}
