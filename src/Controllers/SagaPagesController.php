<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\Csrf;
use RealmForge\Core\Lang;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Saga\Game;

/**
 * The player's pages of a Saga game: the character's page (/character), where a player with no character makes one and a player with one
 * sees its numbers and spends the points a level gave, and the page of the place it stands in (/place), with the ways out. Every form
 * runs the same action as the JSON API (FormActions), so every check and every refusal is the API's, and every page works without scripts.
 *
 * The pages show the player's own character and no one else's: they read only the one that belongs to the signed-in player.
 */
final class SagaPagesController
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

    /** The character's page: the form that makes one, or its numbers. */
    public function character(): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->forms->redirect('/login');
        }
        $overview = $this->game->overview((int)$player['user_id']);
        $data = ['title' => $this->lang->page('character'), 'flash' => $this->session->takeFlash(), 'round' => $overview['round'], 'open' => $overview['open'],
            'character' => $overview['character']];
        if ($overview['character'] === null) {
            return $this->view->render('saga/create', $data + ['groups' => $this->groups()]);
        }
        return $this->view->render('saga/character', $data + ['bonuses' => $this->bonuses($overview['character']['choices'])]);
    }

    /** The place the character stands in and the places it can walk to from there. */
    public function place(): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->forms->redirect('/login');
        }
        $overview = $this->game->overview((int)$player['user_id']);
        if ($overview['character'] === null) {
            return $this->forms->redirect('/character');
        }
        $here = $overview['character']['here'];
        return $this->view->render('saga/place', ['title' => $this->lang->page('place'), 'flash' => $this->session->takeFlash(), 'round' => $overview['round'],
            'open' => $overview['open'], 'character' => $overview['character'], 'here' => $here, 'places' => $this->game->ruleset->places()]);
    }

    /** A player makes a character: a name and one pick for each group of choices. */
    public function create(): string
    {
        return $this->forms->run($this->game->apiActions(), 'create_character', '/character', static fn(array $f): array => ['name' => $f['name'] ?? null,
            'choices' => is_array($f['choice'] ?? null) ? $f['choice'] : []], static fn(string $action, array $result): array => ['name' => (string)($result['name'] ?? '')]);
    }

    /** The character spends the points a level gave: how many into each stat. */
    public function points(): string
    {
        return $this->forms->run($this->game->apiActions(), 'spend_points', '/character', static function (array $f): array {
            $points = [];
            foreach (is_array($f['points'] ?? null) ? $f['points'] : [] as $stat => $amount) {
                $amount = is_string($amount) ? trim($amount) : $amount;
                if ($amount !== '' && $amount !== null) {
                    $points[(string)$stat] = is_string($amount) && preg_match('/^\d{1,4}$/', $amount) === 1 ? (int)$amount : $amount;
                }
            }
            return ['points' => $points];
        }, static fn(string $action, array $result): array => []);
    }

    /** The character walks to a place. */
    public function move(): string
    {
        return $this->forms->run($this->game->apiActions(), 'move', '/place', static fn(array $f): array => ['to' => $f['to'] ?? null],
            fn(string $action, array $result): array => ['place' => $this->lang->name((string)($result['place'] ?? ''), 'place')]);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The choices a new character makes, group by group: the question, and for each option its key, its name, its line about it and what
     * it adds to the stats and the budgets.
     * @return list<array{group:string, question:string, options:list<array{key:string, name:string, about:?string, bonus:string}>}>
     */
    private function groups(): array
    {
        $ruleset = $this->game->ruleset;
        $details = ['class' => $ruleset->classes()] + $ruleset->origins();
        $out = [];
        foreach ($ruleset->newCharacterChoices() as $group => $keys) {
            $options = [];
            foreach ($keys as $key) {
                $options[] = ['key' => $key, 'name' => $this->optionName($group, $key), 'about' => $this->optionAbout($group, $key),
                    'bonus' => $this->bonusLine($details[$group][$key])];
            }
            $question = $group === 'class' && !$this->lang->has('origin.class') ? $this->lang->t('saga.class_question') : $this->lang->name($group, 'origin');
            $out[] = ['group' => $group, 'question' => $question, 'options' => $options];
        }
        return $out;
    }

    /**
     * What the character's own picks added to it, one line each, for its page.
     * @param array<string,string> $choices group => option
     * @return list<array{group:string, name:string, bonus:string}>
     */
    private function bonuses(array $choices): array
    {
        $ruleset = $this->game->ruleset;
        $details = ['class' => $ruleset->classes()] + $ruleset->origins();
        $out = [];
        foreach ($choices as $group => $key) {
            if (isset($details[$group][$key])) {
                $out[] = ['group' => $group, 'name' => $this->optionName($group, $key), 'bonus' => $this->bonusLine($details[$group][$key])];
            }
        }
        return $out;
    }

    private function optionName(string $group, string $key): string
    {
        return $group === 'class' ? $this->lang->name($key, 'class') : $this->lang->name("$group.$key", 'origin');
    }

    private function optionAbout(string $group, string $key): ?string
    {
        $about = ($group === 'class' ? "class.$key" : "origin.$group.$key") . '.about';
        return $this->lang->has($about) ? $this->lang->t($about) : null;
    }

    /**
     * What an option adds, in words: "+2 Might, +1 Grit, +5 Journeys a day". Empty for an option that adds nothing.
     * @param array{stats:array<string,int>, budgets:array<string,int>} $option
     */
    private function bonusLine(array $option): string
    {
        $parts = [];
        foreach ($option['stats'] as $stat => $amount) {
            $parts[] = sprintf('%+d %s', $amount, $this->lang->name($stat, 'stat'));
        }
        foreach ($option['budgets'] as $budget => $amount) {
            $parts[] = $this->lang->t('saga.bonus_budget', ['amount' => sprintf('%+d', $amount), 'budget' => $this->lang->name($budget, 'budget')]);
        }
        return implode(', ', $parts);
    }
}
