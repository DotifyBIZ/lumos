-- What the link check found in published entries (LinkCheck): an address that
-- leads nowhere, an image that is gone, or one that still points at the old
-- WordPress site, with the address it should lead to when one could be guessed.
-- A finding the editor dismissed stays dismissed when the entry is checked again.
-- Summary: Links that lead nowhere or still point at the old WordPress site are found and listed.
CREATE TABLE link_findings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    content_id INT UNSIGNED NOT NULL,
    kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    address VARCHAR(500) NOT NULL,
    suggestion VARCHAR(700) NULL,
    dismissed TINYINT(1) NOT NULL DEFAULT 0,
    found_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY link_findings_address (content_id, kind, address),
    CONSTRAINT link_findings_content FOREIGN KEY (content_id) REFERENCES content (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
