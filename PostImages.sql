-- Keep the original attachment association intact and revision each decision.
CREATE TABLE post_image_moderation (
    file INTEGER PRIMARY KEY REFERENCES files(id) ON DELETE CASCADE,
    hidden INTEGER NOT NULL CHECK(hidden IN (0,1)),
    revision INTEGER NOT NULL CHECK(revision>0),
    updated INTEGER NOT NULL
);
