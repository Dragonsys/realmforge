<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * The Privacy Policy text the admin wrote (docs/CORE_SPEC.md#privacy-policy): plain text, one per language. A language
 * with no text of its own shows the engine's default from the language file (`privacy.default`); saving an empty text
 * goes back to the default. The text is never HTML: pages print it through paragraphs() and e().
 */
final class PrivacyPolicy
{
    /** The most bytes a text may have (the column holds far more; this keeps the page and the form sane). */
    public const MAX_BYTES = 60000;

    public function __construct(private Database $db, private Clock $clock) {}

    /**
     * The admin's text for a language, or null when there is none (or the table is not there yet).
     * @return ?array{body:string, updated_at:int}
     */
    public function get(string $lang): ?array
    {
        try {
            $row = $this->db->fetchOne('SELECT body, updated_at FROM privacy_policy WHERE lang = :l', ['l' => $lang]);
        } catch (\PDOException) {
            return null;
        }
        return $row === null ? null : ['body' => (string)$row['body'], 'updated_at' => (int)$row['updated_at']];
    }

    /**
     * Store a language's text, or, when it is blank, forget the stored one so the default shows again.
     * @return bool true when a text is stored, false when the default is back
     * @throws GameError bad_language (two lowercase letters), bad_privacy (not UTF-8, or over MAX_BYTES)
     */
    public function save(string $lang, string $body): bool
    {
        if (preg_match('#^[a-z]{2}$#', $lang) !== 1) {
            throw new GameError('bad_language');
        }
        $body = trim(str_replace(["\r\n", "\r"], "\n", $body));
        if (!mb_check_encoding($body, 'UTF-8') || strlen($body) > self::MAX_BYTES) {
            throw new GameError('bad_privacy');
        }
        if ($body === '') {
            $this->db->execute('DELETE FROM privacy_policy WHERE lang = :l', ['l' => $lang]);
            return false;
        }
        $this->db->execute(
            'INSERT INTO privacy_policy (lang, body, updated_at) VALUES (:l, :b, :now)
             ON DUPLICATE KEY UPDATE body = :b2, updated_at = :now2',
            ['l' => $lang, 'b' => $body, 'now' => $this->clock->now(), 'b2' => $body, 'now2' => $this->clock->now()]
        );
        return true;
    }

    /**
     * A text as paragraphs: blank lines separate them, and each is trimmed. Single line breaks stay inside a paragraph
     * for the page to show. Nothing is escaped here; print every paragraph through e().
     * @return list<string>
     */
    public static function paragraphs(string $text): array
    {
        $parts = preg_split('/\n[ \t]*\n/', trim(str_replace(["\r\n", "\r"], "\n", $text))) ?: [];
        return array_values(array_filter(array_map('trim', $parts), static fn(string $p): bool => $p !== ''));
    }
}
