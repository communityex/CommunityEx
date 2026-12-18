-- Imported media never receives an entry here. Store aliases, not server paths.
CREATE TABLE IF NOT EXISTS native_files (
    file INTEGER PRIMARY KEY REFERENCES files,
    store TEXT NOT NULL CHECK(length(store) BETWEEN 1 AND 32),
    token TEXT NOT NULL UNIQUE CHECK(length(token)=64 AND token NOT GLOB '*[^a-f0-9]*'),
    sha256 TEXT NOT NULL CHECK(length(sha256)=64 AND sha256 NOT GLOB '*[^a-f0-9]*')
);
PRAGMA user_version=7;
