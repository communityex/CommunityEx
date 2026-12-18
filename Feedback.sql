CREATE TABLE feedback (
 id INTEGER PRIMARY KEY,
 download INTEGER REFERENCES downloads, event INTEGER REFERENCES events,
 kind TEXT NOT NULL CHECK(kind IN ('comment','review')),
 author INTEGER REFERENCES users, anonymous INTEGER NOT NULL DEFAULT 0 CHECK(anonymous IN (0,1)),
 created INTEGER NOT NULL, body TEXT NOT NULL,
 rating INTEGER CHECK(rating BETWEEN 1 AND 5), response TEXT NOT NULL DEFAULT '', version TEXT NOT NULL DEFAULT '',
 state TEXT NOT NULL DEFAULT 'pending' CHECK(state IN ('pending','published','hidden','rejected')),
 revision INTEGER NOT NULL DEFAULT 1,
 source_dataset TEXT, source_id INTEGER, source_state INTEGER, source_note TEXT NOT NULL DEFAULT '',
 CHECK((download IS NOT NULL)+(event IS NOT NULL)=1),
 CHECK(kind='review' OR (rating IS NULL AND response='' AND version='')),
 CHECK(kind='comment' OR download IS NOT NULL),
 CHECK((source_dataset IS NULL)=(source_id IS NULL)),
 UNIQUE(source_dataset,source_id)
);
CREATE INDEX feedback_download ON feedback(download,state,created DESC,id DESC);
CREATE INDEX feedback_event ON feedback(event,state,created DESC,id DESC);
CREATE INDEX feedback_moderation ON feedback(state,created DESC,id DESC);
CREATE INDEX feedback_author ON feedback(author,created DESC);
CREATE UNIQUE INDEX feedback_one_native_review ON feedback(download,author)
 WHERE kind='review' AND source_id IS NULL AND state<>'rejected';
