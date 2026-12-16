-- Core: the Privacy Policy text the admin wrote, one row per language (docs/CORE_SPEC.md#privacy-policy). A language
-- with no row shows the engine's default text from the language file; saving an empty text deletes the row.
CREATE TABLE IF NOT EXISTS privacy_policy (
    lang VARCHAR(8) NOT NULL,
    body MEDIUMTEXT NOT NULL,
    updated_at BIGINT NOT NULL,
    PRIMARY KEY (lang)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
