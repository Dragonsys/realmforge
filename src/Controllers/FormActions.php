<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\Csrf;
use RealmForge\Core\GameError;
use RealmForge\Core\GamePaths;
use RealmForge\Core\Lang;
use RealmForge\Core\PlayerAuth;
use RealmForge\Core\Session;

/**
 * A page's forms, run as the JSON API runs them (docs/API.md): a signed-in player's form is turned into the parameters of one of the family's
 * actions, the action runs, and the player goes back to the page with what happened in a notice. Every check and every refusal is the
 * action's own, so the pages and the API can never disagree. A form with no valid token, or from a visitor, changes nothing: the first
 * goes back to the page with a notice, the second to the sign-in.
 *
 * A notice for a success is the family's `<prefix>.done.<action>` and for a refusal the engine's `error.<key>`. What an action did may
 * call for another notice than its own (a fight that ended): the words the family gives may name it as `done`. And a success may take the
 * player to another page than the one the form was on, which the family says from the result.
 */
final class FormActions
{
    public function __construct(
        private PlayerAuth $auth,
        private Csrf $csrf,
        private Session $session,
        private Lang $lang,
        private GamePaths $paths,
        private string $prefix,
    ) {}

    /**
     * Run one of the family's actions from the posted form and go back to $back.
     * @param array<string,array{params:list<string>, run:callable(int,array<string,mixed>):mixed}> $actions FamilyGame::apiActions()
     * @param callable(array<string,mixed>):array<string,mixed> $params the form's fields (trimmed) turned into the action's parameters
     * @param callable(string,array<string,mixed>):array<string,string|int> $words what the notice of a success says of the action's result;
     *     `done` in it is the suffix of the notice to use instead of the action's own
     * @param ?callable(array<string,mixed>):string $next the page a success goes on to, from the action's result; $back when null
     */
    public function run(array $actions, string $action, string $back, callable $params, callable $words, ?callable $next = null): string
    {
        $player = $this->auth->player();
        if ($player === null) {
            return $this->redirect('/login');
        }
        if (!$this->csrf->validRequest()) {
            $this->session->flash($this->lang->t('error.form_expired'), 'error');
            return $this->redirect($back);
        }
        $form = array_map(static fn(mixed $v): mixed => is_string($v) ? trim($v) : $v, $_POST);
        try {
            $given = array_filter($params($form), static fn(mixed $v): bool => $v !== null);
            $result = ($actions[$action]['run'])((int)$player['user_id'], $given);
            $result = is_array($result) ? $result : [];
            $said = $words($action, $result);
            $done = (string)($said['done'] ?? $action);
            unset($said['done']);
            $this->session->flash($this->lang->t($this->prefix . '.done.' . $done, $said));
            if ($next !== null) {
                $back = $next($result);
            }
        } catch (GameError $e) {
            $this->session->flash($this->lang->t('error.' . $e->key, $e->params), 'error');
        }
        return $this->redirect($back);
    }

    /** A 303 to a page of the game, at the address its ruleset gives it. */
    public function redirect(string $to): string
    {
        if (!headers_sent()) {
            header('Location: ' . $this->paths->url($to), true, 303);
        }
        return '';
    }
}
