<?php
declare(strict_types=1);

// The native adapter calls this before identifier quoting, and only for
// application queries. Importers' SQLite scratch databases remain independent.
final class MysqlWrites {
    public const DUPLICATE_MARKER=' /* cx-ignore-duplicate */';

    // ON DUPLICATE KEY cannot select a conflict target. Restrict it to the
    // keys used by the forum. Profile updates must never insert an avatar ID,
    // since that table also has a unique key for the current avatar.
    private const KEYS=[
        'shop_cart'=>'member,product', 'course_progress'=>'learner,lesson,version',
        'download_changes'=>'download', 'download_daily'=>'download,day',
        'limits'=>'bucket', 'poll_counts'=>'topic,choice', 'event_registration'=>'event',
        'reads'=>'topic,user', 'post_image_moderation'=>'file', 'profile_identity'=>'member',
        'member_upload_usage'=>'member'
    ];

    public static function translate(string $sql,bool $mariaDb=false): string {
        if (!preg_match('/^\s*INSERT\s+(?:OR\s+(IGNORE|REPLACE)\s+)?INTO\s+([a-z_]+)\b/i',$sql,$match)) return $sql;
        $modifier=strtoupper($match[1]);
        $table=strtolower($match[2]);
        if ($modifier!=='') $sql=preg_replace('/^\s*INSERT\s+OR\s+\w+\s+INTO\s+/i','INSERT INTO ',$sql,1);
        if ($modifier==='IGNORE' || preg_match('/\s+ON CONFLICT(?:\([a-z_, ]+\))? DO NOTHING\s*$/iD',$sql,$suffix)) {
            if (isset($suffix)) $sql=substr($sql,0,-strlen($suffix[0]));
            // Catch a duplicate only on a single-row statement. A multi-row
            // INSERT would roll back the other rows along with the duplicate.
            $single=preg_match('/^INSERT INTO [a-z_]+\([a-z_, ]+\)\s+VALUES\([\s?,0-9]+\)\s*$/iD',$sql);
            $oneAccount=$table==='import_credentials' && preg_match(
                '/^INSERT INTO import_credentials\([a-z_, ]+\)\s+SELECT id,version,\?,\? FROM users u WHERE id=\? AND /i',$sql)
                && !preg_match('/\b(?:OR|UNION|JOIN|INTERSECT|EXCEPT)\b/i',$sql);
            if (!$single && !$oneAccount) throw new LogicException('Use single-row duplicate handling.');
            return $sql.self::DUPLICATE_MARKER;
        }
        if ($modifier==='REPLACE') {
            // Update in place. REPLACE would delete a referenced row first.
            $update=match ($table) {
                'settings','theme_fields'=>'value=excluded.value',
                'flags'=>'reason=excluded.reason,closed=0',
                'reactions'=>'label=excluded.label',
                'media_sizes'=>'actual=excluded.actual',
                'limits'=>'hits=excluded.hits,expires=excluded.expires',
                default=>throw new LogicException('Unrecognized replacement table.')
            };
        } elseif (preg_match('/\s+ON CONFLICT\(([a-z_, ]+)\)\s+DO UPDATE SET\s+(.+)$/isD',$sql,$parts)) {
            $sql=substr($sql,0,-strlen($parts[0]));
            $update=$parts[2];
            if ((self::KEYS[$table]??null)!==strtolower(str_replace(' ','',$parts[1]))
                || ($table==='profile_identity' && preg_match('/\bavatar_file\b/i',$sql))
                || preg_match('/\b(?:WHERE|RETURNING)\b/i',$update)) {
                throw new LogicException('Unsupported upsert. Check the target and update conditions.');
            }
            if ($table==='limits' && preg_match('/\bSELECT\b/i',$sql)) {
                // Isolate the aggregate in a derived table to avoid selecting
                // from the INSERT target in a nested WHERE on MySQL.
                if ($update!=='expires=excluded.expires' ||
                    !preg_match("~^INSERT INTO limits\(bucket,hits,expires\)\s+SELECT \?,1,\? WHERE \(SELECT COUNT\(\*\) FROM limits WHERE bucket GLOB 'online:\*'\)<([0-9]+)$~D",$sql,$limit)) {
                    throw new LogicException('Unsupported guest marker condition.');
                }
                return "INSERT INTO limits(bucket,hits,expires)
                    SELECT cx_guest.bucket_id,1,cx_guest.deadline FROM
                    (SELECT ? AS bucket_id,? AS deadline,COUNT(*) AS active_count
                     FROM limits WHERE bucket GLOB 'online:*') AS cx_guest
                    WHERE cx_guest.active_count<{$limit[1]}
                    ON DUPLICATE KEY UPDATE expires=cx_guest.deadline";
            }
            if ($table==='reads') $update=str_ireplace('max(','GREATEST(',$update);
        } else {
            return $sql;
        }
        // MySQL uses the new-row alias. MariaDB uses VALUES(column).
        if (str_contains($update,'excluded.')) {
            if (!$mariaDb) {
                $sql.=' AS cx_new';
                // A read of a column present in both rows would be ambiguous.
                // Qualify old values, leaving assignment targets unchanged.
                $update=preg_replace('/(?<!\.)\b(revision|attempts|version_edit|details_edit|package_edit|last_post)\b(?!\s*=)/i',
                    $table.'.$1',$update);
            }
            $update=preg_replace('/\bexcluded\.([a-z_]+)\b/i',$mariaDb?'VALUES($1)':'cx_new.$1',$update);
        }
        return $sql.' ON DUPLICATE KEY UPDATE '.$update;
    }

    // MySQL lacks INSERT ... RETURNING. Hold the row lock through the read,
    // reusing the caller's write transaction for rollback of daily allowances.
    public static function countLimit(string $bucket,int $now,int $expires,bool $daily=false): array {
        global $db;
        $increment=static function() use($bucket,$now,$expires,$daily): array {
            $deadline=$daily?'?':'CASE WHEN expires<=? THEN ? ELSE expires END';
            $args=$daily?[$bucket,$expires,$now,$expires]:[$bucket,$expires,$now,$now,$expires];
            query("INSERT INTO limits(bucket,hits,expires) VALUES(?,1,?)
                ON DUPLICATE KEY UPDATE hits=CASE WHEN expires<=? THEN 1 ELSE hits+1 END,
                expires=$deadline",$args);
            return one('SELECT hits,expires FROM limits WHERE bucket=? FOR UPDATE',[$bucket]);
        };
        return $db->inTransaction()?$increment():atomic($increment);
    }
}

// INSERT IGNORE can discard foreign key failures and truncate invalid values.
// Only suppress a duplicate-key error for a deliberately marked statement.
final class MysqlWriteStatement extends PDOStatement {
    private bool $duplicate=false;
    protected function __construct() {}

    public function execute(?array $params=null): bool {
        $this->duplicate=false;
        try {
            return parent::execute($params);
        } catch (PDOException $error) {
            if (($error->errorInfo[1]??null)!==1062 || !str_ends_with($this->queryString,MysqlWrites::DUPLICATE_MARKER)) throw $error;
            $this->duplicate=true;
            return true;
        }
    }

    public function rowCount(): int {
        return $this->duplicate?0:parent::rowCount();
    }
}
