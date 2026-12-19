-- One subscription and two high-water marks per consenting member.
-- No recipient address, message content or clear verification code is queued.
CREATE TABLE notification_mail (
    user INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    topics INTEGER NOT NULL CHECK(topics IN (0,1)),
    boards INTEGER NOT NULL CHECK(boards IN (0,1)),
    downloads INTEGER NOT NULL CHECK(downloads IN (0,1)),
    staff INTEGER NOT NULL CHECK(staff IN (0,1)),
    state TEXT NOT NULL CHECK(state IN ('pending','sent','active')),
    digest TEXT,
    attempts INTEGER NOT NULL DEFAULT 0,
    expires INTEGER NOT NULL DEFAULT 0,
    due INTEGER NOT NULL,
    post_cursor INTEGER NOT NULL DEFAULT 0,
    download_cursor INTEGER NOT NULL DEFAULT 0,
    counts TEXT NOT NULL DEFAULT '{}'
);
CREATE INDEX notification_due ON notification_mail(state,due);
CREATE TRIGGER notification_forget AFTER UPDATE OF email,blocked,role,version ON users
WHEN NEW.email COLLATE BINARY IS NOT OLD.email OR NEW.blocked<>OLD.blocked
    OR NEW.role<>OLD.role OR NEW.version<>OLD.version
BEGIN
    DELETE FROM notification_mail WHERE user=OLD.id;
END;

-- SQLite's sequence makes simultaneous edits distinguishable. Replacing
-- the cursor keeps at most one row per download, regardless of follow count.
CREATE TABLE notification_edits (
    seq INTEGER PRIMARY KEY AUTOINCREMENT,
    download INTEGER NOT NULL UNIQUE REFERENCES downloads(id) ON DELETE CASCADE
);
CREATE TRIGGER notification_new_edit AFTER INSERT ON download_changes BEGIN
    DELETE FROM notification_edits WHERE download=NEW.download;
    INSERT INTO notification_edits(download) VALUES(NEW.download);
END;
CREATE TRIGGER notification_next_edit AFTER UPDATE OF revision ON download_changes
WHEN NEW.revision>OLD.revision BEGIN
    DELETE FROM notification_edits WHERE download=NEW.download;
    INSERT INTO notification_edits(download) VALUES(NEW.download);
END;
