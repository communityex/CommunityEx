-- Preserve the configured site. New variants stay private until explicitly offered.
CREATE TABLE IF NOT EXISTS themes (
    id INTEGER PRIMARY KEY, name TEXT NOT NULL COLLATE NOCASE UNIQUE,
    enabled INTEGER NOT NULL DEFAULT 0 CHECK(enabled IN (0,1)),
    revision INTEGER NOT NULL DEFAULT 1, palette TEXT NOT NULL DEFAULT '{}'
);
CREATE TABLE IF NOT EXISTS theme_fields (
    theme INTEGER REFERENCES themes ON DELETE CASCADE, name TEXT NOT NULL,
    value TEXT NOT NULL, PRIMARY KEY(theme,name)
);
CREATE TABLE IF NOT EXISTS theme_choices (
    user INTEGER PRIMARY KEY REFERENCES users ON DELETE CASCADE,
    theme INTEGER NOT NULL REFERENCES themes ON DELETE CASCADE
);
INSERT OR IGNORE INTO themes(id,name,enabled) VALUES (1,'Original',1),(2,'Classic',1),(3,'Midnight',1);
INSERT OR IGNORE INTO theme_fields(theme,name,value)
    SELECT 1,name,value FROM settings WHERE name IN ('layout','eyebrow','strapline','support','support_url',
        'annual_url','product','product_url','second','second_url','art_logo','art_logo_key','art_banner','art_banner_key');
INSERT OR IGNORE INTO theme_fields(theme,name,value) VALUES (1,'layout','classic'),(2,'layout','classic'),(3,'layout','midnight');
INSERT OR IGNORE INTO settings(name,value) VALUES ('default_theme','1');
PRAGMA user_version=6;
