<?php

declare(strict_types=1);

namespace RealmForge\Rulesets;

/**
 * The parts the schemas of the Orders, Saga and Traders families share: where a check starts, the core's page sections, and the small checks
 * the family's own sections are built from. The using class has SECTIONS and GAME_SECTIONS (its settings, and those that make a
 * config a game and not only an identity) and a checkIdentity() of its own, and adds its own checks around these.
 */
trait FamilySchemaChecks
{
    use IdentityChecks;

    /** @var list<string> */
    private array $errors = [];

    /** @return list<string> problems with the identity part, which every ruleset file must have */
    public function identity(array $c): array
    {
        $this->errors = [];
        $this->checkIdentity($c);
        return $this->errors;
    }

    /** Whether the config is still only an identity (a ruleset whose game is not written yet). */
    public function identityOnly(array $c): bool
    {
        return array_intersect(self::GAME_SECTIONS, array_keys($c)) === [];
    }

    /** Start a whole check: clear the problems, check the identity, and refuse any setting the family does not have ($what: "a Saga"). */
    private function startChecks(array $c, string $what): void
    {
        $this->errors = [];
        $this->checkIdentity($c);
        foreach (array_keys($c) as $k) {
            if (!in_array($k, self::SECTIONS, true)) {
                $this->error((string)$k, "is not a setting of $what ruleset (" . implode(', ', self::SECTIONS) . ')');
            }
        }
    }

    /** The identity's family: its key must be the family's own ($family), and $label names the family in the message. */
    private function checkFamily(array $c, string $family, string $label): void
    {
        if (($c['family'] ?? null) !== $family) {
            $this->error('family', "must be $family (this schema checks $label rulesets)");
        }
    }

    /** The core's page sections: their shape only. */
    private function checkCoreShape(array $c): void
    {
        foreach (['round', 'messages', 'navigation', 'layout', 'theme', 'themes', 'images', 'modules'] as $name) {
            if (array_key_exists($name, $c) && !is_array($c[$name])) {
                $this->error($name, 'must be a list of settings');
            }
        }
        if (is_array($c['messages'] ?? null) && array_key_exists('players', $c['messages']) && !is_bool($c['messages']['players'])) {
            $this->error('messages.players', 'must be true or false');
        }
        if (array_key_exists('default_theme', $c) && $c['default_theme'] !== null && !is_string($c['default_theme'])) {
            $this->error('default_theme', 'must be the key of a theme');
        }
        if (is_array($c['round'] ?? null) && array_key_exists('names', $c['round']) && !is_array($c['round']['names']) && !is_string($c['round']['names'])) {
            $this->error('round.names', 'must be a list of names');
        }
    }

    /**
     * The core's page sections: their shape, and `paths` as a list of engine path => the ruleset's own path. A family that checks its
     * paths against its own pages (the Orders schema) has a checkCore() of its own, which takes this one's place.
     */
    private function checkCore(array $c): void
    {
        $this->checkCoreShape($c);
        $paths = $c['paths'] ?? null;
        if ($paths !== null && (!is_array($paths) || ($paths !== [] && array_is_list($paths)))) {
            $this->error('paths', 'must be a list of engine path => path');
        } elseif (is_array($paths)) {
            foreach ($paths as $from => $to) {
                if (!is_string($to) || $to === '') {
                    $this->error("paths.$from", 'must be the ruleset\'s own path for the page');
                }
            }
        }
    }

    /**
     * Whether $value is a list of settings (an array that is not a list) with only $allowed keys; reports the problem if not.
     * @param list<string> $allowed
     * @phpstan-assert-if-true array<mixed> $value
     */
    private function settings(mixed $value, string $path, array $allowed, bool $required): bool
    {
        if ($value === null && !$required) {
            return false;
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->error($path, $value === null ? 'is missing' : 'must be a list of settings (' . implode(', ', $allowed) . ')');
            return false;
        }
        foreach (array_keys($value) as $k) {
            if (!in_array($k, $allowed, true)) {
                $this->error("$path.$k", 'is not a setting here (' . implode(', ', $allowed) . ')');
            }
        }
        return true;
    }

    /** @param array<mixed> $a */
    private function int(array $a, string $key, string $path, int $min, bool $required, int $max): void
    {
        if (!array_key_exists($key, $a)) {
            if ($required) {
                $this->error("$path.$key", 'is missing');
            }
            return;
        }
        if (!is_int($a[$key]) || $a[$key] < $min || $a[$key] > $max) {
            $this->error("$path.$key", "must be a whole number from $min to $max");
        }
    }

    private function error(string $path, string $message): void
    {
        $this->errors[] = "$path $message";
    }
}
