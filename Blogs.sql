CREATE TABLE IF NOT EXISTS blog_categories (
    id INTEGER PRIMARY KEY,
    name TEXT NOT NULL CHECK(length(name) BETWEEN 1 AND 120),
    description TEXT NOT NULL DEFAULT '' CHECK(length(description)<=2000),
    access TEXT NOT NULL DEFAULT 'admin' CHECK(access IN ('public','members','staff','admin')),
    locked INTEGER NOT NULL DEFAULT 0 CHECK(locked IN (0,1)),
    revision INTEGER NOT NULL DEFAULT 1,
    source_id INTEGER UNIQUE
);
INSERT OR IGNORE INTO blog_categories(id,name,access) VALUES(1,'General','public');

CREATE TABLE IF NOT EXISTS blog_entries (
    id INTEGER PRIMARY KEY,
    category INTEGER NOT NULL REFERENCES blog_categories,
    author INTEGER REFERENCES users,
    title TEXT NOT NULL CHECK(length(title) BETWEEN 1 AND 180),
    body TEXT NOT NULL CHECK(length(body)>0),
    state TEXT NOT NULL CHECK(state IN ('draft','pending','published','hidden','rejected','staged')),
    comments_open INTEGER NOT NULL DEFAULT 1 CHECK(comments_open IN (0,1)),
    created INTEGER NOT NULL,
    updated INTEGER NOT NULL,
    published INTEGER,
    revision INTEGER NOT NULL DEFAULT 1,
    source_id INTEGER UNIQUE
);
CREATE INDEX IF NOT EXISTS blog_timeline ON blog_entries(state,published DESC,id DESC);
CREATE INDEX IF NOT EXISTS blog_category_entries ON blog_entries(category,state,published DESC,id DESC);
CREATE INDEX IF NOT EXISTS blog_by_author ON blog_entries(author,updated DESC,id DESC);
CREATE INDEX IF NOT EXISTS blog_review_entries ON blog_entries(state,updated,id);

CREATE TABLE IF NOT EXISTS blog_comments (
    id INTEGER PRIMARY KEY,
    entry INTEGER NOT NULL REFERENCES blog_entries,
    author INTEGER REFERENCES users,
    body TEXT NOT NULL CHECK(length(body)>0),
    state TEXT NOT NULL CHECK(state IN ('pending','published','hidden','rejected','staged')),
    created INTEGER NOT NULL,
    updated INTEGER NOT NULL,
    revision INTEGER NOT NULL DEFAULT 1,
    source_id INTEGER UNIQUE
);
CREATE INDEX IF NOT EXISTS blog_comment_order ON blog_comments(entry,created,id);
CREATE INDEX IF NOT EXISTS blog_visible_comments ON blog_comments(entry,state,created,id);
CREATE INDEX IF NOT EXISTS blog_comments_by_author ON blog_comments(author,updated DESC,id DESC);
CREATE INDEX IF NOT EXISTS blog_review_comments ON blog_comments(state,updated,id);
