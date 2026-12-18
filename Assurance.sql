-- These records complement the readable administrator history. Each seal
-- binds an event to the preceding event and to an operator-held secret.
CREATE TABLE IF NOT EXISTS security_events (
 seq INTEGER PRIMARY KEY, at INTEGER NOT NULL, actor INTEGER NOT NULL,
 event TEXT NOT NULL, result TEXT NOT NULL, reference INTEGER NOT NULL,
 digest TEXT NOT NULL, prior TEXT NOT NULL, seal TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS post_revisions (
 id INTEGER PRIMARY KEY, post INTEGER NOT NULL REFERENCES posts,
 editor INTEGER NOT NULL REFERENCES users, previous TEXT NOT NULL,
 changed INTEGER NOT NULL, reason TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS changes_by_post ON post_revisions(post,id);
