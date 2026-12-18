-- Display-only lengths. Keep the imported manifest separate and unchanged.
CREATE TABLE IF NOT EXISTS media_sizes (
    file INTEGER PRIMARY KEY REFERENCES media(file) ON DELETE CASCADE,
    actual INTEGER NOT NULL CHECK(actual>0)
);
PRAGMA user_version=8;
