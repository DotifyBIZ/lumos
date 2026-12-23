-- Requests from Nox (Nox) seen in the last minutes, by the one-off value each
-- carries, so that no signed request can be sent twice.
-- Summary: The site can connect to Nox, which watches it with requests signed by a shared key.
CREATE TABLE nox_nonces (
    nonce VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    seen_at DATETIME NOT NULL,
    PRIMARY KEY (nonce),
    KEY nox_nonces_seen (seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
