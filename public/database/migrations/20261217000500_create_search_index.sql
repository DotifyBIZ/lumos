-- The site's own search index (Search): each word once, as it is read
-- (lower case, Polish letters plain), which entries use it and how much,
-- and when each entry was last read, so one changed since (or in the same
-- second) is read again.
-- Summary: Visitors' searches find pages and posts by their words.
CREATE TABLE search_words (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    word VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY search_words_word (word)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE search_documents (
    content_id INT UNSIGNED NOT NULL,
    read_at DATETIME NOT NULL,
    PRIMARY KEY (content_id),
    CONSTRAINT search_documents_content FOREIGN KEY (content_id) REFERENCES content (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE search_postings (
    word_id INT UNSIGNED NOT NULL,
    content_id INT UNSIGNED NOT NULL,
    weight INT UNSIGNED NOT NULL,
    PRIMARY KEY (word_id, content_id),
    KEY search_postings_content (content_id),
    CONSTRAINT search_postings_word FOREIGN KEY (word_id) REFERENCES search_words (id) ON DELETE CASCADE,
    CONSTRAINT search_postings_content FOREIGN KEY (content_id) REFERENCES content (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
