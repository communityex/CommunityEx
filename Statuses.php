<?php
declare(strict_types=1);
require_once __DIR__.'/Privacy.php';

function statusDirectoryVisible(): bool {
    global $me;
    return $me && setting('status_enabled','1')==='1';
}

function statusRequireMember(): int {
    $uid=member();
    ensure(statusDirectoryVisible(),'Member updates are disabled.',404);
    return $uid;
}

function statusCanPost(): bool {
    global $me;
    return $me && privacyShowStats((int)$me['id']);
}

// The profile and the person who posted there can differ in migrated data.
// Every view, reply and moderation lookup must recheck both accounts.
function statusFrom(bool $replies=false): string {
    $from=' FROM status_updates s JOIN users owner ON owner.id=s.profile JOIN users writer ON writer.id=s.author';
    if ($replies) $from.=' JOIN status_replies r ON r.parent=s.id JOIN users commenter ON commenter.id=r.author';
    return $from.' WHERE '.privacyStatsSql('owner').' AND '.privacyStatsSql('writer').
        ($replies?' AND '.privacyStatsSql('commenter'):'');
}

function statusSelect(bool $reply=false): string {
    return $reply?'SELECT r.*,commenter.name username,s.profile,s.state parent_state,s.locked,s.body parent_body':
        'SELECT s.*,writer.name username,owner.name owner_name';
}

function statusPublished(int $id): array {
    statusRequireMember();
    $row=one(statusSelect().statusFrom()." AND s.id=? AND s.state='published'",[$id]);
    ensure($row,'Update not found.',404);
    return $row;
}

function statusRevision(array $row): void {
    ensure(field('revision',12,false)===(string)$row['revision'],'This update changed. Reload and try again.',409);
}

// Revision and visibility tests run inside the forum's existing write transaction.
function statusAction(string $action,int $id): string {
    global $admin;
    $uid=member();
    if ($action==='status-settings') {
        ensure($admin,'Administrator access required.',403);
        ensure(field('revision',12,false)===setting('status_revision','1'),'Settings changed. Reload and try again.',409);
        foreach (['enabled','replies','moderate'] as $key) configure('status_'.$key,empty($_POST[$key])?'0':'1');
        configure('status_revision',(string)((int)setting('status_revision','1')+1));
        audit($uid,'Changed member update settings');
        $_SESSION['notice']='Member update settings saved.';
        return '?p=status-review';
    }
    if ($action==='status-post' || $action==='status-reply') {
        statusRequireMember();
        ensure(statusCanPost(),'A listed profile with public statistics is required to post updates.',403);
        $reply=$action==='status-reply';
        if ($reply) {
            $parent=statusPublished($id);
            ensure(!$parent['locked'] && setting('status_replies','1')==='1','Replies are closed.',403);
            statusRevision($parent);
        } else ensure(!$id || $id===$uid,'Post only on your own profile.',403);
        $body=field('body',3000);
        screenPost('edit');
        throttle('status:'.$uid,10,60);
        $table=$reply?'status_replies':'status_updates';
        ensure(!value("SELECT 1 FROM $table WHERE author=? AND body=? AND created>? LIMIT 1",[$uid,$body,time()-60]),
            'You recently submitted this message.',409);
        $pending=!$admin && setting('status_moderate','1')==='1';
        $new=add($table,['author'=>$uid,'body'=>$body,'created'=>time(),'updated'=>time(),
            'state'=>$pending?'pending':'published']+($reply?['parent'=>$id]:['profile'=>$uid]));
        $_SESSION['notice']=$pending?'Submitted for administrator review.':($reply?'Reply posted.':'Update posted.');
        if (!$reply) return $pending?'?p=statuses&filter=mine':'?p=status&id='.$new;
        // Count only replies this member can see, with a stable tie break.
        $count=(int)value('SELECT count(*)'.statusFrom(true).' AND s.id=? AND '.statusReplyScope($uid).' AND (r.created,r.id)<=
            (SELECT created,id FROM status_replies WHERE id=?)',[$id,$new]);
        return '?p=status&id='.$id.'&page='.(1+intdiv(max(0,$count-1),20)).'#status-reply-'.$new;
    }
    if ($action==='status-lock') {
        $row=statusPublished($id);
        ensure($admin || $row['profile']===$uid || $row['author']===$uid,'You cannot change this conversation.',403);
        statusRevision($row);
        query('UPDATE status_updates SET locked=1-locked,updated=?,revision=revision+1 WHERE id=?',[time(),$id]);
        if ($admin) audit($uid,"Changed reply lock on member update #$id");
        return '?p=status&id='.$id;
    }
    ensure($action==='status-hide' || $action==='status-review','Unknown update action.',400);
    if ($action==='status-review') ensure($admin,'Administrator access required.',403);
    else statusRequireMember();
    $kind=field('kind',12);
    ensure(in_array($kind,['update','reply'],true),'Choose an update or reply.');
    $reply=$kind==='reply';
    $table=$reply?'status_replies':'status_updates';
    $row=one(statusSelect($reply).statusFrom($reply).($reply?' AND r.id=?':' AND s.id=?'),[$id]);
    ensure($row,'Update not found.',404);
    if ($action==='status-hide') {
        ensure(in_array($row['state'],['pending','published'],true) && (!$reply || $row['parent_state']==='published') &&
            ($admin || $row['author']===$uid || ($row['profile']===$uid && $row['state']==='published')),'You cannot hide this post.',403);
        $state='hidden';
    } else {
        $state=field('decision',12);
        ensure(in_array($state,['published','rejected'],true) && $row['state']!=='published' && $row['state']!==$state,
            'Choose a valid review decision.');
        if ($state==='published' && $reply) ensure($row['parent_state']==='published','Publish the parent update first.',409);
    }
    statusRevision($row);
    query("UPDATE $table SET state=?,updated=?,revision=revision+1 WHERE id=?",[$state,time(),$id]);
    if ($admin) audit($uid,"Member $kind #$id changed to $state");
    $_SESSION['notice']='Member '.$kind.' '.$state.'.';
    if ($action==='status-review') return '?p=status-review&filter='.$row['state'].'&from='.$kind;
    return $reply?'?p=status&id='.$row['parent']:'?p=statuses';
}

function statusReplyScope(int $uid): string {
    return "(r.state='published' OR (r.state='pending' AND r.source_id IS NULL AND r.author=$uid))";
}

function statusButton(array $row,string $kind,string $action,string $text,string $decision=''): string {
    return form($action,(int)$row['id'],'inline').'<input type="hidden" name="kind" value="'.$kind.'">'.
        '<input type="hidden" name="revision" value="'.(int)$row['revision'].'">'.
        ($decision!==''?'<input type="hidden" name="decision" value="'.$decision.'">':'').
        '<button class="'.($decision==='published'?'primary':'soft').'">'.esc($text).'</button></form>';
}

function statusComposer(?array $parent=null): void {
    global $admin;
    if (!statusCanPost()) return;
    $reply=$parent!==null;
    echo form($reply?'status-reply':'status-post',(int)($parent['id']??0));
    if ($parent) echo '<input type="hidden" name="revision" value="'.(int)$parent['revision'].'">';
    echo '<label>'.($reply?cxHtml('Your reply'):cxHtml('Share a profile update')).'<textarea name="body" maxlength="3000" rows="3" required></textarea></label>';
    echo '<div class="tools"><span class="grow muted">'.cxHtml('Members only · Plain text').'</span>';
    $label=!$admin && setting('status_moderate','1')==='1'?'Submit for review':($reply?'Post reply':'Post update');
    echo '<button class="primary">'.cxHtml($label).'</button></div></form>';
}

function statusProfile(int $id): void {
    global $me;
    if (!statusDirectoryVisible() || !privacyShowStats($id)) return;
    $items=rows(statusSelect().statusFrom()." AND s.profile=? AND s.state='published' ORDER BY s.created DESC,s.id DESC LIMIT 3",[$id]);
    if (!$items && $id!==$me['id']) return;
    echo '<section class="card pad narrow post"><div class="tools"><h2 class="grow">'.cxHtml('Member updates').'</h2>';
    echo '<a class="more" href="?p=statuses&amp;id='.$id.'">'.cxHtml('View updates').'</a></div>';
    if ($id===$me['id']) statusComposer();
    foreach ($items as $row) {
        echo '<p class="postbar"><a class="more" href="?p=status&amp;id='.$row['id'].'">'.esc(mb_strimwidth($row['body'],0,160,'…')).
            '</a><br>'.personLink($row).' · '.ago((int)$row['created']).'</p>';
    }
    echo '</section>';
}

function statusCard(array $row,string $kind='update',bool $review=false,bool $detail=false): void {
    global $me,$admin;
    $uid=$me['id'];
    $reply=$kind==='reply';
    $id=(int)$row['id'];
    $published=$row['state']==='published';
    $manage=$admin || $uid===$row['author'] || $uid===$row['profile'];
    echo '<article class="card pad" id="status-'.$kind.'-'.$id.'"><div class="tools">';
    echo '<strong class="grow">'.personLink($row);
    if (!$reply && $row['profile']!==$row['author']) echo ' → '.profileName((int)$row['profile'],$row['owner_name']);
    echo '</strong><span class="muted">'.ago((int)$row['created']).'</span>';
    if (!$published) echo '<span class="badge">'.ucfirst($row['state']).'</span>';
    if (!empty($row['source_id']) && $review) echo '<span class="badge">Imported</span>';
    if (!$reply && $row['locked']) echo '<span class="badge">'.cxHtml('Replies closed').'</span>';
    echo '</div>';
    if ($review && $reply) echo '<p class="notice">Parent update ('.esc($row['parent_state']).') · '.esc(mb_strimwidth($row['parent_body'],0,180,'…')).'</p>';
    echo '<p class="body">'.nl2br(esc($row['body'])).'</p>';
    if ($review) {
        echo '<div class="tools postbar">';
        if (!$reply || $row['parent_state']==='published') echo statusButton($row,$kind,'status-review','Publish to members','published');
        else echo '<span class="muted">Publish the parent update first.</span>';
        if ($row['state']!=='rejected') echo statusButton($row,$kind,'status-review','Reject','rejected');
        echo '</div>';
    } elseif ($manage || (!$reply && $published && !$detail)) {
        echo '<div class="tools postbar">';
        if (!$reply && $published && !$detail) echo '<a class="btn soft" href="?p=status&amp;id='.$id.'">'.cxHtml('View conversation').'</a>';
        if (!$reply && $published && $detail && $manage) echo statusButton($row,'update','status-lock',$row['locked']?'Open replies':'Close replies');
        if ($manage && in_array($row['state'],['published','pending'],true)) echo statusButton($row,$kind,'status-hide','Hide '.$kind);
        echo '</div>';
    }
    echo '</article>';
}

function statusPage(string $route,int $id=0): void {
    global $admin,$offset;
    if ($route==='status-review') {
        ensure($admin,'Administrator access required.',403);
        statusReviewPage();
        return;
    }
    $uid=statusRequireMember();
    $actions='<a class="btn soft" href="?p=statuses">'.cxHtml('All updates').'</a><a class="btn soft" href="?p=statuses&amp;filter=mine">'.cxHtml('My updates').'</a>';
    if ($admin) $actions.='<a class="btn soft" href="?p=status-review">'.cxHtml('Review').'</a>';
    if ($route==='status') {
        $row=statusPublished($id);
        titleBar(cxText('Member update'),$actions);
        echo '<div class="stack">';
        statusCard($row,'update',false,true);
        $from=statusFrom(true)." AND s.id=? AND s.state='published' AND ".statusReplyScope($uid);
        $total=(int)value('SELECT count(*)'.$from,[$id]);
        $pages=pageCount($total,20);
        echo '<h2>'.cxHtml('Replies').' <span class="badge">'.number_format($total).'</span></h2>';
        foreach (rows(statusSelect(true).$from.' ORDER BY r.created,r.id LIMIT 20 OFFSET ?',[$id,$offset]) as $reply) statusCard($reply,'reply');
        pagination($pages);
        if (!$row['locked'] && setting('status_replies','1')==='1' && statusCanPost()) {
            echo '<section class="card pad">';
            statusComposer($row);
            echo '</section>';
        }
        echo '</div>';
        return;
    }
    $mine=param('filter')==='mine';
    $title=$mine?cxText('My updates'):cxText('Member updates');
    $from=statusFrom().($mine?" AND s.author=$uid AND (s.state='published' OR s.source_id IS NULL)":" AND s.state='published'");
    if ($id) {
        $profile=one('SELECT name FROM users WHERE id=? AND '.privacyStatsSql(),[$id]);
        ensure($profile,'Profile unavailable.',404);
        $title=$profile['name'].' · '.cxText('Member updates');
        $from.=' AND s.profile='.$id;
    }
    $pages=pageCount((int)value('SELECT count(*)'.$from),15);
    $items=rows(statusSelect().$from.' ORDER BY s.created DESC,s.id DESC LIMIT 15 OFFSET ?',[$offset]);
    titleBar($title,$actions);
    echo '<div class="stack">';
    if ((!$id || $id===$uid) && statusCanPost()) {
        echo '<section class="card pad">';
        statusComposer();
        echo '</section>';
    }
    if (!$items) echo '<p class="card pad">'.cxHtml('No updates to display.').'</p>';
    foreach ($items as $row) statusCard($row);
    pagination($pages);
    echo '</div>';
}

function statusReviewPage(): void {
    global $offset;
    $filter=param('filter','pending');
    $kind=param('from','update');
    $states=['pending'=>'Pending','draft'=>'Imported drafts','hidden'=>'Hidden','rejected'=>'Rejected'];
    ensure(isset($states[$filter]) && in_array($kind,['update','reply'],true),'Choose a review queue.',400);
    titleBar('Review member updates',statusDirectoryVisible()?'<a class="btn soft" href="?p=statuses">Member updates</a>':'');
    ?>
    <div class="stack">
        <details class="card pad">
            <summary>Member update settings</summary>
            <?=form('status-settings')?>
            <input type="hidden" name="revision" value="<?=(int)setting('status_revision','1')?>">
            <?=box('enabled','Enable member updates',setting('status_enabled','1')==='1')?>
            <?=box('replies','Accept new replies on open updates',setting('status_replies','1')==='1')?>
            <?=box('moderate','Review new submissions before publication',setting('status_moderate','1')==='1')?>
            <p class="muted">Imported updates and replies always require individual administrator review.</p>
            <button class="primary">Save settings</button>
            </form>
        </details>
        <nav class="tools" aria-label="Update type">
            <?php foreach (['update'=>'Updates','reply'=>'Replies'] as $key=>$label):?>
                <a class="btn <?=$kind===$key?'primary':'soft'?>" href="?p=status-review&amp;from=<?=$key?>&amp;filter=<?=$filter?>"<?=$kind===$key?' aria-current="page"':''?>><?=$label?></a>
            <?php endforeach;?>
        </nav>
        <nav class="tools" aria-label="Review status">
            <?php $from=statusFrom($kind==='reply').' AND '.($kind==='reply'?'r':'s').'.state=?';
            foreach ($states as $key=>$label):
                $count=(int)value('SELECT count(*)'.$from,[$key]);
                if ($key===$filter) $pages=pageCount($count,15);?>
                <a class="btn <?=$filter===$key?'primary':'soft'?>" href="?p=status-review&amp;from=<?=$kind?>&amp;filter=<?=$key?>"<?=$filter===$key?' aria-current="page"':''?>><?=$label?> (<?=number_format($count)?>)</a>
            <?php endforeach;?>
        </nav>
        <?php $reply=$kind==='reply';
        $items=rows(statusSelect($reply).$from.' ORDER BY '.($reply?'r':'s').'.created DESC,'.($reply?'r':'s').'.id DESC LIMIT 15 OFFSET ?',[$filter,$offset]);
        if (!$items) echo '<p class="card pad">This queue is empty.</p>';
        foreach ($items as $row) statusCard($row,$kind,true);
        pagination($pages);?>
    </div>
    <?php
}
