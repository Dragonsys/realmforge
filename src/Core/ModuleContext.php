<?php

declare(strict_types=1);

namespace RealmForge\Core;

/** What a module gets from the core: its name, the database, the clock, the game, its settings and preferences. */
final class ModuleContext
{
    /** @param array<string,mixed> $manifest */
    public function __construct(
        public readonly string $name,
        public readonly array $manifest,
        public readonly Database $db,
        public readonly Clock $clock,
        public readonly FamilyGame $game,
        private Modules $modules,
    ) {}

    /** The module's settings: what the admin set, or the manifest's defaults. @return array<string,bool|int|string> */
    public function settings(): array
    {
        return $this->modules->settings($this->name);
    }

    public function setting(string $key): bool|int|string|null
    {
        return $this->settings()[$key] ?? null;
    }

    /** A player's preferences for the module, or the manifest's defaults. @return array<string,bool|int|string> */
    public function preferences(int $userId): array
    {
        return $this->modules->preferences($this->name, $userId);
    }

    /** The module's own table name: mod_<name>_<table>. */
    public function table(string $table): string
    {
        return 'mod_' . $this->name . '_' . $table;
    }

    /** Where the module's pages start: /m/<name>. */
    public function path(string $rest = ''): string
    {
        return '/m/' . $this->name . ($rest === '' ? '' : '/' . ltrim($rest, '/'));
    }
}
