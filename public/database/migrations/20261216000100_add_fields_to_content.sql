-- The values of an entry's own fields, as its content type defines them
-- (Fields): a JSON object of field key => value. NULL: none.
-- Summary: Entries keep the values of their content type's fields.
ALTER TABLE content
    ADD COLUMN fields MEDIUMTEXT NULL AFTER author_name;
