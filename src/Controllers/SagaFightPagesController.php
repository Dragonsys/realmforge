<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\Csrf;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Saga\FightStory;
use RealmForge\Saga\Game;

/**
 * The fight pages of a Saga game: the fight a character is in (/fight), where each press of a button plays one round, the list of its recent
 * fights (/fights) and the blow-by-blow of one (/fights/{id}). The buttons run the same actions as the JSON API (FormActions). A fight is
 * shown only to the characters that were in it: the one that fought and, for a duel, the one that was challenged.
 */
final class SagaFightPagesController
{
    private readonly FormActions $forms;

    public function __construct(
        private View $view,
        private Game $game,
        private PlayerAuth $auth,
        Csrf $csrf,
        private Session $session,
        private Lang $lang,
    ) {
        $this->forms = new FormActions($auth, $csrf, $session, $lang, $game->paths(), 'saga');
    }

    /** The fight the character is in, as it stands, with what happened in the last round. Without one the player is sent to the place. */
    public function show(): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->forms->redirect('/login');
        }
        $overview = $this->game->overview((int)$player['user_id']);
        $c = $overview['character'];
        if ($c === null) {
            return $this->forms->redirect('/character');
        }
        $fight = $c['fight'];
        if ($fight === null) {
            return $this->forms->redirect('/place');
        }
        $monster = $this->game->ruleset->monsters()[$fight['foe']];
        return $this->view->render('saga/fight', ['title' => $this->lang->page('fight'), 'flash' => $this->session->takeFlash(), 'round' => $overview['round'],
            'open' => $overview['open'], 'character' => $c, 'fight' => $fight, 'monster' => $monster, 'canFlee' => $this->game->ruleset->combat()['flee'] > 0,
            'story' => FightStory::tell($this->lang, $fight, false, $fight['rounds'] === 0 ? null : $fight['rounds']),
            'buffs' => array_keys($c['buffs'])]);
    }

    /** The character strikes. */
    public function attack(): string
    {
        return $this->round('attack');
    }

    /** The character tries to run. */
    public function flee(): string
    {
        return $this->round('flee');
    }

    /** The character's recent fights, newest first. */
    public function index(): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->forms->redirect('/login');
        }
        $overview = $this->game->overview((int)$player['user_id']);
        if ($overview['character'] === null) {
            return $this->forms->redirect('/character');
        }
        $id = $overview['character']['character_id'];
        $rows = [];
        foreach ($this->game->fighting->recent($id, 50) as $f) {
            $asFoe = $f['character_id'] !== $id;
            $rows[] = ['fight' => $f, 'asFoe' => $asFoe, 'foe' => $this->foeName($f, $asFoe), 'result' => $this->result($f, $asFoe),
                'url' => $this->game->paths()->url('/fights/' . $f['fight_id'])];
        }
        return $this->view->render('saga/fights', ['title' => $this->lang->page('fights'), 'flash' => $this->session->takeFlash(), 'round' => $overview['round'],
            'open' => $overview['open'], 'character' => $overview['character'], 'rows' => $rows]);
    }

    /** One fight, blow by blow. */
    public function log(string $id): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->forms->redirect('/login');
        }
        $overview = $this->game->overview((int)$player['user_id']);
        if ($overview['character'] === null) {
            return $this->forms->redirect('/character');
        }
        $me = $overview['character']['character_id'];
        $data = ['title' => $this->lang->page('fights'), 'flash' => $this->session->takeFlash(), 'round' => $overview['round'], 'open' => $overview['open'],
            'character' => $overview['character']];
        try {
            if (preg_match('/^\d{1,9}$/', $id) !== 1) {
                throw new GameError('no_such_fight');
            }
            $fight = $this->game->fighting->show($me, (int)$id);
        } catch (GameError) {
            http_response_code(404);
            return $this->view->render('saga/fight_log', $data + ['fight' => null]);
        }
        $asFoe = $fight['character_id'] !== $me;
        return $this->view->render('saga/fight_log', $data + ['fight' => $fight, 'asFoe' => $asFoe, 'foe' => $this->foeName($fight, $asFoe),
            'result' => $this->result($fight, $asFoe), 'story' => FightStory::tell($this->lang, $fight, $asFoe), 'outcome' => FightStory::outcome($this->lang, $fight, $asFoe),
            'list' => $this->game->paths()->url('/fights')]);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * One round: the button of the fight page. A fight that is over goes on to its log, and one that is not back to the fight.
     * @param string $action `attack` or `flee`
     */
    private function round(string $action): string
    {
        $done = ['won' => 'attack_won', 'lost' => 'attack_lost', 'fled' => 'flee_away'];
        return $this->forms->run($this->game->apiActions(), $action, '/fight', static fn(array $f): array => [],
            static fn(string $a, array $r): array => ['done' => $r['ended'] === null ? ($action === 'flee' ? 'flee_failed' : 'attack') : $done[$r['ended']],
                'monster' => (string)$r['fight']['foe']],
            static fn(array $r): string => $r['ended'] === null ? '/fight' : '/fights/' . $r['fight']['fight_id']);
    }

    /** What the one who fought or was challenged calls the other: a monster by its name in the ruleset's words, a character by its own. @param array<string,mixed> $fight */
    private function foeName(array $fight, bool $asFoe): string
    {
        if ($asFoe) {
            return (string)$fight['character_name'];
        }
        return $fight['kind'] === 'monster' ? ucfirst($this->lang->name((string)$fight['foe'], 'monster')) : (string)$fight['foe'];
    }

    /**
     * How it went for the reader, as a language key suffix: `won`, `lost`, `fled`, `drawn`, or `active` while it goes on.
     * @param array<string,mixed> $fight
     */
    private function result(array $fight, bool $asFoe): string
    {
        $status = (string)$fight['status'];
        return $asFoe ? ['won' => 'lost', 'lost' => 'won'][$status] ?? $status : $status;
    }
}
