-- A popup's settings: what opens it, how long after the page loads, how many
-- times a visitor sees it, and its width (see ThemeParts::POPUP).
-- Summary: Popups can be built in the editor and open on a link or when a page loads.
ALTER TABLE theme_parts ADD COLUMN settings TEXT NULL;
