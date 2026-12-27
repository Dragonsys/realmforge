<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\AdminLog;
use RealmForge\Core\Csrf;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\Session;
use RealmForge\Core\View;
use RealmForge\Orders\Game;

/**
 * The admin's Turn page of an Orders game (/admin/turn): the open turn and its deadline, a form that moves the deadline, and how far the
 * sides are with their orders (a count and the names of the sides that have written none; the orders themselves are sealed until the
 * turn is settled and are never shown here). Moving the deadline is one transaction and goes in the admin log.
 */
final class AdminTurnController extends AdminPage
{
    /** The form's way of writing a time, in UTC. */
    private const FORMAT = 'Y-m-d H:i';

    /** @param array<string,mixed> $config the server settings */
    public function __construct(
        View $view,
        AdminAuth $auth,
        Csrf $csrf,
        Session $session,
        private Game $game,
        private Lang $lang,
        private AdminLog $log,
        private array $config,
    ) {
        parent::__construct($view, $auth, $csrf, $session);
    }

    public function index(): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $round = $this->game->rounds()->current();
        $turn = $round === null ? null : $this->game->turns->open($round['round_id']);
        return $this->view->render('admin/turn', [
            'title' => 'Turn',
            'flash' => $this->session->takeFlash(),
            'round' => $round,
            'turn' => $turn,
            'deadline' => $turn === null ? '' : gmdate(self::FORMAT, $turn['deadline']),
            'now' => $this->game->clock->now(),
            'progress' => $round === null || $turn === null ? null : $this->game->turnProgress($round['round_id'], $turn['turn_no']),
        ]);
    }

    /** Move the open turn's deadline to the time in the form (UTC). */
    public function deadline(): string
    {
        if (($guard = $this->guardPost('/admin/turn')) !== null) {
            return $guard;
        }
        $round = $this->game->rounds()->current();
        try {
            if ($round === null) {
                throw new GameError('no_such_round');
            }
            $at = self::parse((string)($_POST['deadline'] ?? ''));
            $moved = $this->game->turns->moveDeadline($round['round_id'], $at, function (int $turnNo, int $from, int $to) use ($round): void { $this->log->record(0,
                'turn.deadline', ['round_id' => $round['round_id'], 'turn_no' => $turnNo, 'deadline' => ['from' => $from, 'to' => $to]], '',
                AdminController::clientAddress($this->config, $_SERVER), $this->auth->userId()); });
            $this->session->flash($moved['from'] === $moved['to']
                ? 'The deadline of turn ' . $moved['turn_no'] . ' stays at ' . gmdate(self::FORMAT, $moved['to']) . ' UTC.'
                : 'Turn ' . $moved['turn_no'] . ' is now settled at ' . gmdate(self::FORMAT, $moved['to']) . ' UTC.');
        } catch (GameError $e) {
            $this->session->flash($e->key === 'no_such_round' ? 'No round is running.' : $this->lang->t('error.' . $e->key, $e->params), 'error');
        }
        return $this->redirect('/admin/turn');
    }

    /**
     * A time as the form writes it ("2027-01-05 20:00", UTC) in seconds.
     * @throws GameError bad_deadline
     */
    private static function parse(string $text): int
    {
        $text = trim(str_replace('T', ' ', $text));
        $at = \DateTimeImmutable::createFromFormat('!' . self::FORMAT, $text, new \DateTimeZone('UTC'));
        if ($at === false || $at->format(self::FORMAT) !== $text) {
            throw new GameError('bad_deadline');
        }
        return $at->getTimestamp();
    }
}
