<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Traders\Zone;

/**
 * The player's pages of a Traders game that are not about flying: the galaxy page (/galaxy), where a signed-in player sees the round's
 * universe, finds a sector and signs up with a ship, and the ship's page (/ship) with its turns, its score and the galactic date. Every form
 * runs the same action as the JSON API (FormActions), so every check and every refusal is the API's, and every page works without scripts.
 * Flying is TradersTravelPagesController's.
 *
 * The pages show the player's own ship and no one else's: they read only the one that belongs to the signed-in player.
 */
final class TradersPagesController extends TradersController
{
    /** The round's universe: its size and zones, a way to find a sector, and the form that signs a player up with a ship. */
    public function galaxy(): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->forms->redirect('/login');
        }
        $overview = $this->game->overview((int)$player['user_id']);
        $round = $overview['round'];
        $summary = $round === null ? null : $this->game->universe->summary($round['round_id']);
        return $this->view->render('traders/galaxy', ['title' => $this->lang->page('galaxy'), 'flash' => $this->session->takeFlash(), 'round' => $round,
            'open' => $overview['open'], 'summary' => $summary, 'zones' => Zone::cases(), 'ship' => $overview['ship'], 'gsd' => $overview['gsd'],
            'canJoin' => $this->game->signupOpen()]);
    }

    /** A player signs up with a ship: a name for it, and it begins in sector 1. */
    public function join(): string
    {
        return $this->forms->run($this->game->apiActions(), 'create_ship', '/galaxy', static fn(array $f): array => ['name' => $f['name'] ?? null],
            static fn(string $action, array $result): array => ['name' => (string)($result['name'] ?? '')], static fn(array $result): string => '/ship');
    }

    /** The ship's page: its turns (with the warning when they are nearly full), its score and the galactic date. */
    public function ship(): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->forms->redirect('/login');
        }
        $overview = $this->game->overview((int)$player['user_id']);
        if ($overview['ship'] === null) {
            return $this->forms->redirect('/galaxy');
        }
        return $this->view->render('traders/ship', ['title' => $this->lang->page('ship'), 'flash' => $this->session->takeFlash(),
            'round' => $overview['round'], 'open' => $overview['open'], 'ship' => $overview['ship'], 'gsd' => $overview['gsd']]);
    }

    /** The player switches the inbox reminder for full turns on or off. */
    public function reminder(): string
    {
        return $this->forms->run($this->game->apiActions(), 'turns_reminder', '/ship', static fn(array $f): array => ['on' => $f['on'] ?? null],
            static fn(string $action, array $result): array => ['done' => ($result['ship']['reminder'] ?? false) ? 'reminder_on' : 'reminder_off']);
    }
}
