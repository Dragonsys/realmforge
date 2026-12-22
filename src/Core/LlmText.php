<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The text rules of the language-model driver (docs/CORE_SPEC.md#the-language-model-driver). Injection is assumed: anything a
 * player wrote (a message, an empire name, a news line) can try to give the model orders, so it reaches the model only
 *
 * - cleaned: control and invisible characters gone, whitespace collapsed, every character that could open or close a delimiter
 *   (`<`, `>` and their look-alikes) removed, and cut to a length;
 * - inside a fixed pair of markers (OPEN and CLOSE) that the cleaned text cannot contain, which the standing instruction calls data.
 *
 * What the model writes back is held to the same rules before anyone sees it, and a reply is refused when it repeats the
 * instructions it was given.
 */
final class LlmText
{
    /** The markers around data. Cleaned text has no `<` or `>`, and JSON encoded with JSON_HEX_TAG has none outside strings. */
    public const OPEN = '<<<DATA';
    public const CLOSE = 'DATA>>>';

    /** The longest a reply to a message may be. */
    public const REPLY_MAX = 280;

    /** How many words in a row of the instructions a reply may not repeat. */
    private const SHINGLE = 6;

    /** Angle brackets and their look-alikes. */
    private const BRACKETS = "<>\u{FF1C}\u{FF1E}\u{2039}\u{203A}\u{27E8}\u{27E9}\u{2329}\u{232A}\u{00AB}\u{00BB}\u{3008}\u{3009}";

    /** Untrusted text made safe: one line, no markers, at most $max characters. */
    public static function clean(string $text, int $max): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = (string)mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        $text = (string)preg_replace('/[\p{C}\p{Zl}\p{Zp}]+/u', ' ', $text);
        $text = str_replace(mb_str_split(self::BRACKETS), '', $text);
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));
        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max)) : $text;
    }

    /** Untrusted text inside the markers, with what it is. */
    public static function wrap(string $label, string $text, int $max): string
    {
        return self::OPEN . ':' . self::clean($label, 30) . "\n" . self::clean($text, $max) . "\n" . self::CLOSE;
    }

    /**
     * Strip what must not be stored or shown: the API key, bearer tokens and anything shaped like a provider's key.
     */
    public static function redact(string $text, ?string $key = null): string
    {
        if ($key !== null && strlen($key) >= 8) {
            $text = str_replace($key, '[key]', $text);
        }
        $text = (string)preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]{8,}/i', 'Bearer [key]', $text);
        $text = (string)preg_replace('/\b(?:sk|pk|or|key)-[A-Za-z0-9_-]{8,}/i', '[key]', $text);
        return $text;
    }

    /** A reply the model wrote, made fit to send: one cleaned line of at most REPLY_MAX characters. */
    public static function reply(string $text): string
    {
        return self::clean($text, self::REPLY_MAX);
    }

    /**
     * Whether a reply repeats the instructions the model was given: a marker, or a run of their words (SHINGLE words in a row), or a
     * whole line of them, or the key. The reply is not sent when this says true.
     * @param list<string> $secrets the texts the model was told (its system messages) and anything else that must not come back
     */
    public static function leaks(string $reply, array $secrets, ?string $key = null): bool
    {
        if (str_contains($reply, '<<<') || str_contains($reply, '>>>') || str_contains($reply, 'DATA>') || str_contains($reply, '<DATA')) {
            return true;
        }
        if ($key !== null && strlen($key) >= 8 && str_contains($reply, $key)) {
            return true;
        }
        $mine = self::shingles($reply);
        if ($mine === []) {
            return false;
        }
        $line = self::words($reply);
        foreach ($secrets as $secret) {
            if (array_intersect_key($mine, self::shingles($secret)) !== []) {
                return true;
            }
            // a short instruction line that a reply quotes whole
            foreach (preg_split('/[\r\n]+/', $secret) ?: [] as $part) {
                $words = self::words($part);
                if (count($words) >= 4 && count($words) < self::SHINGLE && str_contains(' ' . implode(' ', $line) . ' ', ' ' . implode(' ', $words) . ' ')) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return list<string> the lower-case words of a text */
    private static function words(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}\']+/u', mb_strtolower($text), $m);
        return $m[0];
    }

    /** @return array<string,true> every run of SHINGLE words in a row */
    private static function shingles(string $text): array
    {
        $words = self::words($text);
        $out = [];
        for ($i = 0; $i + self::SHINGLE <= count($words); $i++) {
            $out[implode(' ', array_slice($words, $i, self::SHINGLE))] = true;
        }
        return $out;
    }
}
