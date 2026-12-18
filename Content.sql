-- Version 2 adds editorial pages and site navigation to existing forums.
CREATE TABLE IF NOT EXISTS site_pages (
    id INTEGER PRIMARY KEY,
    title TEXT NOT NULL, slug TEXT NOT NULL COLLATE NOCASE UNIQUE,
    body TEXT NOT NULL, state TEXT NOT NULL DEFAULT 'draft' CHECK(state IN ('draft','published','archived')),
    access TEXT NOT NULL DEFAULT 'admin', team INTEGER REFERENCES teams,
    updated INTEGER NOT NULL, revision INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE IF NOT EXISTS page_versions (
    page INTEGER NOT NULL REFERENCES site_pages,
    revision INTEGER NOT NULL, title TEXT NOT NULL, slug TEXT NOT NULL, body TEXT NOT NULL,
    author INTEGER REFERENCES users, updated INTEGER NOT NULL, PRIMARY KEY(page,revision)
);
CREATE TABLE IF NOT EXISTS menu_items (
    id INTEGER PRIMARY KEY, parent INTEGER REFERENCES menu_items, label TEXT NOT NULL,
    kind TEXT NOT NULL, target TEXT NOT NULL DEFAULT '', position INTEGER NOT NULL DEFAULT 0,
    enabled INTEGER NOT NULL DEFAULT 0, separate INTEGER NOT NULL DEFAULT 0,
    access TEXT NOT NULL DEFAULT 'admin', team INTEGER REFERENCES teams, revision INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX IF NOT EXISTS navigation_order ON menu_items(parent,position,id);
PRAGMA user_version=2;
