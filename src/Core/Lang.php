<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Player-facing text. The engine's wording is in lang/engine/en.php; a ruleset's rulesets/<key>/lang/en.php overrides any of
 * it and names its own items, so each game speaks in its own voice. The engine stores language keys with parameters
 * (news, tick events, refusals) and only turns them into text here.
 *
 * In a text, {name} is replaced by the parameter: numbers are formatted, and a key such as "plains" becomes its name.
 * A key's name is looked up as "<parameter>.<key>" (reason.max), then "name.<key>" (name.plains); without either it is
 * the key itself, capitalised, with spaces for underscores ("Plains").
 *
 * The engine's own names for things and pages are lang keys a ruleset renames (docs/RULESETS.md#names-for-things-and-pages):
 * `term.<name>` (lower case, singular and plural: `term.empire`, `term.empires`) and `page.<key>` (a page or menu
 * entry: `page.war`). A text names them with {term.empire} (as stored), {Term.empire} (first letter capital),
 * {a_term.empire} ("an empire", "a realm"), {A_term.empire} (the same at the start of a sentence) and {page.war}, so a
 * ruleset that renames `term.empire` renames it everywhere the engine speaks of it.
 *
 * {term.acre:acres} is a unit's word chosen by a count: the parameter `acres` is the count, and the text reads `term.acre`
 * for exactly one and `term.acres` (the singular's name with an s) for any other number, so "{acres} {term.acre:acres}"
 * reads "1 acre" or "5 acres", or "1 planet" or "5 planets" in a ruleset that renames them.
 *
 * {a_<param>} and {A_<param>} put "a" or "an" before a parameter's wording, rendered as {<param>} would be: a text
 * says "struck {target} with {a_type}" and the game reads "with an Arrow storm" (the same vowel rule as {a_term.x}).
 * A parameter that is itself called `a_<name>` is printed as it is.
 *
 * A family may stand one term in for another: lang/family/<family>.php returns term key => the key it falls back to
 * (`'term.empire' => 'term.side'`), and a ruleset of that family that does not set the first key itself reads it as the
 * second, so an Orders game that calls its players' side `term.side` is not told "your empire" by the core's pages.
 */
final class Lang
{
    /** Parameters printed as they are: player-chosen text, and API parameter names. */
    private const LITERAL = ['empire', 'player', 'round', 'param', 'name', 'other', 'first', 'second', 'who', 'Who', 'alliance',
        'caster', 'attacker', 'ally', 'buyer', 'winner', 'goal_measure', 'by', 'detail', 'place', 'place_name', 'owner', 'distance', 'reach', 'radius', 'title',
        'starts', 'wait'];

    /** How deep a parameter's own wording may use other parameters (`restart.later` may name `{until}`). */
    private const NESTING = 2;

    private int $depth = 0;

    /** How deep a term's own wording may name other terms (`term.empire` may be `{term.side}`). */
    private int $termDepth = 0;

    /** @var array<string,string> */
    private array $strings = [];

    /**
     * @param ?string $dir a folder laid out as lang/ (engine/, <ruleset>/, family/), for tests; null reads the checkout's own
     * @param ?string $family the ruleset's family, for tests; null looks it up from the ruleset's manifest
     */
    public function __construct(private string $ruleset, private string $locale = 'en', private ?string $dir = null, ?string $family = null)
    {
        $root = $dir ?? dirname(__DIR__, 2) . '/lang';
        $files = $dir === null
            ? [dirname(__DIR__, 2) . "/lang/engine/$locale.php", dirname(__DIR__, 2) . "/rulesets/$ruleset/lang/$locale.php"]
            : ["$dir/engine/$locale.php", "$dir/$ruleset/$locale.php"];
        $own = [];
        foreach ($files as $i => $file) {
            if (preg_match('#^[a-z0-9]+$#', $ruleset) === 1 && preg_match('#^[a-z]{2}$#', $locale) === 1 && is_file($file)) {
                $data = require $file;
                if (is_array($data)) {
                    $this->strings = $data + $this->strings;
                    if ($i === 1) {
                        $own = $data;
                    }
                }
            }
        }
        $this->fallBack($root, $family ?? self::familyOf($ruleset), $own);
    }

    /**
     * The words of another ruleset in the same locale and from the same folder, such as a past round's on the Hall of Fame;
     * this Lang itself when it is the same ruleset.
     */
    public function forRuleset(string $ruleset): self
    {
        return $ruleset === $this->ruleset ? $this : new self($ruleset, $this->locale, $this->dir);
    }

    /** The key of the ruleset's family, or null for a ruleset this checkout does not know. */
    private static function familyOf(string $ruleset): ?string
    {
        try {
            return Rulesets::family($ruleset);
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * Applies the family's term fallbacks (lang/family/<family>.php): each key the ruleset's own file leaves out reads as the
     * key it falls back to, as long as that key has a wording.
     * @param array<string,string> $own the ruleset's own lines
     */
    private function fallBack(string $root, ?string $family, array $own): void
    {
        if ($family === null || preg_match('#^[a-z0-9]+$#', $family) !== 1 || !is_file("$root/family/$family.php")) {
            return;
        }
        $fallbacks = require "$root/family/$family.php";
        foreach (is_array($fallbacks) ? $fallbacks : [] as $key => $source) {
            if (is_string($key) && is_string($source) && !isset($own[$key]) && isset($this->strings[$source])) {
                $this->strings[$key] = '{' . $source . '}';
            }
        }
    }

    /** The language this wording is in (a two-letter code). */
    public function locale(): string
    {
        return $this->locale;
    }

    /**
     * The languages a game offers: `en`, and every two-letter file in lang/engine or in the ruleset's lang folder.
     * @return list<string>
     */
    public static function available(string $ruleset): array
    {
        $root = dirname(__DIR__, 2);
        $found = ['en'];
        $folders = preg_match('#^[a-z0-9]+$#', $ruleset) === 1 ? ["$root/lang/engine", "$root/rulesets/$ruleset/lang"] : ["$root/lang/engine"];
        foreach ($folders as $folder) {
            foreach (glob($folder . '/*.php') ?: [] as $file) {
                $code = basename($file, '.php');
                if (preg_match('#^[a-z]{2}$#', $code) === 1) {
                    $found[] = $code;
                }
            }
        }
        $found = array_values(array_unique($found));
        sort($found);
        return $found;
    }

    public function has(string $key): bool
    {
        return isset($this->strings[$key]);
    }

    /** @param array<string,mixed> $params */
    public function t(string $key, array $params = []): string
    {
        return $this->fill($this->strings[$key] ?? $key, $params);
    }

    /**
     * The engine's name for a kind of thing a player rules or deals with (`term.<name>`: empire, empires, alliance,
     * alliances, treaty, treaties, land, acre, acres), in lower case as stored, or with a capital first letter. A name the language has no
     * word for is the name itself, with spaces for underscores.
     */
    public function term(string $name, bool $capital = false): string
    {
        $text = $this->termText("term.$name") ?? str_replace('_', ' ', $name);
        return $capital ? self::capital($text) : $text;
    }

    /**
     * What an admin page calls a player's place in the running round: the family's `family.<family>.thing` and `.things` (an Orders game's side,
     * in the ruleset's own word), else the empire term. An Empire game's page keeps its plain "empire".
     */
    public function thing(?string $family, bool $plural = false): string
    {
        $key = "family.$family.thing" . ($plural ? 's' : '');
        return $family !== null && $this->has($key) ? $this->t($key) : $this->term($plural ? 'empires' : 'empire');
    }

    /**
     * The name of a page or menu entry (`page.<key>`: war, diplomacy, rankings...), with the terms in it filled. A key the
     * language has no name for is the key, capitalised, with spaces for underscores.
     */
    public function page(string $key): string
    {
        $text = $this->strings["page.$key"] ?? ucfirst(str_replace('_', ' ', $key));
        if ($this->depth >= self::NESTING) {
            return $text;
        }
        $this->depth++;
        try {
            return $this->fill($text, []);
        } finally {
            $this->depth--;
        }
    }

    /**
     * The word of a unit for a count: `term.<name>` for exactly one, else `term.<name>s` ("acre" or "acres"; a ruleset
     * that renames the unit sets both keys). A name with no plural key adds an s to the singular.
     */
    public function plural(int|float $n, string $name): string
    {
        if ($n == 1) {
            return $this->term($name);
        }
        return $this->termText("term.{$name}s") ?? $this->term($name) . 's';
    }

    /** A term's wording with any term it names filled (a family's fallback is `{term.side}`); null when the language has none. */
    private function termText(string $key): ?string
    {
        $text = $this->strings[$key] ?? null;
        if ($text === null || !str_contains($text, '{') || $this->termDepth >= self::NESTING) {
            return $text;
        }
        $this->termDepth++;
        try {
            return $this->terms($text);
        } finally {
            $this->termDepth--;
        }
    }

    /** A count with its unit's word, for a sentence in a view: "1 acre", "5 acres" (see plural()). */
    public function counted(int|float $n, string $name): string
    {
        return $this->number($n) . ' ' . $this->plural($n, $name);
    }

    /** A term with its English article, for a sentence in a view: "an empire", "a realm" (as {a_term.<name>} does in a text). */
    public function aTerm(string $name): string
    {
        return self::article($this->term($name));
    }

    /** A wording with its English article in front: "an empire", "a realm"; "An" or "A" at the start of a sentence. */
    public static function article(string $text, bool $capital = false): string
    {
        return ($capital ? 'A' : 'a') . (preg_match('/^[aeiou]/i', $text) === 1 ? 'n ' : ' ') . $text;
    }

    private static function capital(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }

    /** The text with its {term.x}, {Term.x}, {a_term.x}, {A_term.x} and {page.x} filled. */
    private function terms(string $text): string
    {
        if (!str_contains($text, '{')) {
            return $text;
        }
        return (string)preg_replace_callback('/\{(a_term|A_term|term|Term|page)\.([a-z_]+)\}/', function (array $m): string {
            $term = $m[1] === 'page' ? '' : $this->term($m[2]);
            return match ($m[1]) {
                'term' => $term,
                'Term' => self::capital($term),
                'page' => $this->page($m[2]),
                default => self::article($term, $m[1] === 'A_term'),
            };
        }, $text);
    }

    /** @param array<string,mixed> $params */
    private function fill(string $text, array $params): string
    {
        // {term.acre:acres}: the unit's word for the count in the parameter `acres`
        $text = (string)preg_replace_callback('/\{term\.([a-z_]+):([a-z_]+)\}/', function (array $m) use ($params): string {
            $n = $params[$m[2]] ?? null;
            return is_numeric($n) ? $this->plural($n + 0, $m[1]) : $m[0];
        }, $text);
        $text = $this->terms($text);
        return (string)preg_replace_callback('/\{([a-zA-Z_]+)\}/', function (array $m) use ($params): string {
            if (array_key_exists($m[1], $params)) {
                return $this->value($m[1], $params[$m[1]], $params);
            }
            // {a_type} and {A_type}: the parameter's wording with "a" or "an" before it
            if (preg_match('/^([aA])_([a-z_]+)$/', $m[1], $x) === 1 && array_key_exists($x[2], $params)) {
                return self::article($this->value($x[2], $params[$x[2]], $params), $x[1] === 'A');
            }
            return $m[0];
        }, $text);
    }

    /** The display name of an item key (a resource, land type, unit, building, action, race, level). */
    public function name(string $key, string $kind = 'name'): string
    {
        return $this->terms($this->strings["$kind.$key"] ?? $this->strings["name.$key"] ?? ucfirst(str_replace('_', ' ', $key)));
    }

    /**
     * The words of what a round goal counts: score, net worth, land and population, a ranking column's own label, or the item
     * an honour or goal counts (`resource.gold`: Gold). The land reads as the ruleset's word for it (`term.land`) unless it words
     * `name.land` itself.
     */
    public function measure(string $measure): string
    {
        [, $item] = array_pad(explode('.', $measure, 2), 2, null);
        return match (true) {
            $item !== null => $this->name($item),
            $this->has("measure.$measure") => $this->t("measure.$measure"),
            $this->has("ranking.$measure") => $this->t("ranking.$measure"),
            $measure === 'land' && !$this->has('name.land') => $this->term('land', true),
            default => $this->name($measure, 'measure'),
        };
    }

    /**
     * A modifier's name: lang `modifier.<name>`, a leading `+` (a bonus) left off, and a resource after a dot named
     * too (`price.food`: "Price (Food)").
     */
    public function modifier(string $name): string
    {
        $parts = explode('.', ltrim($name, '+'), 2);
        return $this->name($parts[0], 'modifier') . (isset($parts[1]) ? ' (' . $this->name($parts[1], 'resource') . ')' : '');
    }

    /** A modifier's value as a change: a multiplier as a percent ("+15%", "-10%"), a bonus (a `+` name) as a number. */
    public function change(string $name, float $value): string
    {
        $n = str_starts_with($name, '+') ? round($value, 2) : round(($value - 1) * 100, 1);
        return ($n > 0 ? '+' : ($n < 0 ? '-' : '')) . $this->number(abs($n)) . (str_starts_with($name, '+') ? '' : '%');
    }

    /**
     * A length of time, roughly: "under a minute", "14 min", "3 h 20 min" (under ten hours), "5 h", "2 d"
     * (lang time.*).
     */
    public function span(int $seconds): string
    {
        $s = max(0, $seconds);
        return match (true) {
            $s < 60 => $this->t('time.moment'),
            $s < 3600 => $this->t('time.minutes', ['n' => intdiv($s, 60)]),
            $s < 36000 && $s % 3600 >= 60 => $this->t('time.hours_minutes', ['n' => intdiv($s, 3600), 'm' => intdiv($s % 3600, 60)]),
            $s < 86400 => $this->t('time.hours', ['n' => intdiv($s, 3600)]),
            default => $this->t('time.days', ['n' => intdiv($s, 86400)]),
        };
    }

    /**
     * A length of time in words, for a sentence: "1 day", "6 hours", "90 minutes", "2 days" (lang duration.*). An exact
     * number of days or of hours is given in that unit ("24 hours" is "1 day"); otherwise a length under two hours is
     * in minutes, one of two days or more in whole days, and the rest in whole hours. Under a minute it is "under a
     * minute". The tables and short values keep the brief span().
     */
    public function duration(int $seconds): string
    {
        $s = max(0, $seconds);
        if ($s < 60) {
            return $this->t('time.moment');
        }
        [$n, $unit] = match (true) {
            $s % 86400 === 0 => [intdiv($s, 86400), 'day'],
            $s % 3600 === 0 => [intdiv($s, 3600), 'hour'],
            $s < 7200 => [intdiv($s, 60), 'minute'],
            $s >= 172800 => [intdiv($s, 86400), 'day'],
            default => [intdiv($s, 3600), 'hour'],
        };
        return $this->t($n === 1 ? "duration.$unit" : "duration.{$unit}s", ['n' => $n]);
    }

    /** How long ago something was: "just now" under a minute, else "14 min ago" (lang time.ago). */
    public function ago(int $seconds): string
    {
        return $seconds < 60 ? $this->t('time.just_now') : strtr($this->t('time.ago'), ['{time}' => $this->span($seconds)]);
    }

    public function number(int|float $n): string
    {
        return is_int($n) || floor($n) === $n ? number_format((float)$n) : number_format($n, 2);
    }

    /**
     * Names joined into one phrase: "North", "North and South", "North, South and East" (lang `word.and`).
     * @param list<string> $items
     */
    public function andList(array $items): string
    {
        $last = array_pop($items);
        return $items === [] ? (string)$last : implode(', ', $items) . ' ' . ($this->strings['word.and'] ?? 'and') . ' ' . $last;
    }

    /**
     * A parameter's wording: numbers formatted, item keys named. A list names each item ("Soldier or Archer") and a
     * map counts them ("10 Gold, 5 Soldier"), or is lang `word.none` when empty; their items' kind is the parameter's
     * name without a final s.
     */
    /** @param array<string,mixed> $params all the parameters, for wording that names others */
    private function value(string $param, mixed $v, array $params = []): string
    {
        if (is_array($v)) {
            if ($v === []) {
                return $this->strings['word.none'] ?? 'nothing';
            }
            $kind = rtrim($param, 's');
            if (array_is_list($v)) {
                $names = array_map(fn(mixed $x): string => $this->name((string)$x, $kind), $v);
                $last = array_pop($names);
                return $names === [] ? (string)$last : implode(', ', $names) . ' or ' . $last;
            }
            $parts = [];
            foreach ($v as $k => $n) {
                $parts[] = (is_int($n) || is_float($n) ? $this->number($n) : (string)$n) . ' ' . $this->name((string)$k, $kind);
            }
            return implode(', ', $parts);
        }
        if ($param === 'until' && is_int($v)) {
            return gmdate('j M H:i', $v) . ' UTC';
        }
        if (is_int($v) || is_float($v)) {
            return $this->number($v);
        }
        $v = (string)$v;
        if (in_array($param, self::LITERAL, true)) {
            return $v;
        }
        $text = $this->name($v, $param);
        if ($this->depth < self::NESTING && str_contains($text, '{')) {
            $this->depth++;
            try {
                return $this->fill($text, $params);
            } finally {
                $this->depth--;
            }
        }
        return $text;
    }
}
