<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\AdminAuth;
use RealmForge\Core\AdminLog;
use RealmForge\Core\ComputerPlayers;
use RealmForge\Core\ComputerLlmSettings;
use RealmForge\Core\ComputerSettings;
use RealmForge\Core\Csrf;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\Session;
use RealmForge\Core\View;

/**
 * The admin's Computer players page (/admin/computer-players; docs/CORE_SPEC.md#computer-players). A gamemaster sees the list
 * (empire, personality, difficulty, last and next wake, what each did today), adds one (a chosen kind or a random one from the mix),
 * removes one (its empire abdicates, as a person's may) and wakes one now. The settings (how many, the mix, whether people may
 * attack them, churn, the disclosure line, the batch size), the language-model settings with the write-only key and the budgets, and a
 * player's own model switch need the admin role; the log view of a player's calls to the model is a gamemaster's. Every change is written
 * to the admin log.
 */
final class AdminComputerController extends AdminPage
{
    /** @param array<string,mixed> $config the server settings, for the address a log row keeps */
    public function __construct(
        View $view,
        AdminAuth $auth,
        Csrf $csrf,
        Session $session,
        private ComputerPlayers $computers,
        private AdminLog $log,
        private Lang $lang,
        private array $config,
        private string $thing = 'empire',
    ) {
        parent::__construct($view, $auth, $csrf, $session);
    }

    public function index(): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $llm = $this->computers->llm();
        $settings = $llm->settings();
        $rows = $this->computers->rows();
        return $this->view->render('admin/computers', [
            'title' => 'Computer players', 'flash' => $this->session->takeFlash(), 'rows' => $rows,
            'settings' => $this->computers->settings()->get(), 'personalities' => ComputerSettings::PERSONALITIES,
            'difficulties' => ComputerSettings::DIFFICULTIES, 'canSettings' => $this->auth->canOpen('/admin/computer-players/settings'),
            'thing' => $this->thing, 'word' => $this->word(), 'now' => time(), 'llm' => $settings->get(), 'key' => $settings->keyState(), 'beat' => $settings->lastBeat(),
            'workerHealthy' => $settings->workerHealthy(), 'spentToday' => $llm->log()->globalToday(),
            'noModel' => count(array_filter($rows, static fn(array $r): bool => $r['llm'] && $r['llm_blocked'] === 'no_model')),
        ]);
    }

    /** One player's latest calls to the model (the log view). */
    public function calls(string $id): string
    {
        if (($guard = $this->guard()) !== null) {
            return $guard;
        }
        $userId = (int)$id;
        $row = $this->computers->row($userId);
        if ($row === null) {
            $this->session->flash($this->lang->t('error.no_computer'), 'error');
            return $this->redirect('/admin/computer-players');
        }
        $llm = $this->computers->llm();
        return $this->view->render('admin/computer_calls', [
            'title' => 'Calls to the model', 'flash' => $this->session->takeFlash(), 'userId' => $userId, 'name' => $llm->username($userId),
            'calls' => $llm->log()->recent($userId, 100), 'spent' => $llm->log()->playerToday($userId),
        ]);
    }

    public function add(): string
    {
        if (($guard = $this->guardPost('/admin/computer-players')) !== null) {
            return $guard;
        }
        $personality = self::choice($_POST['personality'] ?? '');
        $difficulty = self::choice($_POST['difficulty'] ?? '');
        try {
            $userId = $this->computers->add($personality, $difficulty, true);
            $row = $this->computers->row($userId);
            $this->record($userId, 'computer.add', ['personality' => ['from' => null, 'to' => $row['personality'] ?? $personality],
                'difficulty' => ['from' => null, 'to' => $row['difficulty'] ?? $difficulty]]);
            $this->session->flash('A computer player was added.');
        } catch (GameError $e) {
            $this->session->flash($this->lang->t('error.' . $e->key, $e->params), 'error');
        } catch (\Throwable $e) {
            // ComputerPlayers::add() has undone what it did; the admin is told why (this page is the admin's), and the log keeps the trace
            $this->failed('A computer player could not be added', $e);
        }
        return $this->redirect('/admin/computer-players');
    }

    public function remove(string $id): string
    {
        if (($guard = $this->guardPost('/admin/computer-players')) !== null) {
            return $guard;
        }
        $userId = (int)$id;
        try {
            $row = $this->computers->row($userId);
            $this->computers->remove($userId);
            // a player the engine added is part of the target count; taking it out lowers the count, or it would be replaced at once
            if ($row !== null && (int)$row['manual'] === 0) {
                $this->computers->settings()->setTarget($this->computers->settings()->get()['target'] - 1);
            }
            $this->record($userId, 'computer.remove', ['retired' => ['from' => false, 'to' => true]]);
            $this->session->flash('The computer player was removed, and its ' . $this->word() . ' ' . ($this->thing === 'empire' ? 'gave itself up' : 'stepped out of play') . '.');
        } catch (GameError $e) {
            $this->session->flash($this->lang->t('error.' . $e->key, $e->params), 'error');
        } catch (\Throwable $e) {
            $this->failed('The computer player could not be removed', $e);
        }
        return $this->redirect('/admin/computer-players');
    }

    public function wake(string $id): string
    {
        if (($guard = $this->guardPost('/admin/computer-players')) !== null) {
            return $guard;
        }
        try {
            // a player the language-model worker plays is queued for it: a page never calls the model
            if ($this->computers->queueWake((int)$id)) {
                $this->session->flash('It is queued. The language-model worker will play it on its next run, within a minute or two.');
                return $this->redirect('/admin/computer-players');
            }
            $r = $this->computers->wake((int)$id, true);
            $this->session->flash($r['skipped'] !== null ? 'It did not play: ' . $this->skipped($r['skipped']) . '.'
                : ($r['error'] !== null ? 'It stopped on an error: ' . $r['error']
                    : self::played((int)$r['played'], (int)$r['refused'])), $r['error'] !== null ? 'error' : 'ok');
        } catch (GameError $e) {
            $this->session->flash($this->lang->t('error.' . $e->key, $e->params), 'error');
        } catch (\Throwable $e) {
            $this->failed('The computer player could not play', $e);
        }
        return $this->redirect('/admin/computer-players');
    }

    /** What a wake did, in words: how many moves it played and the game refused, or why it played none. */
    private static function played(int $played, int $refused): string
    {
        if ($played === 0 && $refused === 0) {
            return 'It found nothing to play, since none of this game\'s moves are ones it can value or afford right now. '
                . 'A ruleset can add computer.actions hints to tell it which moves to make.';
        }
        $moves = static fn(int $n): string => $n . ($n === 1 ? ' move' : ' moves');
        return 'It played ' . $moves($played) . ($refused > 0 ? '; the game refused ' . $moves($refused) : '') . '.';
    }

    /** The language-model settings: the switches, the endpoint, the model, the budgets and the key (administrator only). */
    public function saveLlm(): string
    {
        if (($guard = $this->guardPost('/admin/computer-players')) !== null) {
            return $guard;
        }
        $settings = $this->computers->llm()->settings();
        $before = $settings->get();
        $keyBefore = $settings->keyState();
        $typed = is_string($_POST['api_key'] ?? null) ? trim($_POST['api_key']) : '';
        $problems = $typed !== '' && !ComputerLlmSettings::goodKey($typed)
            ? ['api_key' => 'does not look like an API key (8 to 300 visible characters, no spaces)'] : [];
        // nothing is stored unless the whole form is good
        $problems += $problems === [] ? $settings->save($_POST) : [];
        if ($problems !== []) {
            $this->session->flash('Nothing was saved: ' . implode('; ', array_map(
                static fn(string $field, string $problem): string => str_replace('_', ' ', $field) . ' ' . $problem, array_keys($problems), $problems)) . '.', 'error');
            return $this->redirect('/admin/computer-players');
        }
        $changes = [];
        foreach ($settings->get() as $name => $value) {
            if ($value !== $before[$name]) {
                $changes[$name] = ['from' => $before[$name], 'to' => $value];
            }
        }
        // the key itself is never written anywhere but its row: the log says only that it was set, replaced or cleared
        if ($typed !== '') {
            $settings->setKey($typed);
            $changes['api_key'] = ['from' => $keyBefore['source'] === 'admin' ? 'set' : 'not set', 'to' => 'set'];
        } elseif (isset($_POST['clear_key']) && $keyBefore['source'] === 'admin') {
            $settings->clearKey();
            $changes['api_key'] = ['from' => 'set', 'to' => 'not set'];
        }
        if ($changes !== []) {
            $this->record(0, 'computer.llm', $changes);
        }
        $this->session->flash($changes === [] ? 'Nothing changed.' : 'The language-model settings were saved.');
        return $this->redirect('/admin/computer-players');
    }

    /** One player's language-model switch and model (administrator only: it decides what is spent). */
    public function playerLlm(string $id): string
    {
        if (($guard = $this->guardPost('/admin/computer-players')) !== null) {
            return $guard;
        }
        $userId = (int)$id;
        try {
            $row = $this->computers->row($userId);
            $on = isset($_POST['llm']);
            $model = is_string($_POST['model'] ?? null) ? trim($_POST['model']) : '';
            $this->computers->setLlm($userId, $on, $model);
            $this->record($userId, 'computer.llm_player', ['llm' => ['from' => (int)($row['llm'] ?? 0) === 1, 'to' => $on],
                'model' => ['from' => $row['model'] ?? null, 'to' => $model === '' ? null : $model]]);
            $this->session->flash('The player\'s language-model choice was saved.');
        } catch (GameError $e) {
            $this->session->flash($this->lang->t('error.' . $e->key, $e->params), 'error');
        }
        return $this->redirect('/admin/computer-players');
    }

    public function saveSettings(): string
    {
        if (($guard = $this->guardPost('/admin/computer-players')) !== null) {
            return $guard;
        }
        $before = $this->computers->settings()->get();
        $problems = $this->computers->settings()->save($_POST);
        if ($problems !== []) {
            $this->session->flash('Nothing was saved: ' . implode('; ', array_map(
                static fn(string $field, string $problem): string => str_replace('_', ' ', $field) . ' ' . $problem, array_keys($problems), $problems)) . '.', 'error');
            return $this->redirect('/admin/computer-players');
        }
        $changes = [];
        foreach ($this->computers->settings()->get() as $name => $value) {
            if ($value !== $before[$name]) {
                $changes[$name] = ['from' => $before[$name], 'to' => $value];
            }
        }
        if ($changes !== []) {
            $this->record(0, 'computer.settings', $changes);
        }
        $this->session->flash($changes === [] ? 'Nothing changed.' : 'The settings were saved.');
        return $this->redirect('/admin/computer-players');
    }

    /** The personality or difficulty a form chose; null (a random one from the mix) for "random" or nothing. */
    private static function choice(mixed $value): ?string
    {
        return is_string($value) && $value !== '' && $value !== 'random' ? $value : null;
    }

    /** An unexpected failure: the trace goes to the server's log and the admin sees what went wrong, on the page they came from. */
    private function failed(string $what, \Throwable $e): void
    {
        error_log('RealmForge: ' . $what . ': ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine()
            . "\n" . $e->getTraceAsString());
        $this->session->flash($what . ' (' . get_class($e) . ': ' . $e->getMessage() . '). The error was logged.', 'error');
    }

    /** What the game calls a computer player's place in the round: an Empire game's 'empire', an Orders game's own word for a side. */
    private function word(): string
    {
        return $this->thing === 'empire' ? 'empire' : $this->lang->term($this->thing);
    }

    private function skipped(string $why): string
    {
        return match ($why) {
            'banned' => 'its account is banned', 'locked' => 'its account is locked', 'no_empire' => 'it has no ' . $this->word() . ' in the running round and could not ' . ($this->thing === 'empire' ? 'found one' : 'join') . ' now',
            'asleep' => 'it is outside its play hours', 'no_turns' => 'it has no turns to spend',
            'worker' => 'the language-model worker plays it', 'not_llm' => 'the language model may not play it now', default => $why,
        };
    }

    /** @param array<string,mixed> $changes */
    private function record(int $userId, string $action, array $changes): void
    {
        $this->log->record($userId, $action, $changes, '', AdminController::clientAddress($this->config, $_SERVER), $this->auth->userId());
    }
}
