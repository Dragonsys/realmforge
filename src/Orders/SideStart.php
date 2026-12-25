<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * What a new side begins with, as OrdersRulesetInterface::startSide() answers: the units to create, each with the place to put it
 * on, or null to let the core's placement choose (GameMap::place(), by the map's `start` rules).
 */
final readonly class SideStart
{
    /** @param list<array{type:string, place:?string}> $units */
    public function __construct(public array $units = []) {}
}
