<?php

declare(strict_types=1);

namespace RealmForge\Engine;

use RealmForge\Core\GameError;
use RealmForge\Engine\Adapters\EmpirePurse;

/**
 * The empire family's side of the JSON API (docs/API.md): what GET /api/v1/me shows, and every action a player can
 * take, each one engine service call (one transaction). Each action names its parameters; the core's ApiController
 * hands over the request's JSON object as they came, and the helpers here check their types.
 */
final class EmpireApi
{
    /** The actions of alliances (`diplomacy.alliances`), of sending aid (`diplomacy.aid`) and of writing to a player (`messages.players`). */
    public const ALLIANCE_ACTIONS = ['create_alliance', 'invite', 'join_alliance', 'decline_invite', 'leave_alliance', 'remove_member'];
    /** The actions of electing the leader (`diplomacy.nations`, with `election` set to vote) and of relations between alliances (`nations.relations`). */
    public const NATION_ACTIONS = ['stand_for_leader', 'vote_leader', 'no_confidence'];
    public const RELATION_ACTIONS = ['declare_alliance_war', 'end_alliance_war', 'propose_alliance_treaty', 'accept_alliance_treaty',
        'decline_alliance_treaty', 'withdraw_alliance_treaty', 'end_alliance_treaty'];
    /** The actions of group attacks (`combat.group`). */
    public const GROUP_ACTIONS = ['open_group_attack', 'join_group_attack', 'leave_group_attack', 'launch_group_attack', 'cancel_group_attack'];
    public const AID_ACTIONS = ['send_aid'];
    public const WRITE_ACTIONS = ['send_message', 'reply_message'];

    public function __construct(private Game $game) {}

    /** The player's empire in the active round and what goes with it. @return array<string,mixed> */
    public function state(int $userId): array
    {
        $g = $this->game;
        $round = $g->rounds->current();
        $empire = $round === null ? null : $g->store->forPlayer($round['round_id'], $userId);
        $out = ['round' => $round, 'unread_messages' => $g->messages->unread($userId), 'empire' => null];
        if ($empire === null) {
            return $out;
        }
        $s = $empire->state;
        $out['empire'] = [
            'empire_id' => $empire->id, 'name' => $empire->name, 'score' => $empire->score,
            'networth' => $empire->networth, 'ranking_columns' => $empire->columns, 'turns' => $empire->turns,
            'turns_cap' => $g->turnsWarning->status($empire->turns), 'turns_reminder' => $g->turnsWarning->reminderOn($userId),
            'clock' => $g->turns->clockStatus($empire->turns),
            'protected_turns' => $g->protection->remaining($empire), 'population' => $s->population, 'race' => $s->race,
            'unrest' => $s->unrest, 'tax_rate' => $s->taxRate, 'resources' => $s->resources, 'land' => $s->land,
            'buildings' => $s->buildings, 'units' => $s->units, 'workers' => $s->workers, 'skills' => $s->skills,
            'construction' => $s->queue, 'free_land' => Limits::usesAcres($g->ruleset) ? Limits::free($g->ruleset, $s) : null,
            'idle' => max(0, $s->population - $s->totalWorkers()), 'meters' => $s->meters,
            'op_groups' => $s->opGroups, 'op_tier' => $s->opTier,
            'settings' => array_combine(array_keys($g->ruleset->empireSettings()), array_map(
                static fn(string $k): mixed => $g->ruleset->setting($s, $k), array_keys($g->ruleset->empireSettings()))),
            'unsettled_land' => $s->unsettled,
            'debt' => $s->debt, 'auto_pay_debt' => $s->autoPayDebt,
            'status' => $empire->status, 'out_at' => $empire->outAt, 'out_reason' => $empire->outReason,
            'restarts' => $empire->restarts,
            'restart' => $empire->inPlay() ? null : $g->defeat->restartInfo($empire),
            'abdicate' => $g->ruleset->defeat()['abdicate'],
            'place' => $g->map?->whereIs($empire->roundId, 'empire', $empire->id),   // null without a map
        ];
        $out['pools'] = $g->pools?->amounts($empire->roundId);
        $out['bank'] = $g->bank === null ? null : ['holdings' => $g->bank->holdings(EmpirePurse::owner($empire)),
            'rates' => array_map(static fn(string $k): float => $g->bank->holdingRate($empire->roundId, $k),
                array_combine(array_keys($g->bank->holdingTypes()), array_keys($g->bank->holdingTypes())))];
        $out['offers'] = $g->offers?->open(EmpirePurse::owner($empire));
        $out['titles'] = $g->titles === null ? null : ['holders' => $g->titles($empire->roundId),
            'points' => $g->pointsHidden() ? null : $g->titles->points($empire->roundId)[EmpirePurse::KIND . ':' . $empire->id] ?? 0];
        $out['shared_tax_rate'] = $g->ruleset->sharedTax() === null ? null : $g->world->of($empire->roundId)->sharedTaxRate
            ?? $g->ruleset->sharedTax()['rate'];
        if ($g->alliances->enabled()) {
            $out['alliance'] = $g->alliances->of($empire->id);
        }
        if ($g->nations->enabled()) {
            $mine = $g->alliances->of($empire->id);
            $out['nation'] = $mine === null ? null : $g->nations->status($mine['alliance_id'], $empire->id);
        }
        if ($g->relations->enabled()) {
            $mine ??= $g->alliances->of($empire->id);
            $out['alliance_relations'] = $mine === null ? [] : $g->relations->of($mine['alliance_id']);
            $out['alliances'] = $g->alliances->rankings($empire->roundId, 100);
        }
        $out['treaties'] = $g->diplomacy->enabled() ? $g->diplomacy->treaties($empire->id) : [];
        $out['deals'] = $g->trade->deals($empire->id);
        $out['listings'] = $g->market->myListings($empire->id);
        $out['market'] = $g->market->enabled() ? $g->market->prices($empire) : null;
        $out['outgoing'] = $g->combat->enabled() ? $g->combat->outgoing($empire->id) : [];
        $out['group_attacks'] = $g->groups->view($empire);
        $out['reports'] = $g->combat->enabled() || $g->ops->enabled() ? $g->reports($empire) : [];
        $out['raiders'] = !$g->raiders->enabled() ? null : ['camps' => array_column($g->raiders->camps($empire->roundId), 'key'),
            'known' => $g->raiders->known($empire->id)];
        $out['plans'] = $g->calendar->enabled() ? $g->calendar->plans($empire->id) : [];
        $out['queued_actions'] = $g->actions->enabled() ? $g->actions->queued($empire->id) : [];
        $out['news'] = $g->news->forSubject($empire->roundId, $empire->id, 20);
        $out['afford'] = $g->afford->of($empire);
        $out['modifiers'] = $g->bonuses->of($empire);
        return $out;
    }

    /**
     * Every action: name => the parameters it reads, and what runs it.
     * @return array<string,array{params:list<string>, run:callable(int,array<string,mixed>):mixed}>
     */
    public function actions(): array
    {
        $g = $this->game;
        $e = fn(int $userId): Empire => $this->empire($userId);
        $id = static fn(Empire $x): array => ['empire_id' => $x->id, 'turns' => $x->turns, 'score' => $x->score];
        return [
            'found' => ['params' => ['name', 'choices'], 'run' => function (int $u, array $p) use ($g, $id): array {
                $round = $this->openRound(true);
                $choices = array_map('strval', array_filter(self::map($p, 'choices', false), 'is_scalar'));
                return $id($g->empires->create($round['round_id'], $u, self::text($p, 'name'), $choices));
            }],
            'turns' => ['params' => ['action', 'times'], 'run' => static function (int $u, array $p) use ($g, $e): array {
                $action = self::text($p, 'action', false);
                return ['events' => $g->turns->spend($e($u)->id, $action === '' ? null : $action, self::int($p, 'times'))];
            }],
            'build' => ['params' => ['building', 'count'], 'run' => static fn(int $u, array $p): array =>
                $id($g->empires->build($e($u)->id, self::text($p, 'building'), self::int($p, 'count')))],
            'cancel_build' => ['params' => ['queue'], 'run' => static fn(int $u, array $p): array =>
                $id($g->empires->cancelBuild($e($u)->id, self::int($p, 'queue')))],
            'demolish' => ['params' => ['building', 'count'], 'run' => static fn(int $u, array $p): array =>
                $id($g->empires->demolish($e($u)->id, self::text($p, 'building'), self::int($p, 'count')))],
            'deposit' => ['params' => ['account', 'amount'], 'run' => static fn(int $u, array $p): array =>
                ['received' => $g->bankOrFail()->deposit(EmpirePurse::owner($e($u)), self::text($p, 'account'), self::int($p, 'amount'))]],
            'withdraw' => ['params' => ['account', 'amount'], 'run' => static fn(int $u, array $p): array =>
                ['received' => $g->bankOrFail()->withdraw(EmpirePurse::owner($e($u)), self::text($p, 'account'), self::int($p, 'amount'))]],
            'invest' => ['params' => ['holding', 'amount'], 'run' => static fn(int $u, array $p): array =>
                ['holding_id' => $g->bankOrFail()->invest(EmpirePurse::owner($e($u)), self::text($p, 'holding'), self::int($p, 'amount'))]],
            'cash_in' => ['params' => ['holding'], 'run' => static fn(int $u, array $p): array =>
                $g->bankOrFail()->cashIn(EmpirePurse::owner($e($u)), self::int($p, 'holding'))],
            'offers' => ['params' => [], 'run' => static fn(int $u, array $p): array =>
                ['offers' => $g->offersOrFail()->open(EmpirePurse::owner($e($u)))]],
            'accept_offer' => ['params' => ['offer'], 'run' => static fn(int $u, array $p): array =>
                $g->offersOrFail()->accept(EmpirePurse::owner($e($u)), self::int($p, 'offer'))],
            'decline_offer' => self::done(['offer'], static function (int $u, array $p) use ($g, $e): void {
                $g->offersOrFail()->decline(EmpirePurse::owner($e($u)), self::int($p, 'offer'));
            }),
            'pay_debt' => ['params' => ['resource', 'amount'], 'run' => static fn(int $u, array $p): array =>
                $id($g->empires->payDebt($e($u)->id, self::text($p, 'resource'), self::int($p, 'amount')))],
            'auto_pay' => ['params' => ['on'], 'run' => static fn(int $u, array $p): array =>
                $id($g->empires->setAutoPay($e($u)->id, self::int($p, 'on') === 1))],
            'hire' => ['params' => ['job', 'count'], 'run' => static fn(int $u, array $p): array =>
                $id($g->empires->hire($e($u)->id, self::text($p, 'job'), self::int($p, 'count')))],
            'fire' => ['params' => ['job', 'count'], 'run' => static fn(int $u, array $p): array =>
                $id($g->empires->fire($e($u)->id, self::text($p, 'job'), self::int($p, 'count')))],
            'train' => ['params' => ['unit', 'count'], 'run' => static fn(int $u, array $p): array =>
                $id($g->military->train($e($u)->id, self::text($p, 'unit'), self::int($p, 'count')))],
            'release' => ['params' => ['unit', 'count'], 'run' => static fn(int $u, array $p): array =>
                $id($g->military->release($e($u)->id, self::text($p, 'unit'), self::int($p, 'count')))],
            'buy_land' => ['params' => ['land_type', 'acres'], 'run' => static fn(int $u, array $p): array =>
                $id($g->land->buy($e($u)->id, self::text($p, 'land_type'), self::int($p, 'acres')))],
            'release_land' => ['params' => ['land_type', 'acres'], 'run' => static fn(int $u, array $p): array =>
                $id($g->land->release($e($u)->id, self::text($p, 'land_type'), self::int($p, 'acres')))],
            'set_setting' => ['params' => ['setting', 'value'], 'run' => static fn(int $u, array $p): array =>
                $id($g->empires->setSetting($e($u)->id, self::text($p, 'setting'), $p['value'] ?? null))],
            'settle' => ['params' => ['land'], 'run' => static fn(int $u, array $p): array =>
                $id($g->empires->settle($e($u)->id, self::map($p, 'land')))],
            'tax' => ['params' => ['rate'], 'run' => static fn(int $u, array $p): array =>
                $id($g->empires->setTaxRate($e($u)->id, self::int($p, 'rate')))],
            'send_order' => ['params' => ['order', 'units'], 'run' => static fn(int $u, array $p): array =>
                $id($g->orders->send($e($u)->id, self::text($p, 'order'), self::map($p, 'units')))],
            'attack' => ['params' => ['target', 'type', 'units'], 'run' => static function (int $u, array $p) use ($g, $e): array {
                $charged = null;
                $battle = $g->combat->attack($e($u)->id, self::int($p, 'target'), self::text($p, 'type'), self::map($p, 'units'), $charged);
                return ['battle' => $battle, 'turns' => (int)$charged];
            }],
            'raid' => ['params' => ['camp', 'type', 'units'], 'run' => static function (int $u, array $p) use ($g, $e): array {
                $charged = null;
                $battle = $g->raiders->raid($e($u)->id, self::text($p, 'camp'), self::text($p, 'type'), self::map($p, 'units'), $charged);
                return ['battle' => $battle, 'turns' => (int)$charged];
            }],
            'open_group_attack' => ['params' => ['target', 'alliance', 'type', 'units'], 'run' => static function (int $u, array $p) use ($g, $e): array {
                $charged = null;
                $id = $g->groups->open($e($u)->id, self::text($p, 'type'), self::map($p, 'units'), isset($p['target']) ? self::int($p, 'target') : null,
                    isset($p['alliance']) ? self::int($p, 'alliance') : null, $charged);
                return ['group_id' => $id, 'turns' => (int)$charged];
            }],
            'join_group_attack' => ['params' => ['group', 'units'], 'run' => static function (int $u, array $p) use ($g, $e): array {
                $charged = null;
                $g->groups->join($e($u)->id, self::int($p, 'group'), self::map($p, 'units'), $charged);
                return ['turns' => (int)$charged];
            }],
            'leave_group_attack' => self::done(['group'], static function (int $u, array $p) use ($g, $e): void {
                $g->groups->leave($e($u)->id, self::int($p, 'group'));
            }),
            'launch_group_attack' => ['params' => ['group'], 'run' => static fn(int $u, array $p): array =>
                ['battle' => $g->groups->launch($e($u)->id, self::int($p, 'group')), 'turns' => 0]],
            'cancel_group_attack' => self::done(['group'], static function (int $u, array $p) use ($g, $e): void {
                $g->groups->cancel($e($u)->id, self::int($p, 'group'));
            }),
            'scout' => ['params' => ['op', 'camp'], 'run' => static function (int $u, array $p) use ($g, $e): array {
                $charged = null;
                $result = $g->raiders->scout($e($u)->id, self::text($p, 'op'), self::text($p, 'camp'), $charged);
                return ['result' => $result, 'turns' => (int)$charged];
            }],
            'act' => ['params' => ['action', 'target', 'item', 'amount'], 'run' => static function (int $u, array $p) use ($g, $e): array {
                $charged = null;
                $result = $g->actions->perform($e($u)->id, self::text($p, 'action'), isset($p['target']) ? self::int($p, 'target') : null,
                    array_intersect_key($p, ['item' => 1, 'amount' => 1]), $charged);
                return ['result' => $result, 'turns' => (int)$charged];
            }],
            'turns_reminder' => self::done(['on'], static function (int $u, array $p) use ($g): void {
                $g->turnsWarning->setReminder($u, self::int($p, 'on') === 1);
            }),
            'target_filters' => ['params' => ['hide', 'sort'], 'run' => static function (int $u, array $p) use ($g): array {
                $filters = Targets::filters($p['hide'] ?? [], $p['sort'] ?? 'rank');
                $g->targets->save($u, $filters);
                return ['filters' => $filters];
            }],
            'leave_protection' => ['params' => [], 'run' => static fn(int $u, array $p): array =>
                $id($g->combat->leaveProtection($e($u)->id))],
            'restart' => ['params' => ['choices'], 'run' => static function (int $u, array $p) use ($g, $e, $id): array {
                $choices = array_map('strval', array_filter(self::map($p, 'choices', false), 'is_scalar'));
                return $id($g->defeat->restart($e($u)->id, $choices));
            }],
            'abdicate' => ['params' => ['confirm'], 'run' => static function (int $u, array $p) use ($g, $e, $id): array {
                return $id($g->defeat->abdicate($e($u)->id, ($p['confirm'] ?? null) === true || ($p['confirm'] ?? null) === 1
                    || ($p['confirm'] ?? null) === '1'));
            }],
            'cast' => ['params' => ['op', 'target'], 'run' => static function (int $u, array $p) use ($g, $e): array {
                $charged = null;
                $result = $g->ops->cast($e($u)->id, self::text($p, 'op'), isset($p['target']) ? self::int($p, 'target') : null, $charged);
                return ['result' => $result, 'turns' => (int)$charged];
            }],
            'op_chance' => ['params' => ['op', 'target'], 'run' => static fn(int $u, array $p): array =>
                $g->ops->chance($e($u)->id, self::text($p, 'op'), self::int($p, 'target'))],
            'learn_group' => ['params' => ['group'], 'run' => static fn(int $u, array $p): array =>
                $id($g->ops->learn($e($u)->id, self::text($p, 'group')))],
            'plan' => ['params' => ['day', 'slot', 'action', 'units', 'target', 'count', 'gives', 'wants', 'terms'],
                'run' => static fn(int $u, array $p): array =>
                ['day' => $g->calendar->plan($e($u)->id, self::int($p, 'day'), self::int($p, 'slot'), self::text($p, 'action'),
                    self::map($p, 'units', false), isset($p['target']) ? self::int($p, 'target') : null,
                    ['count' => isset($p['count']) ? self::int($p, 'count') : 0, 'gives' => self::map($p, 'gives', false),
                        'wants' => self::map($p, 'wants', false), 'terms' => self::map($p, 'terms', false)])]],
            'cancel_plan' => self::done(['day', 'slot'], static function (int $u, array $p) use ($g, $e): void {
                $g->calendar->cancel($e($u)->id, self::int($p, 'day'), self::int($p, 'slot'));
            }),
            'propose_treaty' => ['params' => ['target', 'type', 'terms'], 'run' => static fn(int $u, array $p): array =>
                ['treaty_id' => $g->diplomacy->propose($e($u)->id, self::int($p, 'target'), self::text($p, 'type'),
                    array_filter(self::map($p, 'terms', false), static fn(mixed $v): bool => $v !== ''))]],
            'accept_treaty' => self::done(['treaty'], static function (int $u, array $p) use ($g, $e): void {
                $g->diplomacy->accept($e($u)->id, self::int($p, 'treaty'));
            }),
            'decline_treaty' => self::done(['treaty'], static function (int $u, array $p) use ($g, $e): void {
                $g->diplomacy->decline($e($u)->id, self::int($p, 'treaty'));
            }),
            'withdraw_treaty' => self::done(['treaty'], static function (int $u, array $p) use ($g, $e): void {
                $g->diplomacy->withdraw($e($u)->id, self::int($p, 'treaty'));
            }),
            'end_treaty' => self::done(['treaty'], static function (int $u, array $p) use ($g, $e): void {
                $g->diplomacy->end($e($u)->id, self::int($p, 'treaty'));
            }),
            'declare_war' => ['params' => ['target'], 'run' => static fn(int $u, array $p): array =>
                ['war_id' => $g->diplomacy->declareWar($e($u)->id, self::int($p, 'target'))]],
            'end_war' => self::done(['target'], static function (int $u, array $p) use ($g, $e): void {
                $g->diplomacy->endWar($e($u)->id, self::int($p, 'target'));
            }),
            'send_aid' => self::done(['target', 'resources', 'units'], static function (int $u, array $p) use ($g, $e): void {
                $g->diplomacy->sendAid($e($u)->id, self::int($p, 'target'), self::map($p, 'resources', false), self::map($p, 'units', false));
            }),
            'create_alliance' => ['params' => ['name', 'tag'], 'run' => static fn(int $u, array $p): array =>
                ['alliance_id' => $g->alliances->create($e($u)->id, self::text($p, 'name'), self::text($p, 'tag'))]],
            'invite' => self::done(['empire'], static function (int $u, array $p) use ($g, $e): void {
                $g->alliances->invite($e($u)->id, self::int($p, 'empire'));
            }),
            'join_alliance' => self::done(['alliance'], static function (int $u, array $p) use ($g, $e): void {
                $g->alliances->join($e($u)->id, self::int($p, 'alliance'));
            }),
            'decline_invite' => self::done(['alliance'], static function (int $u, array $p) use ($g, $e): void {
                $g->alliances->decline($e($u)->id, self::int($p, 'alliance'));
            }),
            'leave_alliance' => self::done([], static function (int $u, array $p) use ($g, $e): void {
                $g->alliances->leave($e($u)->id);
            }),
            'remove_member' => self::done(['empire'], static function (int $u, array $p) use ($g, $e): void {
                $g->alliances->remove($e($u)->id, self::int($p, 'empire'));
            }),
            'stand_for_leader' => self::done([], static function (int $u, array $p) use ($g, $e): void {
                $g->nations->stand($e($u)->id);
            }),
            'vote_leader' => self::done(['empire'], static function (int $u, array $p) use ($g, $e): void {
                $g->nations->vote($e($u)->id, self::int($p, 'empire'));
            }),
            'no_confidence' => ['params' => [], 'run' => static fn(int $u, array $p): array => $g->nations->motion($e($u)->id)],
            'declare_alliance_war' => ['params' => ['alliance'], 'run' => static fn(int $u, array $p): array =>
                ['relation_id' => $g->relations->declareWar($e($u)->id, self::int($p, 'alliance'))]],
            'end_alliance_war' => self::done(['alliance'], static function (int $u, array $p) use ($g, $e): void {
                $g->relations->endWar($e($u)->id, self::int($p, 'alliance'));
            }),
            'propose_alliance_treaty' => ['params' => ['alliance', 'type'], 'run' => static fn(int $u, array $p): array =>
                ['relation_id' => $g->relations->propose($e($u)->id, self::int($p, 'alliance'), self::text($p, 'type'))]],
            'accept_alliance_treaty' => self::done(['relation'], static function (int $u, array $p) use ($g, $e): void {
                $g->relations->accept($e($u)->id, self::int($p, 'relation'));
            }),
            'decline_alliance_treaty' => self::done(['relation'], static function (int $u, array $p) use ($g, $e): void {
                $g->relations->decline($e($u)->id, self::int($p, 'relation'));
            }),
            'withdraw_alliance_treaty' => self::done(['relation'], static function (int $u, array $p) use ($g, $e): void {
                $g->relations->withdraw($e($u)->id, self::int($p, 'relation'));
            }),
            'end_alliance_treaty' => self::done(['relation'], static function (int $u, array $p) use ($g, $e): void {
                $g->relations->end($e($u)->id, self::int($p, 'relation'));
            }),
            'market_buy' => ['params' => ['resource', 'amount'], 'run' => static fn(int $u, array $p): array =>
                ['cost' => $g->market->buy($e($u)->id, self::text($p, 'resource'), self::int($p, 'amount'))]],
            'market_sell' => ['params' => ['resource', 'amount'], 'run' => static fn(int $u, array $p): array =>
                ['paid' => $g->market->sell($e($u)->id, self::text($p, 'resource'), self::int($p, 'amount'))]],
            'list_goods' => ['params' => ['resource', 'amount', 'price'], 'run' => static fn(int $u, array $p): array =>
                ['order_id' => $g->market->list($e($u)->id, self::text($p, 'resource'), self::int($p, 'amount'), self::int($p, 'price'))]],
            'buy_listing' => ['params' => ['order', 'amount'], 'run' => static fn(int $u, array $p): array =>
                ['cost' => $g->market->buyListing($e($u)->id, self::int($p, 'order'), self::int($p, 'amount'))]],
            'cancel_listing' => self::done(['order'], static function (int $u, array $p) use ($g, $e): void {
                $g->market->cancel($e($u)->id, self::int($p, 'order'));
            }),
            'offer_deal' => ['params' => ['target', 'gives', 'wants'], 'run' => static fn(int $u, array $p): array =>
                ['deal_id' => $g->trade->offer($e($u)->id, self::int($p, 'target'), self::map($p, 'gives', false), self::map($p, 'wants', false))]],
            'accept_deal' => self::done(['deal'], static function (int $u, array $p) use ($g, $e): void {
                $g->trade->accept($e($u)->id, self::int($p, 'deal'));
            }),
            'decline_deal' => self::done(['deal'], static function (int $u, array $p) use ($g, $e): void {
                $g->trade->decline($e($u)->id, self::int($p, 'deal'));
            }),
            'withdraw_deal' => self::done(['deal'], static function (int $u, array $p) use ($g, $e): void {
                $g->trade->withdraw($e($u)->id, self::int($p, 'deal'));
            }),
            'send_message' => ['params' => ['to', 'subject', 'body'], 'run' => static fn(int $u, array $p): array =>
                ['message_id' => $g->messages->send($u, self::int($p, 'to'), self::text($p, 'subject', false), self::text($p, 'body'))]],
            'read_message' => ['params' => ['message'], 'run' => static fn(int $u, array $p): array =>
                ['message' => $g->messages->read($u, self::int($p, 'message'))]],
            'delete_message' => self::done(['message'], static function (int $u, array $p) use ($g): void {
                $g->messages->delete($u, self::int($p, 'message'));
            }),
            'inbox' => ['params' => [], 'run' => static fn(int $u, array $p): array =>
                ['inbox' => $g->messages->inbox($u), 'sent' => $g->messages->sent($u)]],
            'threads' => ['params' => [], 'run' => static fn(int $u, array $p): array =>
                ['threads' => $g->messages->threads($u)]],
            'read_thread' => ['params' => ['thread'], 'run' => static fn(int $u, array $p): array =>
                ['thread' => $g->messages->thread($u, self::int($p, 'thread'))]],
            'reply_message' => ['params' => ['thread', 'body'], 'run' => static fn(int $u, array $p): array =>
                ['message_id' => $g->messages->reply($u, self::int($p, 'thread'), self::text($p, 'body'))]],
            'delete_thread' => self::done(['thread'], static function (int $u, array $p) use ($g): void {
                $g->messages->deleteThread($u, self::int($p, 'thread'));
            }),
        ];
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @param bool $signup a tournament's sign-up window counts as open too (founding an empire)
     * @return array<string,mixed> the active round, when players may act in it
     */
    private function openRound(bool $signup = false): array
    {
        $round = $this->game->rounds->current() ?? throw new GameError('no_round');
        if (!$this->game->rounds->isOpen($round) && !($signup && $this->game->rounds->signingUp($round))) {
            throw new GameError('round_closed');
        }
        return $round;
    }

    private function empire(int $userId): Empire
    {
        $round = $this->openRound();
        return $this->game->store->forPlayer($round['round_id'], $userId) ?? throw new GameError('no_empire');
    }

    /**
     * An action that answers {"ok": true} when it is done.
     * @param list<string> $params @param callable(int,array<string,mixed>):void $run
     * @return array{params:list<string>, run:callable(int,array<string,mixed>):array{ok:true}}
     */
    private static function done(array $params, callable $run): array
    {
        return ['params' => $params, 'run' => static function (int $userId, array $p) use ($run): array {
            $run($userId, $p);
            return ['ok' => true];
        }];
    }

    /** A whole number parameter (a JSON number, or digits in a string). */
    private static function int(array $p, string $name): int
    {
        $v = $p[$name] ?? null;
        if (is_int($v) || (is_string($v) && preg_match('/^-?\d{1,12}$/', $v) === 1)) {
            return (int)$v;
        }
        throw new GameError('bad_param', ['param' => $name]);
    }

    private static function text(array $p, string $name, bool $required = true): string
    {
        $v = $p[$name] ?? null;
        if (is_string($v) && ($v !== '' || !$required)) {
            return $v;
        }
        if ($v === null && !$required) {
            return '';
        }
        throw new GameError('bad_param', ['param' => $name]);
    }

    /** A JSON object parameter, such as units: key => count. @return array<string,mixed> */
    private static function map(array $p, string $name, bool $required = true): array
    {
        $v = $p[$name] ?? null;
        if (is_array($v) && ($v === [] || !array_is_list($v))) {
            return $v;
        }
        if ($v === null && !$required) {
            return [];
        }
        throw new GameError('bad_param', ['param' => $name]);
    }
}
