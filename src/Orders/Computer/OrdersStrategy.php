<?php

declare(strict_types=1);

namespace RealmForge\Orders\Computer;

use RealmForge\Core\ComputerContext;
use RealmForge\Core\ComputerStrategy;
use RealmForge\Orders\Rulesets\OrdersRulesetInterface;

/**
 * The built-in computer player for the Orders family (docs/CORE_SPEC.md#computer-players, docs/RULESETS.md#computer-players-orders): it
 * writes and revises a side's orders for the open turn, through the same order calls a person's page makes, and plays any Orders ruleset
 * from its config alone. A ruleset's `computer` hints say what its ground is worth and how to play its own orders; a class of the ruleset's
 * own (`computer.strategy`) replaces all of it.
 *
 * It reads only what the side's own player is shown (OrdersHost::computerView()): the fogged board, the side's own units and orders and
 * the public rankings, never another side's orders or units out of sight. OrdersPlan does the planning; this class reads the view, builds the
 * Picture and hands the personality and the difficulty over.
 *
 * The personalities are the core's four, so the admin's mix needs nothing new. A `builder` spreads out steadily and attacks when it is sure;
 * a `raider` goes for the rivals it sees; a `trader` is an opportunist who backs the weaker against the leader where the ruleset lets a
 * unit support another side's; a `turtle` holds ground and backs its own. Difficulty is how often a player misjudges and how carefully it
 * counts what its rivals could bring.
 */
final class OrdersStrategy implements ComputerStrategy
{
    /** What `computer.orders.<type>.place` may be: where an order of the ruleset's own is aimed. */
    public const PLACE_HINTS = ['none', 'own', 'frontier', 'valued', 'rival'];

    /**
     * How each personality plays: the chance to take an attack that looks good (`attack`), to move toward ground it wants (`expand`), the
     * force of rivals it is willing to face on a place it moves to beyond what the unit holds with (`risk`), how often it backs a unit that
     * could be pushed out (`backing`), how often it backs a weaker side against the leader (`balance`), how much it goes after rivals
     * it sees (`chase`) and how readily a unit with nothing to fear lends its support to an attack of its side (`rally`).
     */
    private const TEMPER = [
        'builder' => ['attack' => 0.45, 'expand' => 0.9, 'risk' => 0, 'backing' => 0.8, 'balance' => 0.2, 'chase' => 0.0, 'rally' => 0.8],
        'raider' => ['attack' => 1.0, 'expand' => 0.9, 'risk' => 1, 'backing' => 0.5, 'balance' => 0.0, 'chase' => 1.0, 'rally' => 1.0],
        'trader' => ['attack' => 0.6, 'expand' => 0.7, 'risk' => 0, 'backing' => 0.7, 'balance' => 0.8, 'chase' => 0.3, 'rally' => 0.7],
        'turtle' => ['attack' => 0.25, 'expand' => 0.4, 'risk' => 0, 'backing' => 1.0, 'balance' => 0.5, 'chase' => 0.0, 'rally' => 0.5],
    ];

    /** How often a player of each difficulty judges soundly; the rest of the time a unit holds or goes where it can. */
    private const SKILL = ['easy' => 0.5, 'normal' => 0.8, 'hard' => 0.95];

    /**
     * What a language model may call, each with a description (ComputerHost::computerLlmActions()): the order calls a player has.
     * @var array<string,array{description:string, required:list<string>}>
     */
    public const LLM_ACTIONS = [
        'set_order' => ['description' => 'Write the order of one unit for the open turn: `unit` (its id), `type` (`hold`, `move`, `support` or one of the game\'s own), `to` for a move, `at` to back a unit that holds, `from` and `to` to back a move, and `retreat`, a list of places it falls back to if pushed out, best first.', 'required' => ['unit', 'type']],
        'clear_order' => ['description' => 'Take back the order of the unit `unit`; with no order it holds.', 'required' => ['unit']],
        'set_side_order' => ['description' => 'Give an order the side carries out as a whole: `type`, `place` where it asks for one, `slot` to replace an earlier order of the same turn.', 'required' => ['type']],
        'clear_side_order' => ['description' => 'Take back the side order in `slot`.', 'required' => ['slot']],
    ];

    /** How the language model's persona reads for each personality in an Orders game (LlmPrompts). */
    public const LLM_PERSONALITIES = [
        'builder' => 'You like to spread out steadily and take ground you can hold, and you attack when you are sure of winning.',
        'raider' => 'You go after the other sides: you look for a unit you can push out and you take the chance.',
        'trader' => 'You are an opportunist: you watch who is ahead, and where the rules allow it you back the weaker against the leader.',
        'turtle' => 'You hold what you have, keep your units next to each other and back them, and you only attack when it is safe.',
    ];

    public function __construct(private OrdersRulesetInterface $ruleset) {}

    /** The personalities this strategy knows. @return list<string> */
    public static function personalities(): array
    {
        return array_keys(self::TEMPER);
    }

    public function decide(ComputerContext $c): array
    {
        $view = $c->view;
        $side = $view['side'] ?? null;
        $turn = $view['turn'] ?? null;
        if (!is_array($side) || !is_array($turn) || ($side['status'] ?? 'out') === 'out' || empty($turn['orders_open']) || !is_array($view['map'] ?? null)) {
            return [];
        }
        $types = $this->ruleset->unitTypes();
        $orders = $this->ruleset->orderTypes();
        $doubt = $c->difficulty === 'hard' ? 1 : 0;
        $picture = new Picture($view, $types, $orders['support']['enabled'] && $orders['support']['foreign'], $doubt);
        if ($picture->units === []) {
            return [];
        }
        $plan = new OrdersPlan($c, $picture, $this->ruleset, self::TEMPER[$c->personality] ?? self::TEMPER['builder'], self::SKILL[$c->difficulty] ?? self::SKILL['normal']);
        return $plan->moves();
    }
}
