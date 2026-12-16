<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\Database;
use RealmForge\Core\EmpireChange;
use RealmForge\Core\EmpireChangeSet;
use RealmForge\Core\ModuleLimits;
use RealmForge\Core\NewsService;
use RealmForge\Rulesets\RulesetInterface;

/**
 * What the modules ask to change in one locked empire while an event runs: the `change` of an `empire.turn_ended` event,
 * and what the host's forEmpire() hands its callable. Each module asks through its own view (by(), a ModuleChange),
 * which lets only what the ruleset's `modules.<name>.allow` lists reach record(). apply() then makes the changes in the
 * order they were asked, on the empire's state in memory, in the transaction the empire is already locked in: the caller
 * (TurnService::apply(), EmpireModuleHost::forEmpire()) saves the empire as it always does.
 *
 * Clamping: a resource never goes below nothing (a `take` takes at most what is there), a meter stays between its lowest
 * and highest value, and an effect replaces the module's earlier one on the same modifier. Nothing here throws into the
 * turn: a change that fails to apply is logged and the rest go on.
 */
final class EmpireChanges implements EmpireChangeSet
{
    /** The effect source of a module: `mod:<name>`, cut to the column's 32 characters. */
    public const SOURCE_LENGTH = 32;

    /** @var list<array{0:string, 1:list<mixed>}> module, then the op: add|take|meter|effect|notice and its arguments */
    private array $asked = [];

    /** @var array<string,ModuleChange> */
    private array $views = [];

    /** How many have been built in this process: a test shows that a game nobody listens in builds none. */
    private static int $built = 0;

    public function __construct(
        private readonly Empire $empire,
        private readonly RulesetInterface $ruleset,
        private readonly Database $db,
        private readonly NewsService $news,
        private readonly EmpireService $empires,
        private readonly int $now,
    ) {
        self::$built++;
    }

    /** How many changes have been built in this process (for tests). */
    public static function built(): int
    {
        return self::$built;
    }

    public function by(string $module): EmpireChange
    {
        return $this->views[$module] ??= new ModuleChange($this, $this->empire, $this->ruleset, $module,
            ModuleLimits::of($module, $this->ruleset->feature('modules')));
    }

    /**
     * Note a change a module asked for and the ruleset allows (ModuleChange calls it).
     * @param list<mixed> $op
     */
    public function record(string $module, array $op): void
    {
        $this->asked[] = [$module, $op];
    }

    /** Forget what a module asked for: one of its listeners failed, so none of its changes for this event are made. */
    public function discard(string $module): void
    {
        $this->asked = array_values(array_filter($this->asked, static fn(array $a): bool => $a[0] !== $module));
    }

    /** What has been asked for and not applied yet. */
    public function pending(): int
    {
        return count($this->asked);
    }

    /** Make every change asked for, once, in order. A second call has nothing left to do. */
    public function apply(): void
    {
        $asked = $this->asked;
        $this->asked = [];
        if ($asked === []) {
            return;
        }
        $e = $this->empire;
        $resources = $e->state->resources;
        $meters = $e->state->meters;
        $effects = false;
        foreach ($asked as [$module, $op]) {
            try {
                switch ($op[0]) {
                    case 'add':
                        $have = $resources[$op[1]] ?? 0;
                        $resources[$op[1]] = $op[2] > PHP_INT_MAX - $have ? PHP_INT_MAX : $have + $op[2];
                        break;
                    case 'take':
                        $resources[$op[1]] = max(0, ($resources[$op[1]] ?? 0) - $op[2]);
                        break;
                    case 'meter':
                        $def = $this->ruleset->meters()[$op[1]] ?? null;
                        if ($def !== null) {
                            $meters[$op[1]] = round(max($def['min'], min($def['max'], ($meters[$op[1]] ?? $def['start']) + $op[2])), 4);
                        }
                        break;
                    case 'effect':
                        $this->setEffect($module, (string)$op[1], (float)$op[2], (int)$op[3]);
                        $effects = true;
                        break;
                    case 'notice':
                        $this->news->post($e->roundId, $e->id, "module.$module.{$op[1]}", (array)$op[2], (bool)$op[3], $e->name);
                        break;
                }
            } catch (\Throwable $ex) {
                error_log("RealmForge: a change by module '$module' ({$op[0]}) could not be applied: " . $ex->getMessage());
            }
        }
        $e->state = $e->state->with(['resources' => $resources, 'meters' => $meters]);
        if ($effects) {
            $e->state = $e->state->with(['effects' => $this->empires->effectsOf($e->id)]);
        }
    }

    /** Store the effect, in place of the module's earlier one on the modifier; its state is folded in by apply(). */
    private function setEffect(string $module, string $modifier, float $value, int $minutes): void
    {
        $source = substr("mod:$module", 0, self::SOURCE_LENGTH);
        $this->db->execute('DELETE FROM empire_effects WHERE empire_id = :e AND source = :s AND modifier = :m',
            ['e' => $this->empire->id, 's' => $source, 'm' => $modifier]);
        $this->db->execute(
            'INSERT INTO empire_effects (empire_id, modifier, value, source, expires_at) VALUES (:e, :m, :v, :s, :until)',
            ['e' => $this->empire->id, 'm' => $modifier, 'v' => $value, 's' => $source, 'until' => $this->now + $minutes * 60]
        );
    }
}
