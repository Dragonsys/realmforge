<?php

declare(strict_types=1);

namespace RealmForge\Core;

/** A backup file is not in the exact format BackupService writes (DumpReader); the message names the line. */
final class DumpError extends RestoreError
{
}
