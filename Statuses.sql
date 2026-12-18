-- Imported updates and replies each start as separate private drafts.
CREATE TABLE IF NOT EXISTS status_updates (
    id INTEGER PRIMARY KEY,
    source_id INTEGER UNIQUE,
    profile INTEGER NOT NULL REFERENCES users,
    author INTEGER NOT NULL REFERENCES users,
    body TEXT NOT NULL CHECK(length(body) BETWEEN 1 AND 50000),
    created INTEGER NOT NULL,
    updated INTEGER NOT NULL,
    state TEXT NOT NULL DEFAULT 'draft' CHECK(state IN ('draft','pending','published','hidden','rejected')),
    locked INTEGER NOT NULL DEFAULT 0 CHECK(locked IN (0,1)),
    revision INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX IF NOT EXISTS status_updates_feed ON status_updates(state,created DESC,id DESC);
CREATE INDEX IF NOT EXISTS status_updates_profile ON status_updates(profile,state,created DESC,id DESC);
CREATE INDEX IF NOT EXISTS status_updates_author ON status_updates(author,created DESC,id DESC);
CREATE TABLE IF NOT EXISTS status_replies (
    id INTEGER PRIMARY KEY,
    source_id INTEGER UNIQUE,
    parent INTEGER NOT NULL REFERENCES status_updates,
    author INTEGER NOT NULL REFERENCES users,
    body TEXT NOT NULL CHECK(length(body) BETWEEN 1 AND 50000),
    created INTEGER NOT NULL,
    updated INTEGER NOT NULL,
    state TEXT NOT NULL DEFAULT 'draft' CHECK(state IN ('draft','pending','published','hidden','rejected')),
    revision INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX IF NOT EXISTS status_replies_order ON status_replies(parent,state,created,id);
CREATE INDEX IF NOT EXISTS status_replies_review ON status_replies(state,created DESC,id DESC);
