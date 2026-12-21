<?php
declare(strict_types=1);

const DELETION_REASONS=['spam'=>'Spam','duplicate'=>'Duplicate','accidental'=>'Accidental post',
    'policy'=>'Community policy','request'=>'Verified removal request'];

// A reversible removal retains imported mappings, files and the whole thread.
// Restore to hidden so a moderator can check its audience before publication.
function trashTopic(int $id,bool $restore): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $t=one('SELECT * FROM topics WHERE id=?',[$id]);
    ensure($t,'Topic not found.',404);
    board($t['board']);
    if ($restore) {
        ensure((int)$t['hidden']===PostApprovals::TRASH,'The topic is no longer in the trash.',409);
        $to=1;
    } else {
        PostApprovals::requireOpen($t);
        ensure(field('confirm',20)==='trash','Confirm the move to trash.');
        ensure(!value('SELECT 1 FROM posts WHERE topic=? AND hidden=2 LIMIT 1',[$id]),'Resolve pending replies first.',409);
        $to=PostApprovals::TRASH;
    }
    ensure(query('UPDATE topics SET hidden=? WHERE id=? AND hidden=?',[$to,$id,$t['hidden']])->rowCount()===1,
        'The topic changed. Reload the forum.',409);
    audit(member(),($restore?'Restored as hidden':'Moved to trash').' topic #'.$id);
    $_SESSION['notice']=$restore?'Topic restored as hidden. Review it before publishing.':'Topic moved to trash.';
    return $restore?'?p=topic&id='.$id:'?p=board&id='.$t['board'];
}

// SQLite can reuse the largest row ID after a deletion. Keep old permalinks
// and audit references from ever resolving to a newer native post or topic.
function addForumRecord(string $table,array $fields): int {
    ensure(in_array($table,['posts','topics'],true),'Unknown forum record.',500);
    $retired=(int)setting('retired_'.$table);
    if ($retired>0) {
        $highest=max($retired,(int)value("SELECT MAX(id) FROM $table"));
        ensure($highest<PHP_INT_MAX,'Forum numbering exhausted.',503);
        $fields['id']=$highest+1;
    }
    return add($table,$fields);
}

// Called again under the action transaction's write lock. Deleting a topic
// is deliberately limited to a hidden, standalone opening post.
function replyRetention(array $t,array $p,bool $whole): string {
    $id=$p['id'];$topic=$t['id'];
    if ($t['hidden']===2 || $p['hidden']===2) return 'Decide on the pending submission before deleting it.';
    if (Assurance::restricted() || setting('sealed_log')==='1' || value('SELECT 1 FROM security_events LIMIT 1')
        || (string)getenv('CX_AUDIT_KEY')!==''
        || getenv('CX_POST_HISTORY')==='1' || !in_array(getenv('CX_ERASURE_HOLD'),[false,'','0'],true))
        return 'This installation requires record retention.';
    if ($t['archived']) return 'Archived discussions are read-only.';
    if ($whole) {
        if (!$t['hidden']) return 'Hide the topic first.';
        if (value('SELECT 1 FROM posts WHERE topic=? AND id<>? LIMIT 1',[$topic,$id]))
            return 'Review and remove each reply separately before deleting this topic.';
        if ($t['poll']!==null || value('SELECT 1 FROM topic_polls WHERE topic=?',[$topic]) ||
            value('SELECT 1 FROM downloads WHERE topic=? LIMIT 1',[$topic]) ||
            value("SELECT 1 FROM menu_items WHERE kind='topic' AND CAST(target AS INTEGER)=? LIMIT 1",[$topic]))
            return 'A poll, download or menu item is linked to this topic.';
        if (value("SELECT 1 FROM legacy WHERE kind='topics' AND local_id=?",[$topic]))
            return 'Imported topics retain their source records.';
    } else {
        if (!$p['hidden']) return 'Hide the reply first.';
        if (!value('SELECT 1 FROM posts WHERE topic=? AND (created,id)<(?,?) LIMIT 1',[$topic,$p['created'],$id]))
            return 'The opening post belongs to the topic. It cannot be deleted as a reply.';
    }
    if (value("SELECT 1 FROM legacy WHERE kind='posts' AND local_id=?",[$id]))
        return 'Imported posts retain their source records.';
    if (value('SELECT 1 FROM files WHERE post=? LIMIT 1',[$id])) return 'This post has attached files.';
    if (value('SELECT 1 FROM post_revisions WHERE post=? LIMIT 1',[$id])) return 'Earlier revisions must be retained.';
    // Only an explicit 1 closes a report, including on older nullable schemas.
    if (value('SELECT 1 FROM flags WHERE post=? AND (closed IS NULL OR closed<>1) LIMIT 1',[$id]))
        return 'Resolve all reports on this post first.';
    if (value('SELECT 1 FROM topics WHERE answer=? AND id<>? LIMIT 1',[$id,$topic]))
        return 'Another topic refers to this post.';

    // A hold also protects other people's linked records that would be
    // discarded, even when their privacy cases have already been closed.
    if (!value('SELECT 1 FROM privacy_cases WHERE legal_hold=1 LIMIT 1')) return '';
    $affected='SELECT ? UNION SELECT ? UNION SELECT user FROM flags WHERE post=?
        UNION SELECT user FROM reactions WHERE post=? UNION SELECT user FROM alerts WHERE post=?';
    $args=[$p['author'],$t['author'],$id,$id,$id];
    if ($whole) {
        $affected.=' UNION SELECT user FROM follows WHERE topic=? UNION SELECT user FROM bookmarks WHERE topic=?
            UNION SELECT user FROM reads WHERE topic=?';
        array_push($args,$topic,$topic,$topic);
    } else {
        $affected.=' UNION SELECT user FROM reads WHERE topic=? AND last_post=?';
        array_push($args,$topic,$id);
    }
    if (value("SELECT 1 FROM privacy_cases WHERE legal_hold=1 AND user IN ($affected) LIMIT 1",$args))
        return 'A retention hold applies to this discussion.';
    return '';
}

function replyRemovalProof(array $t,array $p,bool $whole,int $expires): string {
    $fields=[$expires,$whole,$t['id'],$t['board'],$t['title'],$t['hidden'],$t['answer'],
        $p['id'],$p['author'],$p['guest'],$p['created'],$p['edited'],$p['hidden'],$p['body']];
    return $expires.'.'.hash_hmac('sha256',json_encode($fields,JSON_THROW_ON_ERROR),$_SESSION['removal_key']);
}

function replyRemovalExpiry(string $revision): int {
    // Parse the timestamp separately. A hexadecimal digest can start with
    // digits and an "e" that PHP would interpret as a numeric exponent.
    return preg_match('/^([0-9]{1,12})\.[0-9a-f]{64}$/D',$revision,$m)?(int)$m[1]:0;
}

function replyRemovalControls(array $t,array $p,bool $first): void {
    global $admin,$me;
    if (!$admin || !($first?$t['hidden']:$p['hidden'])) return;
    $kind=$first?'topic':'reply';
    $id=$first?$t['id']:$p['id'];
    $reason=replyRetention($t,$p,$first);
    if ($reason!=='') {
        echo '<p class="muted">Permanent deletion unavailable. '.esc($reason).'</p>';
        return;
    }
    $_SESSION['removal_key']??=bin2hex(random_bytes(32));
    $revision=replyRemovalProof($t,$p,$first,time()+600);
    echo '<details class="mod"><summary>Delete '.$kind.' permanently</summary><div>'.
        form('delete-'.$kind,$id).'<input type="hidden" name="revision" value="'.$revision.'">';
    echo '<p class="notice">This permanently removes '.($first?'the topic and its only post, follows and bookmarks':'this reply and any solution mark').
        ', including reactions, alerts and resolved reports. You cannot undo this here. Quotes, backups and audit records may remain.</p>';
    echo '<label>Reason for the activity log<select name="reason" required>'.options([''=>'Choose a reason']+DELETION_REASONS,'').'</select></label>';
    echo input('confirm','Type DELETE '.strtoupper($kind).' '.$id,'','text',48).
        input('current','Current administrator password','','password',512);
    if (value('SELECT 1 FROM two_step WHERE user=?',[$me['id']]))
        echo '<label>Authenticator or recovery code<input name="factor" type="password" autocomplete="one-time-code" maxlength="80" required></label>';
    echo '<small>Confirm within ten minutes. Reload to review any changes.</small>'.
        '<button class="primary">Permanently delete '.$kind.' #'.$id.'</button></form></div></details>';
}

function deleteForumRecord(bool $whole,int $target): string {
    global $admin,$me,$db;
    ensure($admin && $db->inTransaction() && $_SERVER['REQUEST_METHOD']==='POST','Administrator access required.',403);
    if ($whole) {
        $t=topic($target);
        $p=one('SELECT * FROM posts WHERE topic=? ORDER BY created,id LIMIT 1',[$target]);
        ensure($p,'Opening post unavailable.',409);
    } else {
        $p=post($target);
        $t=topic($p['topic']);
    }
    $id=$p['id'];$topic=$t['id'];
    $reason=replyRetention($t,$p,$whole);
    ensure($reason==='',$reason,409);
    $kind=$whole?'topic':'reply';
    $revision=field('revision',96);
    $expires=replyRemovalExpiry($revision);
    ensure(isset($_SESSION['removal_key']) && $expires>time() &&
        hash_equals(replyRemovalProof($t,$p,$whole,$expires),$revision),'The deletion review changed or expired. Reload the discussion.',409);
    $code=field('reason',30);
    ensure(isset(DELETION_REASONS[$code]) && field('confirm',48)==='DELETE '.strtoupper($kind).' '.$target,
        'Choose a reason and type the exact confirmation.');
    ensure(!empty($me['password']) && password_verify(secretField('current'),$me['password']),'Confirm your administrator password.',403);
    if (value('SELECT 1 FROM two_step WHERE user=?',[$me['id']]))
        ensure(verifySecondFactor($me['id'],secretField('factor')),'Enter a fresh authenticator or recovery code.',403);

    query('DELETE FROM reactions WHERE post=?',[$id]);
    query('DELETE FROM alerts WHERE post=?',[$id]);
    query('DELETE FROM flags WHERE post=? AND closed=1',[$id]);
    query('UPDATE topics SET answer=NULL WHERE id=? AND answer=?',[$topic,$id]);
    if ($whole) {
        query('DELETE FROM reads WHERE topic=?',[$topic]);
        query('DELETE FROM follows WHERE topic=?',[$topic]);
        query('DELETE FROM bookmarks WHERE topic=?',[$topic]);
    } else {
        $prior=value('SELECT id FROM posts WHERE topic=? AND (created,id)<(?,?) ORDER BY created DESC,id DESC LIMIT 1',
            [$topic,$p['created'],$id]);
        query('UPDATE reads SET last_post=COALESCE((SELECT max(id) FROM posts WHERE topic=? AND id<?),0)
            WHERE topic=? AND last_post=?',[$topic,$id,$topic,$id]);
    }
    configure('retired_posts',(string)max($id,(int)setting('retired_posts')));
    ensure(query('DELETE FROM posts WHERE id=? AND topic=?',[$id,$topic])->rowCount()===1,'The post changed.',409);
    if ($whole) {
        configure('retired_topics',(string)max($topic,(int)setting('retired_topics')));
        ensure(query('DELETE FROM topics WHERE id=? AND hidden IN (1,3)',[$topic])->rowCount()===1,'The topic changed.',409);
        if (class_exists(AddonFields::class,false)) AddonFields::removeTopic($topic);
    } else updateTopic($topic);
    audit($me['id'],"Permanently deleted $kind #$target (topic #$topic, post #$id) · ".DELETION_REASONS[$code]);
    $_SESSION['notice']=ucfirst($kind).' permanently deleted.';
    return $whole?'?p=board&id='.$t['board']:postUrl($prior);
}
