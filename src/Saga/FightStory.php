<?php

declare(strict_types=1);

namespace RealmForge\Saga;

use RealmForge\Core\Lang;

/**
 * A fight told in words, for the fight pages (the JSON API gives the blows as they are and leaves the telling to the client): each blow of
 * the log as a line, and what the end paid or cost. A fight is kept from its fighter's side, so a duel read by the one who was challenged is
 * told the other way round: it is read `$asFoe`, and "you" is the foe.
 */
final class FightStory
{
    /**
     * The fight's blows as lines, each with the round it belongs to.
     * @param array<string,mixed> $fight a fight as FightStore gives it
     * @param ?int $round only the blows of this round (null: all of them)
     * @return list<array{round:int, text:string}>
     */
    public static function tell(Lang $lang, array $fight, bool $asFoe, ?int $round = null): array
    {
        $monster = $fight['kind'] === 'monster' && !$asFoe;
        // the other side, as the reader names it: a monster by its name in the ruleset's words ("the bog rat"), a character by its own
        $other = $asFoe ? (string)$fight['character_name'] : (string)$fight['foe'];
        if ($monster) {
            $other = mb_strtolower($lang->t('fight.the_monster', ['monster' => $fight['foe']]));
        }
        $lines = [];
        foreach ($fight['log'] as $blow) {
            if ($round !== null && $blow['round'] !== $round) {
                continue;
            }
            // the fighter strikes as the log says `hero`; the reader is the fighter unless the fight is read from the foe's side
            $reader = ($blow['by'] === 'hero') !== $asFoe;
            $suffix = match ($blow['kind']) {
                'attack' => $blow['hit'] ? '_hit' : '_miss',
                'flee' => $blow['hit'] ? '_away' : '_failed',
                default => $blow['damage'] >= 0 ? '_up' : '_down',
            };
            $who = $monster ? ucfirst($other) : $other;
            $lines[] = ['round' => (int)$blow['round'], 'text' => $lang->t('fight.' . ($reader ? 'you_' : '') . $blow['kind'] . $suffix,
                ['who' => $who, 'other' => $reader ? $other : $lang->t('fight.you'), 'damage' => $blow['damage'], 'amount' => abs((int)$blow['damage'])])];
        }
        return $lines;
    }

    /**
     * What the end of the fight paid or cost the reader, as a line.
     * @param array<string,mixed> $fight a fight as FightStore gives it
     */
    public static function outcome(Lang $lang, array $fight, bool $asFoe): string
    {
        $status = (string)$fight['status'];
        if ($status === 'drawn') {
            return $lang->t('fight.outcome_drawn');
        }
        if ($status === 'fled') {
            return $lang->t('fight.outcome_fled');
        }
        $o = $fight['outcome'];
        // the numbers are the fighter's; a duel read from the foe's side has the foe's own as foe_gold and foe_xp
        $gold = abs((int)($o[$asFoe ? 'foe_gold' : 'gold'] ?? 0));
        $xp = abs((int)($o[$asFoe ? 'foe_xp' : 'xp'] ?? 0));
        if ($asFoe ? $status === 'lost' : $status === 'won') {
            $line = $lang->t('fight.outcome_won', ['xp' => $xp, 'gold' => $gold]);
            $levels = $asFoe ? 0 : (int)($o['levels'] ?? 0);
            return $levels > 0 ? $line . ' ' . $lang->t($levels === 1 ? 'fight.outcome_level' : 'fight.outcome_levels', ['levels' => $levels]) : $line;
        }
        return $lang->t('fight.outcome_lost', ['xp' => $xp, 'gold' => $gold]);
    }
}
