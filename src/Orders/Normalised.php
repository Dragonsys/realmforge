<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * Step 1 of the resolver's answer: every unit's order after normalising, in unit order, and for each order that was changed into
 * a hold the reason it could not be carried out.
 */
final readonly class Normalised
{
    /**
     * @param array<int,Order> $orders one for every unit, lowest unit id first
     * @param array<int,string> $reasons unit id => why its order became a hold
     */
    public function __construct(public array $orders, public array $reasons) {}
}
