<?php
declare(strict_types=1);

/** PostgreSQL adapter for CommunityEx's own SQL. Source dumps never execute here.
 * All values remain bound to native parameters, including binary attachments. */
final class PgConnection extends PDO {
    private PgInsertedId $inserted;

    public function __construct(#[SensitiveParameter] array $cfg) {
        $endpoint="host={$cfg['host']};port={$cfg['port']};dbname={$cfg['name']}";
        $tls='sslmode=prefer';
        if ($cfg['ca']!=='') {
            // libpq connection-string quoting, distinct from SQL quoting.
            $path=str_replace(["\\","'"],["\\\\","\\'"],$cfg['ca']);
            $tls="sslmode=verify-full;sslrootcert='$path';gssencmode=disable";
        } else {
            ensure(in_array(strtolower($cfg['host']),['127.0.0.1','::1','localhost'],true),'Database TLS required.',503);
        }
        $this->inserted=new PgInsertedId();
        parent::__construct("pgsql:$endpoint;connect_timeout=8;$tls",$cfg['user'],$cfg['password'],[
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_STRINGIFY_FETCHES=>false,
            PDO::ATTR_STATEMENT_CLASS=>[PgStatement::class,[$this->inserted]]
        ]);
        ensure((int)parent::query('SHOW server_version_num')->fetchColumn()>=160000,'PostgreSQL 16 or newer required.',503);
        ensure(parent::query('SHOW server_encoding')->fetchColumn()==='UTF8','Create a UTF8 PostgreSQL database.',503);
        parent::exec('SET search_path TO public');
        parent::exec("SET client_encoding TO 'UTF8'");
        parent::exec('SET standard_conforming_strings TO on');
        parent::exec('SET DateStyle TO ISO');
        parent::exec("SET TIME ZONE 'UTC'");
    }

    public function prepare(string $query,array $options=[]): PDOStatement|false {
        return parent::prepare(self::sql($query),$options);
    }

    public function query(string $query,?int $fetchMode=null,mixed ...$fetchModeArgs): PDOStatement|false {
        if (preg_match('/^\s*INSERT\b/i',$query)) {
            $st=$this->prepare($query);
            if ($fetchMode!==null) $st->setFetchMode($fetchMode,...$fetchModeArgs);
            return $st->execute()?$st:false;
        }
        return parent::query(self::sql($query),$fetchMode,...$fetchModeArgs);
    }

    // Do not translate DDL, PL/pgSQL functions or data in the installer.
    public function exec(string $statement): int|false {
        if (!preg_match('/^\s*(?:INSERT|UPDATE|DELETE)\s/i',$statement)
            || preg_match('/^\s*INSERT INTO "/i',$statement)) return parent::exec($statement);
        $st=$this->prepare($statement);
        return $st->execute()?$st->rowCount():false;
    }

    public function lastInsertId(?string $name=null): string|false {
        return $name===null?$this->inserted->value:parent::lastInsertId($name);
    }

    private static function sql(string $sql): string {
        if (preg_match('/^\s*INSERT\s+(?:OR\s+(IGNORE|REPLACE)\s+)?INTO\s+([a-z_]+)\b/i',$sql,$m))
            $sql=self::insert($sql,strtolower($m[2]),strtoupper($m[1]));

        $sql=str_ireplace([
            "bucket GLOB 'online:*'","currency GLOB '[A-Z][A-Z][A-Z]'","slug NOT GLOB '*[^a-z0-9-]*'",
            "date('now')",'CAST(target AS INTEGER)',' AS INTEGER)','max(updated,?)','MAX(last_event,CAST(',
            'SELECT ? UNION SELECT ? UNION SELECT','SUM(c.revision>f.seen)','closed IS NOT 1',
            'ORDER BY expires,rowid LIMIT 1','MAX(rowid) FROM billing_events',
            'SET seen=(user=?)','answer=CASE WHEN answer=? THEN NULL ELSE ? END',
            "SELECT value FROM settings WHERE name='homepage_page'"
        ],[
            "bucket LIKE 'online:%'","currency ~ '^[A-Z]{3}$'","slug !~ '[^a-z0-9-]'",
            'CURRENT_DATE::text',"CASE WHEN target ~ '^[0-9]+$' THEN CAST(target AS NUMERIC) END",
            ' AS BIGINT)','GREATEST(updated,?)','GREATEST(last_event,CAST(',
            'SELECT CAST(? AS BIGINT) UNION SELECT CAST(? AS BIGINT) UNION SELECT',
            'SUM((c.revision>f.seen)::integer)','closed IS DISTINCT FROM 1',
            'ORDER BY expires,ticket LIMIT 1 FOR UPDATE SKIP LOCKED','MAX(cx_sequence) FROM billing_events',
            'SET seen=(user=?)::integer','answer=CASE WHEN answer=? THEN NULL ELSE ?::bigint END',
            "SELECT CASE WHEN value ~ '^[0-9]{1,19}$' THEN value::numeric END FROM settings WHERE name='homepage_page'"
        ],$sql);
        $sql=preg_replace("~lower\\(f\\.name\\) GLOB '\\*\\.([a-z0-9]+)'~i","lower(f.name) LIKE '%.$1'",$sql);
        $sql=preg_replace('~\binstr\(lower\((.*?)\),lower\(\?\)\)(?:>0)?~is','strpos(lower($1),lower(?))>0',$sql);
        // An unrestricted listing scope is the standalone integer 1 in
        // SQLite. Do not change IDs, limits or the bounds of BETWEEN.
        $sql=preg_replace('~\bBETWEEN\s+\S+\s+AND\s+1\b(*SKIP)(*F)|\b((?:WHERE|AND)\s+\(*)1(?=\s*(?:\)|(?:AND|OR|GROUP|ORDER|LIMIT|UNION|HAVING|OFFSET)\b|$))~i',
            '$1TRUE',$sql);
        if (stripos($sql,'json_extract(')!==false) {
            $sql=str_ireplace("trim(json_extract(original,'$.email'),char(9,10,11,13,32))",
                "btrim(original::json ->> 'email',chr(9)||chr(10)||chr(11)||chr(13)||chr(32))",$sql);
            $sql=preg_replace("~json_extract\\(((?:[a-z]+\\.)?original),'\\$\\.([a-z_]+)'\\)~i","($1::json ->> '$2')",$sql);
        }

        // The generated account lookup keys are selected in Database.php.
        // Other SQLite NOCASE operands fold ASCII only, independent of locale.
        if (stripos($sql,'FROM themes ')!==false) $sql=preg_replace('~\bname=\?(?! COLLATE)~i','$0 COLLATE NOCASE',$sql);
        if (stripos($sql,'FROM site_pages')!==false) $sql=preg_replace('~\bslug=\?(?! COLLATE)~i','$0 COLLATE NOCASE',$sql);
        if (stripos($sql,'COLLATE NOCASE')!==false) {
            $sql=preg_replace('~\b([\w.]+)=\? COLLATE NOCASE~i','lower($1 COLLATE "C")=lower(?::text COLLATE "C")',$sql);
            // PostgreSQL requires a distinct query to select its sort key.
            $sql=preg_replace('~^(SELECT DISTINCT category FROM shop_products .*?) ORDER BY category COLLATE NOCASE$~is',
                'SELECT category FROM ($1) AS categories ORDER BY category COLLATE NOCASE',$sql);
            $sql=preg_replace('~\b([\w.]+) COLLATE NOCASE~i','lower($1 COLLATE "C")',$sql);
        }
        // USER is reserved. Preserve quoted identifiers and literal values.
        return preg_replace('~(?:\x27[^\x27]*\x27|"[^"]*")(*SKIP)(*F)|\buser\b~i','"user"',$sql);
    }

    private static function insert(string $sql,string $table,string $modifier): string {
        if ($modifier!=='') $sql=preg_replace('/^\s*INSERT\s+OR\s+\w+\s+INTO\s+/i','INSERT INTO ',$sql);
        $sql=rtrim($sql," \t\r\n;");
        if ($modifier==='IGNORE') $sql.=' ON CONFLICT DO NOTHING';
        if ($modifier==='REPLACE') {
            $sql.=' ON CONFLICT '.match ($table) {
                'settings'=>'(name) DO UPDATE SET value=excluded.value',
                'theme_fields'=>'(theme,name) DO UPDATE SET value=excluded.value',
                'flags'=>'(post,user) DO UPDATE SET reason=excluded.reason,closed=0',
                'reactions'=>'(post,user) DO UPDATE SET label=excluded.label',
                'media_sizes'=>'(file) DO UPDATE SET actual=excluded.actual',
                'limits'=>'(bucket) DO UPDATE SET hits=excluded.hits,expires=excluded.expires',
                default=>throw new LogicException('Unrecognized replacement table.')
            };
        }

        // The old row and EXCLUDED share column names. Qualify only references,
        // never assignment targets or columns requested by an explicit RETURNING.
        if (preg_match('/\bDO UPDATE SET\s+(.+?)(?=\s+RETURNING\b|$)/isD',$sql,$m,PREG_OFFSET_CAPTURE)) {
            [$updates,$start]=$m[1];
            $updates=str_ireplace(['max(last_post,',"typeof(download_daily.hits)='integer'"],
                ['GREATEST(last_post,','download_daily.hits IS NOT NULL'],$updates);
            $updates=preg_replace('/WHEN excluded\.([a-z]+_edit) THEN/i','WHEN excluded.$1<>0 THEN',$updates);
            $updates=preg_replace('/(?<!\.)\b(hits|expires|votes|attempts|revision|version_edit|details_edit|package_edit|last_post)\b(?!\s*=)/i',
                $table.'.$1',$updates);
            $sql=substr_replace($sql,$updates,$start,strlen($m[1][0]));
        }

        // Driver lastval() can belong to a notification trigger instead of
        // this insert. Collect the actual id without consuming caller results.
        if (in_array($table,self::ID_TABLES,true) && !preg_match('/\bRETURNING\b/i',$sql))
            $sql.=' RETURNING id'.PgStatement::ID_MARKER;
        return $sql;
    }

    private const ID_TABLES=[
        'users','teams','boards','topics','posts','collections','downloads','threads','messages','files','alerts',
        'audit','site_pages','menu_items','registration_requests','guard_events','events','themes','gallery_albums',
        'gallery_images','clubs','club_topics','club_posts','blog_categories','blog_entries','blog_comments',
        'courses','course_modules','course_lessons','course_questions','feedback','shop_products','shop_orders',
        'shop_items','achievement_ranks','achievement_badges','privacy_cases','privacy_case_holds','status_updates',
        'status_replies','post_revisions','moderation_cases','moderation_history','moderation_notices','shop_payments',
        'ip_blocks','rss_schedules','billing_plans','billing_subscriptions','shop_paypal','commerce_history'
    ];
}

final class PgInsertedId {
    public string $value='0';
}

final class PgStatement extends PDOStatement {
    public const ID_MARKER=' /* cx-insert-id */';
    protected function __construct(private PgInsertedId $inserted) {}

    public function execute(?array $params=null): bool {
        $ok=parent::execute($params);
        if (str_ends_with($this->queryString,self::ID_MARKER)) {
            $id=parent::fetchColumn();
            $this->inserted->value=$id===false?'0':(string)$id;
        } elseif (preg_match('/^\s*INSERT\b/i',$this->queryString)) {
            $this->inserted->value='0';
        }
        return $ok;
    }

    // PDO_PGSQL exposes BYTEA as a stream. Application code consumes chunks
    // and images as binary strings on every supported database.
    private static function unpack(mixed $value): mixed {
        if (is_resource($value)) {
            $bytes=stream_get_contents($value);
            if ($bytes===false) throw new RuntimeException('Could not read binary data.');
            return $bytes;
        }
        if (is_array($value)) {
            // Internal identity keys are absent from SQLite and MySQL SELECT *.
            unset($value['cx_name'],$value['cx_email'],$value['cx_sequence']);
            foreach ($value as $key=>$field) if (is_resource($field)) $value[$key]=self::unpack($field);
        }
        return $value;
    }

    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0): mixed {
        return self::unpack(parent::fetch($mode,$cursorOrientation,$cursorOffset));
    }

    public function fetchColumn(int $column=0): mixed {
        return self::unpack(parent::fetchColumn($column));
    }

    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array {
        return array_map(self::unpack(...),parent::fetchAll($mode,...$args));
    }

    public function getIterator(): Iterator {
        foreach (parent::getIterator() as $key=>$row) yield $key=>self::unpack($row);
    }
}
