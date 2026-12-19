<?php
declare(strict_types=1);

require_once __DIR__.'/PublishingLimits.php';

const CLUB_MODES=['private'=>'Private · added by an administrator','approval'=>'Listed · application required','open'=>'Listed · join immediately'];
const CLUB_STATES=['active'=>'Member','pending'=>'Applied','review'=>'Imported for review','blocked'=>'Blocked','left'=>'Former member','inactive'=>'Inactive'];

// The directory exposes just a name, description and joining policy. Reading
// discussions requires an active membership even in an open club.
function clubDirectoryScope(): string {
    global $me,$admin;
    if ($admin) return '1';
    $uid=(int)($me['id']??0);
    return "c.archived=0 AND (c.mode IN ('open','approval') OR EXISTS
        (SELECT 1 FROM club_members m WHERE m.club=c.id AND m.user=$uid AND m.state='active'))";
}

function clubDirectoryVisible(): bool {
    global $admin;
    return $admin || (bool)value('SELECT 1 FROM clubs c WHERE '.clubDirectoryScope().' LIMIT 1');
}

function clubRecord(int $id,bool $discussion=false): array {
    global $admin,$me;
    $club=one('SELECT c.*,m.state,m.revision member_revision FROM clubs c
        LEFT JOIN club_members m ON m.club=c.id AND m.user=?
        WHERE c.id=? AND '.clubDirectoryScope(),[$me['id']??0,$id]);
    ensure($club && (!$discussion || $admin || $club['state']==='active'),'Club not found.',404);
    return $club;
}

function clubVersion(array $row,string $field='revision'): void {
    ensure((string)$row['revision']===field($field,16),'This record changed. Reload before trying again.',409);
}

function clubSave(int $id,int $uid): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $mode=field('mode',12);
    ensure(isset(CLUB_MODES[$mode]),'Choose a club joining policy.');
    $name=field('name',120);
    $description=field('description',3000,false);
    $archived=(int)isset($_POST['archived']);
    $now=time();
    if ($id) {
        clubVersion(clubRecord($id));
        query('UPDATE clubs SET name=?,description=?,mode=?,archived=?,updated=?,revision=revision+1 WHERE id=?',
            [$name,$description,$mode,$archived,$now,$id]);
    } else {
        $id=add('clubs',['name'=>$name,'description'=>$description,'mode'=>$mode,'archived'=>$archived,'created'=>$now,'updated'=>$now]);
    }
    audit($uid,"Saved club #$id ($mode".($archived?', archived':'').')');
    $_SESSION['notice']=$archived?'Club archived. Only administrators can see it.':'Club saved.';
    return '?p=club&id='.$id;
}

function clubMembership(string $action,array $club,int $uid): string {
    global $admin;
    $id=$club['id'];
    clubVersion($club);
    $managing=$action==='club-member';
    if ($managing) {
        ensure($admin,'Administrator access required.',403);
        $user=filter_var(field('member_id',16),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        ensure($user!==false,'Enter a member number.');
        $decision=field('decision',12);
    } else {
        ensure(!$admin && !$club['archived'],'Membership changes are unavailable.',403);
        $user=$uid;
        $decision=$action==='club-join'?'join':'leave';
    }
    $previous=one('SELECT * FROM club_members WHERE club=? AND user=?',[$id,$user]);
    $state=$previous['state']??'';
    $next=match ($decision) {
        'join'=>!$managing && $club['mode']!=='private' && in_array($state,['','left','inactive'],true)
            ? ($club['mode']==='open'?'active':'pending') : null,
        'leave'=>!$managing && in_array($state,['active','pending'],true)?'left':null,
        'add'=>$managing && in_array($state,['','left','inactive'],true)?'active':null,
        'approve'=>$managing && in_array($state,['pending','review'],true)?'active':null,
        'decline'=>$managing && in_array($state,['pending','review'],true)?'left':null,
        'remove'=>$managing && $state==='active'?'left':null,
        'block'=>$managing && $previous && $state!=='blocked'?'blocked':null,
        'unblock'=>$managing && $state==='blocked'?'left':null,
        default=>null
    };
    ensure($next!==null,'That membership change is unavailable.',403);
    clubVersion($previous??['revision'=>0],'member_revision');
    if ($next==='active') {
        ensure(value("SELECT 1 FROM users WHERE id=? AND blocked=0 AND role<>'admin'",[$user]),
            'Choose an active account. Administrators already have access.');
    }
    if ($previous) {
        query('UPDATE club_members SET state=?,joined=?,revision=revision+1 WHERE club=? AND user=?',
            [$next,$decision==='join' || $decision==='add'?time():$previous['joined'],$id,$user]);
    } else {
        add('club_members',['club'=>$id,'user'=>$user,'state'=>$next,'joined'=>time()]);
    }
    audit($uid,"Club #$id membership $decision for account #$user");
    $_SESSION['notice']=match ($next) {
        'pending'=>'Application submitted. An administrator will review it.',
        'active'=>'Club membership confirmed.',
        default=>'Club membership updated.'
    };
    if ($managing) return '?p=club-members&id='.$id;
    return $next==='left'?'?p=clubs':'?p=club&id='.$id;
}

function clubDiscussion(int $id): array {
    global $staff;
    $topic=one('SELECT * FROM club_topics WHERE id=?',[$id]);
    ensure($topic && ($staff || !$topic['hidden']),'Discussion not found.',404);
    // This includes site moderators. Only administrators bypass membership.
    return [$topic,clubRecord($topic['club'],true)];
}

function clubPostUrl(int $topic,int $post,int $created): string {
    global $staff;
    $condition=$staff?'':' AND hidden=0';
    $prior=value("SELECT count(*) FROM club_posts WHERE topic=? AND (created,id)<(?,?) $condition",[$topic,$created,$post]);
    return '?p=club-topic&id='.$topic.'&page='.(1+intdiv($prior,postsPerPage())).'#club-post-'.$post;
}

function clubWrite(string $action,int $id,int $uid): string {
    global $staff;
    $creating=$action==='club-create';
    $kind=$creating?'create':'reply';
    if ($creating) {
        $club=clubRecord($id,true);
    } else {
        [$topic,$club]=clubDiscussion($id);
        ensure(!$topic['hidden'] && !$topic['locked'],'This discussion is closed.',403);
    }
    ensure(!$club['archived'],'This club is archived.',403);
    clubVersion($club);
    $body=field('body',50000);
    screenPost($kind);
    throttle('publish:'.$uid,15,60);
    enforcePublishingLimits($kind,$id);
    $now=time();
    if (!$staff && setting('spam','on')==='on' && mb_strlen($body)>=24) {
        $normalize=static fn(string $text)=>mb_strtolower(preg_replace('/\s+/u',' ',trim($text)));
        $key=$normalize($body);
        foreach (query('SELECT body FROM club_posts WHERE author=? AND created>? ORDER BY created DESC LIMIT 15',[$uid,$now-300]) as $row) {
            if ($key===$normalize($row['body'])) spamRefusal('Posts','Duplicate within five minutes');
        }
    }
    if ($creating) {
        $id=add('club_topics',['club'=>$id,'title'=>field('title',180),'author'=>$uid,'created'=>$now,'updated'=>$now]);
    } else query('UPDATE club_topics SET updated=? WHERE id=?',[$now,$id]);
    $post=add('club_posts',['topic'=>$id,'author'=>$uid,'body'=>$body,'created'=>$now]);
    return clubPostUrl($id,$post,$now);
}

function clubModerate(string $action,int $id,int $uid): string {
    global $staff;
    ensure($staff,'Moderator access required.',403);
    $decision=field('decision',12);
    if ($action==='club-post-change') {
        $post=one('SELECT * FROM club_posts WHERE id=?',[$id]);
        ensure($post,'Post not found.',404);
        [$topic,$club]=clubDiscussion($post['topic']);
        clubVersion($post);
        ensure($decision===($post['hidden']?'restore':'hide'),'Invalid moderation action.');
        query('UPDATE club_posts SET hidden=1-hidden,revision=revision+1 WHERE id=?',[$id]);
        query('UPDATE club_topics SET updated=COALESCE((SELECT MAX(created) FROM club_posts WHERE topic=? AND hidden=0),created) WHERE id=?',
            [$topic['id'],$topic['id']]);
        audit($uid,"Club #{$club['id']} $decision post #$id");
        return clubPostUrl($topic['id'],$id,$post['created']);
    }
    [$topic,$club]=clubDiscussion($id);
    clubVersion($topic);
    $column=match ($decision) {
        ($topic['hidden']?'restore':'hide')=>'hidden',
        ($topic['locked']?'unlock':'lock')=>'locked',
        default=>throw new Problem('Invalid moderation action.',422)
    };
    query("UPDATE club_topics SET $column=1-$column,revision=revision+1 WHERE id=?",[$id]);
    audit($uid,"Club #{$club['id']} $decision discussion #$id");
    return '?p=club-topic&id='.$id;
}

function clubAction(string $action,int $id,int $uid): string {
    global $db;
    ensure($uid===member() && $db->inTransaction(),'Club changes require a signed-in write transaction.',403);
    return match ($action) {
        'club-save'=>clubSave($id,$uid),
        'club-join','club-leave','club-member'=>clubMembership($action,clubRecord($id),$uid),
        'club-create','club-reply'=>clubWrite($action,$id,$uid),
        'club-post-change','club-topic-change'=>clubModerate($action,$id,$uid),
        default=>throw new Problem('Unknown club action.',404)
    };
}

function clubRevisionField(int $revision,string $name='revision'): string {
    return '<input type="hidden" name="'.$name.'" value="'.$revision.'">';
}

function clubButton(string $page,int $id,string $label,string $style='soft'): string {
    return '<a class="btn '.$style.'" href="?p='.$page.($id?'&amp;id='.$id:'').'">'.esc($label).'</a>';
}

function clubDirectory(): void {
    global $admin,$me,$offset;
    titleBar(cxText('Clubs'),$admin?clubButton('club-edit',0,cxText('Create club'),'primary'):'');
    $where=clubDirectoryScope();
    $pages=pageCount((int)value("SELECT COUNT(*) FROM clubs c WHERE $where"));
    pagination($pages,'Top');
    $clubs=rows("SELECT c.*,m.state FROM clubs c LEFT JOIN club_members m ON m.club=c.id AND m.user=?
        WHERE $where ORDER BY c.archived,c.name COLLATE NOCASE,c.id LIMIT ".PAGE." OFFSET $offset",[$me['id']??0]);
    echo '<section class="card list">';
    if (!$clubs) echo '<p class="empty">'.cxHtml('No clubs are available yet.').'</p>';
    foreach ($clubs as $club) {
        $id=$club['id'];
        echo '<article class="row line"><div class="grow"><a class="subject" href="?p=club&amp;id='.$id.'">'.esc($club['name']).'</a> ';
        if ($club['archived']) echo '<span class="badge">'.cxHtml('Archived').'</span> ';
        if ($club['state']==='active' || $club['state']==='pending') echo '<span class="badge">'.cxHtml(CLUB_STATES[$club['state']]).'</span>';
        echo '<p>'.esc(mb_strimwidth($club['description'],0,240,'…')).'</p><small>'.cxHtml(CLUB_MODES[$club['mode']]).'</small></div>';
        if ($admin) {
            $pending=(int)value("SELECT count(*) FROM club_members WHERE club=? AND state IN ('pending','review')",[$id]);
            echo '<div class="tools">'.clubButton('club-members',$id,$pending?$pending.' to review':'Memberships').
                clubButton('club-edit',$id,'Edit').'</div>';
        }
        echo '</article>';
    }
    echo '</section>';
    pagination($pages);
}

function clubEditor(int $id): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $club=$id?clubRecord($id):['name'=>'','description'=>'','mode'=>'private','archived'=>1,'revision'=>0];
    titleBar($id?'Edit club':cxText('Create club'),clubButton('clubs',0,cxText('All clubs')));
    echo '<section class="card pad">'.form('club-save',$id).clubRevisionField($club['revision']).
        input('name','Club name',$club['name'],'text',120).
        '<label>Description<textarea name="description" maxlength="3000" rows="5">'.esc($club['description']).'</textarea></label>'.
        '<label>Membership<select name="mode">'.options(CLUB_MODES,$club['mode']).'</select></label>'.
        '<small>Listed names and descriptions are public. Discussions are always restricted to club members and site administrators.</small>'.
        box('archived','Archive this club and restrict it to administrators',(bool)$club['archived']);
    if (!empty($club['source_id'])) {
        echo '<p class="notice">Imported club #'.$club['source_id'].' · '.esc($club['source_type']?:'Unspecified type').
            ($club['source_owner']?' · Original owner account #'.$club['source_owner']:'').
            '. Review the description and membership before opening. Associated forums keep their own access rules.</p>';
    }
    echo '<div class="tools"><button class="primary">Save club</button>';
    if ($id) echo clubButton('club-members',$id,'Review memberships');
    echo '</div></form></section>';
}

function clubMembers(int $id): void {
    global $admin,$offset;
    ensure($admin,'Administrator access required.',403);
    $club=clubRecord($id);
    titleBar('Memberships · '.$club['name'],clubButton('club',$id,'Back to club').clubButton('club-edit',$id,'Edit club'));
    $filter=param('filter');
    ensure($filter==='' || isset(CLUB_STATES[$filter]),'Unknown membership filter.',400);
    $where='m.club=?';
    $args=[$id];
    if ($filter!=='') {
        $where.=' AND m.state=?';
        $args[]=$filter;
    }
    $revision=clubRevisionField($club['revision']);
    echo '<section class="card pad stack"><h2>Add a member</h2><small>Use the account number from <a href="?p=admin-members">Manage members</a>. Adding an account gives it access when the club opens.</small>'.
        form('club-member',$id,'tools').$revision.clubRevisionField(0,'member_revision').input('member_id','Account number','','number',16).
        '<button class="primary" name="decision" value="add">Add member</button></form>'.
        '<small>For an existing record, use its controls below. Imported leaders and moderators receive ordinary membership on approval.</small></section>';
    echo '<form method="get" action="./" class="tools filters"><input type="hidden" name="p" value="club-members">'.
        '<input type="hidden" name="id" value="'.$id.'"><label>Membership status<select name="filter">'.
        options([''=>'All memberships']+CLUB_STATES,$filter).'</select></label><button class="soft">Filter</button></form>';
    $pages=pageCount((int)value("SELECT count(*) FROM club_members m WHERE $where",$args));
    pagination($pages,'Top');
    $members=rows("SELECT m.*,u.name,u.role,u.blocked FROM club_members m JOIN users u ON u.id=m.user WHERE $where
        ORDER BY CASE m.state WHEN 'pending' THEN 0 WHEN 'review' THEN 1 ELSE 2 END,m.joined DESC,m.user LIMIT ".PAGE." OFFSET $offset",$args);
    echo '<section class="card list">';
    if (!$members) echo '<p class="empty">No matching memberships.</p>';
    foreach ($members as $m) {
        $uid=$m['user'];
        echo '<article class="row line"><div class="grow"><a class="subject" href="?p=admin-members&amp;id='.$uid.'">'.esc($m['name']).'</a> #'.$uid.
            ' <span class="badge">'.CLUB_STATES[$m['state']].'</span>';
        if ($m['source_role']) echo '<small> Source status · '.esc($m['source_role']).'</small>';
        if ($m['blocked']) echo ' <span class="badge">Site account blocked</span>';
        echo '</div>'.form('club-member',$id,'tools').$revision.clubRevisionField($m['revision'],'member_revision').
            '<input type="hidden" name="member_id" value="'.$uid.'">';
        $choices=match ($m['state']) {
            'pending','review'=>['approve'=>'Approve','decline'=>'Decline'],
            'active'=>['remove'=>'Remove'],
            'blocked'=>['unblock'=>'Unblock'],
            default=>['add'=>'Add member']
        };
        if ($m['blocked'] || $m['role']==='admin') unset($choices['approve'],$choices['add']);
        if ($m['state']!=='blocked') $choices['block']='Block from club';
        foreach ($choices as $key=>$label) echo '<button name="decision" value="'.$key.'" class="'.($key==='approve'?'primary':'soft').'">'.$label.'</button>';
        echo '</form></article>';
    }
    echo '</section>';
    pagination($pages);
}

function clubOverview(int $id): void {
    global $admin,$staff,$me,$offset,$boards;
    $club=clubRecord($id);
    $access=$admin || $club['state']==='active';
    $tools=clubButton('clubs',0,cxText('All clubs'));
    if ($admin) $tools.=clubButton('club-members',$id,'Memberships').clubButton('club-edit',$id,'Edit club');
    titleBar($club['name'],$tools);
    echo '<section class="card pad stack"><strong>'.cxHtml(CLUB_MODES[$club['mode']]).'</strong>';
    if ($club['description']!=='') echo '<p>'.nl2br(esc($club['description'])).'</p>';
    if ($club['archived']) echo '<p class="notice">Archived · only administrators can see this club.</p>';
    if (!$admin) {
        if (!$access) echo '<small>Only members of this club can read or start discussions.</small>';
        if (!$me) echo '<div>'.clubButton('login',0,cxText('Sign in to join'),'primary').'</div>';
        elseif ($club['state']==='review') echo '<p>Your membership is awaiting review.</p>';
        elseif ($club['state']==='blocked') echo '<p>Membership is unavailable.</p>';
        else {
            $leaving=$access || $club['state']==='pending';
            $label=$leaving?($access?'Leave club':'Withdraw application'):($club['mode']==='open'?'Join club':'Apply to join');
            if ($club['state']==='pending') echo '<p>Application awaiting approval.</p>';
            echo form($leaving?'club-leave':'club-join',$id,'tools').clubRevisionField($club['revision']).
                clubRevisionField($club['member_revision']??0,'member_revision').
                '<button class="'.($leaving?'soft':'primary').'">'.cxHtml($label).'</button></form>';
        }
    }
    echo '</section>';
    if (!$access) return;
    $links='';
    foreach (query('SELECT board FROM club_forums WHERE club=? ORDER BY board',[$id]) as $row) {
        $board=$boards[$row['board']]??null;
        if ($board) $links.=clubButton('board',$board['id'],$board['name']);
    }
    if ($links!=='') echo '<section class="card pad stack"><h2>'.cxHtml('Associated forums').'</h2><small>Forum permissions apply separately.</small><div class="tools">'.$links.'</div></section>';
    if (!$club['archived']) {
        echo '<details class="card pad"><summary>'.cxHtml('Start a club topic').'</summary>'.form('club-create',$id).clubRevisionField($club['revision']).input('title','Topic title');
        editor('Publish topic','',false);
        echo '</details>';
    }
    $where='t.club=?'.($staff?'':' AND t.hidden=0');
    $pages=pageCount((int)value("SELECT count(*) FROM club_topics t WHERE $where",[$id]));
    pagination($pages,'Top');
    $topics=rows("SELECT t.*,u.name username,(SELECT count(*) FROM club_posts p WHERE p.topic=t.id AND p.hidden=0) n
        FROM club_topics t JOIN users u ON u.id=t.author WHERE $where ORDER BY t.updated DESC,t.id DESC LIMIT ".PAGE." OFFSET $offset",[$id]);
    echo '<section class="card list"><h2 class="pad">'.cxHtml('Club discussions').'</h2>';
    if (!$topics) echo '<p class="empty">'.cxHtml('No discussions yet.').'</p>';
    foreach ($topics as $t) {
        echo '<article class="row line">'.avatar($t['username'],$t['author']).'<div class="grow"><a class="subject" href="?p=club-topic&amp;id='.$t['id'].'">'.
            esc($t['title']).'</a>'.($t['hidden']?' <span class="badge">Hidden</span>':'').($t['locked']?' <span class="badge">'.cxHtml('Locked').'</span>':'').
            '<div>'.personLink($t).' · '.$t['n'].' '.($t['n']===1?'post':'posts').'</div></div>'.ago($t['updated']).'</article>';
    }
    echo '</section>';
    pagination($pages);
}

function clubThread(int $id): void {
    global $staff,$offset;
    [$topic,$club]=clubDiscussion($id);
    titleBar($topic['title'],clubButton('club',$club['id'],$club['name']));
    if ($staff) {
        echo form('club-topic-change',$id,'tools').clubRevisionField($topic['revision']).
            ($topic['locked']?'<button class="soft" name="decision" value="unlock">Unlock topic</button>':'<button class="soft" name="decision" value="lock">Lock topic</button>').
            ($topic['hidden']?'<button class="soft" name="decision" value="restore">Restore topic</button>':'<button class="soft" name="decision" value="hide">Hide topic</button>').'</form>';
    }
    $where='p.topic=?'.($staff?'':' AND p.hidden=0');
    $size=postsPerPage();
    $pages=pageCount((int)value("SELECT count(*) FROM club_posts p WHERE $where",[$id]),$size);
    pagination($pages,'Top');
    $posts=rows("SELECT p.*,u.name username FROM club_posts p JOIN users u ON u.id=p.author
        WHERE $where ORDER BY p.created,p.id LIMIT $size OFFSET $offset",[$id]);
    if (!$posts) echo '<p class="empty">No posts are visible.</p>';
    foreach ($posts as $p) {
        echo '<article id="club-post-'.$p['id'].'" class="card pad stack"><div class="row">'.
            avatar($p['username'],$p['author']).'<div class="grow">'.personLink($p).' · '.ago($p['created']).'</div>'.
            ($p['hidden']?'<span class="badge">Hidden</span>':'').'</div><div class="body">'.bodyHtml($p['body']).'</div>';
        if ($staff) echo form('club-post-change',$p['id'],'tools').clubRevisionField($p['revision']).
            ($p['hidden']?'<button class="soft" name="decision" value="restore">Restore post</button>':'<button class="soft" name="decision" value="hide">Hide post</button>').'</form>';
        echo '</article>';
    }
    pagination($pages);
    if ($club['archived'] || $topic['hidden'] || $topic['locked']) echo '<p class="notice">This discussion is closed.</p>';
    else {
        echo '<section class="card pad"><h2>'.cxHtml('Reply to this discussion').'</h2>'.form('club-reply',$id).clubRevisionField($club['revision']);
        editor('Post reply','',false);
        echo '</section>';
    }
}

function clubPage(string $page,int $id): void {
    match ($page) {
        'clubs'=>clubDirectory(),
        'club'=>clubOverview($id),
        'club-members'=>clubMembers($id),
        'club-edit'=>clubEditor($id),
        'club-topic'=>clubThread($id),
        default=>throw new Problem('Club page not found.',404)
    };
}
