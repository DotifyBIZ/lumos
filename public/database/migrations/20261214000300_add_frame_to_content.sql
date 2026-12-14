-- How each entry is framed by the theme: in the theme's own column (theme),
-- across the whole width (full), or alone, without the theme's header and
-- footer (canvas); and whether the theme shows its title. Elementor's page
-- templates and its "hide title" setting come across as these.
-- Summary: Pages can be shown full width or without the header and footer, and without their title.
ALTER TABLE content
    ADD COLUMN frame VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'theme' AFTER image_id,
    ADD COLUMN show_title TINYINT(1) NOT NULL DEFAULT 1 AFTER frame;
