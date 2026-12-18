-- The site's own statistics (Statistics): views and visitors per day and
-- page, and the site they came from. visitors_today tells one day's visitors
-- apart by a salted hash, and is emptied when the salt changes each day.
-- Summary: The site counts its visits without cookies or personal data.
CREATE TABLE visits (
    day DATE NOT NULL,
    path VARCHAR(300) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    referrer VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    views INT UNSIGNED NOT NULL DEFAULT 0,
    visitors INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (day, path, referrer)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE visitors_today (
    day DATE NOT NULL,
    hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (day, hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
