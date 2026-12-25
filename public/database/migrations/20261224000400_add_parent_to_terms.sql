-- A category can sit below another: a list or archive of the parent includes the posts of its subcategories.
-- Summary: Categories keep their parent from an import.
ALTER TABLE terms
    ADD COLUMN parent_id INT UNSIGNED NULL AFTER slug,
    ADD CONSTRAINT terms_parent_fk FOREIGN KEY (parent_id) REFERENCES terms (id) ON DELETE SET NULL;
