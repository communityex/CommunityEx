<?php
declare(strict_types=1);

/**
 * Optional SQLite-only substring index. Only lowercase trigrams and row IDs
 * go into the index. All board, visibility and topic checks remain in SQL.
 */
final class SearchIndex {
    private const TABLE='cx_post_terms';
    private static function database(): PDO {
        global $db;
        ensure(PHP_SAPI==='cli' && !isServerDb($db),'This index is for SQLite installations.');
        return $db;
    }
    public static function available(PDO $db): bool {
        if (isServerDb($db))return false;
        return (int)$db->query("SELECT count(*) FROM sqlite_master WHERE
            (type='table' AND name='cx_post_terms') OR
            (type='trigger' AND tbl_name='posts' AND name IN ('cx_terms_insert','cx_terms_change','cx_terms_delete'))")->fetchColumn()===4;
    }
    public static function rebuild(bool $enable): void {
        $db=self::database();
        // Fail the whole transaction on unsupported SQLite builds. Never
        // relax trusted_schema, including when FTS triggers are unavailable.
        if ($enable) ensure(version_compare((string)$db->query('SELECT sqlite_version()')->fetchColumn(),'3.43.0','>=') &&
            $db->query("SELECT sqlite_compileoption_used('ENABLE_FTS5')")->fetchColumn(),'SQLite FTS5 3.43+ required.');
        atomic(function() use($db,$enable){
            $db->exec('DROP TRIGGER IF EXISTS cx_terms_insert;
                DROP TRIGGER IF EXISTS cx_terms_change;
                DROP TRIGGER IF EXISTS cx_terms_delete;
                DROP TABLE IF EXISTS cx_post_terms');
            if (!$enable)return;
            $db->exec("CREATE VIRTUAL TABLE cx_post_terms USING fts5(body,content='',contentless_delete=1,tokenize='trigram case_sensitive 1')");
            $insert="INSERT OR REPLACE INTO cx_post_terms(rowid,body) SELECT new.id,lower(new.body) WHERE new.hidden=0;";
            $db->exec("CREATE TRIGGER cx_terms_insert AFTER INSERT ON posts BEGIN $insert END;
                CREATE TRIGGER cx_terms_change AFTER UPDATE OF id,body,hidden ON posts BEGIN
                    DELETE FROM cx_post_terms WHERE rowid=old.id; $insert END;
                CREATE TRIGGER cx_terms_delete AFTER DELETE ON posts BEGIN
                    DELETE FROM cx_post_terms WHERE rowid=old.id; END;");
            // Make SQLite compile all three maintenance paths before committing.
            $db->exec('UPDATE posts SET body=body WHERE 0; DELETE FROM posts WHERE 0; INSERT INTO posts(id) SELECT 1 WHERE 0');
            $db->exec('INSERT INTO cx_post_terms(rowid,body) SELECT id,lower(body) FROM posts WHERE hidden=0');
            $db->exec("INSERT INTO cx_post_terms(cx_post_terms) VALUES('integrity-check')");
            ensure((int)value('SELECT count(*) FROM cx_post_terms')===(int)value('SELECT count(*) FROM posts WHERE hidden=0'),'Index count mismatch.');
        });
    }
    public static function phrase(string $q): ?string {
        global $db;
        // FTS5 trigrams count Unicode code points, not UTF-8 bytes. Its
        // tokenizer merges U+FFFD through U+FFFF, so use literal SQL for those.
        if (!preg_match('/\A[^\p{Cc}\x{FFFD}-\x{FFFF}]{3,150}\z/u',$q) || !self::available($db))return null;
        // Fold non-ASCII input with the same database function used by the
        // index triggers. SQLite installations can override lower().
        $folded=mb_check_encoding($q,'ASCII')?strtolower($q):(string)value('SELECT lower(?)',[$q]);
        if (mb_strlen($folded,'UTF-8')<3)return null;
        // FTS syntax is never accepted from the search field.
        return '"'.str_replace('"','""',$folded).'"';
    }
}
