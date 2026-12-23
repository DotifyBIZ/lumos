-- Pages edited by several people at once (Live): the latest state everyone's
-- changes merged into, in the order the server received them. seq counts the
-- changes; epoch counts fresh starts from the saved page, after everyone left.
-- Summary: Several people can edit the same page at once and see each other's changes.
CREATE TABLE content_live (
    content_id INT UNSIGNED NOT NULL,
    epoch INT UNSIGNED NOT NULL,
    seq INT UNSIGNED NOT NULL,
    state MEDIUMTEXT NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (content_id),
    CONSTRAINT content_live_entry_fk FOREIGN KEY (content_id) REFERENCES content (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
