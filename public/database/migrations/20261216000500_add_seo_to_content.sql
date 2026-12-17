-- What search engines and link previews show of an entry: a JSON object of
-- title, description, image (a media id) and noindex. NULL: the entry's own
-- title, excerpt and featured image, and indexed.
-- Summary: Entries set their own search title, description and social image.
ALTER TABLE content
    ADD COLUMN seo TEXT NULL AFTER fields;
