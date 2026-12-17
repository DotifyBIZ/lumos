-- A short summary and a main image for every entry. Posts show both in lists
-- and at the top; pages may use them later for search engines and sharing.
-- Summary: Posts get a short summary and a main image.
ALTER TABLE content
    ADD COLUMN excerpt VARCHAR(1000) NOT NULL DEFAULT '' AFTER body,
    ADD COLUMN image_id INT UNSIGNED NULL AFTER excerpt,
    ADD CONSTRAINT content_image_fk FOREIGN KEY (image_id) REFERENCES media (id) ON DELETE SET NULL;
