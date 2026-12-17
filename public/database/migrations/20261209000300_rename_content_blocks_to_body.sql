-- An entry's body is now a layout of sections, columns and blocks
-- (docs/adr/0003), so the column that holds it is named for what it holds.
ALTER TABLE content CHANGE COLUMN blocks body MEDIUMTEXT NOT NULL;
