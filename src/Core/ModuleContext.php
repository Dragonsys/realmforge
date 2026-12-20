<?php

declare(strict_types=1);

namespace RealmForge\Core;

/** What a module gets from the core: its name, the database, the clock, the game, its settings and preferences. */
final class ModuleContext
{
    private ?ModuleImages $images = null;

    /** @param array<string,mixed> $manifest */
    public function __construct(
        public readonly string $name,
        public readonly array $manifest,
        public readonly Database $db,
        public readonly Clock $clock,
        public readonly FamilyGame $game,
        private Modules $modules,
    ) {}

    /**
     * The address of one of the game's own pages as the running ruleset names it: pass the engine path (`/empire/bank`,
     * `/messages/3`, a query string may follow). A module links to a game page with this and never writes the path by hand,
     * because a ruleset may rename it (docs/RULESETS.md#paths). Its views get the same as `$paths->url(...)`.
     */
    public function gameUrl(string $path): string
    {
        return $this->game->paths()->url($path);
    }

    /** The module API the manifest says it was written for (1 or 2). */
    public function api(): int
    {
        return is_int($this->manifest['api'] ?? null) ? $this->manifest['api'] : 1;
    }

    /**
     * The host (API 2): what the module uses to play a move for a player, bound to this module so the ruleset's limits for
     * it apply (docs/MODULES.md#the-host).
     * @throws ModuleError for a module on API 1, which never had it
     */
    public function host(): ModuleHost
    {
        if ($this->api() < 2) {
            throw new ModuleError("{$this->name} is on module API 1, which has no host: its manifest must say \"api\": 2.");
        }
        return $this->game->moduleHost($this->name);
    }

    /**
     * This module's part of the change an `empire.turn_ended` event carries (API 2): what the listener asks of the
     * character goes through it, so the ruleset's `modules.<name>.allow` for this module is what limits it.
     * @param array<string,mixed> $event the event the listener was given
     * @throws ModuleError for a module on API 1, or an event that carries no change
     */
    public function change(array $event): EmpireChange
    {
        if ($this->api() < 2) {
            throw new ModuleError("{$this->name} is on module API 1, which has no EmpireChange: its manifest must say \"api\": 2.");
        }
        $set = $event['change'] ?? null;
        if (!$set instanceof EmpireChangeSet) {
            throw new ModuleError('This event carries no change to make.');
        }
        return $set->by($this->name);
    }

    /**
     * The game's dice (API 2): the same source Play::random() gives a move, so a test that fixes the game's dice fixes the
     * numbers a listener draws too. A listener draws from it (a daily prize draw, say) instead of reaching into the engine.
     * @throws ModuleError for a module on API 1, which never had it
     */
    public function random(): Random
    {
        $this->needsApi2('random()');
        return $this->game->random();
    }

    /**
     * What the running ruleset lets this module do (API 2): its entry in the ruleset's `modules` section, read only
     * (`resource`, `maxStake`, `maxShare`, `daily`, `turns`, `allow`, and allows() and allowsPool()); null when the ruleset
     * has no entry for it, which is also what a module without host rights has.
     * @throws ModuleError for a module on API 1, which never had it
     */
    public function limits(): ?ModuleLimits
    {
        $this->needsApi2('limits()');
        return $this->game->moduleLimits($this->name);
    }

    /**
     * One of the module's own pictures (API 2: the `images` section of its manifest, files in its `assets/` folder) as an
     * <img> tag, or '' when there is none to show: no such key, a file that is missing or unreadable, or a module that is not
     * serving its files. The text stays either way. The size is icon, card or banner; the alt text is empty unless given,
     * except for `banner`, which defaults to the module's title.
     * @throws ModuleError for a module on API 1, which never had it
     */
    public function image(string $key, string $size = 'icon', ?string $alt = null): string
    {
        $this->needsApi2('image()');
        return $this->images()->tag($key, $size, $alt);
    }

    /** The module's pictures, which its views get as `$modImg` (API 2). @throws ModuleError for a module on API 1 */
    public function images(): ModuleImages
    {
        $this->needsApi2('images()');
        return $this->images ??= $this->modules->images($this->name);
    }

    /**
     * The running round's map, read only (API 2): its places and who stands on them, as the game shows them to anyone. A module
     * can look at the map and cannot place or move anything on it (writes may come later). With fog of war it sees nothing until
     * it looks `as()` a player. Null when the ruleset has no `map` section.
     * @throws ModuleError for a module on API 1, which never had it
     */
    public function map(): ?MapReader
    {
        $this->needsApi2('map()');
        $map = $this->game->map();
        return $map === null ? null : new MapReader($map, fn(): ?int => $this->game->rounds()->current()['round_id'] ?? null,
            fn(int $userId): ?array => $this->game->mapSubject($userId));
    }

    private function needsApi2(string $what): void
    {
        if ($this->api() < 2) {
            throw new ModuleError("{$this->name} is on module API 1, which has no $what: its manifest must say \"api\": 2.");
        }
    }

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
