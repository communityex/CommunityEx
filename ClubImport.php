<?php
declare(strict_types=1);

require_once __DIR__.'/Import.php';

// Use the existing, allowlisted snapshot. A source member number must always
// resolve through legacy. It is never a local user ID or evidence of a role.
function clubSourceUser(int $source): ?int {
    if ($source<=0) return null;
    $id=value("SELECT u.id FROM legacy l JOIN users u ON u.id=l.local_id
        WHERE l.kind='members' AND l.source_id=? AND u.id<>1 AND u.role='member'",[(string)$source]);
    return $id===false?null:(int)$id;
}

function clubSourceText(mixed $input,int $size): string {
    if (!is_string($input)) return '';
    return mb_substr(str_replace("\0",'',plain($input)),0,$size);
}

function stageImportedClubs(): array {
    global $db;
    ensure($db->inTransaction(),'Import clubs in a database transaction.',500);
    $counts=['clubs'=>0,'already_staged'=>0,'memberships'=>0,'inactive'=>0,'blocked'=>0,
        'duplicate_memberships'=>0,'unmapped_memberships'=>0,'board_links'=>0,'unmapped_boards'=>0];
    $fresh=[];
    $seen=[];
    foreach (query("SELECT metadata FROM history WHERE dataset='core_clubs'") as $row) {
        $data=json_decode($row['metadata'],true,32,JSON_THROW_ON_ERROR);
        $source=asId($data['id']??0);
        ensure($source>0 && !isset($seen[$source]),'Invalid or duplicate club number in source history.');
        $seen[$source]=true;
        if (value('SELECT 1 FROM clubs WHERE source_id=?',[$source])) {
            $counts['already_staged']++;
            continue;
        }
        $created=max(0,(int)($data['created']??0));
        $fresh[$source]=add('clubs',[
            'name'=>clubSourceText($data['name']??'',120)?:'Imported club '.$source,
            'description'=>clubSourceText($data['about']??'',3000),
            'created'=>$created,'updated'=>$created,'archived'=>1,'mode'=>'private',
            'source_id'=>$source,'source_type'=>clubSourceText($data['type']??'',40),
            'source_owner'=>clubSourceUser(asId($data['owner']??null))
        ]);
        $counts['clubs']++;
    }
    if (!$fresh) return $counts;

    foreach (query("SELECT metadata FROM history WHERE dataset IN ('core_clubs_memberships','core_clubs_members')") as $row) {
        $data=json_decode($row['metadata'],true,32,JSON_THROW_ON_ERROR);
        $source=asId($data['club_id']??0);
        if (isset($seen[$source]) && !isset($fresh[$source])) continue;
        $club=$fresh[$source]??null;
        $user=clubSourceUser(asId($data['member_id']??0));
        if (!$user || !$club) {
            $counts['unmapped_memberships']++;
            continue;
        }
        $role=mb_strtolower(clubSourceText($data['status']??'',40));
        $state=match ($role) {
            'member','leader','moderator','owner','approved','pending','requested'=>'review',
            'banned','blocked'=>'blocked',
            default=>'inactive'
        };
        $existing=value('SELECT state FROM club_members WHERE club=? AND user=?',[$club,$user]);
        if ($existing!==false) {
            // Conflicting source membership records need an independent manual
            // grant. A prior ban always wins, irrespective of source order.
            $state=($state==='blocked'||$existing==='blocked')?'blocked':'inactive';
            query("UPDATE club_members SET state=?,source_role='multiple records' WHERE club=? AND user=?",[$state,$club,$user]);
            $counts['duplicate_memberships']++;
            continue;
        }
        add('club_members',['club'=>$club,'user'=>$user,'state'=>$state,
            'joined'=>max(0,(int)($data['joined']??0)),'source_role'=>$role]);
        $counts['memberships']++;
    }
    foreach ($fresh as $club) {
        foreach (['blocked','inactive'] as $state)
            $counts[$state]+=(int)value('SELECT count(*) FROM club_members WHERE club=? AND state=?',[$club,$state]);
    }

    // Keep the original forum tree, attachments, restrictions and grants
    // untouched. Display these links only through the normal forum scope.
    foreach (query("SELECT l.original,b.id FROM legacy l LEFT JOIN boards b ON b.id=l.local_id WHERE l.kind='forums'") as $row) {
        $source=asId(json_decode($row['original'],true,64,JSON_THROW_ON_ERROR)['clubId']??0);
        if (!$source || (isset($seen[$source]) && !isset($fresh[$source]))) continue;
        if (empty($fresh[$source]) || !$row['id']) {
            $counts['unmapped_boards']++;
            continue;
        }
        add('club_forums',['club'=>$fresh[$source],'board'=>$row['id']]);
        $counts['board_links']++;
    }
    return $counts;
}

function importClubs(bool $apply=false): array {
    ensure(PHP_SAPI==='cli','Run the club import from the console.',403);
    return atomic(function() use($apply) {
        $counts=stageImportedClubs();
        if ($apply && $counts['clubs']) add('audit',['actor'=>null,'event'=>'Staged '.$counts['clubs'].' clubs for review','created'=>time()]);
        return ['status'=>$apply?'applied':'preview']+$counts;
    },!$apply);
}
