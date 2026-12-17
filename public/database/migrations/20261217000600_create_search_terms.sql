-- What visitors searched the site for (Search::searched): each query once
-- per language, as the index reads it, and as it was last typed, with how
-- often, how many results the last search had, and when. Only the most recently searched are kept
-- (Search::TERMS_KEPT), so a script cannot fill the database.
-- Summary: The admin sees what visitors search for, and which searches find nothing.
CREATE TABLE search_terms (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    locale VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    query VARCHAR(200) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    shown VARCHAR(200) NOT NULL,
    searches INT UNSIGNED NOT NULL DEFAULT 1,
    results INT UNSIGNED NOT NULL,
    last_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY search_terms_query (locale, query),
    KEY search_terms_last (last_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
