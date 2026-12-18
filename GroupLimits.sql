-- NULL inherits the existing site policy. A group can only make it stricter.
CREATE TABLE group_limits (
    team INTEGER PRIMARY KEY REFERENCES teams(id) ON DELETE CASCADE,
    upload_mib INTEGER CHECK(upload_mib BETWEEN 0 AND 1000000),
    downloads INTEGER CHECK(downloads BETWEEN 0 AND 10000),
    topics INTEGER CHECK(topics BETWEEN 0 AND 10000),
    posts INTEGER CHECK(posts BETWEEN 0 AND 10000),
    conversations INTEGER CHECK(conversations BETWEEN 0 AND 10000),
    messages INTEGER CHECK(messages BETWEEN 0 AND 10000),
    reports INTEGER CHECK(reports BETWEEN 0 AND 10000),
    revision INTEGER NOT NULL DEFAULT 1 CHECK(revision>0)
);

-- Only members with an active download allowance need distinct-listing
-- accounting. The key contains no client address or file path.
CREATE TABLE group_download_usage (
    day INTEGER NOT NULL CHECK(day>=0),
    member INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    listing INTEGER NOT NULL REFERENCES downloads(id) ON DELETE CASCADE,
    PRIMARY KEY(day,member,listing)
) WITHOUT ROWID;
