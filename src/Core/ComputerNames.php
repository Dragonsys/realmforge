<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Made-up names for computer players: an account name that looks like one a person would pick (it shows in the Hall of Fame and
 * the standings), and a name for what they found. The engine's word lists are here; a ruleset adds its own
 * (`computer.names`). Every name is checked against the rules for real ones (Players::NAME_PATTERN and the family's own).
 */
final class ComputerNames
{
    private const FIRST = ['Alex', 'Amara', 'Anders', 'Beatrix', 'Bruno', 'Callum', 'Camila', 'Dario', 'Delia', 'Elias', 'Elena', 'Emre',
        'Farid', 'Freya', 'Gideon', 'Greta', 'Hana', 'Hugo', 'Ines', 'Ivan', 'Jonas', 'Jules', 'Kai', 'Karin', 'Lars', 'Leona',
        'Marta', 'Mateo', 'Nadia', 'Niko', 'Olga', 'Oscar', 'Pavel', 'Petra', 'Quinn', 'Rafael', 'Rhea', 'Samir', 'Sofia', 'Tariq',
        'Thea', 'Tomas', 'Uma', 'Viktor', 'Wren', 'Xavier', 'Yara', 'Zane', 'Mira', 'Dmitri', 'Lucia', 'Owen', 'Nora', 'Felix'];

    private const LAST = ['Archer', 'Barlow', 'Castell', 'Dunmore', 'Ellery', 'Fenwick', 'Garrity', 'Hollis', 'Ivers', 'Jarrow',
        'Kessler', 'Lindqvist', 'Marlowe', 'Novak', 'Orsini', 'Pemberton', 'Quill', 'Rowan', 'Sato', 'Thorne', 'Underhill', 'Vance',
        'Whitlock', 'Yates', 'Zeller', 'Brandt', 'Calder', 'Drummond', 'Ferris', 'Gallo', 'Hale', 'Kovac', 'Larsen', 'Moreau'];

    private const WORDS = ['amber', 'badger', 'cobalt', 'dusk', 'ember', 'falcon', 'granite', 'harbor', 'iron', 'juniper', 'kestrel',
        'lantern', 'maple', 'nomad', 'otter', 'pine', 'quartz', 'raven', 'saffron', 'timber', 'umber', 'violet', 'willow', 'yarrow',
        'zephyr', 'ash', 'birch', 'cinder', 'drift', 'fable', 'glen', 'heron', 'ivory', 'jade', 'lynx', 'moss', 'north', 'onyx',
        'pebble', 'quiver', 'rook', 'sable', 'thistle', 'vale', 'wolf', 'fox', 'crow', 'stag', 'wren', 'marten'];

    private const EMPIRE_A = ['Ash', 'Bright', 'Cold', 'Dawn', 'East', 'Fair', 'Green', 'High', 'Iron', 'Long', 'Mist', 'North', 'Oak',
        'Red', 'Silver', 'Storm', 'Thorn', 'West', 'White', 'Wild', 'Amber', 'Black', 'Crown', 'Gold', 'Stone', 'Raven', 'Wolf',
        'Elder', 'Hollow', 'Sun'];

    private const EMPIRE_B = ['haven', 'hold', 'march', 'reach', 'vale', 'wick', 'ford', 'gate', 'ridge', 'moor', 'fall', 'crest',
        'field', 'shire', 'watch', 'mere', 'stead', 'hollow', 'wood', 'port', 'keep', 'bridge', 'cross', 'dale'];

    /** @param list<string> $words extra words from the ruleset (`computer.names.players`) */
    public function __construct(private Random $random, private array $words = [], private array $empireWords = []) {}

    /** @param list<string> $items */
    private function pick(array $items): string
    {
        return $items[min(count($items) - 1, (int)floor($this->random->between(0, count($items) - 0.001)))];
    }

    /** An account name that passes Players::cleanName() and looks like a person's. */
    public function player(): string
    {
        $words = array_merge(self::WORDS, array_filter($this->words, static fn(string $w): bool => preg_match('/^[A-Za-z0-9]{2,12}$/', $w) === 1));
        $number = (int)floor($this->random->between(1, 99.99));
        $year = (int)floor($this->random->between(70, 99.99));
        $name = match ((int)floor($this->random->between(0, 6.99))) {
            0 => $this->pick(self::FIRST) . $this->pick(self::LAST),
            1 => strtolower($this->pick(self::FIRST)) . '_' . strtolower($this->pick(self::LAST)),
            2 => ucfirst($this->pick($words)) . ucfirst($this->pick($words)),
            3 => $this->pick($words) . $number,
            4 => $this->pick(self::FIRST) . $year,
            5 => strtolower($this->pick(self::FIRST)) . '.' . strtolower($this->pick(self::LAST)),
            default => ucfirst($this->pick($words)) . $this->pick(self::FIRST),
        };
        $name = substr($name, 0, 24);
        return preg_match(Players::NAME_PATTERN, $name) === 1 ? $name : 'Player' . $number . $year;
    }

    /** A name for what a computer player founds: "Ashhaven", "Silver Reach". Checked against the empire name rule by the caller. */
    public function empire(): string
    {
        if ($this->empireWords !== [] && $this->random->between(0, 1) < 0.4) {
            return substr($this->pick($this->empireWords), 0, 32);
        }
        $a = $this->pick(self::EMPIRE_A);
        $b = $this->pick(self::EMPIRE_B);
        return $this->random->between(0, 1) < 0.5 ? $a . $b : $a . ' ' . ucfirst($b);
    }
}
