<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404); exit;}

function performanceIndexTests(string $dir): void {
    $data=getenv('CX_DATA');
    $root=$dir.'/cx-indexes-'.bin2hex(random_bytes(10));
    ensure(mkdir($root,0700),'Cannot prepare index test.');
    try {
        putenv('CX_DATA='.$root);
        $db=connect(true);
        $extra=['cx_staff_board','cx_staff_thread','cx_post_visibility','cx_participant_inbox','cx_saved_by_member','cx_followed_by_member'];
        $ready=array_fill_keys(array_merge(['cx_users_activity','cx_downloads_author','cx_board_order'],$extra),'ready');
        $planned=array_fill_keys(array_keys($ready),'planned');
        check(DatabaseConfig::performanceIndexes($db)===$ready,'new installation includes all performance indexes');
        foreach ($extra as $index) $db->exec("DROP INDEX $index");
        $db->exec("INSERT INTO users(name,joined,seen,listed,blocked,public_stats) VALUES
            ('Visible',1,1000,1,0,1),('Unlisted',1,1000,0,0,1),('Blocked',1,1000,1,1,1),('Private',1,1000,1,0,0);
            INSERT INTO collections(name) VALUES('Restricted'),('Public');
            INSERT INTO downloads(author,collection,hidden,paid,title,description,created,updated) VALUES
            (1,1,0,0,'Restricted','',1,2),(1,2,1,0,'Hidden','',2,2),(1,2,0,1,'Paid','',3,3),(1,2,0,0,'Visible','',4,4);
            DROP INDEX cx_users_activity; DROP INDEX cx_downloads_author; DROP INDEX board_time;
            CREATE INDEX board_time ON topics(board,hidden,pinned DESC,updated DESC)");
        $db=null;
        $db=connect();
        $version=static fn()=>(int)$db->query('PRAGMA schema_version')->fetchColumn();
        $start=$version();
        check(DatabaseConfig::performanceIndexes($db)===$planned,'opening an existing database skips optional DDL');
        child(['performance-indexes']);
        check($version()===$start,'CLI preview leaves schema untouched');
        child(['performance-indexes','--apply']);
        $done=$version();
        check($done>$start && DatabaseConfig::performanceIndexes($db)===$ready,'CLI apply creates missing indexes');
        child(['performance-indexes','--apply']);
        check($version()===$done && databaseSchemaVersion($db)===DATABASE_SCHEMA_VERSION,'repeated apply does not change schema');
        $users='SELECT id FROM users WHERE '.visibleActivityScope(1001,true).' ORDER BY seen DESC,id DESC LIMIT 6';
        $downloads='SELECT id,created FROM downloads WHERE author=1 AND hidden=0 AND paid=0 AND collection IN (2)';
        foreach ([$users=>1,$downloads=>4] as $query=>$id) {
            check($db->query($query)->fetchAll(PDO::FETCH_COLUMN)===[$id],'visibility predicates remain effective');
        }
        $db->exec('DROP INDEX cx_users_activity; DROP INDEX cx_downloads_author; DROP INDEX cx_board_order;
            CREATE INDEX local_order ON topics(board,hidden,pinned,updated,id);
            CREATE INDEX local_members ON users(listed,blocked,public_stats,seen,id,name);
            CREATE INDEX local_downloads ON downloads(author,hidden,paid,collection,created,id)');
        check(DatabaseConfig::performanceIndexes($db,true)===$ready,'equivalent prefixes and reverse ordering recognized');
        foreach ($extra as $index) $db->exec("DROP INDEX $index");
        $db->exec('CREATE INDEX mixed_staff_posts ON posts(topic,created DESC,id);
            CREATE INDEX mixed_staff_topics ON topics(board,pinned DESC,updated,id DESC,hidden);
            CREATE INDEX partial_unread ON participants(user,seen,thread) WHERE seen=0');
        $db->exec('DROP INDEX local_members; DROP INDEX local_downloads; DROP INDEX local_order;
            CREATE INDEX mixed_topics ON topics(board,hidden,pinned DESC,updated DESC,id);
            CREATE INDEX mixed_order ON users(listed,blocked,public_stats,seen DESC,id);
            CREATE INDEX partial_only ON downloads(author,hidden,paid,collection,created,id) WHERE id<4;
            CREATE INDEX expression_key ON downloads(author,hidden,paid,abs(collection),created,id)');
        check(DatabaseConfig::performanceIndexes($db)===$planned,'partial, expression and mixed-order indexes do not qualify');
        $db->exec('CREATE INDEX cx_downloads_author ON downloads(updated)');
        rejects(fn()=>DatabaseConfig::performanceIndexes($db,true),'different definition');
        check(!$db->query("SELECT 1 FROM sqlite_master WHERE name='cx_users_activity'")->fetchColumn(),
            'check all names before applying any change');
        $db->exec('PRAGMA user_version=21');
        rejects(fn()=>connect(requireCurrent:true),'Complete the database upgrade');
        check(databaseSchemaVersion($db)===21,'maintenance cannot migrate an older database');
    } finally {
        unset($version,$db);
        putenv($data===false?'CX_DATA':'CX_DATA='.$data);
        clearTestDir($root);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    performanceIndexTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
