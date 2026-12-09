-- Pages, posts and every other kind of content: one row per language version.
-- path is the address below the site root without the language prefix, made of
-- slugs (a-z, 0-9, hyphens), so it is unique per language. Translations of one
-- entry share a translation_group; it stays NULL until the first translation.
-- An entry is visible when it is published and its published_at has passed,
-- which is how publishing at a later time works without a scheduled task.
CREATE TABLE content (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    type VARCHAR(60) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    locale VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    translation_group INT UNSIGNED NULL,
    parent_id INT UNSIGNED NULL,
    slug VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    path VARCHAR(700) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    title VARCHAR(300) NOT NULL,
    blocks MEDIUMTEXT NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'draft',
    author_id INT UNSIGNED NULL,
    published_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY content_address (locale, path),
    UNIQUE KEY content_translation (translation_group, locale),
    KEY content_listing (type, locale, status, published_at),
    KEY content_parent (parent_id),
    KEY content_author (author_id),
    CONSTRAINT content_parent_fk FOREIGN KEY (parent_id) REFERENCES content (id),
    CONSTRAINT content_author_fk FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
