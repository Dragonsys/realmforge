<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\Clock;
use RealmForge\Core\Database;
use RealmForge\Core\GameError;
use RealmForge\Core\NewsService;
use RealmForge\Saga\Rulesets\SagaRulesetInterface;

/**
 * Making a character and what happens to it as it grows (docs/SAGA_PLAN.md#architecture): creating it from the choices a ruleset offers,
 * giving it experience and the levels that earns, letting its player spend the stat points a level gives, and the cost of dying. Every
 * method is one transaction that takes the character's row first, so a failure leaves nothing half done, and every number comes from the
 * ruleset's hooks: this class decides who may do what and stores the answer.
 *
 * What a player sees of it goes to the news: a new character, a level reached and a fall are public lines, worded from `news.saga_*`.
 */
final class CharacterService
{
    /** A character's name: the rule of the Orders family's sides and the empire's names, 3 to 32 letters, digits, spaces, dots, dashes or apostrophes. */
    public const NAME_PATTERN = "/^[\\p{L}\\p{N}][\\p{L}\\p{N} .'\\-]{1,30}[\\p{L}\\p{N}.]$/u";

    private readonly DayClock $days;

    public function __construct(
        private Database $db,
        private Clock $clock,
        private SagaRulesetInterface $ruleset,
        private CharacterStore $characters,
        private NewsService $news,
    ) {
        $this->days = DayClock::fromDay($ruleset->day());
    }

    /**
     * Make the player's character in the round, as the ruleset's newCharacter() begins it, on the game day it is now. It is scored as it
     * is made, so the rankings never show it at 0 for want of a new day.
     * @param array<string,mixed> $choices what the player picked: an option for each group the ruleset offers (`class`, the origins)
     * @return array{character_id:int, name:string}
     * @throws GameError no_round, create_closed, already_created, bad_character_name, character_name_taken, bad_choice
     */
    public function create(int $roundId, int $userId, string $name, array $choices): array
    {
        $name = trim($name);
        $picked = $this->checkChoices($choices);
        return $this->db->transaction(function () use ($roundId, $userId, $name, $picked): array {
            // the round's row serialises creations, so the name and the one-character rule are checked against the characters there really are
            $now = $this->clock->now();
            $open = $this->characters->roundOpen($roundId, $now, true);
            if ($open === null) {
                throw new GameError('no_round');
            }
            if (!$open) {
                throw new GameError('create_closed');
            }
            if ($this->characters->forPlayer($roundId, $userId) !== null) {
                throw new GameError('already_created');
            }
            if (preg_match(self::NAME_PATTERN, $name) !== 1 || str_contains($name, '  ')) {
                throw new GameError('bad_character_name');
            }
            if ($this->characters->nameTaken($roundId, $name)) {
                throw new GameError('character_name_taken');
            }
            $state = $this->ruleset->newCharacter($picked);
            $id = $this->characters->insert($roundId, $userId, $name, $state, $this->ruleset->score($state), $this->days->index($now), $now);
            $this->news->post($roundId, $id, 'saga_created', ['name' => $name], true, $name);
            return ['character_id' => $id, 'name' => $name];
        });
    }

    /**
     * Give a character experience and gold (a victory, an errand, a prize): the ruleset's advance() adds the experience and the levels it
     * earns, and a level reached is told in the news. This is what a won fight calls; the gold is added as it is, and never takes the
     * purse below nothing.
     * @return StoredCharacter the character as it is now
     * @throws GameError no_character
     */
    public function award(int $characterId, int $xp, int $gold = 0): StoredCharacter
    {
        return $this->change($characterId, function (StoredCharacter $c) use ($xp, $gold): CharacterState {
            $grown = $this->ruleset->advance($c->state, $xp);
            if ($grown->level > $c->state->level) {
                $this->news->post($c->roundId, $c->id, 'saga_level', ['name' => $c->name, 'level' => $grown->level], true, $c->name);
            }
            return $gold === 0 ? $grown : $grown->with(['gold' => max(0, $grown->gold + $gold)]);
        });
    }

    /**
     * The player puts the stat points a level gave into the stats of their choice, in one go.
     * @param array<string,mixed> $points stat key => how many points to put into it
     * @throws GameError no_character, bad_param, bad_stat, not_enough_points, stat_maxed
     */
    public function spend(int $characterId, array $points): StoredCharacter
    {
        $stats = $this->ruleset->stats();
        $given = [];
        foreach ($points as $stat => $amount) {
            if (!isset($stats[(string)$stat])) {
                throw new GameError('bad_stat', ['stat' => (string)$stat]);
            }
            if (!is_int($amount) || $amount < 0 || $amount > 1000) {
                throw new GameError('bad_param', ['param' => 'points']);
            }
            if ($amount > 0) {
                $given[(string)$stat] = $amount;
            }
        }
        if ($given === []) {
            throw new GameError('bad_param', ['param' => 'points']);
        }
        return $this->change($characterId, function (StoredCharacter $c) use ($given, $stats): CharacterState {
            if (array_sum($given) > $c->state->points) {
                throw new GameError('not_enough_points', ['need' => array_sum($given), 'have' => $c->state->points]);
            }
            foreach ($given as $stat => $amount) {
                if (($c->state->stats[$stat] ?? 0) + $amount > $stats[$stat]['max']) {
                    throw new GameError('stat_maxed', ['stat' => $stat, 'max' => $stats[$stat]['max']]);
                }
            }
            return $this->ruleset->spend($c->state, $given);
        }, true);
    }

    /**
     * A character falls: the ruleset's defeat() takes its share of gold and experience and puts it where the dead go. This is what a lost
     * fight calls.
     * @param ?string $event the public news line that tells of it (`news.<event>`, given the character's `name` and $params), or null when
     *     the caller tells it itself, as a duel does
     * @param array<string,int|string> $params
     * @throws GameError no_character
     */
    public function defeat(int $characterId, ?string $event = 'saga_fell', array $params = []): StoredCharacter
    {
        return $this->change($characterId, function (StoredCharacter $c) use ($event, $params): CharacterState {
            if ($c->state->alive && $event !== null) {
                $this->news->post($c->roundId, $c->id, $event, ['name' => $c->name] + $params, true, $c->name);
            }
            return $c->state->alive ? $this->ruleset->defeat($c->state) : $c->state;
        });
    }

    /**
     * One change to a character in one transaction: its row is taken, $change says what it becomes, and the answer is stored with its new
     * score.
     * @param callable(StoredCharacter):CharacterState $change
     * @param bool $byPlayer whether it was the player's own doing (it counts as playing for the game list's active players)
     * @throws GameError no_character
     */
    private function change(int $characterId, callable $change, bool $byPlayer = false): StoredCharacter
    {
        return $this->db->transaction(function () use ($characterId, $change, $byPlayer): StoredCharacter {
            $c = $this->characters->find($characterId, true) ?? throw new GameError('no_character');
            $state = $change($c);
            $this->characters->save($c->id, $state, $this->ruleset->score($state), null, $byPlayer ? $this->clock->now() : null);
            return $this->characters->find($c->id) ?? throw new GameError('no_character');
        });
    }

    /**
     * The picks a ruleset asks for, each one of the group's options.
     * @param array<string,mixed> $choices
     * @return array<string,string>
     * @throws GameError bad_choice
     */
    private function checkChoices(array $choices): array
    {
        $picked = [];
        foreach ($this->ruleset->newCharacterChoices() as $group => $options) {
            $option = $choices[$group] ?? null;
            if (!is_string($option) || !in_array($option, $options, true)) {
                throw new GameError('bad_choice', ['group' => $group]);
            }
            $picked[$group] = $option;
        }
        return $picked;
    }
}
