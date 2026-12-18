-- Keep only a private reading position per member. Editing a listing updates
-- a single revision record, even when many people follow that listing.
CREATE TABLE download_changes (
    download INTEGER PRIMARY KEY REFERENCES downloads(id) ON DELETE CASCADE,
    revision INTEGER NOT NULL CHECK(revision>=1),
    version_edit INTEGER NOT NULL CHECK(version_edit>=0),
    details_edit INTEGER NOT NULL CHECK(details_edit>=0),
    package_edit INTEGER NOT NULL CHECK(package_edit>=0),
    changed INTEGER NOT NULL
);
CREATE TABLE download_follows (
    user INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    download INTEGER NOT NULL REFERENCES downloads(id) ON DELETE CASCADE,
    seen INTEGER NOT NULL CHECK(seen>=0),
    followed INTEGER NOT NULL,
    PRIMARY KEY(user,download)
) WITHOUT ROWID;
CREATE INDEX download_follow_listing ON download_follows(download);
