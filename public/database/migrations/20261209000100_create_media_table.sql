-- One row per uploaded file. path is under public/uploads/, such as
-- 2026/12/photo.jpg; filename is the name the file had on the uploader's computer.
CREATE TABLE media (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    path VARCHAR(190) NOT NULL,
    filename VARCHAR(255) NOT NULL,
    mime VARCHAR(100) NOT NULL,
    size BIGINT UNSIGNED NOT NULL,
    width INT UNSIGNED NULL,
    height INT UNSIGNED NULL,
    alt VARCHAR(500) NOT NULL DEFAULT '',
    uploaded_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY media_path (path),
    KEY media_uploaded_by (uploaded_by),
    CONSTRAINT media_uploaded_by_fk FOREIGN KEY (uploaded_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
