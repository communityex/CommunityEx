<?php
declare(strict_types=1);

/**
 * Optional SQLite-only substring index. Only lowercase trigrams and row IDs
 * go into the index. All board, visibility and topic checks remain in SQL.
 */
final class SearchIndex {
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
        atomic(static fn()=>self::replace($db,$enable));
    }
    public static function supported(PDO $db): bool {
        return !isServerDb($db) && version_compare((string)$db->query('SELECT sqlite_version()')->fetchColumn(),'3.43.0','>=') &&
            (bool)$db->query("SELECT sqlite_compileoption_used('ENABLE_FTS5')")->fetchColumn();
    }
    /** The applied boundary belongs to the physical index. It must survive
     * disabling, removing or changing the add-on while searches are running. */
    private static function boundary(): int {
        return (int)setting('cx_terms_since','0');
    }
    public static function status(): string {
        global $db;
        if (!self::supported($db)) return 'The optional search index requires SQLite 3.43 or later with FTS5.';
        if (!self::available($db)) return 'Standard search active.';
        $start=self::boundary();
        if (!$start) return 'Full post index active.';
        $days=(int)setting('cx_terms_days');
        return 'Posts indexed since '.gmdate('Y-m-d H:i',$start).' UTC ('.$days.' days at last refresh). Older posts remain searchable.';
    }
    /** An explicit CLI refresh builds the requested window. The scheduler can
     * only advance an existing one, never enable FTS or apply a changed size. */
    public static function refresh(bool $scheduled=false): void {
        $db=self::database();
        require_once __DIR__.'/Addons.php';
        $apply=static function() use ($db,$scheduled): void {
            $package=AddonCatalog::active(true,true)['search-window']??null;
            ensure($package!==null,'Enable the Search window add-on before applying a window.');
            $days=(int)$package['state']['options']['days'];
            ensure($days>=1 && $days<=3650,'Choose a search window between 1 and 3650 days.');
            $start=time()-86400*$days;
            if (!$scheduled) {
                self::replace($db,true,$start,$days);
                return;
            }
            $old=self::boundary();
            if (!$old || $start<=$old || $days!==(int)setting('cx_terms_days') || !self::available($db)) return;
            // Walk only indexed row IDs. This removes terms, never source posts.
            query('DELETE FROM cx_post_terms WHERE rowid IN (
                SELECT f.rowid FROM cx_post_terms f CROSS JOIN posts p ON p.id=f.rowid WHERE p.created<?)',[$start]);
            configure('cx_terms_since',(string)$start);
        };
        if (!$scheduled) {atomic($apply);return;}
        ensure($db->inTransaction(),'Scheduled refresh requires the add-on task transaction.');
        $apply();
    }
    private static function replace(PDO $db,bool $enable,int $start=0,int $days=0): void {
        // Fail the whole transaction on unsupported SQLite builds. Never
        // relax trusted_schema, including when FTS triggers are unavailable.
        if ($enable) ensure(self::supported($db),'SQLite FTS5 3.43+ required.');
        $db->exec("DROP TRIGGER IF EXISTS cx_terms_insert;
            DROP TRIGGER IF EXISTS cx_terms_change;
            DROP TRIGGER IF EXISTS cx_terms_delete;
            DROP TABLE IF EXISTS cx_post_terms;
            DELETE FROM settings WHERE name IN ('cx_terms_since','cx_terms_days')");
        if (!$enable)return;
        $limit=$dates=$update='';
        if ($start>0) {
            configure('cx_terms_since',(string)$start);
            configure('cx_terms_days',(string)$days);
            $limit=" AND new.created>=(SELECT CAST(value AS INTEGER) FROM settings WHERE name='cx_terms_since')";
            $dates=' AND created>='.$start;
            $update=',created';
        }
        $db->exec("CREATE VIRTUAL TABLE cx_post_terms USING fts5(body,content='',contentless_delete=1,tokenize='trigram case_sensitive 1')");
        $insert="INSERT OR REPLACE INTO cx_post_terms(rowid,body) SELECT new.id,lower(new.body) WHERE new.hidden=0$limit;";
        $db->exec("CREATE TRIGGER cx_terms_insert AFTER INSERT ON posts BEGIN $insert END;
            CREATE TRIGGER cx_terms_change AFTER UPDATE OF id,body,hidden$update ON posts BEGIN
                DELETE FROM cx_post_terms WHERE rowid=old.id; $insert END;
            CREATE TRIGGER cx_terms_delete AFTER DELETE ON posts BEGIN
                DELETE FROM cx_post_terms WHERE rowid=old.id; END;");
        // Make SQLite compile all three maintenance paths before committing.
        $db->exec('UPDATE posts SET body=body WHERE 0; DELETE FROM posts WHERE 0; INSERT INTO posts(id) SELECT 1 WHERE 0');
        $db->exec('INSERT INTO cx_post_terms(rowid,body) SELECT id,lower(body) FROM posts WHERE hidden=0'.$dates);
        $db->exec("INSERT INTO cx_post_terms(cx_post_terms) VALUES('integrity-check')");
        ensure((int)value('SELECT count(*) FROM cx_post_terms')===(int)value('SELECT count(*) FROM posts WHERE hidden=0'.$dates),'Index count mismatch.');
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
