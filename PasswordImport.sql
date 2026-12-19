-- Optional first-login migration. No source credential is copied into users or legacy.
CREATE TABLE IF NOT EXISTS import_password_sources (
    source TEXT PRIMARY KEY REFERENCES imports(source) ON DELETE CASCADE,
    digest TEXT NOT NULL,
    prefix TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS import_credentials (
    user INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    version INTEGER NOT NULL,
    expires INTEGER NOT NULL,
    sealed TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS pending_password_expiry ON import_credentials(expires);

-- Revoke outstanding grants on account changes, including erasure and activation.
CREATE TRIGGER IF NOT EXISTS revoke_import_password
AFTER UPDATE OF email, password, version, role, blocked ON users BEGIN
    DELETE FROM import_credentials WHERE user=OLD.id;
END;
CREATE TRIGGER IF NOT EXISTS revoke_import_on_mfa
AFTER INSERT ON two_step BEGIN
    DELETE FROM import_credentials WHERE user=NEW.user;
END;
PRAGMA user_version=19;
