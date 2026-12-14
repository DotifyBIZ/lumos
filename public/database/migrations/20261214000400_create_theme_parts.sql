-- Headers and footers built in the page editor: which part of the theme each
-- template entry stands for, and where it shows, as Elementor's Theme Builder
-- conditions (see ThemeParts).
-- Summary: Headers and footers can be built in the editor and shown where their conditions say.
CREATE TABLE theme_parts (
    content_id INT UNSIGNED NOT NULL PRIMARY KEY,
    part VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    conditions TEXT NOT NULL,
    CONSTRAINT theme_parts_entry_fk FOREIGN KEY (content_id) REFERENCES content (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
