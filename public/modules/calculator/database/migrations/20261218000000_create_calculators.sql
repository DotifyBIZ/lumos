-- Price calculators: a name, and the fields, formula and format a visitor's
-- total is worked out from, as JSON (Calculators::clean).
-- Summary: Price calculators can be built and placed in pages.
CREATE TABLE calculators (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(80) NOT NULL,
    definition MEDIUMTEXT NOT NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
