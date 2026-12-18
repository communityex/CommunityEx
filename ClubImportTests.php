<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function clubImportTests(string $dir): void {
    global $db;
    require_once __DIR__.'/ClubImport.php';
    $previous=$db??null;
    try {
        $db=connect(true,$dir.'/club-import.sqlite');
        add('users',['name'=>'Site administrator','role'=>'admin','joined'=>1]);
        $legacy=static function(string $kind,int $source,int $local,array $data=[]): void {
            add('legacy',['kind'=>$kind,'source_id'=>(string)$source,'local_id'=>$local,
                'original'=>json_encode($data,JSON_THROW_ON_ERROR)]);
        };
        $history=static function(string $dataset,int $item,array $data): void {
            add('history',['dataset'=>$dataset,'item'=>(string)$item,'metadata'=>json_encode($data,JSON_THROW_ON_ERROR)]);
        };
        foreach ([99,23,70,31,40,60] as $source) {
            $local=add('users',['name'=>'Example '.$source,'joined'=>1]);
            $legacy('members',$source,$local);
        }
        $board=add('boards',['name'=>'Restricted club forum','access'=>'admin','readonly'=>1]);
        $legacy('forums',77,$board,['clubId'=>15]);
        add('source_acl',['board'=>$board,'visible'=>'*','readable'=>'*','restricted'=>1]);
        $topic=add('topics',['board'=>$board,'author'=>2,'title'=>'Original','created'=>3,'updated'=>3]);
        add('posts',['topic'=>$topic,'author'=>2,'body'=>'Unchanged','created'=>3]);
        $history('core_clubs',1,['id'=>'15','type'=>'open','owner'=>'99','name'=>'Workshop',
            'created'=>'1546300800','about'=>'<p>First</p><script>unwanted</script><p>Second</p>']);
        $history('core_clubs',2,['id'=>42,'type'=>'private','owner'=>1,'name'=>'Reading group']);
        $i=0;
        foreach ([99=>'leader',23=>'moderator',70=>'invited',31=>'member',40=>'banned',60=>'unknown',1=>'member'] as $source=>$status) {
            $history('core_clubs_memberships',++$i,['club_id'=>'15','member_id'=>(string)$source,'status'=>$status,'joined'=>'1546300900']);
        }
        $history('core_clubs_members',1,['club_id'=>42,'member_id'=>23,'status'=>'member']);
        $history('core_clubs_members',2,['club_id'=>15,'member_id'=>40,'status'=>'member']);
        $preview=importClubs();
        check($preview['status']==='preview' && $preview['clubs']===2 && $preview['memberships']===7 &&
            $preview['board_links']===1 && $preview['inactive']===2 && $preview['blocked']===1 &&
            $preview['unmapped_memberships']===1 && $preview['duplicate_memberships']===1,'aggregate club preview');
        check(!value('SELECT count(*) FROM clubs') && !value('SELECT count(*) FROM club_members') &&
            !value('SELECT count(*) FROM club_forums') && !value('SELECT count(*) FROM audit'),'club preview rolls back');
        $history('core_clubs',3,['id'=>15,'name'=>'Duplicate']);
        rejects(fn()=>importClubs(true),'duplicate club');
        check(!value('SELECT count(*) FROM clubs'),'malformed import rolls back fully');
        query("DELETE FROM history WHERE dataset='core_clubs' AND item='3'");
        $report=importClubs(true);
        check($report['clubs']===2 && (int)value("SELECT count(*) FROM clubs WHERE archived=1 AND mode='private'")===2,
            'all clubs initially archived and private');
        $first=one('SELECT * FROM clubs WHERE source_id=15');
        check($first['source_owner']===2 && $first['source_type']==='open' && $first['description']==="First\nSecond"
            && $first['created']===1546300800,'source owner remap, sanitized text and date');
        check(value('SELECT source_owner FROM clubs WHERE source_id=42')===null,'unmapped owner cannot resolve to local account');
        check(!value("SELECT count(*) FROM club_members WHERE state='active' OR user=1") &&
            value("SELECT count(*) FROM club_members WHERE state='review'")===4 &&
            value("SELECT count(*) FROM users WHERE role<>'member'")===1,'no automatic membership or site roles');
        check(value('SELECT state FROM club_members WHERE club=? AND user=4',[$first['id']])==='inactive' &&
            value('SELECT state FROM club_members WHERE club=? AND user=6',[$first['id']])==='blocked',
            'invited records inactive and duplicate conflicts preserve ban');
        check(value('SELECT board FROM club_forums WHERE club=?',[$first['id']])===$board &&
            value('SELECT restricted FROM source_acl WHERE board=?',[$board])===1 &&
            !accessible(['role'=>'member','id'=>2]) && !value('SELECT count(*) FROM grants') &&
            value('SELECT body FROM posts')==='Unchanged' && !value('SELECT count(*) FROM club_posts'),
            'association preserves restrictions and existing discussions');
        query("UPDATE clubs SET archived=0,mode='approval',name='Reviewed' WHERE source_id=15");
        query("UPDATE club_members SET state='active' WHERE club=? AND user=2",[$first['id']]);
        $again=importClubs(true);
        check($again['already_staged']===2 && !$again['clubs'] && value('SELECT count(*) FROM audit')===1 &&
            value('SELECT name FROM clubs WHERE source_id=15')==='Reviewed' &&
            value("SELECT count(*) FROM club_members WHERE state='active'")===1,'repeat does not reset reviewed data');
        verifyDatabase();
        echo "Club history staging, private defaults, owner mapping and board isolation checks passed.\n";
    } finally {$db=$previous;}
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-club-import-'.bin2hex(random_bytes(12));
    ensure(mkdir($dir,0700),'Cannot create isolated club import fixture.');
    try {clubImportTests($dir);echo "PASS $checks assertions.\n";}
    finally {clearTestDir($dir);}
}
