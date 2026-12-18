-- Deliberately separate from forum permissions, profiles and search indexes.
CREATE TABLE clubs (
 id INTEGER PRIMARY KEY, name TEXT NOT NULL, description TEXT NOT NULL DEFAULT '',
 mode TEXT NOT NULL DEFAULT 'private' CHECK(mode IN ('private','approval','open')),
 archived INTEGER NOT NULL DEFAULT 1 CHECK(archived IN (0,1)),
 created INTEGER NOT NULL, updated INTEGER NOT NULL, revision INTEGER NOT NULL DEFAULT 1,
 source_id INTEGER UNIQUE, source_type TEXT, source_owner INTEGER REFERENCES users
);
CREATE INDEX clubs_listing ON clubs(archived,mode,name COLLATE NOCASE,id);
CREATE TABLE club_members (
 club INTEGER NOT NULL REFERENCES clubs, user INTEGER NOT NULL REFERENCES users,
 state TEXT NOT NULL CHECK(state IN ('pending','active','left','blocked','review','inactive')),
 joined INTEGER NOT NULL, revision INTEGER NOT NULL DEFAULT 1, source_role TEXT,
 PRIMARY KEY(club,user)
);
CREATE INDEX club_members_review ON club_members(club,state,joined,user);
CREATE INDEX club_members_by_user ON club_members(user,state,club);
-- A link records an association only. Never grant access to its target.
CREATE TABLE club_forums (
 club INTEGER NOT NULL REFERENCES clubs, board INTEGER NOT NULL UNIQUE REFERENCES boards,
 PRIMARY KEY(club,board)
);
CREATE TABLE club_topics (
 id INTEGER PRIMARY KEY, club INTEGER NOT NULL REFERENCES clubs,
 author INTEGER NOT NULL REFERENCES users, title TEXT NOT NULL,
 created INTEGER NOT NULL, updated INTEGER NOT NULL, revision INTEGER NOT NULL DEFAULT 1,
 locked INTEGER NOT NULL DEFAULT 0 CHECK(locked IN (0,1)),
 hidden INTEGER NOT NULL DEFAULT 0 CHECK(hidden IN (0,1))
);
CREATE INDEX club_activity ON club_topics(club,hidden,updated DESC,id DESC);
CREATE TABLE club_posts (
 id INTEGER PRIMARY KEY, topic INTEGER NOT NULL REFERENCES club_topics,
 author INTEGER NOT NULL REFERENCES users, body TEXT NOT NULL, created INTEGER NOT NULL,
 revision INTEGER NOT NULL DEFAULT 1, hidden INTEGER NOT NULL DEFAULT 0 CHECK(hidden IN (0,1))
);
CREATE INDEX club_thread ON club_posts(topic,hidden,created,id);
CREATE INDEX club_author ON club_posts(author,created DESC);
