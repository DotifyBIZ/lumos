-- Saved versions of an entry's title and layout, for the editor's history:
-- one row per save that changed either, the newest 50 per entry.
-- Summary: Pages keep their earlier versions, which can be brought back in the editor.
CREATE TABLE content_revisions (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    content_id INT UNSIGNED NOT NULL,
    title VARCHAR(300) NOT NULL,
    body MEDIUMTEXT NOT NULL,
    saved_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY content_revisions_entry (content_id, id),
    CONSTRAINT content_revisions_entry_fk FOREIGN KEY (content_id) REFERENCES content (id) ON DELETE CASCADE,
    CONSTRAINT content_revisions_user_fk FOREIGN KEY (saved_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What every entry holds now is its first version.
INSERT INTO content_revisions (content_id, title, body, saved_by, created_at)
    SELECT id, title, body, NULL, updated_at FROM content;
