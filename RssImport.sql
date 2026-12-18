-- Keep duplicate protection even after moderation removes a topic. The
-- ledger contains opaque identity digests, never a feed URL or source text.
CREATE TABLE IF NOT EXISTS rss_imports (
    board INTEGER NOT NULL REFERENCES boards(id) ON DELETE CASCADE,
    digest TEXT NOT NULL CHECK(length(digest)=64),
    created INTEGER NOT NULL,
    PRIMARY KEY(board,digest)
) WITHOUT ROWID;
