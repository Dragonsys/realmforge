<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\Csrf;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Engine\Adapters\EmpirePurse;
use RealmForge\Engine\Empire;
use RealmForge\Engine\EmpireApi;
use RealmForge\Engine\Game;

/**
 * The empire's other pages: war (attacks, covert ops and spells, expeditions), the day plans of a calendar game,
 * diplomacy and alliances, the markets and trade deals, the bank, the offers, and messages. Every form posts to act()
 * (or, for an offer, to its own route), which runs the same action as the JSON API (EmpireApi), so the web and the API
 * refuse and do exactly the same things.
 */
final class EmpirePagesController
{
    /** The pages an action may send the player back to. */
    private const PAGES = ['/empire', '/empire/war', '/empire/plans', '/empire/diplomacy', '/empire/market', '/messages',
        '/empire/actions', '/empire/bank', '/empire/offers'];

    /** Actions with pages of their own, not run through act(). */
    private const NOT_HERE = ['found', 'inbox', 'read_message', 'threads', 'read_thread'];

    public function __construct(
        private View $view,
        private Game $game,
        private PlayerAuth $auth,
        private Csrf $csrf,
        private Session $session,
        private Lang $lang,
    ) {}

    // ------------------------------------------------------------------ pages

    /**
     * The ruleset's own actions offered on one page (`actions` by default), each with its form. A ruleset may give
     * the page its own template, views/empire/actions-<page>.php, found before the engine's empire/actions.
     */
    public function actions(string $page = 'actions'): string
    {
        $list = $this->game->actions->list($page);
        if ($list === [] || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $page) !== 1) {
            return $this->redirect('/empire');
        }
        $template = $this->view->has('empire/actions-' . $page) ? 'actions-' . $page : 'actions';
        return $this->page($template, $this->lang->has('page.' . $page) ? $this->lang->page($page) : $this->lang->page('actions'),
            fn(Empire $e): array => [
                'page' => $page,
                'actions' => $list,
                'queued' => $this->game->actions->queued($e->id),
                'protected' => $this->game->protection->active($e),
                'back' => $this->game->paths()->url($page === 'actions' ? '/empire/actions' : '/empire/actions/' . $page),
            ]);
    }

    public function war(): string
    {
        return $this->page('war', $this->lang->page('war'), function (Empire $e): array {
            $g = $this->game;
            $calendar = $g->calendar->enabled();
            $attack = $g->combat->enabled() && !$calendar
                ? $this->eligible($e, fn(Empire $d) => $g->combat->check($e, $d)) : [[], []];
            $op = $g->ops->enabled() && !$calendar
                ? $this->eligible($e, function (Empire $t) use ($g, $e): void {
                    $g->ops->checkTarget($e, $t, $g->ops->inProtection());
                    $g->ops->checkReach($e, $t);
                }) : [[], []];
            // the player's filters: the target list and the attack choice follow them all; the op choice all but range
            $filters = $g->targets->saved($e->userId);
            $wide = $g->combat->enabled() || $g->ops->enabled()
                ? $g->targets->list($e, ['hide' => array_values(array_diff($filters['hide'], ['range'])), 'sort' => $filters['sort']]) : [];
            $shown = in_array('range', $filters['hide'], true) ? array_values(array_filter($wide, static fn(array $t): bool => !$t['range'])) : $wide;
            $attack[0] = self::keep($attack[0], $shown);
            $op[0] = self::keep($op[0], $wide);
            $groups = $calendar ? null : $g->groups->view($e);
            $mine = $groups === null || !$groups['settings']['nations'] ? null : $g->alliances->of($e->id);
            return [
                'groups' => $groups,
                'groupAlliances' => $groups === null || !$groups['settings']['nations'] ? [] : array_values(array_filter(
                    $g->alliances->rankings($e->roundId, 100), static fn(array $a): bool => $a['alliance_id'] !== ($mine['alliance_id'] ?? 0))),
                'combat' => $g->combat->enabled(),
                'ops' => $g->ops->enabled() ? array_filter($g->ruleset->ops(), static fn(array $d): bool => $d['target'] !== 'raiders') : [],
                'opBlocked' => $g->ops->enabled() ? array_filter(array_map(
                    static fn(string $k): ?string => $g->ops->whyNot($e->state, $k)?->key, array_keys($g->ruleset->ops())
                ), static fn(?string $x): bool => $x !== null) : [],
                'opGroups' => $g->ops->enabled() ? $g->ruleset->opGroups() : null,
                'maxGroups' => $g->ops->maxGroups($e),
                'learned' => $e->state->opGroups,
                'orders' => $g->orders->enabled() ? $g->ruleset->orders() : [],
                'attackTypes' => array_filter($g->ruleset->attackTypes(), static fn(array $d): bool => ($d['target'] ?? 'empires') === 'empires'),
                'camps' => $g->raiders->enabled() ? array_column($g->raiders->camps($e->roundId), 'key') : [],
                'known' => $g->raiders->enabled() ? $g->raiders->known($e->id) : [],
                'raidTypes' => $g->raiders->raidTypes(),
                'scoutOps' => $g->raiders->scoutOps(),
                'outgoing' => $g->combat->enabled() ? $g->combat->outgoing($e->id) : [],
                'expeditions' => $g->orders->enabled() ? $g->orders->outgoing($e->id) : [],
                'calendar' => $calendar,
                'attackTargets' => $attack[0], 'attackSkipped' => $attack[1],
                'opTargets' => $op[0], 'opSkipped' => $op[1],
                'targets' => $shown, 'filters' => $filters, 'hidden' => count($this->directory()) - 1 - count($shown),
                'reports' => $g->combat->enabled() || $g->ops->enabled() ? $g->reports($e) : [],
                'now' => $g->clock->now(), 'staleAfter' => $g->reportsStale,
                'recent' => $this->recent($e, ['attacked', 'attack_held', 'attack_result', 'op_hit', 'op_caught', 'order_back', 'raid_result', 'camp_struck', 'camp_held']),
            ];
        });
    }

    public function plans(): string
    {
        if (!$this->game->calendar->enabled()) {
            return $this->redirect('/empire');
        }
        return $this->page('plans', $this->lang->page('plans'), function (Empire $e): array {
            $g = $this->game;
            $pace = $g->ruleset->pace();
            $costs = $g->ruleset->management();
            $prefixed = static fn(string $prefix, array $list): array => $list === [] ? [] : array_combine(
                array_map(static fn(string $k): string => $prefix . ':' . $k, array_keys($list)), array_values($list));
            $units = array_filter($g->ruleset->units(), fn(string $k): bool => $g->military->buyable($k), ARRAY_FILTER_USE_KEY);
            $goods = array_merge(array_fill_keys(array_keys(array_filter($g->ruleset->resources(),
                static fn(array $r): bool => ($r['trade'] ?? true) !== false)), 'resource'),
                array_fill_keys(array_keys(array_filter($g->ruleset->units(), static fn(array $u): bool => (bool)($u['trade'] ?? false))), 'unit'));
            return [
                'plans' => $g->calendar->plans($e->id),
                'costs' => $costs,
                'goods' => $g->ruleset->trade() !== null && $costs['trade'] > 0 ? $goods : [],
                'management' => [
                    'Build' => $costs['build'] > 0 ? $prefixed('build', $g->ruleset->buildings()) : [],
                    'Train' => $costs['train'] > 0 ? $prefixed('train', $units) : [],
                    'Trade' => $g->ruleset->trade() !== null && $costs['trade'] > 0 ? ['deal' => []] : [],
                    'Treaties' => $g->diplomacy->enabled() && $costs['treaty'] > 0 ? $prefixed('treaty', $g->ruleset->treaties()) : [],
                ],
                'openDay' => (int)$e->worldDay + 1,
                'slots' => (int)$pace['actions_per_day'],
                'queueDays' => max(1, (int)$pace['queue_days']),
                'choices' => [
                    'Focus' => $g->ruleset->actions(),
                    'Expeditions' => $g->ruleset->orders(),
                    'Attacks' => $g->ruleset->attackTypes(),
                    'Covert ops and spells' => $g->ruleset->ops(),
                ],
            ];
        });
    }

    public function diplomacy(): string
    {
        return $this->page('diplomacy', $this->lang->page('diplomacy'), function (Empire $e): array {
            $g = $this->game;
            $alliance = $g->alliances->of($e->id);
            $treaties = $g->diplomacy->enabled() ? $g->diplomacy->treaties($e->id) : [];
            $wars = $g->diplomacy->wars($e->id);
            $leader = $alliance !== null && $alliance['leader_id'] === $e->id;
            $invited = $leader ? $g->alliances->invited($alliance['alliance_id']) : [];
            $invitedIds = array_column($invited, 'empire_id');
            // an empire with a treaty in force may still be offered one that `requires` it (an upgrade)
            $upgradable = array_map('strval', array_filter(array_column($g->ruleset->treaties(), 'requires')));
            $withTreaty = array_column(array_filter($treaties, static fn(array $t): bool =>
                $t['status'] !== 'active' || !in_array($t['type'], $upgradable, true)), 'other_id');
            $atWar = array_column(array_filter($wars, static fn(array $w): bool => $w['declared_by_me']), 'other_id');
            $aidTypes = $g->diplomacy->aidOn() ? array_filter($g->ruleset->treaties(), static fn(array $t): bool => !empty($t['aid'])) : [];
            $aid = $aidTypes !== [] && !$g->calendar->enabled()
                ? $this->eligible($e, fn(Empire $r) => $g->diplomacy->checkAid($e, $r)) : [[], []];
            $nation = $alliance === null ? null : $g->nations->status($alliance['alliance_id'], $e->id);
            $relations = $alliance === null ? [] : $g->relations->of($alliance['alliance_id']);
            $related = array_column($relations, 'other_id');
            return [
                'treatyTypes' => $g->ruleset->treaties(),
                'treaties' => $treaties,
                'wars' => $wars,
                'alliancesOn' => $g->alliances->enabled(),
                'alliance' => $alliance,
                'members' => $alliance === null ? [] : $g->alliances->members($alliance['alliance_id']),
                'invitations' => $alliance === null ? $g->alliances->invitations($e->id) : [],
                'invited' => $invited,
                'allianceRankings' => $g->alliances->rankings($e->roundId, 20),
                'allianceSize' => $g->ruleset->diplomacy()['alliance_size'],
                'now' => $g->clock->now(), 'nationsOn' => $g->nations->enabled(), 'votingOn' => $g->nations->voting(), 'relationsOn' => $g->relations->enabled(),
                'leaderTitle' => $g->nations->title(), 'nation' => $nation,
                'electionHistory' => $nation === null || !$nation['voting'] ? [] : $g->nations->history($alliance['alliance_id'], 5),
                'relations' => $relations,
                'relatable' => $alliance === null || !$leader ? [] : array_values(array_filter($g->alliances->rankings($e->roundId, 100),
                    static fn(array $a): bool => $a['alliance_id'] !== $alliance['alliance_id'] && !in_array($a['alliance_id'], $related, true))),
                'aidTypes' => $aidTypes,
                'aidTargets' => $aid[0], 'aidSkipped' => $aid[1],
                'inviteTargets' => !$leader ? [] : $this->eligible($e, function (Empire $o) use ($g, $invitedIds): void {
                    if (in_array($o->id, $invitedIds, true)) {
                        throw new GameError('invited', ['name' => $o->name]);
                    }
                    if ($g->alliances->of($o->id) !== null) {
                        throw new GameError('in_alliance', ['name' => $o->name]);
                    }
                })[0],
                'treatyTargets' => $this->eligible($e, function (Empire $o) use ($withTreaty): void {
                    if (in_array($o->id, $withTreaty, true)) {
                        throw new GameError('treaty_exists', ['name' => $o->name]);
                    }
                })[0],
                'warTargets' => $this->eligible($e, function (Empire $o) use ($g, $e, $treaties, $atWar): void {
                    foreach ($treaties as $t) {
                        if ($t['other_id'] === $o->id && $t['status'] === 'active') {
                            throw new GameError('treaty_in_force', ['name' => $o->name]);
                        }
                    }
                    if ($g->alliances->together($o->id, $e->id)) {
                        throw new GameError('allied', ['name' => $o->name]);
                    }
                    if (in_array($o->id, $atWar, true)) {
                        throw new GameError('at_war', ['name' => $o->name]);
                    }
                })[0],
                'recent' => $this->recent($e, ['treaty_accepted', 'treaty_declined', 'treaty_ended', 'invite_declined',
                    'member_left', 'alliance_removed', 'war_on_you', 'aid_received']),
            ];
        });
    }

    /** The bank's page (rulesets with the shared feature `bank`): accounts, holdings and interest. */
    public function bank(): string
    {
        $bank = $this->game->bank;
        if ($bank === null) {
            return $this->redirect('/empire');
        }
        return $this->page('bank', $this->lang->page('bank'), fn(Empire $e): array => [
            'bank' => $bank,
            'holdings' => $bank->holdings(EmpirePurse::owner($e)),
            'rates' => array_map(static fn(string $k): float => $bank->holdingRate($e->roundId, $k),
                array_combine(array_keys($bank->holdingTypes()), array_keys($bank->holdingTypes()))),
            'now' => $this->game->clock->now(),
        ]);
    }

    /** The offers' page (rulesets with the shared feature `offers`): what is on offer to the empire now. */
    public function offers(): string
    {
        $offers = $this->game->offers;
        if ($offers === null) {
            return $this->redirect('/empire');
        }
        return $this->page('offers', $this->lang->page('offers'), fn(Empire $e): array => [
            'offers' => $offers,
            'open' => $offers->open(EmpirePurse::owner($e)),
            'now' => $this->game->clock->now(),
        ]);
    }

    /** POST /empire/offers/{id}/accept: take an offer (the API's accept_offer). */
    public function acceptOffer(string $id): string
    {
        return $this->answerOffer('accept_offer', $id);
    }

    /** POST /empire/offers/{id}/decline: turn an offer down (the API's decline_offer). */
    public function declineOffer(string $id): string
    {
        return $this->answerOffer('decline_offer', $id);
    }

    public function market(): string
    {
        if (!$this->game->market->enabled()) {
            return $this->redirect('/empire');
        }
        return $this->page('market', $this->lang->page('market'), function (Empire $e): array {
            $g = $this->game;
            $trade = $g->ruleset->trade();
            return [
                'prices' => $g->ruleset->worldMarket() === [] ? [] : $g->market->prices($e),
                'afford' => $g->afford->goods($e),
                'trade' => $trade,
                'listings' => $trade === null ? [] : $g->market->listings($e->roundId),
                'myListings' => $trade === null ? [] : $g->market->myListings($e->id),
                'deals' => $trade === null ? [] : $g->trade->deals($e->id),
                'recent' => $this->recent($e, ['deal_accepted', 'deal_declined', 'deal_expired', 'listing_sold', 'listing_expired']),
            ];
        });
    }

    public function messages(): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->redirect('/login');
        }
        $userId = $player['user_id'];
        return $this->view->render('empire/messages', [
            'title' => $this->lang->page('messages'),
            'flash' => $this->session->takeFlash(),
            'threads' => $this->game->messages->threads($userId),
            'names' => $this->names(),
            'canWrite' => $this->game->messages->playersAllowed(),
            'recipients' => $this->game->messages->playersAllowed()
                ? array_values(array_filter($this->directory(), static fn(array $d): bool => $d['user_id'] !== $userId)) : [],
        ] + $this->tabs());
    }

    public function message(string $id): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->redirect('/login');
        }
        try {
            $thread = $this->game->messages->thread($player['user_id'], (int)$id);
        } catch (GameError) {
            http_response_code(404);
            return $this->view->render('error', ['title' => 'Not found', 'message' => 'There is no such conversation in your mailbox.']);
        }
        return $this->view->render('empire/message', [
            'title' => $thread['notices'] ? 'Notices' : $thread['subject'],
            'flash' => $this->session->takeFlash(),
            'thread' => $thread,
            'canWrite' => $this->game->messages->playersAllowed(),
            'names' => $this->names(),
            'me' => $player['username'],
        ] + $this->tabs());
    }

    // ------------------------------------------------------------------ actions

    /**
     * Run one action from a form, as the JSON API runs it, and go back to the page it came from with what happened.
     * Form fields are the action's parameters; a group of fields such as units[soldier] is a map, and its blank and
     * zero entries are left out.
     */
    public function act(string $action): string
    {
        // the form says where it came from by the ruleset's path (an engine path is taken too); it is checked as an engine path
        $back = $this->game->paths()->engine((string)($_POST['back'] ?? ''));
        if (!in_array($back, self::PAGES, true) && preg_match('#^/messages/\d{1,18}$#', $back) !== 1
            && preg_match('#^/(empire/actions|r/[a-z][a-z0-9_]{0,31})/[a-z][a-z0-9_]{0,31}$#', $back) !== 1) {
            $back = '/empire';
        }
        $player = $this->auth->player();
        if ($player === null) {
            return $this->redirect('/login');
        }
        if (!$this->csrf->validRequest()) {
            $this->session->flash($this->lang->t('error.form_expired'), 'error');
            return $this->redirect($back);
        }
        $actions = $this->game->apiActions();
        if (!isset($actions[$action]) || in_array($action, self::NOT_HERE, true) || in_array($action, $this->game->actionsOff(), true)) {
            http_response_code(404);
            return $this->view->render('error', ['title' => 'Not found', 'message' => 'There is no such action.']);
        }
        return $this->perform($player['user_id'], $action, self::params($actions[$action]['params'], $_POST), $back);
    }

    /** An answer to an offer, from the Offers page: the same action as the API's, then back to the page. */
    private function answerOffer(string $action, string $id): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->redirect('/login');
        }
        if (!$this->csrf->validRequest()) {
            $this->session->flash($this->lang->t('error.form_expired'), 'error');
            return $this->redirect('/empire/offers');
        }
        return $this->perform($player['user_id'], $action, ['offer' => $id], '/empire/offers');
    }

    /**
     * Run an API action for the player, keep its outcome and say what happened in the next page's notice.
     * @param array<string,mixed> $params
     */
    private function perform(int $userId, string $action, array $params, string $back): string
    {
        try {
            $result = ($this->game->apiActions()[$action]['run'])($userId, $params);
            $this->session->set('_outcome', ['action' => $action, 'result' => $result]);
            $sent = is_array($result) && (($action === 'attack' && ($result['battle'] ?? null) === null)
                || ($action === 'cast' && ($result['result']['queued'] ?? false) === true));
            $called = is_array($result) && $action === 'launch_group_attack' && ($result['battle'] ?? null) === null;
            $this->session->flash($this->lang->t('done.' . $action . ($sent ? '_sent' : ($called ? '_failed' : '')),
                $this->words($params, is_array($result) ? $result : [])));
        } catch (GameError $e) {
            $this->session->flash($this->lang->t('error.' . $e->key, $e->params), 'error');
        }
        return $this->redirect($back);
    }

    /**
     * The action's parameters from a form: text as it came, groups of fields as maps without their blank or zero
     * entries, and blank fields left out (so an optional target stays unset).
     * @param list<string> $names @param array<string,mixed> $form @return array<string,mixed>
     */
    public static function params(array $names, array $form): array
    {
        $params = [];
        foreach ($names as $name) {
            $v = $form[$name] ?? null;
            if (is_array($v)) {
                $params[$name] = array_filter(array_map(static fn(mixed $x): string => is_scalar($x) ? trim((string)$x) : '', $v),
                    static fn(string $x): bool => $x !== '' && $x !== '0');
            } elseif (is_scalar($v) && trim((string)$v) !== '') {
                $params[$name] = trim((string)$v);
            }
        }
        return $params;
    }

    // ------------------------------------------------------------------ helpers

    /**
     * A page about the player's empire, or the empire page when there is none to show (signed out, no open round,
     * no empire yet).
     * @param callable(Empire):array<string,mixed> $data
     */
    private function page(string $template, string $title, callable $data): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->redirect('/login');
        }
        $round = $this->game->rounds->current();
        $empire = $round === null || !$this->game->rounds->isOpen($round) ? null
            : $this->game->store->forPlayer($round['round_id'], $player['user_id']);
        if ($empire === null || !$empire->inPlay()) {
            return $this->redirect('/empire');
        }
        $outcome = $this->session->get('_outcome');
        $this->session->remove('_outcome');
        return $this->view->render('empire/' . $template, $data($empire) + [
            'title' => $title,
            'flash' => $this->session->takeFlash(),
            'outcome' => is_array($outcome) ? $outcome : null,
            'empire' => $empire,
            'turnUnit' => $this->game->turns->unit(),
            'rules' => $this->game->ruleset,
            'others' => array_values(array_filter($this->directory(), static fn(array $d): bool => $d['empire_id'] !== $empire->id)),
            'money' => $this->game->ruleset->resourceWithRole('money'),
        ] + $this->tabs());
    }

    /**
     * The empire pages' tabs, the ones this ruleset has, with how many things wait for the player on each: unread
     * messages, trade deals offered to them, and alliance invitations and treaty offers.
     * @return array{tabs:array<string,string>, counts:array<string,int>}
     */
    public function tabs(): array
    {
        $g = $this->game;
        $id = $this->auth->id();
        $round = $id === null ? null : $g->rounds->current();
        $e = $round === null ? null : $g->store->forPlayer($round['round_id'], (int)$id);
        if ($e !== null && !$e->inPlay()) {
            // an empire out of play has its page and its messages
            return ['tabs' => ['/empire' => $this->lang->page('empire'), '/messages' => $this->lang->page('messages')],
                'counts' => ['/messages' => $g->messages->unread((int)$id)]];
        }
        $off = $g->pagesOff();
        $tabs = [];
        foreach (['/empire' => 'empire', '/empire/war' => 'war', '/empire/plans' => 'plans', '/empire/diplomacy' => 'diplomacy',
            '/empire/market' => 'market', '/empire/bank' => 'bank', '/empire/offers' => 'offers', '/empire/actions' => 'actions',
            '/messages' => 'messages'] as $path => $page) {
            if (!in_array($path, $off, true)) {
                $tabs[$path] = $this->lang->page($page);
            }
        }
        $counts = ['/messages' => $id === null ? 0 : $g->messages->unread($id)];
        if ($e !== null) {
            $counts['/empire/diplomacy'] = count($g->alliances->invitations($e->id)) + count(array_filter(
                $g->diplomacy->treaties($e->id), static fn(array $t): bool => $t['status'] === 'pending' && !$t['proposed_by_me']));
            $mine = $g->alliances->of($e->id);
            if ($mine !== null && $g->nations->enabled()) {
                $nation = $g->nations->status($mine['alliance_id'], $e->id);
                $counts['/empire/diplomacy'] += ($nation['election'] ?? null) !== null && $nation['election']['my_vote'] === null ? 1 : 0;
                if ($mine['leader_id'] === $e->id) {
                    $counts['/empire/diplomacy'] += count(array_filter($g->relations->of($mine['alliance_id']),
                        static fn(array $r): bool => $r['status'] === 'pending' && !$r['proposed_by_me']));
                }
            }
            $groups = $g->groups->view($e);
            if ($groups !== null && !in_array('/empire/war', $off, true)) {
                // group attacks of its alliance that it may still join
                $counts['/empire/war'] = count(array_filter($groups['open'], static fn(array $x): bool => $x['can_join']));
            }
            if ($g->offers !== null) {
                $counts['/empire/offers'] = $g->offers->waiting(EmpirePurse::owner($e));
            }
            if ($g->ruleset->trade() !== null) {
                $counts['/empire/market'] = count(array_filter($g->trade->deals($e->id), static fn(array $d): bool => !$d['mine']));
            }
        }
        return ['tabs' => $tabs, 'counts' => $counts];
    }

    /**
     * Split the round's other empires into those $check lets the empire act on and those it refuses, with the
     * refusal's wording, so a form offers only real choices and says why the rest are missing.
     * @param callable(Empire):mixed $check throws a GameError to refuse
     * @return array{0:list<array{empire_id:int, name:string}>, 1:list<array{name:string, reason:string}>}
     */
    private function eligible(Empire $e, callable $check): array
    {
        $ok = [];
        $skipped = [];
        foreach ($this->directory() as $d) {
            if ($d['empire_id'] === $e->id) {
                continue;
            }
            $other = $this->game->store->load($d['empire_id']);
            if ($other === null) {
                continue;
            }
            try {
                $check($other);
                $ok[] = ['empire_id' => $d['empire_id'], 'name' => $d['name']];
            } catch (GameError $err) {
                $skipped[] = ['name' => $d['name'], 'reason' => $this->lang->t('error.' . $err->key, $err->params)];
            }
        }
        return [$ok, $skipped];
    }

    /**
     * The choices that the player's target list keeps, in its order.
     * @param list<array{empire_id:int, name:string}> $choices @param list<array{empire_id:int}> $list
     * @return list<array{empire_id:int, name:string}>
     */
    private static function keep(array $choices, array $list): array
    {
        $byId = array_column($choices, null, 'empire_id');
        $out = [];
        foreach ($list as $t) {
            if (isset($byId[$t['empire_id']])) {
                $out[] = $byId[$t['empire_id']];
            }
        }
        return $out;
    }

    /**
     * The empire's latest news of some kinds, worded, for a page's "Lately" list.
     * @param list<string> $events @return list<array{text:string, at:int}>
     */
    private function recent(Empire $e, array $events, int $limit = 6): array
    {
        $out = [];
        foreach ($this->game->news->forSubject($e->roundId, $e->id, 100) as $n) {
            if (in_array($n['event'], $events, true)) {
                $out[] = ['text' => $this->lang->t('news.' . $n['event'], $n['params']), 'at' => $n['created_at']];
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }

    /** @return list<array{empire_id:int, name:string, user_id:int}> the current round's empires */
    private function directory(): array
    {
        $round = $this->game->rounds->current();
        return $round === null ? [] : $this->game->store->directory($round['round_id']);
    }

    /** @return array<int,string> user id => the name of their empire in the current round */
    private function names(): array
    {
        $round = $this->game->rounds->current();
        return array_column($round === null ? [] : $this->game->store->directory($round['round_id'], false), 'name', 'user_id');
    }

    /**
     * The words a success message may use: the result's numbers, and the form's choices with their names.
     * @param array<string,mixed> $params @param array<string,mixed> $result @return array<string,mixed>
     */
    private function words(array $params, array $result): array
    {
        $words = [];
        foreach ($params + $result as $k => $v) {
            if (is_int($v) || (is_string($v) && preg_match('/^\d{1,12}$/', $v) === 1)) {
                $words[$k] = (int)$v;
            } elseif (is_string($v)) {
                $words[$k] = $v;
            }
        }
        $r = $this->game->ruleset;
        foreach (['type' => 'attack_type', 'op' => 'op', 'order' => 'order', 'resource' => 'resource', 'camp' => 'camp'] as $k => $kind) {
            if (isset($params[$k]) && is_string($params[$k])) {
                $words[$k] = $this->lang->name($params[$k], $kind);
            }
        }
        if (isset($params['type']) && is_string($params['type']) && isset($r->treaties()[$params['type']])) {
            $words['type'] = $this->lang->name($params['type'], 'treaty');
        }
        foreach (['target', 'empire', 'to'] as $k) {
            if (isset($params[$k]) && is_string($params[$k])) {
                $words[$k] = $this->nameOf($k === 'to' ? 'user' : 'empire', (int)$params[$k]);
            }
        }
        if (isset($params['alliance']) && is_scalar($params['alliance'])) {
            $name = $this->game->db->fetchValue('SELECT name FROM alliances WHERE alliance_id = :a', ['a' => (int)$params['alliance']]);
            $words['alliance'] = $name === null ? '?' : (string)$name;
        }
        $words['title'] = $this->game->nations->title();
        $words['money'] = $this->lang->name((string)$r->resourceWithRole('money'), 'resource');
        if (is_string($result['kind'] ?? null)) {
            $words['offer'] = $this->lang->name($result['kind'], 'offer');
        }
        foreach (['paid', 'gave'] as $k) {
            if (is_array($result[$k] ?? null)) {
                $words[$k] = $result[$k];
            }
        }
        if (($result['day'] ?? null) !== null) {
            $words['day'] = (int)$result['day'] + 1;
        }
        return $words;
    }

    private function nameOf(string $kind, int $id): string
    {
        foreach ($this->directory() as $d) {
            if (($kind === 'user' ? $d['user_id'] : $d['empire_id']) === $id) {
                return $d['name'];
            }
        }
        return '?';
    }

    /** Send the visitor to $to, an engine path such as /empire/bank: the ruleset's own path for it is the one used. */
    private function redirect(string $to): string
    {
        if (!headers_sent()) {
            header('Location: ' . $this->game->paths()->url($to), true, 303);
        }
        return '';
    }
}
