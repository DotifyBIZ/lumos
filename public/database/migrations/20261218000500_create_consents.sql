-- Visitors' answers to the cookie banner (Consent): which kinds of outside
-- tools they allowed, when, and to which version of the question. The visitor
-- is a random number their browser made, nothing more.
-- Summary: The site keeps a record of what each visitor allowed in the cookie banner.
CREATE TABLE consents (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    visitor CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    version INT UNSIGNED NOT NULL,
    statistics TINYINT(1) NOT NULL,
    marketing TINYINT(1) NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY consents_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
