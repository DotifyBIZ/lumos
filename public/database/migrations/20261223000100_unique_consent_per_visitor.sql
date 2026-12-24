-- One answer per visitor and version of the question (Consent): a later
-- answer replaces the earlier one. Older duplicates keep only the latest.
-- Summary: The record of consent holds one answer for each visitor and version.
DELETE c FROM consents c
    JOIN consents later ON later.visitor = c.visitor AND later.version = c.version AND later.id > c.id;

ALTER TABLE consents
    ADD UNIQUE KEY consents_visitor_version (visitor, version);
