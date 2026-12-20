<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\AdminLog;
use RealmForge\Core\AdminRoles;
use RealmForge\Core\Csrf;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\PlayerAdmin;
use RealmForge\Core\Players;
use RealmForge\Core\Session;
use RealmForge\Core\View;

/**
 * The admin's player editor (docs/CORE_SPEC.md#admin-panel): one page per player, with one form for the account (rename, a
 * new password, ban, a timed lock, sign out everywhere) and the player's game as the family offers it (the empire: name,
 * amounts, turns, protection, a return into play), ending in one reason and one button, and the history of what admins
 * changed. A save runs in one transaction with its log rows (PlayerAdmin) and ends in a redirect back to the page with a
 * note, or with the error and nothing changed. The Players list keeps its quick ban and lift-ban forms. What the form offers
 * and accepts depends on the admin's role (AdminRoles::PLAYER_FIELDS): a moderator has no password reset and no game section, a
 * player whose role is above the admin's is shown but not editable, and only the server password sees the admin role select.
 */
final class AdminPlayerController extends AdminPage
{
    private const HISTORY_PER_PAGE = 50;
    /** The session key holding a freshly generated password until the editor page shows it, once. */
    public const NEW_PASSWORD = '_admin_new_password';

    /** What each log action reads as. */
    private const ACTIONS = [
        'player.rename' => 'Renamed the player', 'player.password_reset' => 'Reset the password', 'player.ban' => 'Banned',
        'player.unban' => 'Lifted the ban', 'player.lock' => 'Locked the account', 'player.unlock' => 'Lifted the lock',
        'player.sign_out' => 'Signed out everywhere', 'empire.rename' => 'Renamed the empire', 'empire.amounts' => 'Set amounts',
        'empire.turns' => 'Set turns', 'empire.protection_end' => 'Ended protection',
        'empire.protection_restore' => 'Gave protection back', 'empire.return' => 'Brought back into play',
        'player.role' => 'Changed the admin role',
    ];

    /** Fields that hold a time (Unix seconds). */
    private const TIMES = ['locked_until', 'protection_ended_at', 'created_at'];

    /** @param array<string,mixed> $config */
    public function __construct(
        View $view,
        AdminAuth $auth,
        Csrf $csrf,
        Session $session,
        private Players $players,
        private PlayerAdmin $admin,
        private AdminLog $log,
        private Lang $lang,
        private array $config,
    ) {
        parent::__construct($view, $auth, $csrf, $session);
    }

    public function show(string $id): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $userId = self::id($id);
        $player = $this->players->get($userId);
        if ($player === null) {
            $this->session->flash('There is no such player.', 'error');
            return $this->redirect('/admin/players');
        }
        $shown = $this->session->get(self::NEW_PASSWORD);
        $this->session->remove(self::NEW_PASSWORD);
        $page = max(1, (int)($_GET['h'] ?? 1));
        $total = $this->log->countForPlayer($userId);
        $history = array_map(fn(array $r): array => $r + ['label' => self::ACTIONS[$r['action']] ?? self::label($r['action']),
            'lines' => self::lines($r['changes'])], $this->log->forPlayer($userId, self::HISTORY_PER_PAGE, ($page - 1) * self::HISTORY_PER_PAGE));
        return $this->view->render('admin/player', [
            'title' => 'Players',
            'flash' => $this->session->takeFlash(),
            'player' => $player,
            'tokens' => $this->admin->tokenCount($userId),
            'game' => $this->admin->editor()?->describe($userId),
            'noGame' => $this->admin->editor() === null ? 'This game has nothing to edit besides the account.'
                : $this->lang->t('error.admin_no_empire'),
            'newPassword' => is_array($shown) && ($shown['user_id'] ?? null) === $userId ? (string)$shown['password'] : null,
            'history' => $history,
            'page' => $page,
            'pages' => max(1, (int)ceil($total / self::HISTORY_PER_PAGE)),
            'now' => time(),
            'maxLockDays' => intdiv(Players::MAX_LOCK, 86400),
            'can' => $this->may($player),
            'roles' => AdminRoles::ALL,
        ]);
    }

    /** The editor's one form: everything on it is saved together, or nothing is. */
    public function save(string $id): string
    {
        $userId = self::id($id);
        $back = "/admin/players/$userId";
        if (($guard = $this->guardPost($back)) !== null) {
            return $guard;
        }
        if ($this->players->get($userId) === null) {
            $this->session->flash('There is no such player.', 'error');
            return $this->redirect('/admin/players');
        }
        try {
            $done = $this->admin->save($userId, $_POST, self::reason(), $this->address(), $this->auth->userId(),
                $this->auth->role() ?? AdminRoles::MODERATOR);
            if ($done['password'] !== null) {
                $this->session->set(self::NEW_PASSWORD, ['user_id' => $userId, 'password' => $done['password']]);
            }
            $this->session->flash(implode(' ', $done['notices']));
        } catch (GameError $e) {
            $this->session->flash($this->lang->t('error.' . $e->key, $e->params), 'error');
        }
        return $this->redirect($back);
    }

    /** The Players list's quick form: ban, back to the list. */
    public function ban(string $id): string
    {
        return $this->fromList($id, 'The player is banned.', fn(int $u) => $this->admin->ban($u, self::reason(), $this->address(), $this->auth->userId(),
            $this->auth->role() ?? AdminRoles::MODERATOR));
    }

    /** The Players list's quick form: lift the ban, back to the list. */
    public function unban(string $id): string
    {
        return $this->fromList($id, 'The ban is lifted.', fn(int $u) => $this->admin->unban($u, self::reason(), $this->address(), $this->auth->userId(),
            $this->auth->role() ?? AdminRoles::MODERATOR));
    }

    /**
     * Check the sign-in and form token, run $change for the player and say how it went, back on the Players list.
     * @param callable(int):void $change
     */
    private function fromList(string $id, string $done, callable $change): string
    {
        $userId = self::id($id);
        if (($guard = $this->guardPost('/admin/players')) !== null) {
            return $guard;
        }
        try {
            $change($userId);
            $this->session->flash($done);
        } catch (GameError $e) {
            $this->session->flash($this->lang->t('error.' . $e->key, $e->params), 'error');
        }
        return $this->redirect('/admin/players');
    }

    /**
     * What the signed-in admin may use on the player's page: `form` is false for a player whose role is above theirs (shown, not
     * editable), `password` and `game` follow their role, and `role` is the select for the admin role, for the server password only.
     * @param array{admin_role:?string} $player
     * @return array{form:bool, password:bool, game:bool, role:bool}
     */
    private function may(array $player): array
    {
        $role = $this->auth->role();
        return ['form' => AdminRoles::rank($player['admin_role']) <= AdminRoles::rank($role),
            'password' => AdminRoles::allowsField($role, 'reset_password'), 'game' => AdminRoles::allowsField($role, 'game'),
            'role' => $this->auth->isServerPassword()];
    }

    private static function reason(): string
    {
        return (string)($_POST['reason'] ?? '');
    }

    private function address(): string
    {
        return AdminController::clientAddress($this->config, $_SERVER);
    }

    /** What a log action nobody listed reads as: a ruleset's own field (`empire.<ruleset>.<field>`) is "Set <field>". */
    private static function label(string $action): string
    {
        $parts = explode('.', $action, 3);
        return count($parts) === 3 && $parts[0] === 'empire' ? 'Set ' . str_replace(['_', '.'], ' ', $parts[2]) : $action;
    }

    /**
     * A log row's changes as readable lines: "name: Ann to Anna".
     * @param array<string,mixed> $changes
     * @return list<string>
     */
    public static function lines(array $changes): array
    {
        $lines = [];
        foreach ($changes as $field => $change) {
            $name = str_replace(['_', '.'], ' ', (string)$field);
            if (is_array($change) && array_key_exists('from', $change) && array_key_exists('to', $change)) {
                $time = in_array($field, self::TIMES, true);
                $lines[] = $name . ': ' . self::value($change['from'], $time) . ' to ' . self::value($change['to'], $time)
                    . (array_key_exists('requested', $change) ? ' (asked for ' . self::value($change['requested'], false) . ')' : '');
            } else {
                $lines[] = $name . ': ' . self::value($change, false);
            }
        }
        return $lines;
    }

    private static function value(mixed $v, bool $time): string
    {
        return match (true) {
            $v === null => 'none',
            is_bool($v) => $v ? 'yes' : 'no',
            $time && is_int($v) => gmdate('Y-m-d H:i', $v) . ' UTC',
            is_scalar($v) => (string)$v,
            default => (string)json_encode($v),
        };
    }

    private static function id(string $id): int
    {
        return preg_match('/^\d{1,9}$/', $id) === 1 ? (int)$id : 0;
    }
}
