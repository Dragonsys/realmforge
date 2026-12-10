<?php

declare(strict_types=1);

namespace Realmforge\Core;

/** One random token per session; every form posts it back and every POST handler checks it. */
class Csrf
{
    public const FIELD = 'csrf_token';

    public function __construct(private Session $session) {}

    public function token(): string
    {
        $token = $this->session->get('_csrf');
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            $this->session->set('_csrf', $token);
        }
        return $token;
    }

    public function valid(mixed $given): bool
    {
        return is_string($given) && $given !== '' && hash_equals($this->token(), $given);
    }

    /** True when the current POST request carries the right token. */
    public function validRequest(): bool
    {
        return $this->valid($_POST[self::FIELD] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null));
    }

    /** The hidden form field. */
    public function field(): string
    {
        return '<input type="hidden" name="' . self::FIELD . '" value="' . e($this->token()) . '">';
    }
}
