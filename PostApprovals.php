<?php
declare(strict_types=1);
require_once __DIR__.'/ApprovalPolicy.php';

/** Ordinary moderation uses 0 (visible) and 1 (hidden). Review states are
 * private until an administrator explicitly decides on the submitted text. */
final class PostApprovals {
    public const PENDING=2;
    public const DECLINED=3;
    public const TRASH=4;

    public static function required(string $kind): bool {
        global $admin;
        return !$admin && ApprovalPolicy::required($kind,member());
    }

    public static function managed(array $row): bool {
        return in_array((int)$row['hidden'],[self::PENDING,self::DECLINED,self::TRASH],true);
    }

    public static function label(array $row): string {
        return match((int)$row['hidden']) {
            self::PENDING=>'Awaiting approval',self::DECLINED=>'Declined',self::TRASH=>'Deleted',default=>'Hidden'
        };
    }

    public static function requireOpen(array $row): void {
        ensure(!self::managed($row),'This submission is closed to changes.',409);
        if (isset($row['topic'])) self::requireOpen(topic($row['topic']));
    }

    public static function submitted(string $action,int $topic,?int $board): string {
        $_SESSION['notice']=match($action) {
            'create'=>'Your topic is awaiting administrator approval.',
            'reply'=>'Your reply is awaiting administrator approval.',
            'edit'=>'Your edited post is hidden until an administrator approves it.'
        };
        return $board===null?'?p=topic&id='.$topic:'?p=board&id='.$board;
    }

    // Both immediate publication and a later approval use the same alert path.
    public static function publish(int $post,int $topic,int $author,?int $board,bool $newTopic=false): void {
        // Immediate creation writes the topic and its first post with the same
        // timestamp. Replies and delayed approvals still need a full recount.
        if (!$newTopic) updateTopic($topic);
        query('INSERT INTO alerts(user,post) SELECT user,? FROM follows WHERE topic=? AND user!=?',[$post,$topic,$author]);
        if ($board!==null) query('INSERT INTO alerts(user,post) SELECT user,? FROM board_follows WHERE board=? AND user!=?',[$post,$board,$author]);
        // A held post reaches this point only after an administrator publishes it.
        if (function_exists('addonPublished')) addonPublished($post,$board!==null);
    }

    // A digest may have advanced past this ID while the post was held. Reopen
    // only its unread recipients' range and leave their delivery times intact.
    private static function reopenDigests(int $post,int $topic,int $board,bool $opening): void {
        $subscription=$opening
            ? 'n.boards=1 AND EXISTS (SELECT 1 FROM board_follows f WHERE f.user=a.user AND f.board=?)'
            : 'n.topics=1 AND EXISTS (SELECT 1 FROM follows f WHERE f.user=a.user AND f.topic=?)';
        $recipients=rows("SELECT u.id,u.role FROM alerts a JOIN users u ON u.id=a.user
            JOIN notification_mail n ON n.user=a.user
            WHERE a.post=? AND a.seen=0 AND u.blocked=0 AND n.state='active' AND n.post_cursor>=?
            AND $subscription",[$post,$post,$opening?$board:$topic]);
        foreach ($recipients as $recipient) {
            if (!isset(accessible($recipient)[$board])) continue;
            query("UPDATE notification_mail SET post_cursor=? WHERE user=? AND state='active' AND post_cursor>=?",
                [$post-1,$recipient['id'],$post]);
        }
    }

    // A reviewer must see everything that approval would publish, including
    // fields reserved for another group. Never run package PHP for review.
    private static function topicDetails(int $topic): ?array {
        $stored=rows('SELECT name,value FROM settings WHERE name LIKE ? ORDER BY name',["at:%:%:$topic"]);
        if (!$stored) return [];
        if (!class_exists(AddonCatalog::class,false)) return null;
        try {$packages=AddonCatalog::active(true,true);}
        catch (Problem) {return null;}
        $details=[];
        foreach ($stored as $row) {
            [, $id,$field]=explode(':',$row['name']);
            $spec=$packages[$id]['topicFields'][$field]??null;
            // A paused or changed package must not publish an unseen value
            // when it is enabled again after the topic has been approved.
            if (!$spec) return null;
            $raw=$row['value'];
            $text=$spec['type']==='choice'?($spec['items'][$raw]??null):$raw;
            if ($text===null) return null;
            $details[]=['label'=>$packages[$id]['name'].' · '.$spec['label'],'text'=>$text,
                'key'=>$row['name'],'value'=>$raw,'revision'=>$packages[$id]['state']['revision']];
        }
        return $details;
    }

    // Include every submitted field and the visibility of attachments. Changes
    // to view counts or other readers' activity do not invalidate a review.
    private static function item(int $id): ?array {
        $post=one('SELECT id,topic,author,guest,body,created,edited,hidden FROM posts WHERE id=? AND hidden=2',[$id]);
        if (!$post) return null;
        $topic=one('SELECT id,board,author,title,tags,hidden,archived,locked FROM topics WHERE id=?',[$post['topic']]);
        ensure($topic,'Topic no longer available.',409);
        $board=board($topic['board']);
        $opening=(int)$topic['hidden']===self::PENDING;
        $poll=$opening?one('SELECT questions,state,revision FROM topic_polls WHERE topic=?',[$topic['id']]):null;
        $files=rows('SELECT f.id,f.name,f.digest,f.bytes,m.hidden,m.revision FROM files f
            LEFT JOIN post_image_moderation m ON m.file=f.id WHERE f.post=? ORDER BY f.id',[$id]);
        $details=$opening?self::topicDetails($topic['id']):[];
        $revision=hash_hmac('sha256',json_encode([$post,$topic,$board['access'],$poll,$files,$details],JSON_THROW_ON_ERROR),
            $_SESSION['post_review_key']);
        return compact('post','topic','board','opening','poll','files','details','revision');
    }

    public static function decide(int $id,bool $approve): string {
        global $admin,$db;
        ensure($admin && $db->inTransaction() && $_SERVER['REQUEST_METHOD']==='POST','Administrator access required.',403);
        $review=isset($_SESSION['post_review_key'])?self::item($id):null;
        ensure($review && hash_equals($review['revision'],field('revision',64,false)),
            'The submission changed or has already been reviewed. Reload approvals.',409);
        $p=$review['post'];
        $t=$review['topic'];
        $topic=$t['id'];
        $opening=$review['opening'];
        ensure(!$approve || $review['details']!==null,'Restore the topic field definitions before approval.',409);
        $edit=$p['edited']!==null;
        if ($opening) {
            ensure(!$edit && !value('SELECT 1 FROM posts WHERE topic=? AND id<>? LIMIT 1',[$topic,$id]),
                'Review the opening post and topic together.',409);
        } else {
            ensure(!$approve || !$t['hidden'],'Restore this topic before publishing a post.',409);
        }
        ensure(!$approve || !$t['archived'],'Archived discussions are read-only.',409);
        $next=$approve?0:self::DECLINED;
        ensure(query('UPDATE posts SET hidden=? WHERE id=? AND hidden=2',[$next,$id])->rowCount()===1,'The post changed.',409);
        if ($opening) ensure(query('UPDATE topics SET hidden=? WHERE id=? AND hidden=2',[$next,$topic])->rowCount()===1,
            'The topic changed.',409);
        if ($approve) {
            if ($edit) updateTopic($topic);
            else {
                self::publish($id,$topic,(int)$p['author'],$opening?$t['board']:null);
                self::reopenDigests($id,$topic,$t['board'],$opening);
            }
        } elseif ($edit) {
            query('UPDATE topics SET answer=NULL WHERE id=? AND answer=?',[$topic,$id]);
            updateTopic($topic);
        }
        $kind=$opening?'topic':($edit?'edit':'reply');
        audit(member(),($approve?'Approved':'Declined')." $kind (topic #$topic, post #$id)");
        $_SESSION['notice']=$approve?'Submission approved.':'Submission declined. The post remains hidden.';
        return '?p=approvals';
    }

    public static function render(): void {
        global $admin;
        ensure($admin,'Administrator access required.',403);
        $_SESSION['post_review_key']??=bin2hex(random_bytes(32));
        $count=(int)value('SELECT count(*) FROM posts WHERE hidden=2');
        $pages=max(1,(int)ceil($count/PAGE));
        $page=min($pages,max(1,(int)param('post_page','1')));
        $offset=($page-1)*PAGE;
        echo '<section class="stack" id="pending-posts"><h2>Posts awaiting approval ('.number_format($count).')</h2>';
        if (!$count) echo '<p class="muted">No posts are awaiting approval.</p>';
        $pending=rows('SELECT id FROM posts WHERE hidden=2 ORDER BY COALESCE(edited,created),id LIMIT '.PAGE.' OFFSET '.$offset);
        foreach ($pending as $row) {
            $item=self::item($row['id']);
            if (!$item) continue;
            $p=$item['post'];$t=$item['topic'];$id=$p['id'];
            $author=$p['author']?value('SELECT name FROM users WHERE id=?',[$p['author']]):null;
            $kind=$item['opening']?'New topic':($p['edited']!==null?'Edited post':'Reply');
            echo '<article class="card pad stack" id="review-post-'.$id.'"><div class="row"><span class="badge">'.$kind.'</span>'.
                '<a href="?p=jump&amp;id='.$id.'"><b>'.esc($t['title']).'</b> · #'.$id.'</a></div>'.
                '<small>'.esc($item['board']['name']).' · Original author '.esc($author?:($p['guest']?:'Guest')).' · '.ago($p['edited']??$p['created']).'</small>';
            if ($item['opening'] && $t['tags']!=='') echo '<p>Tags · '.esc($t['tags']).'</p>';
            if ($item['details']===null) echo '<p class="notice">Some topic fields cannot be reviewed. Restore the add-on and its field definitions before approval, or decline this submission.</p>';
            else foreach ($item['details'] as $detail)
                echo '<p><strong>'.esc($detail['label']).'</strong> · '.esc($detail['text']).'</p>';
            // Escape the source so pending links and embeds stay inactive here.
            echo '<div class="body">'.nl2br(esc($p['body'])).'</div>';
            if ($item['poll']) {
                foreach (json_decode($item['poll']['questions'],true,16,JSON_THROW_ON_ERROR) as $question) {
                    echo '<div><strong>Poll · '.esc($question['title']).'</strong><ul>';
                    foreach ($question['choices'] as $choice) echo '<li>'.esc($choice['text']).'</li>';
                    echo '</ul></div>';
                }
            }
            if ($item['files']) attachments('post',$id);
            echo '<div class="tools">';
            $actions=['approve-post'=>'Approve','decline-post'=>'Decline'];
            if ($item['details']===null) unset($actions['approve-post']);
            foreach ($actions as $action=>$text)
                echo form($action,$id,'inline').'<input type="hidden" name="revision" value="'.$item['revision'].'">'.
                    '<button class="'.($action==='approve-post'?'primary':'soft').'">'.$text.'</button></form>';
            echo '</div></article>';
        }
        if ($pages>1) {
            echo '<nav class="tools" aria-label="Pending posts">';
            if ($page>1) echo '<a class="btn soft" href="?p=approvals&amp;post_page='.($page-1).'#pending-posts">Previous</a>';
            echo '<span>Page '.$page.' of '.$pages.'</span>';
            if ($page<$pages) echo '<a class="btn soft" href="?p=approvals&amp;post_page='.($page+1).'#pending-posts">Next</a>';
            echo '</nav>';
        }
        echo '</section>';
    }
}
