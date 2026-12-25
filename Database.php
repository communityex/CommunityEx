<?php
declare(strict_types=1);

require_once __DIR__.'/NativeStorage.php';
require_once __DIR__.'/ProfileIdentity.php';
require_once __DIR__.'/Languages.php';
require_once __DIR__.'/Online.php';
require_once __DIR__.'/Assurance.php';

require_once __DIR__.'/DatabaseConfig.php';
require_once __DIR__.'/TopicLocks.php';

const VERSION = '0.3.44';
function requireSupportedPhp(): void {
    ensure(PHP_VERSION_ID>=80300 && PHP_INT_SIZE===8,'Use a patched 64-bit PHP 8.3 or later runtime.',503);
}
const ICONS = ['chat','announce','help','code','rocket','layers','coffee','globe','heart','tool','book'];
const PAGE = 20;
const DATABASE_SCHEMA_VERSION = 24;

class Problem extends RuntimeException {}

function ensure(mixed $ok, string $message, int $status = 422): void {
    if (!$ok) throw new Problem($message, $status);
}
function dataDir(): string {
    return getenv('CX_DATA') ?: __DIR__.'/data';
}
function isMysql(PDO $db): bool {return $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';}
function isPgsql(PDO $db): bool {return $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='pgsql';}
function isServerDb(PDO $db): bool {return $db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite';}

function databaseSchemaVersion(PDO $connection): int {
    if (isServerDb($connection)) return (int)$connection->query('SELECT schema_version FROM cx_install WHERE id=1')->fetchColumn();
    $version=(int)$connection->query('PRAGMA user_version')->fetchColumn();
    ensure($version>=1 && $version<=DATABASE_SCHEMA_VERSION,'Unsupported schema version.',503);
    return $version;
}
function connect(bool $new = false, ?string $path = null, bool $importPoll = false, bool $upgradeServer = false,
    bool $requireCurrent = false): PDO {
    if (!$new && $path===null && DatabaseConfig::driver()!=='sqlite') {
        ensure(DatabaseConfig::installed(dataDir()),'Run the installer first.',503);
        return DatabaseConfig::open(dataDir(),$upgradeServer);
    }
    $file = $path ?? dataDir().'/community.sqlite';
    if ($new) {
        ensure(!file_exists($file), 'Database already exists. Use a new data directory.');
    } else {
        ensure(is_file($file), 'Run the command-line installer first.', 503);
    }
    $db = new PDO('sqlite:'.$file, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => $importPoll ? 0 : 10
    ]);
    $db->exec('PRAGMA foreign_keys=ON; PRAGMA trusted_schema=OFF');
    if ($importPoll) {
        // A worker may temporarily have an exclusive lock. Never wait for a
        // full write timeout or attempt a schema upgrade from a status poll.
        $db->exec('PRAGMA busy_timeout=150; PRAGMA query_only=ON');
        ensure(databaseSchemaVersion($db)===DATABASE_SCHEMA_VERSION,'Complete the database upgrade first.',503);
        return $db;
    }
    $db->exec('PRAGMA busy_timeout=10000');
    // A maintenance preview must never run the usual SQLite schema upgrade.
    if ($requireCurrent) ensure(databaseSchemaVersion($db)===DATABASE_SCHEMA_VERSION,'Complete the database upgrade first.',503);
    if ($new) $db->exec('PRAGMA journal_mode=WAL');
    if ($new || databaseSchemaVersion($db)<DATABASE_SCHEMA_VERSION) {
        $db->beginTransaction();
        try {
            if (!$new) reserveSqliteWriter($db);
            if ($new) $db->exec(file_get_contents(__DIR__.'/schema.sql'));
            // A competing connection may have finished the upgrade while we
            // waited for the writer lock. Only the locked version is authoritative.
            $version=databaseSchemaVersion($db);
            if ($version===1) $db->exec(file_get_contents(__DIR__.'/Content.sql'));
            if ($version<3) $db->exec(file_get_contents(__DIR__.'/Accounts.sql'));
            if ($version<4) $db->exec(file_get_contents(__DIR__.'/Events.sql'));
            if ($version<5) $db->exec(file_get_contents(__DIR__.'/Activation.sql'));
            if ($version<6) $db->exec(file_get_contents(__DIR__.'/Themes.sql'));
            if ($version<7) $db->exec(file_get_contents(__DIR__.'/NativeStorage.sql'));
            if ($version<8) $db->exec(file_get_contents(__DIR__.'/MediaSizes.sql'));
            if ($version<9) $db->exec(file_get_contents(__DIR__.'/Gallery.sql'));
            if ($version<10) installStorageBudgets($db);
            if ($version<11) foreach (['Clubs','Blogs','Courses'] as $schema) $db->exec(file_get_contents(__DIR__.'/'.$schema.'.sql'));
            if ($version<12) foreach (['Feedback','Commerce','Achievements','Participation'] as $schema) $db->exec(file_get_contents(__DIR__.'/'.$schema.'.sql'));
            if ($version<13) $db->exec(file_get_contents(__DIR__.'/Privacy.sql'));
            if ($version<14) $db->exec(file_get_contents(__DIR__.'/Statuses.sql'));
            if ($version<15) $db->exec(file_get_contents(__DIR__.'/Assurance.sql'));
            if ($version<16) $db->exec(file_get_contents(__DIR__.'/Moderation.sql'));
            if ($version<17) foreach (['DownloadsDaily','Payments','TimedBans','SiteControls','PostImages','RssImport','RssSchedules','DownloadFollows','GroupAccess','GroupLimits'] as $schema) {
                $sql=file_get_contents(__DIR__.'/'.$schema.'.sql');
                ensure(is_string($sql) && trim($sql)!=='','Missing schema file.',503);
                $db->exec($sql);
            }
            if ($version<18) {
                $sql=file_get_contents(__DIR__.'/NotificationMail.sql');
                ensure(is_string($sql) && trim($sql)!=='','Missing notification schema.',503);
                $db->exec($sql);
            }
            if ($version<19) {
                $sql=file_get_contents(__DIR__.'/PasswordImport.sql');
                ensure(is_string($sql) && trim($sql)!=='','Missing imported login schema.',503);
                $db->exec($sql);
            }
            if ($version<20) {
                foreach (['Billing','ProfileIdentity','PayPal','CommerceImport','Donations'] as $name) {
                    $sql=file_get_contents(__DIR__.'/'.$name.'.sql');
                    ensure(is_string($sql) && trim($sql)!=='','Missing membership schema.',503);
                    $db->exec($sql);
                }
            }
            if ($version<21) {
                $db->exec('ALTER TABLE users ADD COLUMN last_login INTEGER NOT NULL DEFAULT 0');
                $db->exec('ALTER TABLE downloads ADD COLUMN views INTEGER NOT NULL DEFAULT 0');
                $db->exec(<<<'SQL'
CREATE TABLE download_receipts (
    id INTEGER PRIMARY KEY,
    listing BIGINT NOT NULL,
    reader_id BIGINT NOT NULL,
    recorded BIGINT NOT NULL,
    handoff INTEGER NOT NULL CHECK (handoff IN (0,1)),
    FOREIGN KEY (listing) REFERENCES downloads(id) ON DELETE CASCADE,
    FOREIGN KEY (reader_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX receipts_by_listing ON download_receipts(listing,recorded);
CREATE INDEX receipts_by_date ON download_receipts(recorded);
CREATE INDEX receipts_by_member ON download_receipts(reader_id);
SQL);
            }
            if ($version<22) DatabaseConfig::installReplyLinks($db,!$new);
            if ($version<23) DatabaseConfig::installDonationGoals($db);
            if ($version<24) $db->exec('ALTER TABLE topics ADD COLUMN lock_at BIGINT NOT NULL DEFAULT 0');
            if ($new) DatabaseConfig::performanceIndexes($db,true);
            if ($version<DATABASE_SCHEMA_VERSION) $db->exec('PRAGMA user_version='.DATABASE_SCHEMA_VERSION);
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    }
    return $db;
}
function query(string $sql, array $args = []): PDOStatement {
    global $db;
    if (isServerDb($db)) {
        // SQLite NOCASE folds ASCII only. Use the same fold for the indexed
        // server keys, so similarly spelled international names stay distinct.
        if (stripos($sql,'FROM users WHERE ')!==false) {
            if (preg_match('/FROM users WHERE (?:name|email)=\?/i',$sql,$m,PREG_OFFSET_CAPTURE)) {
                $n=substr_count(substr($sql,0,$m[0][1]),'?');
                $sql=preg_replace_callback('~(FROM users WHERE )((?:name|email)=\?(?: OR email=\?)?)(?: COLLATE NOCASE)?~i',
                    static function(array $m)use(&$args,$n) {
                        $args[$n]=strtolower((string)$args[$n]);
                        if (substr_count($m[2],'?')===2) $args[$n+1]=strtolower((string)$args[$n+1]);
                        return $m[1].str_replace(['name=?','email=?'],['cx_name=?','cx_email=?'],$m[2]);
                    },$sql,1);
            }
        }
        if (isset($args['uid']) && str_contains($sql,':uid')) {
            $args=array_fill(0,substr_count($sql,':uid'),$args['uid']);
            $sql=str_replace(':uid','?',$sql);
        }
    }
    $st = $db->prepare($sql);
    $st->execute($args);
    return $st;
}
function rows(string $sql, array $args = []): array {
    return query($sql, $args)->fetchAll();
}
function one(string $sql, array $args = []): ?array {
    return query($sql, $args)->fetch() ?: null;
}
function value(string $sql, array $args = []): mixed {
    return query($sql, $args)->fetchColumn();
}
// Table and column names here are constants supplied by the application.
function add(string $table, array $fields): int {
    global $db;
    $names = implode(',', array_keys($fields));
    query("INSERT INTO $table ($names) VALUES (".implode(',',array_fill(0,count($fields),'?')).')',array_values($fields));
    return (int)$db->lastInsertId();
}
// PHP 8.3 PDO SQLite does not track a manually issued BEGIN IMMEDIATE.
// Start through PDO and reserve the writer before any read using a zero-row
// update. This keeps inTransaction(), rollback and concurrent writers consistent.
function reserveSqliteWriter(PDO $db): void {
    $db->exec('UPDATE settings SET value=value WHERE 0');
}
// Standalone module commands own their transactions. A full migration has
// already acquired the installation lock and controls the single rollback.
function importModule(callable $fn,bool $preview): mixed {
    global $db;
    if (!$preview && PHP_SAPI==='cli' && class_exists('InvisionMigration',false) && InvisionMigration::joining()) {
        ensure($db->inTransaction(),'Missing outer import transaction.',500);
        return $fn();
    }
    return atomic($fn,$preview);
}
function atomic(callable $fn, bool $preview = false): mixed {
    global $db;
    $server=isServerDb($db);
    $db->beginTransaction();
    try {
        if (!$server) reserveSqliteWriter($db);
        // Use one row per installation to serialize decisions such as the
        // final inventory check, while ordinary reads remain concurrent.
        if ($server) ensure($db->query('SELECT id FROM cx_install WHERE id=1 FOR UPDATE')->fetchColumn(),'Missing installation lock.',503);
        $result = $fn();
        if ($preview) $db->rollBack(); else $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        nativeStorageFinish(false);
        throw $e;
    }
    nativeStorageFinish(!$preview);
    return $result;
}
// Batch frequently repeated presentation reads for one HTML response only.
// Exclude access rules, sessions, moderation, extensions and cache revisions.
function primeDisplaySettings(): void {
    global $db,$displaySettings;
    if (PHP_SAPI==='cli' || $db->inTransaction() || ($_SERVER['REQUEST_METHOD']??'')!=='GET') return;
    $keys=['title','intro','zone','posts_per_page','topic_lock_days','default_theme','announcement','friendly_urls',
        'task_modes','online_minutes','seo_url','seo_description','seo_structured','seo_snippets','social_links',
        'navigation','imported_navigation','custom_more','sidebar_blocks','similar_topics','embed_youtube'];
    $values=array_fill_keys($keys,null);
    $slots=implode(',',array_fill(0,count($keys),'?'));
    foreach (rows("SELECT name,value FROM settings WHERE name IN ($slots)",$keys) as $row)
        $values[$row['name']]=(string)$row['value'];
    $displaySettings=[$db,$values];
}
function setting(string $key, string $fallback = ''): string {
    global $db,$displaySettings;
    if (isset($displaySettings) && $displaySettings[0]===$db && array_key_exists($key,$displaySettings[1]) && !$db->inTransaction())
        return $displaySettings[1][$key]??$fallback;
    $v = value('SELECT value FROM settings WHERE name=?',[$key]);
    return $v === false ? $fallback : (string)$v;
}
function configure(string $key,string $val): void {
    $GLOBALS['displaySettings']=null;
    query('INSERT OR REPLACE INTO settings(name,value) VALUES(?,?)',[$key,$val]);
}
function passwordFor(#[SensitiveParameter] string $password): string {
    // Ignore invisible edge padding when checking strength. Hash the original
    // value so that spaces in a valid passphrase remain significant at login.
    ensure(strlen($password)<=512 && mb_check_encoding($password,'UTF-8'),'Use a UTF-8 passphrase up to 512 bytes.');
    $core=preg_replace('/^[\p{Z}\p{Cc}\p{Cf}]+|[\p{Z}\p{Cc}\p{Cf}]+$/uD','',$password);
    ensure(is_string($core) && mb_strlen($core)>=15,'Use at least 15 characters, excluding leading and trailing whitespace.');
    $flat=mb_strtolower($core);
    ensure(!preg_match('/^(.{1,6})\\1+$/uD',$flat) && !in_array($flat,['123456789012345','1234567890123456','password123456789','qwertyuiopasdfghjkl','letmein123456789','communityex12345','correct horse battery staple'],true),
        'Choose a less predictable password or a unique passphrase.');
    return password_hash($password, PASSWORD_ARGON2ID);
}
function validName(string $name): bool {
    return (bool)preg_match('/^[\pL\pN][\pL\pN._ -]{1,39}$/uD',$name);
}
function emailFor(string $mail): string {
    ensure(strlen($mail)<=254 && filter_var($mail,FILTER_VALIDATE_EMAIL), 'Enter a valid email address.');
    return strtolower($mail);
}
// Content-addressed blocks keep duplicate attachments cheap and bound memory for large media.
function putObject(string $kind,int $ref,string $name,$stream,int $bytes,string $digest): int {
    global $db;
    ensure(in_array($kind,['post','message','download','avatar'],true),'Unsupported file association.');
    $name=trim(preg_replace('/[\x00-\x1f\x7f]/','',basename(str_replace('\\','/',$name))));
    ensure($name!=='' && strlen($name)<=1024,'Invalid attachment name.');
    ensure($bytes>=0 && preg_match('/^[0-9a-f]{64}$/D',$digest),'Invalid file metadata.');
    $new=query('INSERT OR IGNORE INTO objects(digest,bytes) VALUES(?,?)',[$digest,$bytes])->rowCount();
    if ($new) {
        $sum=hash_init('sha256');
        $stmt=$db->prepare('INSERT INTO chunks VALUES(?,?,?)');
        $size=$seq=0;
        while (!feof($stream)) {
            $data=fread($stream,1048576);
            ensure($data!==false,'Cannot read attachment.');
            if ($data==='') break;
            $size+=strlen($data);
            hash_update($sum,$data);
            $stmt->bindValue(1,$digest);
            $stmt->bindValue(2,$seq++,PDO::PARAM_INT);
            $stmt->bindValue(3,$data,PDO::PARAM_LOB);
            $stmt->execute();
        }
        ensure(hash_equals($digest,hash_final($sum)) && $size===$bytes,'Attachment checksum or size mismatch.');
    } else ensure($bytes===(int)value('SELECT bytes FROM objects WHERE digest=?',[$digest]),'Duplicate size mismatch.');
    return add('files',[$kind=>$ref,'name'=>$name,'bytes'=>$bytes,'digest'=>$digest]);
}
function putFile(int $post,string $name,string $bytes): int {
    $stream=fopen('php://temp','w+b');
    try {
        fwrite($stream,$bytes);
        rewind($stream);
        return putObject('post',$post,$name,$stream,strlen($bytes),hash('sha256',$bytes));
    } finally {fclose($stream);}
}
function collectionsFor(?array $user): array {
    $items=array_column(rows('SELECT * FROM collections ORDER BY name'),null,'id');
    $out=[];
    $gates=[];
    if (($user['role']??'')!=='admin') {
        foreach (rows('SELECT collection,team FROM collection_groups') as $g) $gates[$g['collection']][]=$g['team'];
    }
    $groups=$user && $gates?array_column(rows('SELECT team FROM membership WHERE user=?',[$user['id']]),'team'):[];
    foreach ($items as $id=>$item) {
        $seen=[];
        while ($item) {
            if (isset($seen[$item['id']]) || !canSee($item,$user,[],[])) continue 2;
            if (isset($gates[$item['id']]) && !array_intersect($groups,$gates[$item['id']])) continue 2;
            $seen[$item['id']]=1;
            if ($item['parent']!==null && !isset($items[$item['parent']])) continue 2;
            $item=$item['parent'] ? ($items[$item['parent']]??null) : null;
        }
        $out[$id]=$items[$id];
    }
    return $out;
}
// Only carry a numeric listing ID through authentication. The listing checks
// the new viewer's permissions again and never starts a transfer on login.
function returnDownloadId(mixed $value): int {
    return is_string($value) && preg_match('/^[1-9][0-9]{0,15}$/D',$value)?(int)$value:0;
}
function sourcePackageGroups(int $category): array {
    $allowed=json_decode(setting('source_packages_'.$category,'[]'),true);
    if (!is_array($allowed) || !array_is_list($allowed)) return [];
    foreach ($allowed as $group) if (!is_int($group) || $group<1) return [];
    return $allowed;
}
// Restoring a catalogue listing is separate from releasing its packages.
// Keep this check on both the detail page and direct file/preview endpoints.
function listingOnly(int $download): bool {
    $category=value('SELECT collection FROM downloads WHERE id=?',[$download]);
    global $me;
    if (!$category || setting('imported_catalog_'.$category)!=='listings') return false;
    if (!$me || !empty($me['blocked'])) return true;
    $allowed=sourcePackageGroups((int)$category);
    if (!$allowed) return true;
    $groups=array_column(rows('SELECT team FROM membership WHERE user=?',[$me['id']]),'team');
    return !array_intersect($groups,$allowed);
}
function openingPostId(int $topic): int {
    return (int)value('SELECT id FROM posts WHERE topic=? ORDER BY created,id LIMIT 1',[$topic]);
}
// A forum must still be visible. Older permission records inherit normal
// attachment access until an administrator chooses a narrower audience.
function forumAttachmentAllowed(int $board,bool $upload=false): bool {
    global $boards;
    return isset($boards[$board]) && ($boards[$board][$upload?'can_attach':'can_download']??true);
}
function fileFor(int $id): array {
    global $me,$admin;
    $f=one('SELECT * FROM files WHERE id=?',[$id]);
    ensure($f,'File unavailable.',404);
    if ($f['post']) {
        $post=post($f['post']);
        ensure(forumAttachmentAllowed((int)$post['board']),'File unavailable.',404);
    }
    elseif ($f['message']) threadFor((int)value('SELECT thread FROM messages WHERE id=?',[$f['message']]));
    elseif ($f['avatar']) {
        $member=(int)$f['avatar'];
        ensure(profileAvatarAllowed($member,$id) && ($admin || $member===($me['id']??0)
            || value('SELECT 1 FROM users WHERE id=? AND listed=1 AND blocked=0',[$member])
            || (($GLOBALS['route']??'')==='preview' && !$f['digest'] && profileAvatarFile($member)===$id
                && importedPortraitVisible($member))),'File unavailable.',404);
    }
    elseif ($f['download']) {
        $d=one('SELECT * FROM downloads WHERE id=?',[$f['download']]);
        ensure($d && $d['hidden']!==4 && isset(collectionsFor($me)[$d['collection']]) && ($admin || (!$d['hidden'] && !$d['paid'])),'File unavailable.',404);
        if (!$admin && listingOnly($f['download']))
            ensure(($GLOBALS['route']??'')==='preview' && value("SELECT 1 FROM media WHERE file=? AND root='screenshots'",[$id]),'File unavailable.',404);
    } else throw new Problem('File unavailable.',404);
    return $f;
}
function boardTree(): array {
    return array_column(rows('SELECT * FROM boards ORDER BY position,id'),null,'id');
}
function canSee(array $b, ?array $user, array $memberships, array $grants): bool {
    if (($user['role']??'')==='admin') return true;
    return match ($b['access']) {
        'public'=>true, 'members'=>!!$user,
        'groups'=>!!array_intersect($memberships,$grants[$b['id']]??[]),
        default=>false
    };
}
// Apply the most restrictive audience in the path. A broken tree is never public.
function accessible(?array $user): array {
    $tree = boardTree();
    $groups = $user ? array_column(rows('SELECT team FROM membership WHERE user=?',[$user['id']]),'team') : [];
    $rules=array_column(rows("SELECT name,value FROM settings WHERE name IN ('source_board_writes','forum_permissions')"),'value','name');
    $writes=json_decode($rules['source_board_writes']??'{}',true,8,JSON_THROW_ON_ERROR);
    $local=json_decode($rules['forum_permissions']??'{}',true,8,JSON_THROW_ON_ERROR);
    ensure(is_array($writes) && is_array($local),'Invalid forum permissions.',503);
    $grants = [];
    foreach (rows('SELECT * FROM grants') as $row) $grants[$row['board']][] = $row['team'];
    $out = [];
    foreach ($tree as $id=>$node) {
        $visited = [];
        for ($cur=$node; ; $cur=$tree[$cur['parent']]) {
            if (isset($visited[$cur['id']]) || !canSee($cur,$user,$groups,$grants)) continue 2;
            $visited[$cur['id']] = true;
            if ($cur['parent']===null) break;
            if (!isset($tree[$cur['parent']])) continue 2;
        }
        if (($user['role']??'')!=='admin' && (isset($writes[$id]) || isset($local[$id]))) {
            // Local rules are sparse. Clearing an override restores the source
            // rule. No action can bypass the read checks on this entire path.
            $permissions=($local[$id]??[])+($writes[$id]??[]);
            foreach (['new'=>'can_start','reply'=>'can_reply','attach'=>'can_attach','download'=>'can_download'] as $key=>$field) {
                if (!array_key_exists($key,$permissions)) continue;
                $rule=$permissions[$key];
                $node[$field]=($key==='download' && $rule==='public') || ($user &&
                    ($rule==='members' || (is_array($rule) && (bool)array_intersect($groups,$rule))));
            }
        }
        $out[$id]=$node;
    }
    return $out;
}
function updateTopic(int $id): void {
    query('UPDATE topics SET updated=COALESCE((SELECT MAX(created) FROM posts WHERE topic=? AND hidden=0),created) WHERE id=?',[$id,$id]);
}
function audit(int $actor, string $event): void {
    $id=add('audit',['actor'=>$actor,'event'=>$event,'created'=>time()]);
    Assurance::event('admin-record',$actor,$id,'ok',Assurance::recordDigest('audit',$id));
}
function verifyDatabase(): void {
    global $db;
    if (isServerDb($db)) {
        ensure(databaseSchemaVersion($db)===DATABASE_SCHEMA_VERSION && (!isMysql($db) || value('SELECT @@SESSION.foreign_key_checks')==1),
            'Server schema or constraint checks failed.',503);
    } else ensure(value('PRAGMA integrity_check')==='ok' && !one('PRAGMA foreign_key_check'),'Database integrity check failed.');
    ensure(count(accessible(['role'=>'admin','id'=>0])) === count(boardTree()),'Forum hierarchy has a cycle or missing parent.');
    ensure(!one('SELECT t.id FROM topics t WHERE NOT EXISTS(SELECT 1 FROM posts p WHERE p.topic=t.id) LIMIT 1'),'A topic has no posts. Check the source export.');
}

// Run before resolving the viewer. The common case is an indexed read with no
// writer lock. Check again under the writer lock so a renewal always wins.
function expireTimedBans(): void {
    $now=time();
    if (!value('SELECT 1 FROM timed_bans WHERE expires<=? LIMIT 1',[$now])) return;
    atomic(static function() use ($now): void {
        foreach (rows('SELECT user FROM timed_bans WHERE expires<=? ORDER BY expires,user',[$now]) as $timer) {
            $id=$timer['user'];
            // The blocked-column trigger consumes this timer. Never grant
            // access to the owner or to a newly promoted administrator.
            $changed=query("UPDATE users SET blocked=0,version=version+1
                WHERE id=? AND id>1 AND role IN ('member','moderator') AND blocked=1",[$id])->rowCount();
            if (!$changed) {
                query('DELETE FROM timed_bans WHERE user=?',[$id]);
                continue;
            }
            query('DELETE FROM activation_requests WHERE user=?',[$id]);
            $log=add('audit',['actor'=>null,'event'=>"Timed ban expired for account #$id",'created'=>$now]);
            Assurance::event('admin-record',0,$log,'ok',Assurance::recordDigest('audit',$log));
        }
    });
}
