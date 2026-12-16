-- Comments on posts, held for approval: the name and, for visitors without
-- an account, the email address they gave (never shown), or the account they
-- wrote with. And whether each entry takes comments, when the site does.
-- Summary: Posts take comments, shown once approved.
CREATE TABLE comments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    content_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(190) NOT NULL DEFAULT '',
    body TEXT NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY comments_entry (content_id, status, id),
    KEY comments_status (status, id),
    CONSTRAINT comments_entry_fk FOREIGN KEY (content_id) REFERENCES content (id) ON DELETE CASCADE,
    CONSTRAINT comments_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE content
    ADD COLUMN comments TINYINT(1) NOT NULL DEFAULT 1 AFTER show_title;
