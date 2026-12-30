<?php

declare(strict_types=1);

namespace RealmForge\Orders;

/**
 * A ruleset's `settle()` hook asked for something the settlement cannot do (see SettleResult). It is a mistake in the ruleset, not
 * in a player's order, so it is not a GameError: it rolls the turn back and shows up in the log, and the turn is tried again at the next run.
 */
final class InvalidSettleResult extends \LogicException
{
}
