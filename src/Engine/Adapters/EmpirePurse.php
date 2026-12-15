<?php

declare(strict_types=1);

namespace RealmForge\Engine\Adapters;

use RealmForge\Core\Database;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireService;
use RealmForge\Rulesets\RulesetInterface;
use RealmForge\Shared\Contracts\Owner;
use RealmForge\Shared\Contracts\Purse;
use RealmForge\Shared\Contracts\Wallet;

/**
 * The empire family's Purse (docs/REALMFORGE_PLAN.md#shared-features): an empire's resources, changed inside
 * EmpireService::change(), so the empire is locked, fitted and saved with its new score in one transaction.
 */
final class EmpirePurse implements Purse
{
    public const KIND = 'empire';

    public function __construct(private EmpireService $empires, private RulesetInterface $ruleset, private Database $db) {}

    public static function owner(Empire $e): Owner
    {
        return new Owner(self::KIND, $e->id, $e->roundId, $e->name);
    }

    public function change(Owner $owner, callable $change): mixed
    {
        if ($owner->kind !== self::KIND) {
            throw new \InvalidArgumentException("An empire purse holds empires, not {$owner->kind}");
        }
        $out = null;
        $this->empires->change($owner->id, function (Empire $e) use ($change, &$out): void {
            $wallet = new Wallet($e->state->resources);
            $out = $change($wallet);
            $e->state = $e->state->with(['resources' => $wallet->amounts()]);
        });
        return $out;
    }

    public function owners(int $roundId, string $resource): array
    {
        return array_map(static fn(array $r): Owner => new Owner(self::KIND, (int)$r['empire_id'], $roundId, (string)$r['name']),
            $this->db->fetchAll(
                'SELECT e.empire_id, e.name FROM empires e JOIN empire_resources r ON r.empire_id = e.empire_id
                 WHERE e.round_id = :round AND e.status = \'active\' AND r.item_key = :k AND r.amount > 0 ORDER BY e.empire_id',
                ['round' => $roundId, 'k' => $resource]
            ));
    }

    public function resources(): array
    {
        return array_map('strval', array_keys($this->ruleset->resources()));
    }
}
