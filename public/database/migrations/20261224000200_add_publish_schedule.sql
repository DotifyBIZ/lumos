-- When an entry is to go live and when it is to come down again, in UTC; the
-- task runner applies each as a manual publish or unpublish would, and then
-- clears it. An empty date does nothing.
-- Summary: Entries can be published and unpublished on a date.
ALTER TABLE content
    ADD COLUMN publish_at DATETIME NULL AFTER published_at,
    ADD COLUMN unpublish_at DATETIME NULL AFTER publish_at,
    ADD KEY content_schedule (publish_at, unpublish_at);
