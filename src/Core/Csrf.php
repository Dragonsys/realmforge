<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The session's anti-forgery token (docs/CORE_SPEC.md#csrf-tokens): every form sends it, every POST handler checks it.
 * Its field comes with a fresh one-time token (OnceForms), so a form sent twice runs once.
 */
class Csrf
{
    public const FIELD = 'csrf_token';

    private const KEY = '_csrf';

    public function __construct(private Session $session) {}

    /** The token: 64 hex characters, made the first time it is needed. */
    public function token(): string
    {
        $stored = $this->session->get(self::KEY);
        if (is_string($stored) && preg_match('/^[0-9a-f]{64}$/', $stored) === 1) {
            return $stored;
        }
        $fresh = bin2hex(random_bytes(32));
        $this->session->set(self::KEY, $fresh);
        return $fresh;
    }

    public function valid(mixed $given): bool
    {
        if (!is_string($given) || $given === '') {
            return false;
        }
        return hash_equals($this->token(), $given);
    }

    /** True when this request sent the token, in the form or in an X-CSRF-Token header. */
    public function validRequest(): bool
    {
        return $this->valid($_POST[self::FIELD] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    }

    public function field(): string
    {
        return sprintf('<input type="hidden" name="%s" value="%s">', self::FIELD, e($this->token())) . OnceForms::field();
    }
}
