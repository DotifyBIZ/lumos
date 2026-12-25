-- The widths of an image's smaller copies beside it (Media::WIDTHS), as a JSON list such as [480,960]; an empty list
-- when it has none, and null until they are made: then the "images" task makes them.
-- Summary: Images get smaller copies for small screens.
ALTER TABLE media ADD COLUMN sizes VARCHAR(100) NULL AFTER height;
