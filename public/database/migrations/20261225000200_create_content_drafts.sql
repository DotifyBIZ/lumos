-- Each editor's own copy of their unsaved changes to an entry (Drafts), kept
-- every half minute while they edit. The entry changes only when they save;
-- saving or discarding removes the copy, and so does the daily privacy
-- clean-up after 30 days.
-- Summary: The editors keep a private copy of unsaved changes and offer it again when the entry is reopened.
CREATE TABLE content_drafts (
    content_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    state MEDIUMTEXT NOT NULL,
    saved_at DATETIME NOT NULL,
    PRIMARY KEY (content_id, user_id),
    KEY content_drafts_saved (saved_at),
    CONSTRAINT content_drafts_entry_fk FOREIGN KEY (content_id) REFERENCES content (id) ON DELETE CASCADE,
    CONSTRAINT content_drafts_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
