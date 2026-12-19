<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function mysqlWritesTests(): void {
    global $db;
    check(isMysql($db),'MySQL write tests require an InnoDB installation');
    rejects(fn()=>MysqlWrites::translate('INSERT OR IGNORE INTO membership(user,team) VALUES(?,?),(?,?)'),
        'single-row duplicate handling');
    rejects(fn()=>MysqlWrites::translate('INSERT OR IGNORE INTO membership(user,team) SELECT id,1 FROM users'),
        'single-row duplicate handling');
    rejects(fn()=>MysqlWrites::translate('INSERT INTO profile_identity(member,avatar_file) VALUES(?,?)
        ON CONFLICT(member) DO UPDATE SET avatar_file=excluded.avatar_file'),'Unsupported upsert');
    $member=(int)value("SELECT id FROM users WHERE role='admin'");
    $topic=(int)value('SELECT min(id) FROM topics');
    $post=(int)value('SELECT min(id) FROM posts');
    $team=(int)value('SELECT min(id) FROM teams');
    $listing=(int)value('SELECT min(id) FROM downloads');
    check(min($member,$topic,$post,$team,$listing)>0,'write fixture references');
    $key=hash('sha256','transactional limit test');
    check(MysqlWrites::countLimit($key,10,40)===['hits'=>1,'expires'=>40],'first request starts a window');
    check(MysqlWrites::countLimit($key,30,60)===['hits'=>2,'expires'=>40],'repeated requests keep the original window');
    check(MysqlWrites::countLimit($key,40,70)===['hits'=>1,'expires'=>70],'counter expires at the boundary');
    atomic(static function() use($db,$key,$member,$topic,$post,$team,$listing) {
        check(MysqlWrites::countLimit($key,50,80,true)===['hits'=>2,'expires'=>80],'daily publication window');
        $online="INSERT INTO limits(bucket,hits,expires)
            SELECT ?,1,? WHERE (SELECT COUNT(*) FROM limits WHERE bucket GLOB 'online:*')<2
            ON CONFLICT(bucket) DO UPDATE SET expires=excluded.expires";
        foreach (['first'=>11,'second'=>22,'third'=>33] as $name=>$expires) {
            query($online,['online:'.$name,$expires]);
            if ($name==='first') query($online,['online:first',12]);
        }
        check(value("SELECT expires FROM limits WHERE bucket='online:first'")===12
            && !value("SELECT 1 FROM limits WHERE bucket='online:third'"),'guest presence refresh and cap');
        $stmt=$db->prepare('INSERT OR IGNORE INTO membership(user,team,main) VALUES(?,?,?)');
        $stmt->execute([$member,$team,0]);
        check($stmt->rowCount()===1,'first membership inserted');
        $stmt->execute([$member,$team,1]);
        check($stmt->rowCount()===0 && !value('SELECT main FROM membership WHERE user=? AND team=?',[$member,$team]),
            'duplicate membership leaves the first row intact');
        $refused=false;
        try {$stmt->execute([$member,-99,0]);}
        catch (PDOException $e) {$refused=($e->errorInfo[1]??0)===1452;}
        check($refused,'duplicate handling preserves foreign key errors');
        $group=add('teams',['name'=>'Follow-up group']);
        $stmt->execute([$member,$group,0]);
        check($stmt->rowCount()===1,'reused statement reports the new insert');
        $read='INSERT INTO reads(topic,user,last_post) VALUES(?,?,?) ON CONFLICT(topic,user) DO UPDATE SET last_post=max(last_post,excluded.last_post)';
        foreach ([1,8,3] as $pos) query($read,[$topic,$member,$pos]);
        check(value('SELECT last_post FROM reads WHERE topic=? AND user=?',[$topic,$member])===8,'read marker never moves backwards');
        $report='INSERT OR REPLACE INTO flags(post,user,reason) VALUES(?,?,?)';
        query($report,[$post,$member,'First report']);
        query('UPDATE flags SET closed=1 WHERE post=? AND user=?',[$post,$member]);
        query($report,[$post,$member,'Second report']);
        check(one('SELECT reason,closed FROM flags WHERE post=? AND user=?',[$post,$member])===['reason'=>'Second report','closed'=>0],
            'report replacement reopens a closed case');
        $usage='INSERT INTO member_upload_usage(member,day,bytes) VALUES(?,?,?)
            ON CONFLICT(member) DO UPDATE SET day=excluded.day,bytes=excluded.bytes';
        query($usage,[$member,1,8]);
        query($usage,[$member,2,5]);
        check(one('SELECT day,bytes FROM member_upload_usage WHERE member=?',[$member])===['day'=>2,'bytes'=>5],
            'daily upload usage replaces the previous day');
        $history='INSERT INTO download_daily(download,day,hits) VALUES(?,?,?)
            ON CONFLICT(download,day) DO UPDATE SET hits=download_daily.hits+excluded.hits';
        query($history,[$listing,35,2]);
        query($history,[$listing,35,3]);
        check(value('SELECT hits FROM download_daily WHERE download=? AND day=35',[$listing])===5,'daily counts are additive');
        require_once __DIR__.'/DownloadFollows.php';
        recordDownloadEdit($listing,false,true,false);
        recordDownloadEdit($listing,true,false,true);
        recordDownloadEdit($listing,false,true,true);
        check(one('SELECT revision,version_edit,details_edit,package_edit FROM download_changes WHERE download=?',[$listing])===
            ['revision'=>3,'version_edit'=>2,'details_edit'=>3,'package_edit'=>3],'watcher revisions use the old value once');
        check(value('SELECT count(*) FROM notification_edits WHERE download=?',[$listing])===1,'one high-water mark per listing');
    },true);
    check(one('SELECT hits,expires FROM limits WHERE bucket=?',[$key])===['hits'=>1,'expires'=>70],'outer rollback restores quota');
    check(!value('SELECT count(*) FROM notification_edits WHERE download=?',[$listing]),'rollback includes trigger changes');
    query('DELETE FROM limits WHERE bucket=?',[$key]);
}
