-- One row per series. Times are UTC seconds, with the original zone for wall-clock repeats.
CREATE TABLE IF NOT EXISTS events (
    id INTEGER PRIMARY KEY,
    source_id INTEGER UNIQUE,
    author INTEGER REFERENCES users,
    title TEXT NOT NULL, body TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
    starts INTEGER NOT NULL, ends INTEGER NOT NULL, timezone TEXT NOT NULL,
    all_day INTEGER NOT NULL DEFAULT 0 CHECK(all_day IN (0,1)),
    recurrence TEXT NOT NULL DEFAULT 'none' CHECK(recurrence IN ('none','daily','weekly','monthly','yearly')),
    repeat_every INTEGER NOT NULL DEFAULT 1 CHECK(repeat_every BETWEEN 1 AND 99),
    until_date TEXT,
    access TEXT NOT NULL DEFAULT 'admin' CHECK(access IN ('admin','members','groups','public')),
    team INTEGER REFERENCES teams,
    hidden INTEGER NOT NULL DEFAULT 1 CHECK(hidden IN (0,1)),
    review TEXT NOT NULL DEFAULT '', cover_path TEXT NOT NULL DEFAULT '',
    updated INTEGER NOT NULL, revision INTEGER NOT NULL DEFAULT 1,
    CHECK(ends>=starts), CHECK(access<>'groups' OR team IS NOT NULL)
);
CREATE INDEX IF NOT EXISTS event_schedule ON events(hidden,recurrence,ends,starts);
CREATE INDEX IF NOT EXISTS download_ranking ON downloads(hidden,paid,hits DESC,id);
CREATE INDEX IF NOT EXISTS listed_members ON users(listed,blocked,joined DESC,id DESC);
PRAGMA user_version=4;
