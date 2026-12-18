-- Original uploads are discarded after decoding. Only metadata-free raster
-- renditions are saved, and neither rendition is served as a static file.
CREATE TABLE IF NOT EXISTS gallery_albums (
    id INTEGER PRIMARY KEY,
    title TEXT NOT NULL CHECK(length(title) BETWEEN 1 AND 120),
    description TEXT NOT NULL DEFAULT '' CHECK(length(description)<=2000),
    access TEXT NOT NULL DEFAULT 'admin' CHECK(access IN ('public','members','admin')),
    archived INTEGER NOT NULL DEFAULT 0 CHECK(archived IN (0,1)),
    allow_members INTEGER NOT NULL DEFAULT 0 CHECK(allow_members IN (0,1)),
    created INTEGER NOT NULL, updated INTEGER NOT NULL,
    revision INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX IF NOT EXISTS gallery_album_order ON gallery_albums(archived,updated DESC,id DESC);

CREATE TABLE IF NOT EXISTS gallery_images (
    id INTEGER PRIMARY KEY,
    album INTEGER NOT NULL REFERENCES gallery_albums,
    author INTEGER REFERENCES users,
    caption TEXT NOT NULL DEFAULT '' CHECK(length(caption)<=1000),
    state TEXT NOT NULL DEFAULT 'pending' CHECK(state IN ('published','pending','hidden','rejected')),
    created INTEGER NOT NULL, updated INTEGER NOT NULL,
    revision INTEGER NOT NULL DEFAULT 1,
    width INTEGER NOT NULL CHECK(width BETWEEN 1 AND 1920),
    height INTEGER NOT NULL CHECK(height BETWEEN 1 AND 1920),
    mime TEXT NOT NULL CHECK(mime IN ('image/jpeg','image/png')),
    bytes INTEGER NOT NULL CHECK(bytes>0),
    photo BLOB NOT NULL CHECK(typeof(photo)='blob' AND length(photo)=bytes),
    thumb BLOB NOT NULL CHECK(typeof(thumb)='blob' AND length(thumb)>0)
);
CREATE INDEX IF NOT EXISTS gallery_album_images ON gallery_images(album,state,created DESC,id DESC);
CREATE INDEX IF NOT EXISTS gallery_recent_images ON gallery_images(state,created DESC,id DESC);
CREATE INDEX IF NOT EXISTS gallery_author_images ON gallery_images(author,created DESC,id DESC);
PRAGMA user_version=9;
