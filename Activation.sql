-- A browser holds the random ticket. The queue contains only its digest
-- and a reference to the account, never a supplied address or clear code.
CREATE TABLE IF NOT EXISTS activation_requests (
    ticket TEXT PRIMARY KEY,
    user INTEGER REFERENCES users ON DELETE CASCADE,
    version INTEGER,
    address_hash TEXT NOT NULL,
    expires INTEGER NOT NULL,
    queued INTEGER NOT NULL DEFAULT 1 CHECK(queued IN (0,1)),
    digest TEXT,
    attempts INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS pending_activations ON activation_requests(queued,expires);
CREATE INDEX IF NOT EXISTS activation_expiry ON activation_requests(expires);
PRAGMA user_version=5;
