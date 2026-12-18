-- Historical warnings and reports can only be reviewed by administrators.
-- A separate table and composite foreign key restrict member notices to
-- explicitly created native cases for that same account.
CREATE TABLE IF NOT EXISTS moderation_cases (
    id INTEGER PRIMARY KEY,
    origin TEXT NOT NULL CHECK(origin IN ('native','warning','report')),
    source_id INTEGER,
    member INTEGER REFERENCES users,
    source_member INTEGER,
    subject TEXT NOT NULL CHECK(length(subject) BETWEEN 1 AND 160),
    material TEXT NOT NULL DEFAULT '',
    state TEXT NOT NULL DEFAULT 'open' CHECK(state IN ('open','closed')),
    created INTEGER NOT NULL, updated INTEGER NOT NULL,
    revision INTEGER NOT NULL DEFAULT 1,
    CHECK((origin='native')=(source_id IS NULL)),
    CHECK(origin<>'native' OR member IS NOT NULL),
    UNIQUE(origin,source_id), UNIQUE(id,origin,member)
);
CREATE INDEX IF NOT EXISTS moderation_case_queue ON moderation_cases(state,updated DESC,id DESC);
CREATE INDEX IF NOT EXISTS moderation_case_member ON moderation_cases(member,updated DESC,id DESC);
CREATE TABLE IF NOT EXISTS moderation_reports (
    source_id INTEGER PRIMARY KEY, parent INTEGER NOT NULL REFERENCES moderation_cases,
    reporter_source INTEGER, reported INTEGER NOT NULL,
    category TEXT NOT NULL DEFAULT '', body TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS moderation_report_case ON moderation_reports(parent,reported,source_id);
CREATE TABLE IF NOT EXISTS moderation_history (
    id INTEGER PRIMARY KEY, parent INTEGER NOT NULL REFERENCES moderation_cases,
    actor INTEGER REFERENCES users,
    event TEXT NOT NULL CHECK(event IN ('opened','note','closed','reopened','issued','withdrawn','acknowledged')),
    note TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS moderation_history_case ON moderation_history(parent,id);
CREATE TABLE IF NOT EXISTS moderation_notices (
    id INTEGER PRIMARY KEY,
    parent INTEGER NOT NULL UNIQUE,
    origin TEXT NOT NULL DEFAULT 'native' CHECK(origin='native'),
    recipient INTEGER NOT NULL,
    title TEXT NOT NULL CHECK(length(title) BETWEEN 1 AND 160),
    body TEXT NOT NULL CHECK(length(body) BETWEEN 1 AND 5000),
    issued INTEGER NOT NULL, acknowledged INTEGER, withdrawn INTEGER,
    FOREIGN KEY(parent,origin,recipient) REFERENCES moderation_cases(id,origin,member)
);
CREATE INDEX IF NOT EXISTS moderation_notice_recipient ON moderation_notices(recipient,withdrawn,issued DESC,id DESC);
