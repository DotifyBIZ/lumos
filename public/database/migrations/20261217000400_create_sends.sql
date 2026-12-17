-- When comments and form messages were sent, and from where, as a keyed hash
-- of the address (Spam): one address may send only a few in a while. Rows
-- older than a day are removed.
-- Summary: Scripts cannot flood the site with comments and form messages.
CREATE TABLE sends (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY sends_source (kind, source, created_at),
    KEY sends_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
