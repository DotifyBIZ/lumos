-- Addresses a category or tag had before it was renamed, or that a term
-- merged into it had: they lead to its address now.
-- Summary: A renamed or merged category keeps its old address working.
CREATE TABLE term_slugs (
    taxonomy VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    locale VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    slug VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    term_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (taxonomy, locale, slug),
    KEY term_slugs_term (term_id),
    CONSTRAINT term_slugs_term_fk FOREIGN KEY (term_id) REFERENCES terms (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
