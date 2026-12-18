-- Public scores are calculated from current permissions. No stale totals
-- remain when a board is restricted or a contribution is hidden.
CREATE TABLE IF NOT EXISTS achievement_ranks (
    id INTEGER PRIMARY KEY,
    title TEXT NOT NULL CHECK(length(title) BETWEEN 1 AND 100),
    points INTEGER NOT NULL CHECK(points>=0),
    enabled INTEGER NOT NULL DEFAULT 0 CHECK(enabled IN (0,1)),
    source_id INTEGER UNIQUE,
    revision INTEGER NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX IF NOT EXISTS achievement_rank_score ON achievement_ranks(points) WHERE enabled=1;
CREATE TABLE IF NOT EXISTS achievement_badges (
    id INTEGER PRIMARY KEY,
    title TEXT NOT NULL CHECK(length(title) BETWEEN 1 AND 100),
    description TEXT NOT NULL DEFAULT '' CHECK(length(description)<=500),
    metric TEXT NOT NULL DEFAULT 'manual' CHECK(metric IN ('manual','posts','answers','likes','points')),
    target INTEGER NOT NULL DEFAULT 1 CHECK(target>=1),
    enabled INTEGER NOT NULL DEFAULT 0 CHECK(enabled IN (0,1)),
    source_id INTEGER UNIQUE,
    revision INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE IF NOT EXISTS achievement_awards (
    badge INTEGER NOT NULL REFERENCES achievement_badges,
    recipient INTEGER NOT NULL REFERENCES users,
    issued INTEGER NOT NULL, actor INTEGER NOT NULL REFERENCES users,
    PRIMARY KEY(badge,recipient)
);
CREATE INDEX IF NOT EXISTS achievement_recipient ON achievement_awards(recipient,badge);

-- Imported totals may include nonpublic material. Neither of these tables
-- participates in public ranks, automatic awards, or the leaderboard.
CREATE TABLE IF NOT EXISTS achievement_legacy_points (
    recipient INTEGER PRIMARY KEY REFERENCES users,
    points INTEGER NOT NULL, source_id INTEGER NOT NULL UNIQUE
);
CREATE TABLE IF NOT EXISTS achievement_legacy_awards (
    source_id INTEGER PRIMARY KEY,
    recipient INTEGER NOT NULL REFERENCES users,
    badge INTEGER NOT NULL REFERENCES achievement_badges,
    issued INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS achievement_legacy_recipient ON achievement_legacy_awards(recipient,badge);

INSERT OR IGNORE INTO achievement_ranks(id,title,points,enabled) VALUES
    (1,'Newcomer',0,1),(2,'Contributor',25,1),(3,'Regular',100,1),
    (4,'Veteran',500,1),(5,'Community expert',2000,1);
INSERT OR IGNORE INTO achievement_badges(id,title,description,metric,target,enabled) VALUES
    (1,'First post','Publish a post in a public forum.','posts',1,1),
    (2,'Conversation starter','Contribute 25 public posts.','posts',25,1),
    (3,'Helping hand','Have a public post selected as an answer.','answers',1,1),
    (4,'Appreciated','Receive 10 reactions on public posts.','likes',10,1),
    (5,'Century','Earn 100 public points.','points',100,1);
