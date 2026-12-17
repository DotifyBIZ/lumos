-- The name an entry shows as its author when that is not one of the site's
-- people: an imported post keeps its old site's author. Empty: the person
-- who wrote it here.
-- Summary: Imported posts keep their author's name.
ALTER TABLE content
    ADD COLUMN author_name VARCHAR(190) NOT NULL DEFAULT '' AFTER author_id;
