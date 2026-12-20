<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * One-time form tokens: a form runs its action once, however often it is sent (a double click, a reload of a POST,
 * the back button). Every form carries a fresh token next to the anti-forgery one (Csrf::field()). The first POST
 * with a token runs; what it led to is kept in the session (the page it redirected to, and the message, report and
 * outcome it left for that page). Sending the same token again runs nothing: the visitor is sent to that page again
 * with the first result and a note that it was already done.
 *
 * PHP's session is locked for the whole request, so two clicks from one browser are handled one after the other and
 * the second always sees the first's record. Forms without a token (tests, scripts) run as before.
 */
final class OnceForms
{
    public const FIELD = '_once';
    /** Where the used tokens are kept in the session, newest last. */
    private const DONE = '_once_done';
    /** How many used tokens a session keeps. */
    private const KEEP = 100;
    /** Session values an action leaves for the page it leads to; they are kept with its record and given back. */
    public const CARRIED = ['_flash', '_outcome', '_report'];

    public function __construct(private Session $session, private Lang $lang) {}

    /** A fresh token for one form. */
    public static function token(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function field(): string
    {
        return sprintf('<input type="hidden" name="%s" value="%s">', self::FIELD, self::token());
    }

    /** The token this request sent, or null for none (or a malformed one). @param array<string,mixed> $post */
    public static function given(array $post): ?string
    {
        $t = $post[self::FIELD] ?? null;
        return is_string($t) && preg_match('/^[0-9a-f]{32}$/', $t) === 1 ? $t : null;
    }

    /**
     * Run a POST at most once for its token. $dispatch handles the request as usual; when it ends in a redirect, the
     * redirect and the values it left for the next page are kept under the token. A token seen before sends the
     * visitor to the same place with the same values, and the message says it was already done.
     */
    public function handle(string $method, callable $dispatch): void
    {
        $token = $method === 'POST' ? self::given($_POST) : null;
        if ($token === null) {
            $dispatch();
            return;
        }
        $done = $this->session->get(self::DONE, []);
        $done = is_array($done) ? $done : [];
        if (isset($done[$token]) && is_array($done[$token])) {
            $this->replay($done[$token]);
            return;
        }
        $dispatch();
        $location = self::location();
        if ($location === null) {
            return;   // a page was shown (say, a form with problems): sending it again may run it
        }
        $carried = [];
        foreach (self::CARRIED as $key) {
            if ($this->session->has($key)) {
                $carried[$key] = $this->session->get($key);
            }
        }
        $done = $this->session->get(self::DONE, []);
        $done = is_array($done) ? $done : [];
        $done[$token] = ['location' => $location, 'carried' => $carried];
        $this->session->set(self::DONE, array_slice($done, -self::KEEP, null, true));
    }

    /** Send the visitor where the first run led, with what it left, and say it was already done. @param array<string,mixed> $record */
    private function replay(array $record): void
    {
        foreach ((array)($record['carried'] ?? []) as $key => $value) {
            if (in_array($key, self::CARRIED, true)) {
                $this->session->set($key, $value);
            }
        }
        $first = $this->session->get('_flash');
        $text = is_array($first) && is_string($first['message'] ?? null) ? (string)$first['message'] : '';
        $this->session->flash(trim($this->lang->t('notice.already_done') . ' ' . $text),
            is_array($first) && ($first['kind'] ?? 'ok') === 'error' ? 'error' : 'ok');
        if (!headers_sent()) {
            header('Location: ' . (string)($record['location'] ?? '/'), true, 303);
        }
    }

    /**
     * Where this response redirects after the action ran, or null when it is not such a redirect. A 301, 307 or 308 sends the same
     * request on to another address (a renamed game path, GamePaths) and ran nothing, so it is not recorded.
     */
    private static function location(): ?string
    {
        if (!in_array(http_response_code(), [302, 303], true)) {
            return null;
        }
        foreach (headers_list() as $h) {
            if (stripos($h, 'Location:') === 0) {
                $to = trim(substr($h, 9));
                return str_starts_with($to, '/') && !str_starts_with($to, '//') ? $to : null;
            }
        }
        return null;
    }
}
