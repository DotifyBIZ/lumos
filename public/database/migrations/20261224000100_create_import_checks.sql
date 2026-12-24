-- Whether an imported page was compared with the old one and found to match
-- or to need work, with a note, who said so and when (Compare).
-- Summary: Imported pages can be compared with the old ones and signed off.
CREATE TABLE import_checks (
    content_id INT UNSIGNED NOT NULL,
    state VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    note VARCHAR(500) NOT NULL DEFAULT '',
    user_id INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (content_id),
    CONSTRAINT import_checks_entry_fk FOREIGN KEY (content_id) REFERENCES content (id) ON DELETE CASCADE,
    CONSTRAINT import_checks_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
