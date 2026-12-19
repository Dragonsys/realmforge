<?php

declare(strict_types=1);

namespace RealmForge\Core;

/** A restore is refused or cannot go on; the message says why, in words for the admin panel. */
class RestoreError extends \RuntimeException
{
}
