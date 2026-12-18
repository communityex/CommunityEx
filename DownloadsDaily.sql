-- Keep daily totals independent of member identities and request details.
CREATE TABLE download_daily (
    download INTEGER NOT NULL REFERENCES downloads(id) ON DELETE CASCADE,
    day INTEGER NOT NULL CHECK(day >= 0),
    hits INTEGER NOT NULL CHECK(typeof(hits)='integer' AND hits > 0),
    PRIMARY KEY (download, day)
) WITHOUT ROWID;
CREATE INDEX downloads_by_day ON download_daily(day, download);
