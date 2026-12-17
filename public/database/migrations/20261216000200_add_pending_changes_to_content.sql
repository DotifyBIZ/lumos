-- A change to an entry that waits for a reviewer (the content.review
-- setting): the editor's input as JSON, who made it and when. NULL: none.
-- Summary: Changes by authors who may not publish can wait for approval.
ALTER TABLE content
    ADD COLUMN pending MEDIUMTEXT NULL AFTER fields,
    ADD COLUMN pending_by INT UNSIGNED NULL AFTER pending,
    ADD COLUMN pending_at DATETIME NULL AFTER pending_by,
    ADD CONSTRAINT content_pending_by_fk FOREIGN KEY (pending_by) REFERENCES users (id) ON DELETE SET NULL;
