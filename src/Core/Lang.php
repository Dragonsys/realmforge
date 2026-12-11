<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * Player-facing text. The engine's wording is in lang/engine/en.php; a ruleset's lang/<key>/en.php overrides any of
 * it and names its own items, so each game speaks in its own voice. The engine stores language keys with parameters
 * (news, tick events, refusals) and only turns them into text here.
 *
 * In a text, {name} is replaced by the parameter: numbers are formatted, and a key such as "plains" becomes its name.
 * A key's name is looked up as "<parameter>.<key>" (reason.max), then "name.<key>" (name.plains); without either it is
 * the key itself, capitalised, with spaces for underscores ("Plains").
 */
final class Lang
{
    /** Parameters printed as they are: player-chosen text, and API parameter names. */
    private const LITERAL = ['empire', 'player', 'round', 'param'];

    /** @var array<string,string> */
    private array $strings = [];

    public function __construct(string $ruleset, string $locale = 'en', ?string $dir = null)
    {
        $dir ??= dirname(__DIR__, 2) . '/lang';
        foreach (["$dir/engine/$locale.php", "$dir/$ruleset/$locale.php"] as $file) {
            if (preg_match('#/[a-z0-9]+/[a-z]{2}\.php$#', $file) === 1 && is_file($file)) {
                $data = require $file;
                if (is_array($data)) {
                    $this->strings = $data + $this->strings;
                }
            }
        }
    }

    public function has(string $key): bool
    {
        return isset($this->strings[$key]);
    }

    /** @param array<string,mixed> $params */
    public function t(string $key, array $params = []): string
    {
        $text = $this->strings[$key] ?? $key;
        return (string)preg_replace_callback('/\{([a-z_]+)\}/', function (array $m) use ($params): string {
            if (!array_key_exists($m[1], $params)) {
                return $m[0];
            }
            return $this->value($m[1], $params[$m[1]]);
        }, $text);
    }

    /** The display name of an item key (a resource, land type, unit, building, action, race, level). */
    public function name(string $key, string $kind = 'name'): string
    {
        return $this->strings["$kind.$key"] ?? $this->strings["name.$key"] ?? ucfirst(str_replace('_', ' ', $key));
    }

    public function number(int|float $n): string
    {
        return is_int($n) || floor($n) === $n ? number_format((float)$n) : number_format($n, 2);
    }

    private function value(string $param, mixed $v): string
    {
        if (is_int($v) || is_float($v)) {
            return $this->number($v);
        }
        $v = (string)$v;
        return in_array($param, self::LITERAL, true) ? $v : $this->name($v, $param);
    }
}
