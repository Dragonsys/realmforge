<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Where game dice come from. The engine asks for numbers through this interface, so tests can pass a source that
 * gives known numbers and check every outcome exactly.
 */
interface Random
{
    /** A number from $min to $max (both included), evenly spread. */
    public function between(float $min, float $max): float;
}
