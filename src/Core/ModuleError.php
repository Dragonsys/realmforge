<?php

declare(strict_types=1);

namespace RealmForge\Core;

/** A module cannot be installed, switched on or loaded; the message says why, for the admin panel. */
final class ModuleError extends \RuntimeException
{
}
