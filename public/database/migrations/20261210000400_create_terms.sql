-- Categories and tags: names in one language, each with its own address
-- (/category/<slug>, /tag/<slug>), and the entries filed under them.
-- Summary: Posts get categories and tags.
CREATE TABLE terms (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    taxonomy VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    locale VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    name VARCHAR(100) NOT NULL,
    slug VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    UNIQUE KEY terms_address (taxonomy, locale, slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE content_terms (
    content_id INT UNSIGNED NOT NULL,
    term_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (content_id, term_id),
    KEY content_terms_term (term_id),
    CONSTRAINT content_terms_entry_fk FOREIGN KEY (content_id) REFERENCES content (id) ON DELETE CASCADE,
    CONSTRAINT content_terms_term_fk FOREIGN KEY (term_id) REFERENCES terms (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
