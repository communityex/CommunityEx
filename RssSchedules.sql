CREATE TABLE rss_schedules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source TEXT NOT NULL,
    fingerprint TEXT NOT NULL,
    board INTEGER NOT NULL,
    actor INTEGER NOT NULL,
    version INTEGER NOT NULL,
    hours INTEGER NOT NULL CHECK(hours IN (1,6,24)),
    due INTEGER NOT NULL DEFAULT 0,
    checked INTEGER NOT NULL DEFAULT 0,
    result TEXT NOT NULL DEFAULT 'Waiting',
    UNIQUE(source,board)
);
