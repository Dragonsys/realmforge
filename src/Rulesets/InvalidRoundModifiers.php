<?php

declare(strict_types=1);

namespace RealmForge\Rulesets;

/** A choice of round modifiers that cannot be applied; the message lists every problem, one per line. */
final class InvalidRoundModifiers extends \InvalidArgumentException
{
    /**
     * @param list<string> $keys the modifiers chosen
     * @param list<string> $problems
     */
    public function __construct(public readonly array $keys, public readonly array $problems)
    {
        parent::__construct('Round modifiers [' . implode(', ', $keys) . "] cannot be used:\n- " . implode("\n- ", $problems));
    }
}
