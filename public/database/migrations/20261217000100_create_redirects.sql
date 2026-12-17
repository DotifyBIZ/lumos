-- Old addresses that lead on: path is below the language's home, as
-- content.path is, and may hold any letter an old site used. A redirect made
-- when an entry moved leads to that entry wherever it is now (content_id),
-- so moving it again makes no chain; one made in the admin leads to target,
-- an address on the site or elsewhere. Asked only when nothing is there.
-- Summary: Old addresses lead on to new ones, also when a page moves.
CREATE TABLE redirects (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    locale VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    path VARCHAR(700) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    content_id INT UNSIGNED NULL,
    target VARCHAR(1000) NOT NULL DEFAULT '',
    hits INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY redirects_address (locale, path),
    KEY redirects_content (content_id),
    CONSTRAINT redirects_content FOREIGN KEY (content_id) REFERENCES content (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
