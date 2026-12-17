-- Addresses visitors asked for and did not find, with how often and when
-- last; path is below the language's home, as redirects.path is. Only the
-- most recently asked are kept (Redirects::MISSED_KEPT), so a scan cannot
-- fill the database.
-- Summary: The admin sees which missing addresses visitors ask for.
CREATE TABLE not_found (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    locale VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    path VARCHAR(700) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    hits INT UNSIGNED NOT NULL DEFAULT 1,
    last_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY not_found_address (locale, path),
    KEY not_found_last (last_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
