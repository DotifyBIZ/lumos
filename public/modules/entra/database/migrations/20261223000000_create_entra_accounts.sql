-- Which Microsoft account (Entra tenant and object id) signs in as which user.
-- A sign-in with Microsoft finds its user here only, never by email.
-- Summary: Microsoft sign-in finds people by their Microsoft account, not by email.
CREATE TABLE entra_accounts (
    tenant_id CHAR(36) NOT NULL,
    object_id CHAR(36) NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (tenant_id, object_id),
    UNIQUE KEY entra_accounts_user (user_id),
    CONSTRAINT entra_accounts_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
