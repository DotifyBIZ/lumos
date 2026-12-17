-- An entry only visitors signed in to an account see (Members); anyone else
-- is asked to sign in. Search engines and the site search never read it.
-- Summary: Pages and posts can be shown to signed-in visitors only.
ALTER TABLE content
    ADD COLUMN members_only TINYINT(1) NOT NULL DEFAULT 0 AFTER comments;
