-- Sparse rows preserve the existing visibility of verified imported avatars.
-- An override with no file means initials, even if a later scan finds old photos.
CREATE TABLE profile_identity (
    member INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    avatar_file INTEGER UNIQUE REFERENCES files(id) ON DELETE SET NULL,
    avatar_override INTEGER NOT NULL DEFAULT 0 CHECK(avatar_override IN (0,1)),
    signature TEXT NOT NULL DEFAULT '' CHECK(length(signature)<=300),
    signature_visible INTEGER NOT NULL DEFAULT 0 CHECK(signature_visible IN (0,1)),
    show_signatures INTEGER NOT NULL DEFAULT 1 CHECK(show_signatures IN (0,1)),
    legacy_reviewed INTEGER NOT NULL DEFAULT 0 CHECK(legacy_reviewed IN (0,1)),
    revision INTEGER NOT NULL DEFAULT 0 CHECK(revision>=0),
    CHECK(avatar_file IS NULL OR avatar_override=1)
);
-- Replacement and removal need to check whether another attachment still owns
-- the object. Exclude linked media from this index.
CREATE INDEX profile_object_owners ON files(digest) WHERE digest IS NOT NULL;
