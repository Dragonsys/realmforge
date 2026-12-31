<?php

declare(strict_types=1);

namespace RealmForge\Saga;

/**
 * What one round of a fight left behind (FightRound::play()): both fighters as they stand, the blows struck in order, and how the fight
 * ended (`won`, `lost` or `fled`, from the character's side; null while it goes on).
 *
 * A blow is `round`, `by` (`hero` or `foe`), `kind` (`attack`, `flee` or `regen`), `hit`, `damage` and `hp`: whether it landed (for a
 * flight, whether it worked), what it did (for a regen, the hit points gained or lost), and the hit points the one struck (the one
 * healed, for a regen) had afterwards.
 */
final readonly class RoundResult
{
    /**
     * @param list<array{round:int, by:string, kind:string, hit:bool, damage:int, hp:int}> $blows
     */
    public function __construct(public Combatant $hero, public Combatant $foe, public array $blows, public ?string $end) {}
}
