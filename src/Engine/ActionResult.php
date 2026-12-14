<?php

declare(strict_types=1);

namespace RealmForge\Engine;

/**
 * What one of a ruleset's own actions did (RulesetInterface::perform()). The engine saves both states in the
 * action's transaction, then posts the notices and news and stores the timed effects.
 *
 * - notices: private news for one side (`self` or `target`), a language key `news.<event>` with its numbers; `named`
 *   false keeps the actor's name out of the target's notice (the engine adds `{empire}` only when named), and `mail`
 *   also sends it to the player's mailbox.
 * - news: public news about the acting empire.
 * - effects: timed effects for either side, stored like an op's: modifier (or `+` bonus), value and minutes.
 * - result: numbers to show the player and to answer the API with.
 * - pools: round pool => amount paid in by the acting empire (above 0) or paid out to it (below 0), as TickReport::pool().
 */
final class ActionResult
{
    /** @var list<array{side:string, event:string, params:array<string,int|float|string>, named:bool, mail:bool}> */
    public array $notices = [];

    /** @var list<array{event:string, params:array<string,int|float|string>}> */
    public array $news = [];

    /** @var list<array{side:string, modifier:string, value:float, minutes:int}> */
    public array $effects = [];

    /** @var array<string,int|float|string> */
    public array $result = [];

    /** @var array<string,int> */
    public array $pools = [];

    public function __construct(public EmpireState $self, public ?EmpireState $target = null) {}

    /** @param array<string,int|float|string> $params */
    public function notify(string $side, string $event, array $params = [], bool $named = true, bool $mail = false): self
    {
        if (!in_array($side, ['self', 'target'], true)) {
            throw new \InvalidArgumentException("A notice goes to self or target, not $side");
        }
        $this->notices[] = ['side' => $side, 'event' => $event, 'params' => $params, 'named' => $named, 'mail' => $mail];
        return $this;
    }

    /** @param array<string,int|float|string> $params */
    public function post(string $event, array $params = []): self
    {
        $this->news[] = ['event' => $event, 'params' => $params];
        return $this;
    }

    /** Pay into a round pool (above 0) or ask for a payout to the acting empire (below 0). */
    public function pool(string $pool, int $amount): self
    {
        $this->pools[$pool] = ($this->pools[$pool] ?? 0) + $amount;
        return $this;
    }

    public function effect(string $side, string $modifier, float $value, int $minutes): self
    {
        if (!in_array($side, ['self', 'target'], true) || $minutes < 1) {
            throw new \InvalidArgumentException('An effect needs a side (self or target) and at least one minute');
        }
        $this->effects[] = ['side' => $side, 'modifier' => $modifier, 'value' => $value, 'minutes' => $minutes];
        return $this;
    }
}
