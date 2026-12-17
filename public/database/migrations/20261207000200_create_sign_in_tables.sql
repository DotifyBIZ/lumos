-- A passkey's public key is kept as the COSE key the authenticator sent.
-- credential_hash is the SHA-256 of the credential id, for a short unique key.
CREATE TABLE passkeys (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    credential_id VARCHAR(1400) NOT NULL,
    credential_hash CHAR(64) NOT NULL,
    public_key BLOB NOT NULL,
    algorithm INT NOT NULL,
    sign_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
    transports VARCHAR(190) NOT NULL DEFAULT '',
    backed_up TINYINT(1) NOT NULL DEFAULT 0,
    name VARCHAR(190) NOT NULL,
    created_at DATETIME NOT NULL,
    last_used_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY passkeys_credential (credential_hash),
    KEY passkeys_user (user_id),
    CONSTRAINT passkeys_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Codes are stored as an HMAC, never in plain text.
CREATE TABLE recovery_codes (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    code_hash CHAR(64) NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY recovery_codes_code (user_id, code_hash),
    CONSTRAINT recovery_codes_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per signed-in browser, so a user can see and end their sessions.
-- id is the SHA-256 of a token kept in the PHP session, which rotates its own id.
CREATE TABLE user_sessions (
    id CHAR(64) NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    ip VARCHAR(45) NOT NULL,
    user_agent VARCHAR(500) NOT NULL,
    method VARCHAR(32) NOT NULL,
    created_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    revoked_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY user_sessions_user (user_id, revoked_at),
    CONSTRAINT user_sessions_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sign-in attempts, for throttling. The address is kept as an HMAC.
CREATE TABLE login_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email_hash CHAR(64) NOT NULL,
    ip VARCHAR(45) NOT NULL,
    succeeded TINYINT(1) NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY login_attempts_email (email_hash, created_at),
    KEY login_attempts_ip (ip, created_at),
    KEY login_attempts_time (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What changed, who changed it and from where. Never pruned automatically.
CREATE TABLE audit_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NULL,
    action VARCHAR(100) NOT NULL,
    subject VARCHAR(190) NOT NULL DEFAULT '',
    details LONGTEXT NULL,
    ip VARCHAR(45) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY audit_log_time (created_at),
    KEY audit_log_user (user_id, created_at),
    KEY audit_log_action (action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
