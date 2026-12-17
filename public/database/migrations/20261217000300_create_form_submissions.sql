-- What visitors send through the forms in form blocks (Forms). Each keeps
-- the form's name and the page's title as they were, and its answers as a
-- JSON list of label and value, so it reads the same once the form or the
-- page changes or goes; content_id is then emptied.
-- Summary: Messages sent through the site's forms are kept for the admin.
CREATE TABLE form_submissions (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    content_id INT UNSIGNED NULL,
    block VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    form VARCHAR(190) NOT NULL DEFAULT '',
    page VARCHAR(300) NOT NULL DEFAULT '',
    data MEDIUMTEXT NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY form_submissions_content (content_id),
    CONSTRAINT form_submissions_content FOREIGN KEY (content_id) REFERENCES content (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
