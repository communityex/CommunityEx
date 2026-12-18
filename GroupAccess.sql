-- Group gates narrow the category's normal access at every level.
CREATE TABLE collection_groups (
    collection INTEGER NOT NULL REFERENCES collections(id) ON DELETE CASCADE,
    team INTEGER NOT NULL REFERENCES teams(id),
    PRIMARY KEY(collection,team)
) WITHOUT ROWID;
