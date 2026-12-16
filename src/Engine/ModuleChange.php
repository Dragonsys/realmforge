<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\EmpireChange;
use RealmForge\Core\ModuleLimits;
use RealmForge\Rulesets\RulesetInterface;

/**
 * One module's view of an empire's pending change (Core\EmpireChange): it checks what the module asks for, lets only
 * what the ruleset's `modules.<name>.allow` lists through to the change set (EmpireChanges), and tells the module
 * whether it will be applied. A request the ruleset does not allow is left out and logged once for the module and key
 * in this process, so a ruleset that forgot to list something shows in the server log and not on every turn.
 */
final class ModuleChange implements EmpireChange
{
    /** The name of a notice's event: `module.<name>.<event>` must fit the news column (64). */
    private const EVENT = '/^[a-z][a-z0-9_]{0,23}$/';

    /** The longest modifier name an effect row holds. */
    private const MODIFIER_LENGTH = 64;

    /** Longest a timed effect lasts: thirty days, as a daily item's. */
    public const MAX_MINUTES = 43200;

    /** @var array<string,true> what has been logged as ignored: module|key */
    private static array $told = [];

    public function __construct(
        private readonly EmpireChanges $set,
        private readonly Empire $empire,
        private readonly RulesetInterface $ruleset,
        private readonly string $module,
        private readonly ?ModuleLimits $limits,
    ) {}

    /** Forget what has been logged as ignored (for tests that look at the log). */
    public static function forgetLogged(): void
    {
        self::$told = [];
    }

    public function empireId(): int
    {
        return $this->empire->id;
    }

    public function balance(string $resource): int
    {
        $this->resource($resource);
        return $this->empire->state->resource($resource);
    }

    public function meterValue(string $meter): float
    {
        $def = $this->ruleset->meters()[$meter] ?? throw new \InvalidArgumentException("There is no meter '$meter'");
        return $this->empire->state->meters[$meter] ?? $def['start'];
    }

    public function add(string $resource, int $amount): bool
    {
        $this->resource($resource);
        $this->amount($amount);
        return $this->ask($resource, ['add', $resource, $amount]);
    }

    public function take(string $resource, int $amount): bool
    {
        $this->resource($resource);
        $this->amount($amount);
        return $this->ask($resource, ['take', $resource, $amount]);
    }

    public function moveMeter(string $meter, float $by): bool
    {
        if (!isset($this->ruleset->meters()[$meter])) {
            throw new \InvalidArgumentException("There is no meter '$meter'");
        }
        if (!is_finite($by)) {
            throw new \InvalidArgumentException('A meter moves by a finite number');
        }
        return $this->ask($meter, ['meter', $meter, $by]);
    }

    public function setEffect(string $modifier, float $value, int $minutes): bool
    {
        if ($modifier === '' || strlen($modifier) > self::MODIFIER_LENGTH) {
            throw new \InvalidArgumentException('An effect names a modifier of 1 to ' . self::MODIFIER_LENGTH . ' characters');
        }
        if (!is_finite($value) || (!str_starts_with($modifier, '+') && $value <= 0)) {
            throw new \InvalidArgumentException('An effect is a multiplier above 0 (a bonus, for a + name, is any finite number)');
        }
        if ($minutes < 1 || $minutes > self::MAX_MINUTES) {
            throw new \InvalidArgumentException('An effect lasts 1 to ' . self::MAX_MINUTES . ' minutes');
        }
        return $this->ask("effect.$modifier", ['effect', $modifier, $value, $minutes]);
    }

    public function notice(string $event, array $params = [], bool $public = false): bool
    {
        if (preg_match(self::EVENT, $event) !== 1) {
            throw new \InvalidArgumentException('A notice event is a short lower-case word (letters, digits and _)');
        }
        if (json_encode($params) === false) {
            throw new \InvalidArgumentException('A notice\'s parameters must be plain data');
        }
        return $this->ask('notice', ['notice', $event, $params, $public]);
    }

    /** @param list<mixed> $op */
    private function ask(string $key, array $op): bool
    {
        if ($this->limits === null || !$this->limits->allows($key)) {
            $this->ignored($key);
            return false;
        }
        $this->set->record($this->module, $op);
        return true;
    }

    private function resource(string $resource): void
    {
        if (!isset($this->ruleset->resources()[$resource])) {
            throw new \InvalidArgumentException("There is no resource '$resource'");
        }
    }

    private function amount(int $amount): void
    {
        if ($amount < 1) {
            throw new \InvalidArgumentException('An amount is a whole number of at least 1');
        }
    }

    private function ignored(string $key): void
    {
        $id = $this->module . '|' . $key . '|' . ($this->limits === null ? '-' : '+');
        if (isset(self::$told[$id])) {
            return;
        }
        self::$told[$id] = true;
        error_log($this->limits === null
            ? "RealmForge: module '{$this->module}' asked to change '$key', but the ruleset has no modules.{$this->module} entry; ignored"
            : "RealmForge: module '{$this->module}' asked to change '$key', which modules.{$this->module}.allow does not list; ignored");
    }
}
