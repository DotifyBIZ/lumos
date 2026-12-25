-- Accounts an import brought from a WordPress site (ADR 0004). legacy_hash is
-- the password hash WordPress kept, checked at the first sign-in and then
-- replaced by Lumos's own; welcome says the account came in and has not
-- signed in since, for the note it gets the first time. entra_claim lets the
-- first Microsoft sign-in with the account's email take it over, once.
-- Summary: Users and members can come in from a WordPress site with their passwords.
ALTER TABLE users
    ADD COLUMN legacy_hash VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER password_hash,
    ADD COLUMN welcome TINYINT(1) NOT NULL DEFAULT 0 AFTER legacy_hash,
    ADD COLUMN entra_claim TINYINT(1) NOT NULL DEFAULT 0 AFTER welcome;

ALTER TABLE members
    ADD COLUMN legacy_hash VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER password_hash,
    ADD COLUMN welcome TINYINT(1) NOT NULL DEFAULT 0 AFTER legacy_hash;
