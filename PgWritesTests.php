<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// Called only by the isolated database suite. PostgreSQL aborts the current
// transaction on a constraint error, so delimit each expected failure.
function pgTestConstraint(string $sql,array $values,string $state,string $label): void {
    global $db;
    $db->exec('SAVEPOINT test_constraint');
    $result=null;
    try {query($sql,$values);}
    catch (PDOException $e) {$result=$e->getCode();}
    $db->exec('ROLLBACK TO SAVEPOINT test_constraint');
    $db->exec('RELEASE SAVEPOINT test_constraint');
    check($result===$state,$label);
}

function pgTestBinary(int $post): void {
    global $db;
    // Exercise the real attachment path across the 1 MiB chunk boundary.
    $bytes=str_repeat(implode('',array_map('chr',range(0,255))),4096)."\x00\xff'\\";
    $digest=hash('sha256',$bytes);
    $start=value('SELECT database_bytes FROM storage_budget WHERE id=1');
    $first=putFile($post,'example.bin',$bytes);
    $second=putFile($post,'copy.bin',$bytes);
    check($second>$first && value('SELECT count(*) FROM files WHERE digest=?',[$digest])===2,
        'distinct generated file IDs with shared content');
    check(value('SELECT database_bytes FROM storage_budget WHERE id=1')===$start+strlen($bytes),
        'duplicate content charged once');
    $parts=rows('SELECT content FROM chunks WHERE digest=? ORDER BY seq',[$digest]);
    check(count($parts)===2 && implode('',array_column($parts,'content'))===$bytes,'binary fetchAll preserves bytes');
    check(value('SELECT content FROM chunks WHERE digest=? AND seq=1',[$digest])===substr($bytes,1048576),
        'binary fetchColumn preserves nulls and non-UTF8 data');
    $sum=hash_init('sha256');
    foreach (query('SELECT content FROM chunks WHERE digest=? ORDER BY seq',[$digest]) as $part)
        hash_update($sum,$part['content']);
    check(hash_final($sum)===$digest,'streamed attachment checksum');

    $album=add('gallery_albums',['title'=>'Binary fixtures','created'=>1,'updated'=>1]);
    $photo=substr($bytes,0,256);
    $thumb=substr($bytes,-4);
    $start=value('SELECT gallery_bytes FROM storage_budget WHERE id=1');
    $st=$db->prepare("INSERT INTO gallery_images(album,created,updated,width,height,mime,bytes,photo,thumb)
        VALUES(?,1,2,8,8,'image/png',?,?,?)");
    $st->bindValue(1,$album,PDO::PARAM_INT);
    $st->bindValue(2,strlen($photo),PDO::PARAM_INT);
    $st->bindValue(3,$photo,PDO::PARAM_LOB);
    $st->bindValue(4,$thumb,PDO::PARAM_LOB);
    $st->execute();
    $image=(int)$db->lastInsertId();
    check($image>0 && one('SELECT photo,thumb FROM gallery_images WHERE id=?',[$image])===['photo'=>$photo,'thumb'=>$thumb],
        'gallery reads both binary columns by generated ID');
    check(value('SELECT gallery_bytes FROM storage_budget WHERE id=1')===$start+strlen($photo)+strlen($thumb),
        'gallery trigger counts both binary columns');
    pgTestConstraint('UPDATE gallery_images SET bytes=bytes+1 WHERE id=?',[$image],'23514','mismatched image size rejected');
    query('DELETE FROM gallery_images WHERE id=?',[$image]);
    check(value('SELECT gallery_bytes FROM storage_budget WHERE id=1')===$start,'delete restores the gallery budget');
}

function pgWritesTests(): void {
    global $db;
    check(isPgsql($db),'PostgreSQL adapter is active');
    $other=DatabaseConfig::open(dataDir());
    $member=value("SELECT id FROM users WHERE role='admin'");
    $topic=value('SELECT min(id) FROM topics');
    $post=value('SELECT min(id) FROM posts');
    $listing=value('SELECT min(id) FROM downloads');
    $budget=one('SELECT * FROM storage_budget WHERE id=1');
    $name='Case É'.bin2hex(random_bytes(8));
    $key=hash('sha256',$name);
    $lookup=$other->prepare('SELECT count(*) FROM users WHERE name=?');
    $id=atomic(static function() use($db,$other,$lookup,$name,$key,$member,$topic,$post,$listing) {
        $id=add('users',['name'=>$name,'joined'=>1,'email'=>'mixed@example.test']);
        $row=one('SELECT * FROM users WHERE name=?',[strtolower($name)]);
        check($row['id']===$id && !isset($row['cx_name'],$row['cx_email']),'generated lookup keys stay internal');
        check(value('SELECT id FROM users WHERE email=?',['MIXED@EXAMPLE.TEST'])===$id,'case-insensitive email lookup');
        pgTestConstraint('INSERT INTO users(name,joined) VALUES(?,1)',[strtolower($name)],'23505','duplicate account name refused');
        pgTestConstraint('INSERT INTO users(name,email,joined) VALUES(?,?,1)',['Other','MIXED@EXAMPLE.TEST'],'23505',
            'duplicate mailbox refused');
        $next=add('users',['name'=>str_replace('É','é',$name),'joined'=>1]);
        check($next>$id,'ASCII case folding preserves distinct accented names');
        $lookup->execute([$name]);
        check($lookup->fetchColumn()===0,'second connection cannot read uncommitted members');
        $locked=false;
        try {$other->query('SELECT id FROM cx_install WHERE id=1 FOR UPDATE NOWAIT');}
        catch (PDOException $e) {$locked=$e->getCode()==='55P03';}
        check($locked,'simultaneous writer cannot take the installation lock');

        $group=$db->prepare('INSERT INTO teams(name) VALUES(?)');
        $group->execute(['Group one']);
        $first=(int)$db->lastInsertId();
        $group->execute(['Group two']);
        $second=(int)$db->lastInsertId();
        check($second>$first && value('SELECT name FROM teams WHERE id=?',[$second])==='Group two',
            'reused insert statement returns its own generated ID');
        $join='INSERT OR IGNORE INTO membership(user,team,main) VALUES(?,?,?)';
        check(query($join,[$id,$second,1])->rowCount()===1 && query($join,[$id,$second,0])->rowCount()===0,
            'duplicate membership does not replace the primary group');
        pgTestConstraint($join,[$id,-99,0],'23503','duplicate policy still enforces foreign keys');

        $limit='INSERT INTO limits(bucket,hits,expires) VALUES(?,1,?)
            ON CONFLICT(bucket) DO UPDATE SET hits=CASE WHEN expires<=? THEN 1 ELSE hits+1 END,
            expires=CASE WHEN expires<=? THEN excluded.expires ELSE expires END RETURNING hits,expires';
        check(one($limit,[$key,40,10,10])===['hits'=>1,'expires'=>40],'explicit returning keeps the first counter row');
        check(one($limit,[$key,60,20,20])===['hits'=>2,'expires'=>40],'counter keeps the original window');
        check(one($limit,[$key,80,40,40])===['hits'=>1,'expires'=>80],'counter resets at expiry');
        $read='INSERT INTO reads(topic,user,last_post) VALUES(?,?,?)
            ON CONFLICT(topic,user) DO UPDATE SET last_post=max(last_post,excluded.last_post)';
        foreach ([1,8,3] as $last) query($read,[$topic,$member,$last]);
        check(value('SELECT last_post FROM reads WHERE topic=? AND user=?',[$topic,$member])===8,'read marker never moves backwards');
        require_once __DIR__.'/DownloadFollows.php';
        recordDownloadEdit($listing,false,true,false);
        $seq=value('SELECT seq FROM notification_edits WHERE download=?',[$listing]);
        recordDownloadEdit($listing,true,false,true);
        check(value('SELECT seq FROM notification_edits WHERE download=?',[$listing])>$seq
            && value('SELECT count(*) FROM notification_edits WHERE download=?',[$listing])===1,
            'second edit replaces the notification cursor');
        check(one('SELECT revision,version_edit,details_edit,package_edit FROM download_changes WHERE download=?',[$listing])===
            ['revision'=>2,'version_edit'=>2,'details_edit'=>1,'package_edit'=>2],'revision upsert preserves prior edit fields');
        pgTestBinary($post);
        return $id;
    },true);
    check(!value('SELECT 1 FROM users WHERE id=?',[$id]) && !value('SELECT 1 FROM limits WHERE bucket=?',[$key]),
        'preview rolls back member and quota changes');
    check(one('SELECT * FROM storage_budget WHERE id=1')===$budget
        && !value('SELECT 1 FROM notification_edits WHERE download=?',[$listing]),'rollback includes trigger effects');
    $other->beginTransaction();
    try {
        check($other->query('SELECT id FROM cx_install WHERE id=1 FOR UPDATE NOWAIT')->fetchColumn()===1,
            'rollback releases the installation lock');
    } finally {$other->rollBack();}

    $failed=false;
    try {
        atomic(static function() use($key) {
            query('INSERT INTO limits(bucket,hits,expires) VALUES(?,1,10)',[$key]);
            query('INSERT INTO limits(bucket,hits,expires) VALUES(?,2,20)',[$key]);
        });
    } catch (PDOException $e) {$failed=$e->getCode()==='23505';}
    check($failed && !$db->inTransaction() && !value('SELECT 1 FROM limits WHERE bucket=?',[$key]),
        'constraint failure rolls back the whole operation and leaves the connection usable');
}
