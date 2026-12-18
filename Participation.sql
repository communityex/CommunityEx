CREATE TABLE IF NOT EXISTS topic_polls (
 topic INTEGER PRIMARY KEY REFERENCES topics ON DELETE CASCADE,
 questions TEXT NOT NULL, imported INTEGER NOT NULL DEFAULT 0 CHECK(imported IN(0,1)),
 state TEXT NOT NULL CHECK(state IN('pending','open','closed','hidden')),
 revision INTEGER NOT NULL DEFAULT 1,
 CHECK(imported=0 OR state<>'open')
);
CREATE INDEX IF NOT EXISTS poll_review ON topic_polls(state,topic);
-- A member can submit one ballot. Only aggregate totals are displayed.
CREATE TABLE IF NOT EXISTS poll_ballots (
 topic INTEGER NOT NULL REFERENCES topic_polls ON DELETE CASCADE,
 user INTEGER NOT NULL REFERENCES users, PRIMARY KEY(topic,user)
);
CREATE TABLE IF NOT EXISTS poll_counts (
 topic INTEGER NOT NULL REFERENCES topic_polls ON DELETE CASCADE,
 choice INTEGER NOT NULL, votes INTEGER NOT NULL DEFAULT 0,
 PRIMARY KEY(topic,choice)
);
CREATE TABLE IF NOT EXISTS event_registration (
 event INTEGER PRIMARY KEY REFERENCES events ON DELETE CASCADE,
 capacity INTEGER NOT NULL DEFAULT 0 CHECK(capacity>=0),
 enabled INTEGER NOT NULL DEFAULT 0 CHECK(enabled IN(0,1))
);
CREATE TABLE IF NOT EXISTS event_responses (
 event INTEGER NOT NULL REFERENCES event_registration ON DELETE CASCADE,
 occurrence INTEGER NOT NULL, member INTEGER NOT NULL REFERENCES users,
 response TEXT NOT NULL CHECK(response IN('going','interested')),
 updated INTEGER NOT NULL, PRIMARY KEY(event,occurrence,member)
);
CREATE INDEX IF NOT EXISTS event_attendance ON event_responses(event,occurrence,response);
