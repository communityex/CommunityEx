-- A timer is attached only to an explicit, administrator-issued temporary ban.
-- Existing and imported blocks remain permanent and have no timer.
CREATE TABLE timed_bans (
    user INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE CHECK(user>1),
    issued INTEGER NOT NULL CHECK(issued>0),
    expires INTEGER NOT NULL CHECK(expires>issued AND expires-issued<=31536000)
);
CREATE INDEX timed_ban_due ON timed_bans(expires);

-- An explicit write to the block flag supersedes any timer, even a write of 1
-- to an already blocked account. A new temporary ban inserts its timer last.
CREATE TRIGGER cancel_ban_on_access_change AFTER UPDATE OF blocked ON users
BEGIN
    DELETE FROM timed_bans WHERE user=NEW.id;
END;
CREATE TRIGGER cancel_ban_on_promotion AFTER UPDATE OF role ON users
WHEN NEW.role='admin'
BEGIN
    DELETE FROM timed_bans WHERE user=NEW.id;
END;
