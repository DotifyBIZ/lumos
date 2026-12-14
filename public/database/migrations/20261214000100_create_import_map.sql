-- What each import from a WordPress site brought in: which item of the old
-- site became which item here, and the item as the old site sent it. A later
-- import updates what an earlier one made instead of copying it, and a better
-- conversion can run again without asking the old site (ADR 0004).
-- Summary: Sites can be imported from WordPress.
CREATE TABLE import_map (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    site VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source_id BIGINT UNSIGNED NOT NULL,
    target_id INT UNSIGNED NOT NULL,
    data LONGTEXT NULL,
    imported_at DATETIME NOT NULL,
    UNIQUE KEY import_map_source (site, kind, source_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
