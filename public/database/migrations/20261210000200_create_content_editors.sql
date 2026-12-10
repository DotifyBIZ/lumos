-- Who has an entry open in the editor: the editor checks in every half
-- minute, and a row older than that is someone who has left.
-- Summary: The page list and the editor show who else is editing a page.
CREATE TABLE content_editors (
    content_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    seen_at DATETIME NOT NULL,
    PRIMARY KEY (content_id, user_id),
    CONSTRAINT content_editors_entry_fk FOREIGN KEY (content_id) REFERENCES content (id) ON DELETE CASCADE,
    CONSTRAINT content_editors_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
