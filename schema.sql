PRAGMA user_version=1;
CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT NOT NULL);
CREATE TABLE users (
 id INTEGER PRIMARY KEY, name TEXT NOT NULL COLLATE NOCASE UNIQUE, email TEXT COLLATE NOCASE UNIQUE,
 password TEXT, role TEXT NOT NULL DEFAULT 'member' CHECK(role IN ('admin','moderator','member')),
 blocked INTEGER NOT NULL DEFAULT 0, listed INTEGER NOT NULL DEFAULT 1,
 joined INTEGER NOT NULL, seen INTEGER NOT NULL DEFAULT 0, bio TEXT NOT NULL DEFAULT '',
 reputation INTEGER NOT NULL DEFAULT 0, version INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE teams (id INTEGER PRIMARY KEY, name TEXT NOT NULL);
CREATE TABLE membership (
 user INTEGER REFERENCES users, team INTEGER REFERENCES teams, main INTEGER DEFAULT 0, PRIMARY KEY(user,team)
);
CREATE TABLE boards (
 id INTEGER PRIMARY KEY, parent INTEGER REFERENCES boards, name TEXT NOT NULL, description TEXT NOT NULL DEFAULT '',
 kind TEXT NOT NULL DEFAULT 'discussions', icon TEXT NOT NULL DEFAULT 'chat', position INTEGER NOT NULL DEFAULT 0,
 access TEXT NOT NULL DEFAULT 'admin' CHECK(access IN ('public','members','groups','admin')),
 readonly INTEGER NOT NULL DEFAULT 0, destination TEXT
);
CREATE TABLE grants (board INTEGER REFERENCES boards, team INTEGER REFERENCES teams, PRIMARY KEY(board,team));
CREATE TABLE topics (
 id INTEGER PRIMARY KEY, board INTEGER NOT NULL REFERENCES boards, author INTEGER REFERENCES users,
 guest TEXT, title TEXT NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL,
 views INTEGER NOT NULL DEFAULT 0, locked INTEGER NOT NULL DEFAULT 0, pinned INTEGER NOT NULL DEFAULT 0,
 hidden INTEGER NOT NULL DEFAULT 0, featured INTEGER NOT NULL DEFAULT 0, archived INTEGER NOT NULL DEFAULT 0,
 answer INTEGER, poll TEXT, tags TEXT NOT NULL DEFAULT ''
);
CREATE INDEX board_time ON topics(board,hidden,pinned DESC,updated DESC,id DESC);
CREATE INDEX board_activity ON topics(board,hidden,updated DESC,id DESC);
CREATE INDEX latest ON topics(updated DESC);
CREATE TABLE posts (
 id INTEGER PRIMARY KEY, topic INTEGER NOT NULL REFERENCES topics, author INTEGER REFERENCES users,
 guest TEXT, body TEXT NOT NULL, created INTEGER NOT NULL, edited INTEGER, hidden INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX thread ON posts(topic,hidden,created,id);
CREATE INDEX contributions ON posts(author, created DESC);
CREATE TABLE collections (
 id INTEGER PRIMARY KEY, name TEXT NOT NULL, description TEXT NOT NULL DEFAULT '', parent INTEGER REFERENCES collections,
 access TEXT NOT NULL DEFAULT 'admin' CHECK(access IN ('admin','members','public'))
);
CREATE TABLE downloads (
 id INTEGER PRIMARY KEY, collection INTEGER NOT NULL REFERENCES collections, title TEXT NOT NULL, description TEXT NOT NULL,
 author INTEGER REFERENCES users, version TEXT, created INTEGER NOT NULL, updated INTEGER NOT NULL, hidden INTEGER NOT NULL DEFAULT 0,
 hits INTEGER NOT NULL DEFAULT 0, topic INTEGER REFERENCES topics, paid INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX catalog ON downloads(collection,hidden,updated DESC);
CREATE TABLE objects (digest TEXT PRIMARY KEY, bytes INTEGER NOT NULL);
CREATE TABLE chunks (
 digest TEXT NOT NULL REFERENCES objects, seq INTEGER NOT NULL, content BLOB NOT NULL, PRIMARY KEY(digest,seq)
) WITHOUT ROWID;
CREATE TABLE files (
 id INTEGER PRIMARY KEY, post INTEGER REFERENCES posts, message INTEGER REFERENCES messages, download INTEGER REFERENCES downloads,
 avatar INTEGER REFERENCES users, name TEXT NOT NULL, bytes INTEGER NOT NULL, digest TEXT REFERENCES objects,
 CHECK ((post IS NOT NULL)+(message IS NOT NULL)+(download IS NOT NULL)+(avatar IS NOT NULL)=1)
);
CREATE TABLE media (
 file INTEGER PRIMARY KEY REFERENCES files, root TEXT NOT NULL, relative_path TEXT NOT NULL,
 expected INTEGER NOT NULL, state TEXT NOT NULL DEFAULT 'pending', sha256 TEXT
);
CREATE INDEX media_root ON media(root,relative_path);
CREATE INDEX post_files ON files(post);
CREATE INDEX message_files ON files(message);
CREATE INDEX download_files ON files(download);
CREATE INDEX avatar_files ON files(avatar);
CREATE TABLE board_follows (board INTEGER REFERENCES boards, user INTEGER REFERENCES users, PRIMARY KEY(board,user));
CREATE TABLE source_acl (board INTEGER PRIMARY KEY REFERENCES boards, visible TEXT, readable TEXT, topics TEXT, replies TEXT, restricted INTEGER NOT NULL DEFAULT 1);
CREATE TABLE reactions (
 post INTEGER REFERENCES posts, user INTEGER REFERENCES users, label TEXT NOT NULL, PRIMARY KEY(post,user)
);
CREATE TABLE follows (
 topic INTEGER REFERENCES topics, user INTEGER REFERENCES users, PRIMARY KEY(topic,user)
);
CREATE TABLE bookmarks (
 topic INTEGER REFERENCES topics, user INTEGER REFERENCES users, PRIMARY KEY(topic,user)
);
CREATE TABLE reads (
 topic INTEGER REFERENCES topics, user INTEGER REFERENCES users, last_post INTEGER NOT NULL, PRIMARY KEY(topic,user)
);
CREATE TABLE alerts (
 id INTEGER PRIMARY KEY, user INTEGER REFERENCES users, post INTEGER REFERENCES posts, seen INTEGER DEFAULT 0
);
CREATE INDEX inbox ON alerts(user,seen);
CREATE TABLE flags (
 post INTEGER REFERENCES posts, user INTEGER REFERENCES users, reason TEXT NOT NULL, closed INTEGER DEFAULT 0,
 PRIMARY KEY(post,user)
);
CREATE INDEX last_seen ON users(listed,blocked,name);
CREATE TABLE threads (id INTEGER PRIMARY KEY, title TEXT NOT NULL, updated INTEGER NOT NULL);
CREATE TABLE participants (
 thread INTEGER REFERENCES threads, user INTEGER REFERENCES users, seen INTEGER DEFAULT 0, PRIMARY KEY(thread,user)
);
CREATE TABLE messages (
 id INTEGER PRIMARY KEY, thread INTEGER REFERENCES threads, author INTEGER REFERENCES users, body TEXT NOT NULL, created INTEGER NOT NULL
);
CREATE INDEX dm_order ON messages(thread,created,id);
CREATE TABLE limits (bucket TEXT PRIMARY KEY, hits INTEGER NOT NULL, expires INTEGER NOT NULL);
CREATE TABLE history (
 dataset TEXT NOT NULL, item TEXT NOT NULL, metadata TEXT NOT NULL, PRIMARY KEY(dataset,item)
);
CREATE TABLE legacy (
 kind TEXT NOT NULL, source_id TEXT NOT NULL, local_id INTEGER, original TEXT NOT NULL, PRIMARY KEY(kind,source_id)
);
CREATE INDEX mapped ON legacy(kind,local_id);
CREATE TABLE imports (source TEXT PRIMARY KEY, version INTEGER NOT NULL, digest TEXT NOT NULL, completed INTEGER NOT NULL);
CREATE TABLE audit (id INTEGER PRIMARY KEY, actor INTEGER REFERENCES users, event TEXT NOT NULL, created INTEGER NOT NULL);
