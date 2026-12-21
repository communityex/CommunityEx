<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404); exit;}
require_once __DIR__.'/SearchIndex.php';
require_once __DIR__.'/SmfLegacyLogin.php';

function searchIndexTests(string $dir): void {
    global $db;
    $old=$db??null;
    $local=getenv('CX_LOCAL_ONLY');
    try {
        $db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $db->exec("PRAGMA trusted_schema=OFF;
            CREATE TABLE settings(name TEXT PRIMARY KEY,value TEXT);
            CREATE TABLE posts(id INTEGER PRIMARY KEY,topic INTEGER,body TEXT,hidden INTEGER DEFAULT 0);
            CREATE TABLE users(id INTEGER PRIMARY KEY,password TEXT,version INTEGER,blocked INTEGER);");
        putenv('CX_LOCAL_ONLY=1');
        $name='Example'; $password='Synthetic migration test!';
        $record=SmfLegacyLogin::wrap(9,$name,sha1(strtolower($name).$password));
        query('INSERT INTO users VALUES(9,?,1,0)',[$record]);
        $user=['id'=>9,'blocked'=>0,'password'=>$record,'version'=>1];
        check(!SmfLegacyLogin::exchange($user,'incorrect') && !SmfLegacyLogin::verify(11,$record,$password),'verifier bound to account');
        check(!SmfLegacyLogin::exchange(['blocked'=>1]+$user,$password) &&
            !SmfLegacyLogin::exchange(['version'=>2]+$user,$password),'reject blocked and stale accounts');
        check(SmfLegacyLogin::exchange($user,$password),'exchange eligible verifier');
        $native=value('SELECT password FROM users WHERE id=9');
        check(password_verify($password,$native) && str_starts_with($native,'$argon2id$') &&
            !SmfLegacyLogin::exchange($user,$password),'one-time conversion');
        putenv('CX_LOCAL_ONLY=0');
        check(!SmfLegacyLogin::verify(9,$record,$password),'local migration only');

        check(!SearchIndex::available($db),'unindexed database');
        if (version_compare((string)value('SELECT sqlite_version()'),'3.43.0','<') ||
            !value("SELECT sqlite_compileoption_used('ENABLE_FTS5')")) {
            rejects(fn()=>SearchIndex::rebuild(true),'FTS5');
            return;
        }
        query("INSERT INTO posts(topic,body) VALUES (1,?),(2,'games'),(2,'hidden data'),(3,'sample text')",
            ['GAMEs Demo% Foo_🏁 ! (MATCH OR "hello") End']);
        query('INSERT INTO posts(topic,body) VALUES (1,?),(3,?)',[
            'Réaliste, 日本語検索, 🎮🎮🎮, مرحبا, 💾🐈👁️, María %_! "Jalapeño" école',
            'separate 日本語話者 and réalité on the next line']);
        query('UPDATE posts SET hidden=1 WHERE id=3');
        SearchIndex::rebuild(true);
        $verify=static function()use($db): void {
            check(!value('PRAGMA trusted_schema') && SearchIndex::available($db),'no relaxation of SQLite security');
            foreach (['fo','éë','🎮🎮','日本',"x\u{FFFD}y","x\u{FFFE}y","x\u{FFFF}y","ab\0c","bad\xFF"] as $short)
                check(SearchIndex::phrase($short)===null,'short, ambiguous or invalid input bypasses FTS');
            foreach (['demo%','oo_','%__','! (','games','   ','"he','OR "','"hello"','(MATCH OR','hidden','newly','sample','% or 1=1',' NOT ','End','delete',
                      'réaliste','RÉALISTE','日本語','日本語検索','🎮🎮🎮','مرحبا','💾🐈👁️','María %_!','"Jalapeño"','éco','éco'] as $q) {
                check(SearchIndex::phrase($q)!==null,'eligible phrase uses the index');
                $a=rows('SELECT p.id FROM cx_post_terms f JOIN posts p ON f.rowid=p.id WHERE cx_post_terms MATCH ? AND p.hidden=0 ORDER BY p.id',[SearchIndex::phrase($q)]);
                $b=rows('SELECT id FROM posts WHERE hidden=0 AND instr(lower(body),lower(?)) ORDER BY id',[$q]);
                $c=rows("SELECT id FROM posts WHERE hidden=0 AND body LIKE ? ESCAPE '!' ORDER BY id",
                    ['%'.strtr($q,['!'=>'!!','%'=>'!%','_'=>'!_']).'%']);
                check($a===$b && $a===$c,'literal search parity with both unindexed paths');
            }
        };
        $verify();
        $edit=static function() use($db,$verify): void {
            $db->exec("UPDATE posts SET hidden=1 WHERE id=1;UPDATE posts SET hidden=0 WHERE id=3;
                UPDATE posts SET body='newly' WHERE id=2;DELETE FROM posts WHERE id=4;
                INSERT INTO posts(topic,body) VALUES(4,'newly created')");
            $verify();
        };
        atomic($edit,true);
        $verify();
        atomic($edit);
        SearchIndex::rebuild(false);
        check(!SearchIndex::available($db),'remove optional index');
    } finally {
        $db=$old;
        putenv($local===false?'CX_LOCAL_ONLY':'CX_LOCAL_ONLY='.$local);
    }
}
