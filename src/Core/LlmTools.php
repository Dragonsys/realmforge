<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The functions the language model may call (docs/CORE_SPEC.md#the-language-model-driver), in the OpenAI tool format, and the check
 * of what it calls. They come from the game's own action list (ComputerHost::computerActions(), name => the parameters it reads),
 * narrowed to the ones the family allows a model (ComputerHost::computerLlmActions()) and never any that gives something to another
 * player, writes to one, or changes an account or an alliance (NEVER). A call to anything else, with a parameter the action does
 * not read, with a value of the wrong kind or with too many arguments is dropped. What is kept still goes through the game's own
 * actions, which check it all again.
 *
 * The one function that is no action is `end_session`: the model says it has nothing more to do.
 */
final class LlmTools
{
    public const END = 'end_session';

    /** Action names that are never offered, whatever a family allows: gifts and aid, deals, messages, accounts, alliances, joining and leaving. */
    private const NEVER = '/(^|_)(aid|gift|give|send|transfer|deal|message|thread|inbox|alliance|invite|member|abdicate|restart|found|token|password)(_|$)/';

    /** @var array<string,string> parameter name => kind, for the names the actions read; any other is text */
    private const KINDS = [
        'count' => 'int', 'acres' => 'int', 'amount' => 'int', 'times' => 'int', 'target' => 'int', 'queue' => 'int', 'empire' => 'int',
        'rate' => 'int', 'offer' => 'int', 'treaty' => 'int', 'deal' => 'int', 'order' => 'int', 'alliance' => 'int', 'on' => 'int',
        'day' => 'int', 'slot' => 'int', 'price' => 'int',
        'units' => 'map', 'extra' => 'map', 'retreat' => 'list', 'choices' => 'map', 'land' => 'map', 'resources' => 'map', 'gives' => 'map', 'wants' => 'map', 'terms' => 'map',
    ];

    /** The longest argument text and the most entries in a map that are read. */
    private const MAX_ARGS = 4000;
    private const MAX_ENTRIES = 40;

    /** @var array<string,array{params:list<string>, description:string, required:list<string>}> */
    private array $usable = [];

    /**
     * @param array<string,list<string>> $actions every action the game has: name => the parameters it reads
     * @param array<string,array{description:string, required:list<string>}> $allowed what the family lets a model call
     */
    public function __construct(array $actions, array $allowed)
    {
        foreach ($allowed as $name => $info) {
            if (isset($actions[$name]) && preg_match(self::NEVER, $name) !== 1) {
                $this->usable[$name] = ['params' => $actions[$name], 'description' => $info['description'], 'required' => $info['required']];
            }
        }
    }

    /** @return list<string> the actions a model may call */
    public function names(): array
    {
        return array_keys($this->usable);
    }

    /** The tool definitions for the request, `end_session` last. @return list<array<string,mixed>> */
    public function definitions(): array
    {
        $out = [];
        foreach ($this->usable as $name => $info) {
            $props = [];
            foreach ($info['params'] as $param) {
                $props[$param] = match (self::KINDS[$param] ?? 'string') {
                    'int' => ['type' => 'integer'],
                    'map' => ['type' => 'object', 'description' => 'name => value pairs', 'additionalProperties' => true],
                    'list' => ['type' => 'array', 'description' => 'places or names, best first', 'items' => ['type' => 'string']],
                    default => ['type' => 'string'],
                };
            }
            $schema = ['type' => 'object', 'properties' => (object)$props, 'additionalProperties' => false];
            $required = array_values(array_intersect($info['required'], $info['params']));
            if ($required !== []) {
                $schema['required'] = $required;
            }
            $out[] = ['type' => 'function', 'function' => ['name' => $name, 'description' => $info['description'], 'parameters' => $schema]];
        }
        $out[] = ['type' => 'function', 'function' => ['name' => self::END, 'description' => 'Finish: there is nothing more worth doing right now.',
            'parameters' => ['type' => 'object', 'properties' => (object)[], 'additionalProperties' => false]]];
        return $out;
    }

    /**
     * The moves in the tool calls a model answered with.
     * @param mixed $calls the answer's `tool_calls`
     * @return array{moves:list<ComputerMove>, dropped:int, ended:bool}
     */
    public function parse(mixed $calls, int $max, string $note = ''): array
    {
        $moves = [];
        $dropped = 0;
        $ended = false;
        foreach (is_array($calls) ? array_values($calls) : [] as $call) {
            if ($ended) {
                break;
            }
            $fn = is_array($call) && is_array($call['function'] ?? null) ? $call['function'] : null;
            $name = $fn !== null && is_string($fn['name'] ?? null) ? $fn['name'] : '';
            if ($name === self::END) {
                $ended = true;
                continue;
            }
            $params = $name !== '' && isset($this->usable[$name]) ? $this->arguments($name, $fn['arguments'] ?? '') : null;
            if ($params === null || count($moves) >= $max) {
                $dropped++;
                continue;
            }
            $moves[] = new ComputerMove($name, $params, $note);
        }
        return ['moves' => $moves, 'dropped' => $dropped, 'ended' => $ended];
    }

    /**
     * The checked arguments of a call to $name, or null when any is wrong.
     * @return array<string,mixed>|null
     */
    private function arguments(string $name, mixed $raw): ?array
    {
        if (is_string($raw)) {
            if (strlen($raw) > self::MAX_ARGS) {
                return null;
            }
            $raw = $raw === '' ? [] : json_decode($raw, true);
        }
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            return null;
        }
        $info = $this->usable[$name];
        $out = [];
        foreach ($raw as $param => $value) {
            if (!in_array($param, $info['params'], true)) {
                return null;
            }
            $kind = self::KINDS[$param] ?? 'string';
            $checked = match ($kind) {
                'int' => self::whole($value),
                'map' => self::map($value),
                'list' => self::items($value),
                default => is_string($value) ? LlmText::clean($value, 100) : (is_int($value) && $value >= 0 && $value < 1_000_000_000_000 ? (string)$value : null),
            };
            if ($checked === null || $checked === '') {
                return null;
            }
            $out[$param] = $checked;
        }
        foreach ($info['required'] as $need) {
            if (in_array($need, $info['params'], true) && !array_key_exists($need, $out)) {
                return null;
            }
        }
        return $out;
    }

    private static function whole(mixed $value): ?int
    {
        if (is_float($value) && $value == floor($value) && abs($value) < 1e12) {
            return (int)$value;
        }
        if (is_string($value) && preg_match('/^-?\d{1,12}$/', $value) === 1) {
            return (int)$value;
        }
        return is_int($value) && abs($value) < 1_000_000_000_000 ? $value : null;
    }

    /** @return list<string>|null a list of short texts (the places a unit falls back to) */
    private static function items(mixed $value): ?array
    {
        if (!is_array($value) || count($value) > self::MAX_ENTRIES || ($value !== [] && !array_is_list($value))) {
            return null;
        }
        $out = [];
        foreach ($value as $v) {
            if (!is_string($v) || preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $v) !== 1) {
                return null;
            }
            $out[] = $v;
        }
        return $out;
    }

    /** @return array<string,int|string>|null */
    private static function map(mixed $value): ?array
    {
        if (!is_array($value) || count($value) > self::MAX_ENTRIES || ($value !== [] && array_is_list($value))) {
            return null;
        }
        $out = [];
        foreach ($value as $k => $v) {
            $key = (string)$k;
            if (preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $key) !== 1) {
                return null;
            }
            $out[$key] = is_string($v) && preg_match('/^-?\d{1,12}$/', $v) !== 1 ? LlmText::clean($v, 64) : self::whole($v) ?? null;
            if ($out[$key] === null) {
                return null;
            }
        }
        return $out;
    }
}
