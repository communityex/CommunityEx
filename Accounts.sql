-- Only pending registrations contain addresses. Expired entries are purged.
CREATE TABLE IF NOT EXISTS registration_requests (
    id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT NOT NULL, password TEXT NOT NULL,
    method TEXT NOT NULL, digest TEXT, created INTEGER NOT NULL, expires INTEGER NOT NULL, attempts INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS signup_expiry ON registration_requests(expires);
CREATE TABLE IF NOT EXISTS guard_events(
    id INTEGER PRIMARY KEY, created INTEGER NOT NULL, reason TEXT NOT NULL, area TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS two_step(
    user INTEGER PRIMARY KEY REFERENCES users, secret TEXT NOT NULL, last_step INTEGER NOT NULL DEFAULT -1
);
CREATE TABLE IF NOT EXISTS recovery_codes(
    user INTEGER REFERENCES users, digest TEXT NOT NULL, PRIMARY KEY(user,digest)
);
CREATE INDEX IF NOT EXISTS recent_messages_by_author ON messages(author,created);
PRAGMA user_version=3;
