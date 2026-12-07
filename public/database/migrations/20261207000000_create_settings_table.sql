-- Every setting changed in the admin, one JSON value per name.
CREATE TABLE IF NOT EXISTS settings (
    name VARCHAR(190) NOT NULL PRIMARY KEY,
    value LONGTEXT NOT NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
