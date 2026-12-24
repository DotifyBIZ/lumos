-- A person's short bio and picture, which the post author block shows. The
-- picture is an image of the media library; when that is deleted the person
-- has none again.
-- Summary: People get a short bio and a picture.
ALTER TABLE users
    ADD COLUMN bio VARCHAR(500) NOT NULL DEFAULT '' AFTER name,
    ADD COLUMN picture_id INT UNSIGNED NULL AFTER bio,
    ADD CONSTRAINT users_picture_fk FOREIGN KEY (picture_id) REFERENCES media (id) ON DELETE SET NULL;
