<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\View;
use RealmForge\Orders\Game;
use RealmForge\Orders\ReportWords;

/**
 * The turn reports of an Orders game (docs/ORDERS_PLAN.md#the-turn-report): the list of a side's reports (/reports) and one of them (/reports/{turn}).
 * Both read only the report of the signed-in player's own side, found from the account, so no address can show another side's. Every
 * sentence is worded here from language keys, out of the stored report, which holds place keys, unit types and side names and no English.
 */
final class ReportsPagesController
{
    public function __construct(
        private View $view,
        private Game $game,
        private PlayerAuth $auth,
        private Lang $lang,
    ) {}

    /** The side's reports, newest first, with how many moves, bounces, units pushed out and units destroyed each saw, and its own news. */
    public function index(): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->redirect('/login');
        }
        $overview = $this->game->overview((int)$player['user_id']);
        $data = ['title' => $this->lang->page('reports'), 'round' => $overview['round'], 'side' => $overview['side'], 'rows' => [], 'news' => []];
        if ($overview['round'] === null || $overview['side'] === null) {
            return $this->view->render('orders/reports', $data);
        }
        $roundId = $overview['round']['round_id'];
        foreach ($this->game->reportList((int)$player['user_id']) as $r) {
            $data['rows'][] = ['turn' => $r['turn_no'], 'when' => gmdate('j M H:i', $r['resolved_at']) . ' UTC', 'summary' => $r['summary'] + ['moved' => 0,
                'bounced' => 0, 'dislodged' => 0, 'destroyed' => 0], 'url' => $this->game->paths()->url('/reports/' . $r['turn_no'])];
        }
        foreach ($this->game->news->forSubject($roundId, $overview['side']['side_id'], 20) as $n) {
            $turn = $n['event'] === 'orders_report' ? (int)($n['params']['turn'] ?? 0) : 0;
            $data['news'][] = ['when' => gmdate('j M H:i', $n['created_at']), 'text' => $this->lang->t('news.' . $n['event'], $n['params']),
                'url' => $turn > 0 ? $this->game->paths()->url('/reports/' . $turn) : null];
        }
        return $this->view->render('orders/reports', $data);
    }

    /** One report, in words. */
    public function show(string $turn): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->redirect('/login');
        }
        $userId = (int)$player['user_id'];
        $overview = $this->game->overview($userId);
        $data = ['title' => $this->lang->page('reports'), 'round' => $overview['round'], 'side' => $overview['side'], 'report' => null];
        if ($overview['round'] === null || $overview['side'] === null) {
            return $this->view->render('orders/report', $data);
        }
        try {
            if (preg_match('/^\d{1,9}$/', $turn) !== 1) {
                throw new GameError('no_such_turn');
            }
            $report = $this->game->report($userId, (int)$turn);
        } catch (GameError) {
            http_response_code(404);
            return $this->view->render('orders/report', $data + ['missing' => true]);
        }
        $roundId = $overview['round']['round_id'];
        $words = new ReportWords($this->lang, $this->game->map->placeNames($roundId));
        $turns = array_column($this->game->reportList($userId), 'turn_no');
        $before = array_filter($turns, static fn(int $n): bool => $n < (int)$turn);
        $after = array_filter($turns, static fn(int $n): bool => $n > (int)$turn);
        $url = fn(int $n): string => $this->game->paths()->url('/reports/' . $n);
        return $this->view->render('orders/report', ['report' => $words->tell($report), 'turn' => (int)$turn,
            'previous' => $before === [] ? null : $url(max($before)), 'next' => $after === [] ? null : $url(min($after)),
            'list' => $this->game->paths()->url('/reports')] + $data + ['missing' => false]);
    }

    private function redirect(string $to): string
    {
        if (!headers_sent()) {
            header('Location: ' . $this->game->paths()->url($to), true, 303);
        }
        return '';
    }
}
