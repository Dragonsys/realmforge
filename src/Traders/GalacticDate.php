<?php

declare(strict_types=1);

namespace RealmForge\Traders;

/**
 * The game's own calendar, the Galactic Standard Date (docs/TRADERS_PARITY.md row U-31): "GSD 37.73" is day 37 since the round began, and
 * 73 hundredths of the day after that. A hundredth is 14.4 minutes, and is cut, never rounded, so the date never runs ahead of the clock.
 * The round's first moment is GSD 0.00.
 */
final class GalacticDate
{
    /**
     * The date at $now in a round that began at $start.
     * @return array{day:int, hundredths:int, text:string} `text` is the date as it is written, "37.73"
     */
    public static function at(int $now, int $start): array
    {
        $seconds = max(0, $now - $start);
        $day = intdiv($seconds, 86400);
        $hundredths = intdiv($seconds % 86400 * 100, 86400);
        return ['day' => $day, 'hundredths' => $hundredths, 'text' => sprintf('%d.%02d', $day, $hundredths)];
    }
}
