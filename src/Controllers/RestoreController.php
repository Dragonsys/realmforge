<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\Csrf;
use RealmForge\Core\RestoreError;
use RealmForge\Core\RestoreService;
use RealmForge\Core\Session;
use RealmForge\Core\View;

/**
 * Restoring a backup from the admin panel (RestoreService, docs/CORE_SPEC.md#backups): the confirm page for a listed or an
 * uploaded backup, the upload, and, while the site is in maintenance, the progress page that does the restore a few seconds at
 * a time. Every route here needs the administrator role (a path not in AdminRoles::PAGES does). While a restore runs, only the
 * progress page and its buttons are reachable (App::whileRestoring): they take the administrator who started it (the token kept
 * in their session) or the server-password admin.
 */
final class RestoreController extends AdminPage
{
    private const TOKEN = 'restore_token';

    /** @param array<string,mixed> $config */
    public function __construct(
        View $view,
        AdminAuth $auth,
        Csrf $csrf,
        Session $session,
        private RestoreService $restore,
        private array $config,
    ) {
        parent::__construct($view, $auth, $csrf, $session);
    }

    // ------------------------------------------------------------------ before the restore

    /** The confirm page for a backup on the Backups page. */
    public function confirmListed(string $name): string
    {
        return $this->confirm('listed', $name);
    }

    /** The confirm page for an uploaded backup. */
    public function confirmUpload(string $id): string
    {
        return $this->confirm('upload', $id);
    }

    private function confirm(string $source, string $id): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        try {
            $checked = $this->restore->inspect($source, $id);
        } catch (RestoreError $e) {
            $this->session->flash($e->getMessage(), 'error');
            return $this->redirect('/admin/backups');
        }
        return $this->view->render('admin/restore_confirm', [
            'title' => 'Restore',
            'flash' => $this->session->takeFlash(),
            'source' => $source,
            'id' => $id,
            'info' => $checked['info'],
            'problems' => $checked['problems'],
        ]);
    }

    /** Take an uploaded backup, read all of it, and send the admin to its confirm page; a file that fails is deleted. */
    public function upload(): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        if ($_POST === [] && $_FILES === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            $this->session->flash('The upload is bigger than this server accepts (PHP post_max_size ' . ini_get('post_max_size')
                . '). Raise it in php.ini, or restore from a backup already in the backups folder.', 'error');
            return $this->redirect('/admin/backups');
        }
        if (!$this->csrf->validRequest()) {
            $this->session->flash('The form expired. Please try again.', 'error');
            return $this->redirect('/admin/backups');
        }
        try {
            $id = $this->restore->acceptUpload(is_array($_FILES['backup'] ?? null) ? $_FILES['backup'] : []);
        } catch (RestoreError $e) {
            $this->session->flash($e->getMessage(), 'error');
            return $this->redirect('/admin/backups');
        }
        return $this->redirect('/admin/restore/upload/' . $id);
    }

    public function discard(string $id): string
    {
        if (($guard = $this->guardPost('/admin/backups')) !== null) {
            return $guard;
        }
        $this->restore->discardUpload($id);
        $this->session->flash('The uploaded file is deleted.');
        return $this->redirect('/admin/backups');
    }

    /** The confirm form: the box, the reason; the restore starts and the site goes into maintenance. */
    public function start(): string
    {
        if (($guard = $this->guardPost('/admin/backups')) !== null) {
            return $guard;
        }
        $source = (string)($_POST['source'] ?? '');
        $id = (string)($_POST['id'] ?? '');
        $back = ($source === 'upload' ? '/admin/restore/upload/' : '/admin/restore/file/') . rawurlencode($id);
        $token = bin2hex(random_bytes(16));
        $identity = $this->auth->identity();
        try {
            $this->restore->start($source, $id, [
                'user_id' => $identity['user_id'] ?? null,
                'name' => $identity['name'] ?? null,
                'address' => AdminController::clientAddress($this->config, $_SERVER),
            ], (string)($_POST['reason'] ?? ''), ($_POST['understood'] ?? '') === '1', $token);
        } catch (RestoreError $e) {
            $this->session->flash($e->getMessage(), 'error');
            return $this->redirect($back);
        }
        $this->session->set(self::TOKEN, $token);
        return $this->redirect('/admin/restore');
    }

    // ------------------------------------------------------------------ while it runs

    /**
     * The progress page. Each visit does a few seconds of the restore and shows how far it got; it reloads itself until the job
     * finishes or stops on an error.
     */
    public function progress(): string
    {
        if (($guard = $this->watchGuard()) !== null) {
            return $guard;
        }
        if (!$this->restore->job()->exists()) {
            return $this->redirect('/admin/backups');
        }
        $step = $this->restore->step();
        if (in_array($step['state'], ['running', 'busy'], true)) {
            header('Refresh: 1');   // the page does the work: visit it again
        }
        if ($step['state'] === 'done') {
            $this->session->remove(self::TOKEN);
            return $this->view->render('admin/restore_done', ['title' => 'Restore finished', 'result' => $step['result'] ?? []]);
        }
        $job = $step['job'] ?? $this->restore->job()->read();
        if ($job === null) {
            return $this->redirect('/admin/backups');
        }
        return $this->view->render('admin/restore_progress', [
            'title' => 'Restoring',
            'flash' => $this->session->takeFlash(),
            'job' => $job,
            'progress' => RestoreService::progress($job),
            'failed' => $step['state'] === 'failed',
            'afterSwap' => !in_array($job['phase'], ['backup', 'load', 'swap'], true),
        ]);
    }

    public function retry(): string
    {
        return $this->act(fn() => $this->restore->retry(), null);
    }

    public function cancel(): string
    {
        return $this->act(fn() => $this->restore->cancel(), 'The restore was cancelled. The live data was not changed, and the site is open again.');
    }

    public function leave(): string
    {
        return $this->act(fn() => $this->restore->leave(), null);
    }

    /** @param callable():void $work */
    private function act(callable $work, ?string $done): string
    {
        if (($guard = $this->watchGuard(true)) !== null) {
            return $guard;
        }
        try {
            $work();
            if ($done !== null) {
                $this->session->flash($done);
                $this->session->remove(self::TOKEN);
                return $this->redirect('/admin/backups');
            }
        } catch (RestoreError $e) {
            $this->session->flash($e->getMessage(), 'error');
        }
        return $this->redirect('/admin/restore');
    }

    /**
     * Who may watch and advance a running restore: the administrator who started it (the token in their session; the accounts
     * are being replaced, so their sign-in cannot be trusted) or the server-password admin. Null when allowed.
     */
    private function watchGuard(bool $post = false): ?string
    {
        $job = $this->restore->job()->read();
        $token = (string)$this->session->get(self::TOKEN, '');
        $holder = $job !== null && $token !== '' && hash_equals((string)$job['token'], hash('sha256', $token));
        if (!$holder) {
            return $post ? $this->guardPost('/admin/restore') : $this->guard();
        }
        if ($post && !$this->csrf->validRequest()) {
            $this->session->flash('The form expired. Please try again.', 'error');
            return $this->redirect('/admin/restore');
        }
        return null;
    }
}
