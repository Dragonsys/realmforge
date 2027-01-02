<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\GameError;

/**
 * The navigation page of a Traders game (/navigate): the sectors the ship can jump to, the course plotter (a plain form that reads
 * `?to=<sector>`), the autopilot, free flight and the scans. Every form runs the same action as the JSON API (FormActions), so every
 * check and every refusal is the API's. A scan's findings are kept in the session for the one page that shows them, since the page a form
 * goes back to is a new request.
 */
final class TradersTravelPagesController extends TradersController
{
    /** Where the findings of the last scan wait to be shown. */
    private const SCAN = 'traders.scan';

    /** Where the ship is and where it can go: the links to jump along, a plotted course when `to` is given, and what the last scan found. */
    public function show(): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->forms->redirect('/login');
        }
        $userId = (int)$player['user_id'];
        $overview = $this->game->overview($userId);
        if ($overview['ship'] === null) {
            return $this->forms->redirect('/galaxy');
        }
        $plot = null;
        $problem = null;
        $to = (string)($_GET['to'] ?? '');
        if ($to !== '') {
            try {
                $plot = $this->game->travel->plot($overview['ship']['ship_id'], preg_match('/^\d{1,5}$/', $to) === 1 ? (int)$to : -1);
            } catch (GameError $e) {
                $problem = $this->lang->t('error.' . $e->key, $e->params);
            }
        }
        $scan = $this->session->get(self::SCAN);
        $this->session->remove(self::SCAN);
        return $this->view->render('traders/navigate', ['title' => $this->lang->page('navigate'), 'flash' => $this->session->takeFlash(),
            'round' => $overview['round'], 'open' => $overview['open'], 'ship' => $overview['ship'], 'to' => $to, 'plot' => $plot, 'problem' => $problem,
            'scan' => $scan]);
    }

    /** A warp jump along a link. */
    public function move(): string
    {
        return $this->act('move', static fn(array $f): array => ['to' => $f['to'] ?? null], static fn(string $action, array $r): array => ['sector' => (string)$r['sector']['name']]);
    }

    /** A free flight to any sector. */
    public function fly(): string
    {
        return $this->act('free_flight', static fn(array $f): array => ['to' => $f['to'] ?? null],
            static fn(string $action, array $r): array => ['sector' => (string)$r['sector']['name'], 'turns' => (int)$r['spent']]);
    }

    /** The autopilot flies the shortest course to a sector. */
    public function autopilot(): string
    {
        return $this->act('autopilot', static fn(array $f): array => ['to' => $f['to'] ?? null], function (string $action, array $r): array {
            $arrived = $r['stopped'] === null;
            return ['done' => $arrived ? 'autopilot' : 'autopilot_stopped', 'sector' => $this->at($r), 'moved' => (int)$r['moved'], 'turns' => (int)$r['spent'],
                'reason' => $arrived ? '' : $this->lang->t('traders.stop.' . $r['stopped'])];
        });
    }

    /** The local scan of the sector the ship stands in. */
    public function scan(): string
    {
        return $this->act('local_scan', static fn(array $f): array => [], function (string $action, array $r): array {
            $this->session->set(self::SCAN, ['kind' => 'local'] + $r);
            return ['sector' => (string)$r['sector']['name']];
        });
    }

    /** The long-range scan of the sectors around the ship. */
    public function longscan(): string
    {
        return $this->act('long_range_scan', static fn(array $f): array => [], function (string $action, array $r): array {
            $this->session->set(self::SCAN, ['kind' => 'long'] + $r);
            return ['count' => count($r['sectors']), 'turns' => (int)$r['spent']];
        });
    }

    /**
     * One of the family's actions run from a form and back to the navigation page.
     * @param callable(array<string,mixed>):array<string,mixed> $params
     * @param callable(string,array<string,mixed>):array<string,string|int> $words
     */
    private function act(string $action, callable $params, callable $words): string
    {
        return $this->forms->run($this->game->apiActions(), $action, '/navigate', $params, $words);
    }

    /** The name of the sector an autopilot run ended in. @param array<string,mixed> $r */
    private function at(array $r): string
    {
        foreach ($r['route'] as $step) {
            if ($step['sector'] === $r['at']) {
                return (string)$step['name'];
            }
        }
        return (string)$r['at'];
    }
}
