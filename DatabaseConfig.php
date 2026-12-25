<?php
declare(strict_types=1);

/** The private data directory identifies the installation, even on a server DB. */
final class DatabaseConfig {
    public const FILE='database.json';
    public const DEFAULT_DRIVER='sqlite';

    public static function installed(string $root): bool {
        foreach ([self::FILE,'community.sqlite'] as $name) {
            if (file_exists($root.'/'.$name) || is_link($root.'/'.$name)) return true;
        }
        return false;
    }

    public static function driver(): string {
        $root=dataDir();
        if (file_exists($root.'/'.self::FILE) || is_link($root.'/'.self::FILE)) return self::read($root)['driver'];
        if (is_file($root.'/community.sqlite')) return 'sqlite';
        return strtolower(getenv('CX_DB_DRIVER')?:self::DEFAULT_DRIVER);
    }

    public static function defaults(): array {
        $driver=self::driver();
        return ['driver'=>$driver,'host'=>getenv('CX_DB_HOST')?:'127.0.0.1',
            'port'=>(string)(getenv('CX_DB_PORT')?:($driver==='pgsql'?5432:3306)),
            'name'=>getenv('CX_DB_NAME')?:'communityex','user'=>getenv('CX_DB_USER')?:'communityex',
            'password'=>(string)getenv('CX_DB_PASSWORD'),'ca'=>(string)getenv('CX_DB_CA')];
    }

    public static function read(string $root): array {
        $path=$root.'/'.self::FILE;
        $error='Check the private database configuration.';
        ensure(is_file($path) && !is_link($path) && filesize($path)<=8192,$error,503);
        ensure(!file_exists($root.'/community.sqlite'),'Two database configurations are present. Select a single data directory.',503);
        $data=json_decode((string)@file_get_contents($path),true,6);
        ensure(is_array($data) && preg_match('/^[a-f0-9]{32}$/D',$data['site']??''),$error,503);
        return self::validate($data)+['site'=>$data['site']];
    }

    public static function validate(#[SensitiveParameter] array $config): array {
        $c=array_intersect_key($config,array_flip(['driver','host','port','name','user','password','ca']));
        ensure(in_array($c['driver']??null,['mysql','mariadb','pgsql'],true),'Choose a database engine.');
        foreach (['host','port','name','user','password','ca'] as $item) {
            ensure(is_string($c[$item]??null) || ($item==='port' && is_int($c[$item]??null)),'Missing database connection field.');
            ensure(mb_check_encoding((string)$c[$item],'UTF-8') && !preg_match('/[\x00\r\n]/',(string)$c[$item]),'Invalid database connection field.');
        }
        ensure((filter_var($c['host'],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) || filter_var($c['host'],FILTER_VALIDATE_IP))
            && strlen($c['host'])<=253 && !str_contains($c['host'],';'),'Enter a database hostname or IP address.');
        ensure(ctype_digit((string)$c['port']) && $c['port']>=1 && $c['port']<=65535,'Invalid database port.');
        $c['port']=(int)$c['port'];
        ensure(preg_match('/^[a-zA-Z0-9_]{1,64}$/D',$c['name']) && ($c['driver']!=='pgsql'||strlen($c['name'])<=63),'Use letters, numbers and underscores for the database name.');
        ensure(preg_match('/^[a-zA-Z0-9_.-]{1,32}$/D',$c['user']) && $c['password']!=='' && strlen($c['password'])<=1024,
            'Supply a dedicated database account and password.');
        if (!in_array(strtolower($c['host']),['127.0.0.1','::1','localhost'],true))
            ensure($c['ca']!=='','A verified TLS connection is required for remote databases. Set CX_DB_CA on the server.');
        if ($c['ca']!=='') {
            ensure(!str_contains($c['ca'],';') && preg_match('~^(?:/|[A-Za-z]:[\\\\/])~',$c['ca']) && is_file($c['ca']),
                'Supply an absolute path to a readable database CA certificate.');
            // Test actual access under the service identity, including Windows ACLs.
            $handle=@fopen($c['ca'],'rb');
            ensure(is_resource($handle),'Cannot open the database CA certificate.');
            fclose($handle);
        }
        return $c;
    }

    public static function server(#[SensitiveParameter] array $c): PDO {
        if ($c['driver']==='pgsql') {
            ensure(extension_loaded('pdo_pgsql'),'Enable pdo_pgsql.',503);
            require_once __DIR__.'/PgConnection.php';
            return new PgConnection($c);
        }
        ensure(extension_loaded('pdo_mysql'),'Enable pdo_mysql.',503);
        require_once __DIR__.'/MysqlConnection.php';
        return new MysqlConnection($c);
    }

    // A separate creator login lives only during setup. Tables and later
    // requests use the dedicated site login, including on the first install.
    private static function createDestination(#[SensitiveParameter] array $site,
        #[SensitiveParameter] array $creator): void {
        $pg=$site['driver']==='pgsql';
        $name=$site['name'];
        ensure(!in_array(strtolower($name),['template0','template1','postgres','mysql','information_schema','performance_schema','sys'],true),
            'Choose a new forum database name.');
        ensure(!in_array(strtolower($site['user']),['root','postgres'],true),'Use a dedicated application login for the forum.');
        $connection=$site;
        $connection['name']=$pg?'postgres':'information_schema';
        if ($creator) {
            $connection['user']=$creator['user']??null;
            $connection['password']=$creator['password']??null;
            ensure(is_string($connection['user']) && strcasecmp($site['user'],$connection['user'])!==0,
                'Enter a separate creator login or leave both creator fields blank.');
        }
        $server=self::server(self::validate($connection));
        // Only validated identifiers enter DDL. CREATE without IF NOT EXISTS
        // makes a name collision a hard stop, even for an empty database.
        $sql=$pg?'CREATE DATABASE "'.$name.'" OWNER "'.$site['user'].'" TEMPLATE template0 ENCODING \'UTF8\''
            :'CREATE DATABASE "'.$name.'" CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
        try {
            $server->exec($sql);
        } catch (PDOException $e) {
            if ($e->getCode()==='42P04' || (int)($e->errorInfo[1]??0)===1007) {
                throw new Problem('That database already exists. Select a different name or choose an existing empty database.');
            }
            throw new Problem('Cannot create the database. Verify creation privileges and the forum account on this server.');
        }
    }

    public static function matches(string $root): bool {
        $private=self::read($root);
        return hash_equals($private['site'],(string)value('SELECT site FROM cx_install WHERE id=1'));
    }

    // The upgrade CLI runs with a verified backup and paused writers. Only it
    // may apply DDL to an existing server database. MySQL commits each ALTER,
    // so validate any column already present before resuming a partial upgrade.
    private static function migrate20(PDO $db,string $site): void {
        $pg=isPgsql($db);
        $schema=$pg?"'public'":'DATABASE()';
        $check=$db->prepare("SELECT data_type,is_nullable,column_default FROM information_schema.columns
            WHERE table_schema=$schema AND table_name=? AND column_name=?");
        if ($pg) $db->beginTransaction();
        try {
            foreach (['users'=>'last_login','downloads'=>'views'] as $table=>$column) {
                $check->execute([$table,$column]);
                $field=$check->fetch(PDO::FETCH_NUM);
                $check->closeCursor();
                if (!$field) {
                    $db->exec("ALTER TABLE $table ADD COLUMN $column BIGINT NOT NULL DEFAULT 0");
                } else {
                    ensure(strtolower($field[0])==='bigint' && $field[1]==='NO'
                        && (string)$field[2]==='0','Unexpected column in the database upgrade.',503);
                }
            }
            // MySQL can commit this CREATE before the version marker below.
            // A retry may reuse only the empty table the installer would create.
            if ($pg || !self::completedReceiptDdl($db)) {
                $schemaSql=file_get_contents(__DIR__.($pg?'/PgSchema.sql':'/MysqlSchema.sql'));
                $parts=explode('-- download receipts for schema 21',$schemaSql);
                ensure(count($parts)===2,'Missing download receipt schema.',503);
                foreach (preg_split('/^-- cx-statement\s*$/m',$parts[1]) as $statement) {
                    if (trim($statement)!=='') $db->exec($statement);
                }
            }
            $change=$db->prepare('UPDATE cx_install SET schema_version=21 WHERE id=1 AND site=? AND schema_version=20');
            $change->execute([$site]);
            ensure($change->rowCount()===1,'Database upgrade conflict.',503);
            if ($pg) $db->commit();
        } catch (Throwable $e) {
            if ($pg && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    private static function completedReceiptDdl(PDO $db): bool {
        $where="table_schema=DATABASE() AND table_name='download_receipts'";
        $table=$db->query("SELECT table_type,engine FROM information_schema.tables WHERE $where")->fetch(PDO::FETCH_NUM);
        if (!$table) return false;
        $error='Unexpected download receipt table. Review the schema and backup before retrying.';
        ensure($table===['BASE TABLE','InnoDB'] && !$db->query('SELECT 1 FROM download_receipts LIMIT 1')->fetchColumn(),$error,503);
        $fields=$db->query("SELECT column_name,column_type,is_nullable,column_default,extra
            FROM information_schema.columns WHERE $where ORDER BY ordinal_position")->fetchAll(PDO::FETCH_NUM);
        // MariaDB reports numeric display widths. Unsigned and generated
        // columns are not interchangeable with the original signed integers.
        foreach ($fields as $i=>$field) $fields[$i][1]=preg_replace('/\(\d+\)$/D','',$field[1]);
        ensure($fields===[
            ['id','bigint','NO',null,'auto_increment'],['listing','bigint','NO',null,''],
            ['reader_id','bigint','NO',null,''],['recorded','bigint','NO',null,''],['handoff','int','NO',null,'']
        ],$error,503);
        $indexes=$db->query("SELECT index_name,column_name,non_unique FROM information_schema.statistics
            WHERE $where ORDER BY index_name,seq_in_index")->fetchAll(PDO::FETCH_NUM);
        ensure($indexes===[
            ['PRIMARY','id',0],['receipts_by_date','recorded',1],['receipts_by_listing','listing',1],
            ['receipts_by_listing','recorded',1],['receipts_by_member','reader_id',1]
        ],$error,503);
        $foreign=$db->query("SELECT k.column_name,k.referenced_table_name,k.referenced_column_name,r.delete_rule
            FROM information_schema.key_column_usage k JOIN information_schema.referential_constraints r
            ON r.constraint_schema=k.table_schema AND r.table_name=k.table_name AND r.constraint_name=k.constraint_name
            WHERE k.table_schema=DATABASE() AND k.table_name='download_receipts' AND k.referenced_table_schema=DATABASE()
            ORDER BY k.column_name")->fetchAll(PDO::FETCH_NUM);
        ensure($foreign===[['listing','downloads','id','CASCADE'],['reader_id','users','id','CASCADE']],$error,503);
        $maria=stripos($db->getAttribute(PDO::ATTR_SERVER_VERSION),'mariadb')!==false;
        $checks=$db->query("SELECT c.check_clause FROM information_schema.table_constraints t
            JOIN information_schema.check_constraints c ON c.constraint_schema=t.constraint_schema AND c.constraint_name=t.constraint_name
            WHERE t.table_schema=DATABASE() AND t.table_name='download_receipts' AND t.constraint_type='CHECK' AND ".
            ($maria?'c.table_name=t.table_name':"t.enforced='YES'"))->fetchAll(PDO::FETCH_COLUMN);
        ensure(count($checks)===1 && preg_match('/^\(*[`"]?handoff[`"]?\s+in\s*\(0,\s*1\)\)*$/iD',$checks[0]),$error,503);
        return true;
    }

    // Keep the text and moderation state on the original feedback row. A
    // parent cannot be deleted underneath a reply and turn it into a new root.
    public static function replySchema(bool $mysql): array {
        $index=$mysql?', INDEX feedback_children (parent_id,reply_id)':'';
        $engine=$mysql?' ENGINE=InnoDB':'';
        $sql=["CREATE TABLE feedback_replies (
            reply_id BIGINT NOT NULL PRIMARY KEY,
            parent_id BIGINT NOT NULL,
            quote_bytes INTEGER NOT NULL DEFAULT 0 CHECK (quote_bytes>=0),
            FOREIGN KEY (reply_id) REFERENCES feedback(id) ON DELETE CASCADE,
            FOREIGN KEY (parent_id) REFERENCES feedback(id) ON DELETE RESTRICT
            $index
        )$engine"];
        if (!$mysql) $sql[]='CREATE INDEX feedback_children ON feedback_replies(parent_id,reply_id)';
        return $sql;
    }

    // Standalone goals own no shop products. Each request has a single
    // immutable order attribution and a unique retry key.
    public static function donationSchema(string $driver): array {
        $mysql=$driver==='mysql';
        $id=match ($driver) {
            'mysql'=>'BIGINT AUTO_INCREMENT PRIMARY KEY',
            'pgsql'=>'BIGSERIAL PRIMARY KEY',
            'sqlite'=>'INTEGER PRIMARY KEY'
        };
        $suffix=$mysql?' ENGINE=InnoDB':'';
        return ["CREATE TABLE IF NOT EXISTS donation_goals (
            id $id, source_id BIGINT UNIQUE, title VARCHAR(100) NOT NULL, message TEXT NOT NULL,
            currency VARCHAR(3) NOT NULL, target BIGINT NOT NULL CHECK(target>=0),
            opening BIGINT NOT NULL DEFAULT 0 CHECK(opening>=0),
            enabled INTEGER NOT NULL DEFAULT 0 CHECK(enabled IN (0,1)),
            revision BIGINT NOT NULL DEFAULT 1
        )$suffix",
        "CREATE TABLE IF NOT EXISTS donation_gifts (
            order_id BIGINT NOT NULL PRIMARY KEY, goal BIGINT NOT NULL, title VARCHAR(100) NOT NULL,
            request_key VARCHAR(64) NOT NULL UNIQUE, UNIQUE(goal,order_id),
            FOREIGN KEY (order_id) REFERENCES shop_orders(id),
            FOREIGN KEY (goal) REFERENCES donation_goals(id)
        )$suffix"];
    }
    public static function installDonationGoals(PDO $db): void {
        foreach (self::donationSchema($db->getAttribute(PDO::ATTR_DRIVER_NAME)) as $sql) $db->exec($sql);
        // Upgraded sites keep historical donor information in its private
        // archive. Recreate only a disabled goal and its aggregate opening.
        restoreDonationGoals($db);
    }
    private static function migrate22(PDO $db,string $site): void {
        if (!isMysql($db)) $db->beginTransaction();
        try {
            self::installDonationGoals($db);
            if (!$db->inTransaction()) $db->beginTransaction();
            $change=$db->prepare('UPDATE cx_install SET schema_version=23 WHERE id=1 AND site=? AND schema_version=22');
            $change->execute([$site]);
            ensure($change->rowCount()===1,'Database upgrade conflict.',503);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    private static function migrate23(PDO $db,string $site): void {
        $mysql=isMysql($db);
        if (!$mysql) $db->beginTransaction();
        try {
            // MySQL commits ALTER independently. On a retry accept only the
            // signed field we expect, since -1 exempts a topic from expiry.
            $column=$mysql?$db->query("SELECT column_type,is_nullable,column_default,extra
                FROM information_schema.columns WHERE table_schema=DATABASE()
                AND table_name='topics' AND column_name='lock_at'")->fetch(PDO::FETCH_NUM):false;
            if ($column) {
                ensure(preg_match('/^bigint(?:\(\d+\))?$/iD',$column[0]) && $column[1]==='NO'
                    && (string)$column[2]==='0' && $column[3]==='','Unexpected topic expiry column.',503);
            } else $db->exec('ALTER TABLE topics ADD COLUMN lock_at BIGINT NOT NULL DEFAULT 0');
            $change=$db->prepare('UPDATE cx_install SET schema_version=24 WHERE id=1 AND site=? AND schema_version=23');
            $change->execute([$site]);
            ensure($change->rowCount()===1,'Database upgrade conflict.',503);
            if (!$mysql) $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    public static function installReplyLinks(PDO $db,bool $restore): void {
        foreach (self::replySchema(isMysql($db)) as $ddl) $db->exec($ddl);
        if ($restore) {
            require_once __DIR__.'/Feedback.php';
            restoreFeedbackLinks($db);
        }
    }

    // Only application constants enter DDL. Keep the download visibility
    // predicates in the index so profile counts need not read descriptions.
    private const PERFORMANCE_INDEXES=[
        'cx_users_activity'=>['users','listed,blocked,public_stats,seen DESC,id DESC'],
        'cx_downloads_author'=>['downloads','author,hidden,paid,collection,created,id'],
        'cx_board_order'=>['topics','board,hidden,pinned DESC,updated DESC,id DESC'],
        // Staff lists include more than one visibility state. Putting hidden
        // first in those indexes would require sorting the whole board/thread.
        'cx_staff_board'=>['topics','board,pinned DESC,updated DESC,id DESC,hidden'],
        'cx_staff_thread'=>['posts','topic,created,id'],
        'cx_post_visibility'=>['posts','hidden,topic,id'],
        'cx_participant_inbox'=>['participants','user,seen,thread'],
        'cx_saved_by_member'=>['bookmarks','user,topic'],
        'cx_followed_by_member'=>['follows','user,topic']
    ];

    /** Ordered keys of usable, full-table B-trees. Keep expression positions. */
    private static function indexKeys(PDO $db,string $table): array {
        if (isMysql($db)) {
            $maria=stripos($db->getAttribute(PDO::ATTR_SERVER_VERSION),'mariadb')!==false;
            $sql="SELECT index_name,column_name,collation='D' FROM information_schema.statistics
                WHERE table_schema=DATABASE() AND table_name=? AND index_type='BTREE' AND ".
                ($maria?"ignored='NO'":"is_visible='YES'")." ORDER BY index_name,seq_in_index";
        } elseif (isPgsql($db)) {
            $sql="SELECT c.relname,a.attname,(i.indoption[k.n] & 1)
                FROM pg_index i JOIN pg_class c ON c.oid=i.indexrelid JOIN pg_am m ON m.oid=c.relam
                CROSS JOIN LATERAL generate_series(0,i.indnkeyatts-1) k(n)
                LEFT JOIN pg_attribute a ON a.attrelid=i.indrelid AND a.attnum=i.indkey[k.n]
                WHERE i.indrelid=to_regclass(?) AND m.amname='btree' AND i.indisvalid AND i.indpred IS NULL
                ORDER BY c.relname,k.n";
            $table='public.'.$table;
        } else {
            $sql='SELECT i.name,k.name,k."desc" FROM pragma_index_list(?) i JOIN pragma_index_xinfo(i.name) k
                WHERE i.partial=0 AND k."key"=1 ORDER BY i.name,k.seqno';
        }
        $st=$db->prepare($sql);
        $st->execute([$table]);
        $indexes=[];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$name,$column,$desc]) {
            $indexes[$name]['columns'][]=$column;
            $indexes[$name]['desc'][]=(bool)$desc;
        }
        return $indexes;
    }

    /** New installations and explicit CLI maintenance only. Never drop a DBA's index. */
    public static function performanceIndexes(PDO $db,bool $apply=false): array {
        $result=$missing=$tables=[];
        foreach (self::PERFORMANCE_INDEXES as $name=>[$table,$columns]) {
            $prefix=explode(',',str_replace(' DESC','',$columns));
            $indexes=$tables[$table]??=self::indexKeys($db,$table);
            foreach ($indexes as $index) {
                if (array_slice($index['columns'],0,count($prefix))!==$prefix) continue;
                // The two suffixes for the online panel can also be scanned
                // backwards together. The timeline uses equality predicates.
                if ($table==='users' && $index['desc'][3]!==$index['desc'][4]) continue;
                // All three varying keys must run in the same direction.
                if ($table==='topics' && count(array_unique(array_slice($index['desc'],$name==='cx_board_order'?2:1,3)))!==1) continue;
                if ($name==='cx_staff_thread' && $index['desc'][1]!==$index['desc'][2]) continue;
                $result[$name]='ready';
                continue 2;
            }
            ensure(!isset($indexes[$name]),"Index $name has a different definition. Ask the database administrator to review it.");
            // DDL bypasses the query translator. USER is a PostgreSQL keyword.
            if (isPgsql($db)) $columns=preg_replace('/\buser\b/','"user"',$columns);
            $missing[$name]="CREATE INDEX $name ON $table($columns)";
            $result[$name]='planned';
        }
        if (!$apply || !$missing) return $result;
        // SQLite and PostgreSQL can join an install transaction. MySQL DDL
        // commits implicitly, so never run it inside an application transaction.
        $mysql=isMysql($db);
        ensure(!$mysql || !$db->inTransaction(),'Run index maintenance outside a transaction.');
        $own=!$mysql && !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            foreach ($missing as $name=>$sql) {
                $db->exec($sql);
                $result[$name]='created';
            }
            if ($own) $db->commit();
        } catch (Throwable $error) {
            if ($own && $db->inTransaction()) $db->rollBack();
            throw $error;
        }
        return $result;
    }

    private static function migrate21(PDO $db,string $site): void {
        // MySQL commits CREATE TABLE implicitly. Keep the actual import and
        // version update together so a failed conversion never appears ready.
        $mysql=isMysql($db);
        if (!$mysql) $db->beginTransaction();
        try {
            // A restricted forum account can use an empty table provisioned
            // by its DBA. Also permits a retry after a MySQL DDL commit.
            if ($mysql && $db->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE()
                AND table_name='feedback_replies' AND table_type='BASE TABLE' AND engine='InnoDB'")->fetchColumn()) {
                $cols=$db->query("SELECT column_name,data_type,is_nullable,column_key FROM information_schema.columns
                    WHERE table_schema=DATABASE() AND table_name='feedback_replies' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_NUM);
                $keys=$db->query("SELECT column_name FROM information_schema.key_column_usage WHERE table_schema=DATABASE()
                    AND table_name='feedback_replies' AND referenced_table_schema=DATABASE()
                    AND referenced_table_name='feedback' AND referenced_column_name='id' ORDER BY column_name")->fetchAll(PDO::FETCH_COLUMN);
                ensure($cols===[['reply_id','bigint','NO','PRI'],['parent_id','bigint','NO','MUL'],['quote_bytes','int','NO','']]
                    && $keys===['parent_id','reply_id'] && !$db->query('SELECT 1 FROM feedback_replies LIMIT 1')->fetchColumn(),
                    'Unexpected existing feedback reply table.',503);
            } else self::installReplyLinks($db,false);
            if ($mysql) $db->beginTransaction();
            require_once __DIR__.'/Feedback.php';
            restoreFeedbackLinks($db);
            $change=$db->prepare('UPDATE cx_install SET schema_version=22 WHERE id=1 AND site=? AND schema_version=21');
            $change->execute([$site]);
            ensure($change->rowCount()===1,'Database upgrade conflict.',503);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    public static function open(string $root,bool $upgrade=false): PDO {
        $c=self::read($root);
        try {
            $db=self::server($c);
            $row=$db->query('SELECT site,schema_version FROM cx_install WHERE id=1')->fetch();
            ensure($row && hash_equals($c['site'],$row['site']),'Check the selected database and application version.',503);
            if ($upgrade && PHP_SAPI==='cli' && (int)$row['schema_version']===20) {
                self::migrate20($db,$c['site']);
                $row=$db->query('SELECT site,schema_version FROM cx_install WHERE id=1')->fetch();
            }
            if ($upgrade && PHP_SAPI==='cli' && (int)$row['schema_version']===21) {
                self::migrate21($db,$c['site']);
                $row=$db->query('SELECT site,schema_version FROM cx_install WHERE id=1')->fetch();
            }
            if ($upgrade && PHP_SAPI==='cli' && (int)$row['schema_version']===22) {
                self::migrate22($db,$c['site']);
                $row=$db->query('SELECT site,schema_version FROM cx_install WHERE id=1')->fetch();
            }
            if ($upgrade && PHP_SAPI==='cli' && (int)$row['schema_version']===23) {
                self::migrate23($db,$c['site']);
                $row=$db->query('SELECT site,schema_version FROM cx_install WHERE id=1')->fetch();
            }
            ensure($row && hash_equals($c['site'],$row['site']) && (int)$row['schema_version']===DATABASE_SCHEMA_VERSION,
                'Check the selected database and application version.',503);
            return $db;
        } catch (PDOException) {
            throw new Problem('The configured database is unavailable. Check the service and private credentials.',503);
        }
    }

    /** Avoid falling back to an empty SQLite forum after a server outage. */
    public static function install(#[SensitiveParameter] array $config,callable $seed): void {
        $root=realpath(dataDir());
        ensure($root && is_dir($root) && !is_link(dataDir()) && !self::installed($root),'Database already exists. Use a new data directory.',409);
        $web=realpath(__DIR__.'/public')?:__DIR__.'/public';
        ensure(!str_starts_with(nativePathKey($root),nativePathKey($web)) && !str_starts_with(nativePathKey($web),nativePathKey($root)),
            'Keep private data outside the web root.');
        $mask=umask(0077);
        $temp=$root.'/.install-'.bin2hex(random_bytes(16));
        $lockPath=$root.'/.database-install';
        $lock=null;
        $db=null;
        try {
            $lock=@fopen($lockPath,'xb');
            ensure($lock && !self::installed($root),'Another installation is present or in progress.',409);
            require_once __DIR__.'/ChatSchema.php';
            $sqlite=($config['driver']??'')==='sqlite';
            if ($sqlite) {
                ensure(extension_loaded('pdo_sqlite'),'Enable pdo_sqlite.');
                $db=connect(true,$temp);
                chatInstall($db);
                $db->beginTransaction();
            } else {
                $create=$config['create']??false;
                $creator=$config['creator']??[];
                // validate() returns only whitelisted runtime settings.
                $config=self::validate($config);
                if ($create===true) self::createDestination($config,$creator);
                unset($creator);
                $db=self::server($config);
                $config['site']=bin2hex(random_bytes(16));
                self::initialize($db,$config['site']);
                // MySQL DDL commits implicitly. Finish provisioning before the owner transaction.
                chatInstall($db);
                $db->beginTransaction();
            }
            try {
                if ($sqlite) reserveSqliteWriter($db);
                $seed($db);
                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                throw $e;
            }
            if ($sqlite) {
                ensure((int)$db->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchColumn()===0,'Could not checkpoint the new database.',503);
                $db=null;
                clearstatcache(true);
                ensure(!is_file($temp.'-wal')||filesize($temp.'-wal')===0,'Incomplete checkpoint.',503);
            } else {
                $bytes=json_encode($config,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
                ensure(file_put_contents($temp,$bytes,LOCK_EX)===strlen($bytes),'Cannot write private database settings.',503);
            }
            self::publish($root,$temp,$sqlite?'community.sqlite':self::FILE);
        } catch (PDOException $e) {
            // Never echo the DSN, submitted password, or a driver stack trace.
            error_log('CommunityEx database setup failed, driver code '.(int)($e->errorInfo[1]??0));
            throw new Problem('Database setup failed. Check server access, schema privileges and the empty destination. Keep any partial schema for review.',503);
        } finally {
            $db=null;
            if (is_resource($lock)) {fclose($lock); @unlink($lockPath);}
            foreach (['','-wal','-shm','-journal'] as $suffix) if (is_file($temp.$suffix)) @unlink($temp.$suffix);
            umask($mask);
        }
    }

    private static function publish(string $root,string $temp,string $name): void {
        $target=$root.'/'.$name;
        clearstatcache(true);
        ensure(!self::installed($root),'Database already exists.',409);
        if (function_exists('link') && @link($temp,$target)) return;
        // Some Windows and removable filesystems do not support hard links.
        $handle=@fopen($target,'xb');
        ensure($handle,'Cannot reserve the private database file.',503);
        $stat=fstat($handle);
        fclose($handle);
        $current=@lstat($target);
        ensure($current && !is_link($target) && $current['size']===0 && $current['dev']===$stat['dev'] &&
            $current['ino']===$stat['ino'] && @rename($temp,$target),'Could not publish the new database.',503);
    }

    public static function initialize(PDO $db,string $site): void {
        $pg=isPgsql($db);
        $count=$pg?"SELECT count(*) FROM information_schema.tables WHERE table_schema='public'":
            'SELECT count(*) FROM information_schema.tables WHERE table_schema=database()';
        ensure((int)$db->query($count)->fetchColumn()===0,'Select a new, empty database. Existing tables were left untouched.',409);
        // MySQL DDL commits implicitly. Only provision an empty target, and
        // publish the private connection file after the owner transaction commits.
        $schema=file_get_contents(__DIR__.($pg?'/PgSchema.sql':'/MysqlSchema.sql'));
        ensure($schema!==false && strlen($schema)>10000,'Database schema is missing.',503);
        if ($pg) $db->beginTransaction();
        try {
            foreach(preg_split('/^-- cx-statement\s*$/m',$schema) as $sql)if(trim($sql)!=='')$db->exec($sql);
            self::installReplyLinks($db,false);
            self::installDonationGoals($db);
            self::performanceIndexes($db,true);
            $db->exec('CREATE TABLE cx_install (id INTEGER PRIMARY KEY, site VARCHAR(32) NOT NULL, schema_version INTEGER NOT NULL)'.($pg?'':' ENGINE=InnoDB'));
            $db->prepare('INSERT INTO cx_install(id,site,schema_version) VALUES(1,?,?)')->execute([$site,DATABASE_SCHEMA_VERSION]);
            if ($pg) $db->commit();
        } catch (Throwable $e) {
            if ($pg && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
}

// Only aggregate gifts recorded against the same source goal and currency.
// Imported goals stay closed until a local administrator publishes them.
function restoreDonationGoals(PDO $db,array $names=[]): int {
    $goals=[];
    $minor=static function($value): ?int {
        if (!preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,2})0*)?$/D',(string)$value,$m)) return null;
        return (int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
    };
    foreach ($db->query("SELECT h.source_id,h.amount,h.label,h.currency FROM commerce_history h
        WHERE h.kind='goal' AND h.part=0 AND NOT EXISTS
        (SELECT 1 FROM donation_goals g WHERE g.source_id=h.source_id)") as $row) {
        $target=$minor($row['amount']);
        if ($target===null || !in_array($row['currency'],['USD','GBP','EUR'],true)) continue;
        $id=(int)$row['source_id'];
        $title=trim(strip_tags((string)($names[$id]??$row['label'])));
        if ($title==='' || preg_match('~@|://|[\x00-\x1f]~u',$title)) $title='Imported goal #'.$id;
        $goals[$id]=[mb_substr($title,0,100),$row['currency'],$target,0];
    }
    if (!$goals) return 0;
    foreach ($db->query("SELECT goal_id,amount,currency FROM commerce_history
        WHERE kind='donation' AND part=0 AND status IN ('recorded','anonymous')") as $row) {
        $id=(int)$row['goal_id'];
        if (isset($goals[$id]) && $goals[$id][1]===$row['currency']) {
            $amount=$minor($row['amount'])??0;
            if (PHP_INT_MAX-$goals[$id][3]<$amount) throw new RuntimeException('Donation total exceeds the supported range.');
            $goals[$id][3]+=$amount;
        }
    }
    $insert=$db->prepare("INSERT INTO donation_goals(source_id,title,message,currency,target,opening) VALUES(?,?,'',?,?,?)");
    foreach ($goals as $id=>$fields) $insert->execute([$id,...$fields]);
    return count($goals);
}
