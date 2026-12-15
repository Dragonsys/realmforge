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
 * - defeats: empires the action brings down (`self` or `target`), each with the state it falls to (`dead` or `out`) and
 *   a reason key worded in the ruleset's lang file as `reason.<key>`: a fall the numbers do not show. The engine takes
 *   them out of play when the action's change ends (Defeat).
 * - restore: the action brings its target back into play, which must be an empire that is `out` (an action with
 *   `on_out: true` in ruleset_actions aims at those); a dead empire cannot be brought back, only start again.
 * - endRound: the action ends the round, with a declared winner and a reason key (RoundEnd): the round closes in the
 *   action's transaction and ends right after it commits; the first end of a round wins.
 * - offers: offers (shared feature `offers`) the action makes to the acting empire, each a kind from the ruleset's
 *   `offers` section with its own params, and optionally a price and a number of hours in place of the kind's. An
 *   empire that already has the kind's `max_open` open is not offered another. A ruleset with no `offers` section
 *   cannot post one (a LogicException).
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

    /** @var list<array{side:string, state:string, reason:string}> */
    public array $defeats = [];

    public bool $restore = false;

    /**
     * The action ends the round: the declared winner (an empire id, `self` or `target` for the empires of this action,
     * or null for none) and the reason, a key worded in the ruleset's lang file as `reason.<key>`. The engine closes the
     * round in this action's transaction and ends it right after.
     * @var ?array{winner:int|string|null, reason:string}
     */
    public ?array $endRound = null;

    /** @var list<array{kind:string, params:array<string,mixed>, price:?array<string,int>, hours:?int}> */
    public array $offers = [];

    public function __construct(public EmpireState $self, public ?EmpireState $target = null) {}

    /**
     * Make the acting empire an offer of the kind $kind (a key of the ruleset's `offers` section). $params go to the
     * kind's ruleset action when the offer is taken; $price (resource => amount) and $hours replace the kind's own.
     * @param array<string,mixed> $params
     * @param ?array<string,int> $price
     */
    public function offer(string $kind, array $params = [], ?array $price = null, ?int $hours = null): self
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $kind) !== 1 || ($hours !== null && $hours < 1)) {
            throw new \InvalidArgumentException('An offer needs a kind key and, when given, at least one hour');
        }
        $this->offers[] = ['kind' => $kind, 'params' => $params, 'price' => $price, 'hours' => $hours];
        return $this;
    }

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

    /** The empire on $side (`self` or `target`) falls to $state (`dead` or `out`) for $reason, a key such as `exiled`. */
    public function defeat(string $side, string $state, string $reason): self
    {
        if (!in_array($side, ['self', 'target'], true) || !in_array($state, [Empire::DEAD, Empire::OUT], true)
            || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $reason) !== 1) {
            throw new \InvalidArgumentException('A defeat needs a side (self or target), a state (dead or out) and a reason key');
        }
        $this->defeats[] = ['side' => $side, 'state' => $state, 'reason' => $reason];
        return $this;
    }

    /** Bring the target, an empire that is out of play, back (see the class notes). */
    public function restore(): self
    {
        $this->restore = true;
        return $this;
    }

    /**
     * End the round with $winner (an empire id, `self` or `target`, or null for none) for $reason (a key such as
     * `diner_bought`). Only the first end of a round counts.
     */
    public function endRound(int|string|null $winner, string $reason): self
    {
        if (!(is_int($winner) || $winner === null || in_array($winner, ['self', 'target'], true))
            || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $reason) !== 1) {
            throw new \InvalidArgumentException('A round ends with a winner (an empire id, self, target or null) and a reason key');
        }
        $this->endRound ??= ['winner' => $winner, 'reason' => $reason];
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
