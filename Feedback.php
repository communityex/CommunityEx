<?php
declare(strict_types=1);

require_once __DIR__.'/PublishingLimits.php';

const FEEDBACK_STATES=['pending'=>'Awaiting review','published'=>'Published','hidden'=>'Hidden','rejected'=>'Rejected'];
const FEEDBACK_TYPES=['download'=>'Downloads','event'=>'Events'];

function feedbackSourceText(string $input,int $limit,array &$notes,bool $downloadBody=false): string {
    $safe=preg_replace('~<(script|style|iframe|object|template)\b[^>]*>.*?(?:</\1\s*>|\z)~is','',$input)??'';
    if (preg_match('~<\?|\{\{|\{%|\{\$|\{(?:template|expression|include|plugin)\b~i',$safe)) {
        $notes[]='A template or code fragment was omitted.';
        return '';
    }
    // HTML indentation is not a user-entered line break. Use the same bounded
    // formatting as the download description, but keep version labels plain.
    $safe=str_replace("\0",'',$safe);
    $text=$downloadBody?importedDownloadText($safe):plain($safe);
    if (mb_strlen($text)>$limit) $notes[]='Long text was shortened. Check the source archive.';
    return mb_substr($text,0,$limit);
}

function importedReviewByline(mixed $byline,?string $name,bool $usesMember=false): bool {
    if (!$name || preg_match('/^(?:guest|anonymous|deleted user|anonymous user)$/iD',$name)) return false;
    if ($usesMember && ($byline===null || $byline==='')) return true;
    return $byline===$name;
}

function stageImportedFeedback(): array {
    global $db;
    ensure($db->inTransaction(),'Stage feedback inside the import transaction.',500);
    require_once __DIR__.'/Import.php';
    $counts=['downloads_comments'=>0,'downloads_reviews'=>0,'calendar_event_comments'=>0,
        'responses'=>0,'unattributed'=>0,'source_unapproved'=>0,'unmapped_targets'=>0,'invalid'=>0,'already_staged'=>0];
    $sql="SELECT dataset,metadata FROM history WHERE dataset IN ('downloads_comments','downloads_reviews','calendar_event_comments')";
    foreach (query($sql) as $row) {
        $data=json_decode($row['metadata'],true,32,JSON_THROW_ON_ERROR);
        $get=static fn(string $key):string=>is_scalar($data[$key]??null)?trim((string)$data[$key]):'';
        $dataset=$row['dataset'];
        $review=$dataset==='downloads_reviews';
        $event=$dataset==='calendar_event_comments';
        $prefix=$review?'review_':'comment_';
        $source=filter_var($get($prefix.'id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$source) {$counts['invalid']++;continue;}
        if (value('SELECT 1 FROM feedback WHERE source_dataset=? AND source_id=?',[$dataset,$source])) {
            $counts['already_staged']++;
            continue;
        }
        // Event IDs are retained on the event series. Download and member IDs
        // must be resolved through the import map, never by a local fallback.
        $ref=$get($prefix.($event?'eid':'fid'));
        $target=preg_match('/^[1-9][0-9]*$/D',$ref)?value($event
            ?'SELECT id FROM events WHERE source_id=?'
            :"SELECT d.id FROM legacy l JOIN downloads d ON d.id=l.local_id WHERE l.kind='downloads' AND l.source_id=?",[$ref]):null;
        if (!$target) {$counts['unmapped_targets']++;continue;}
        $notes=[];
        $body=feedbackSourceText($get($prefix.'text'),100000,$notes,!$event);
        $rating=$response=$version=null;
        if ($review) {
            $stars=$get('review_rating');
            if (preg_match('/^[1-5]$/D',$stars)) $rating=(int)$stars;
            else $notes[]='Rating unavailable or outside the five-star scale.';
            $response=feedbackSourceText($get('review_author_response'),100000,$notes,true);
            $version=feedbackSourceText($get('review_version'),80,$notes);
        }
        if ($body==='' && !$rating && !$response) {$counts['invalid']++;continue;}
        $anonymous=$get($prefix.'is_anon');
        $user=null;
        if (($anonymous==='0' || $anonymous==='') && preg_match('/^[1-9][0-9]*$/D',$get($prefix.'mid'))) {
            $matched=one("SELECT u.id,u.name FROM legacy l JOIN users u ON u.id=l.local_id
                WHERE l.kind='members' AND l.source_id=?",[$get($prefix.'mid')]);
            $named=$review && $anonymous==='' && importedReviewByline($data['review_author_name']??null,
                $matched['name']??null,($data['review_member_byline']??false)===true);
            if ($named) $anonymous='0';
            if ($matched && ($matched['id']!==1 || $named)) $user=$matched['id'];
        }
        // Missing flags without a verified public byline remain anonymous.
        if (!$user || $anonymous!=='0') $counts['unattributed']++;
        $rawState=$get($dataset==='downloads_comments'?'comment_open':$prefix.'approved');
        $state=filter_var($rawState,FILTER_VALIDATE_INT);
        $date=filter_var($get($prefix.'date'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>253402300799]]);
        if (!$date) $notes[]='Original date unavailable.';
        add('feedback',[
            ($event?'event':'download')=>$target,'kind'=>$review?'review':'comment',
            'author'=>$user,'anonymous'=>(int)($anonymous!=='0'),'created'=>$date?:0,
            'body'=>$body,'rating'=>$rating,'response'=>$response??'','version'=>$version??'',
            'state'=>$state===1?'pending':'hidden','source_dataset'=>$dataset,'source_id'=>$source,
            'source_state'=>$state===false?null:$state,'source_note'=>implode(' ',array_unique($notes))
        ]);
        if ($state!==1) $counts['source_unapproved']++;
        if ($response) $counts['responses']++;
        $counts[$dataset]++;
    }
    return $counts;
}

// Only carry a verified source decision forward once. Later moderator decisions,
// native submissions, closed downloads and uncertain records stay untouched.
function restoreApprovedDownloads(): array {
    global $db;
    ensure($db->inTransaction(),'Restore feedback inside the import transaction.',500);
    $counts=[];
    foreach (['comment'=>'downloads_comments','review'=>'downloads_reviews'] as $kind=>$source) {
        $counts[$kind]=query("UPDATE feedback SET state='published',revision=revision+1
            WHERE state='pending' AND revision=1 AND source_id IS NOT NULL AND source_state=1 AND source_note=''
            AND kind=? AND source_dataset=? AND download IN (SELECT id FROM downloads WHERE hidden=0 AND paid=0)",
            [$kind,$source])->rowCount();
    }
    return $counts;
}

function importFeedback(bool $apply=false): array {
    ensure(PHP_SAPI==='cli','Use the command line to stage feedback.',403);
    return atomic(function() use($apply) {
        $counts=stageImportedFeedback();
        $total=$counts['downloads_comments']+$counts['downloads_reviews']+$counts['calendar_event_comments'];
        if ($apply && $total) add('audit',['actor'=>null,'created'=>time(),'event'=>'Staged '.$total.' feedback entries for review']);
        return ['status'=>$apply?'applied':'preview']+$counts;
    },!$apply);
}

// Repair an older import only if the current text still equals the old
// conversion. This leaves later edits, erased content and moderation intact.
function reformatImportedFeedback(bool $apply=false): array {
    ensure(PHP_SAPI==='cli','Use the command line to reformat feedback.',403);
    require_once __DIR__.'/Import.php';
    return atomic(static function() use($apply): array {
        $counts=['changed'=>0,'unchanged'=>0,'skipped'=>0];
        foreach (query("SELECT dataset,metadata FROM history WHERE dataset IN ('downloads_reviews','downloads_comments')") as $row) {
            $source=json_decode($row['metadata'],true,32,JSON_THROW_ON_ERROR);
            $get=static fn(string $k): string=>is_scalar($source[$k]??null)?trim((string)$source[$k]):'';
            $review=$row['dataset']==='downloads_reviews';
            $prefix=$review?'review_':'comment_';
            $id=$get($prefix.'id');
            $fid=$get($prefix.'fid');
            if (!preg_match('/^[1-9][0-9]*$/D',$id) || !preg_match('/^[1-9][0-9]*$/D',$fid)) {
                $counts['skipped']++;
                continue;
            }
            $item=one("SELECT f.id,f.revision,f.body,f.response FROM feedback f JOIN legacy l
                ON l.local_id=f.download AND l.kind='downloads' WHERE f.source_dataset=? AND f.source_id=?
                AND l.source_id=? AND f.source_note=''",[$row['dataset'],$id,$fid]);
            if (!$item) {$counts['skipped']++;continue;}
            $notes=[];
            $body=$get($prefix.'text');
            $response=$review?$get('review_author_response'):'';
            $new=feedbackSourceText($body,100000,$notes,true);
            $reply=feedbackSourceText($response,100000,$notes,true);
            if ($item['body']===$new && $item['response']===$reply) {$counts['unchanged']++;continue;}
            if ($item['body']!==feedbackSourceText($body,100000,$notes)
                || $item['response']!==feedbackSourceText($response,100000,$notes)
                || $notes || ($item['body']!=='' && $new==='') || ($item['response']!=='' && $reply==='')) {
                $counts['skipped']++;
                continue;
            }
            ensure(query('UPDATE feedback SET body=?,response=?,revision=revision+1 WHERE id=? AND revision=?',
                [$new,$reply,$item['id'],$item['revision']])->rowCount()===1,'Feedback changed. Retry after edits finish.',409);
            $counts['changed']++;
        }
        if ($apply && $counts['changed']) add('audit',['actor'=>null,'created'=>time(),'event'=>'Reformatted '.$counts['changed'].' imported download feedback entries']);
        return ['status'=>$apply?'applied':'preview']+$counts;
    },!$apply);
}

// Every path, including a direct POST, checks the owning record again.
function feedbackTarget(string $type,int $id): array {
    global $admin,$me;
    ensure(isset(FEEDBACK_TYPES[$type]),'Unknown feedback target.',404);
    if ($type==='event') {
        $row=eventRecord($id);
        $closed=!empty($row['hidden']) || !empty($row['archived']);
        $canWrite=!$closed && nextEventSlot($row,time())!==null;
    } else {
        $row=one('SELECT id,title,author,collection,paid,hidden,version FROM downloads WHERE id=?',[$id]);
        ensure($row && isset(collectionsFor($me)[$row['collection']]),'Download not found.',404);
        $closed=$row['paid'] || $row['hidden'];
        ensure($admin || !$closed,'Download not found.',404);
        $canWrite=!$closed;
    }
    return ['closed'=>$closed,'can_write'=>$canWrite,'record'=>$row];
}

function feedbackLocation(string $type,int $id): string {
    return '?p='.($type==='event'?'events':'downloads').'&id='.$id.'#feedback';
}

function feedbackReviewExists(int $download,int $uid): bool {
    // Imported pending or anonymous rows must not disclose their existence
    // through a missing form option or a duplicate-review error.
    return (bool)value("SELECT 1 FROM feedback WHERE download=? AND author=? AND kind='review' AND
        ((source_id IS NULL AND state<>'rejected') OR (anonymous=0 AND state='published'))",[$download,$uid]);
}

function feedbackSubmit(string $type,int $id,int $uid): string {
    global $staff;
    $target=feedbackTarget($type,$id);
    ensure($target['can_write'],'Feedback is closed for this item.',403);
    $body=field('body',20000);
    $stars=field('rating',1,false);
    $review=$stars!=='';
    if ($review) {
        ensure($type==='download' && preg_match('/^[1-5]$/D',$stars),'Choose a rating from one to five stars.');
        ensure($uid!==$target['record']['author'],'You cannot review your own download.',403);
        ensure(!feedbackReviewExists($id,$uid),'You have already submitted a review for this download.',409);
    }
    screenPost('reply');
    throttle('publish:'.$uid,15,60);
    enforcePublishingLimits('reply',$id);
    $now=time();
    if (!$staff && setting('spam','on')==='on' && mb_strlen($body)>=24) {
        $clean=static fn(string $text)=>mb_strtolower(preg_replace('/\s+/u',' ',trim($text)));
        $key=$clean($body);
        foreach (query('SELECT body FROM feedback WHERE author=? AND source_id IS NULL AND created>? ORDER BY created DESC LIMIT 15',[$uid,$now-300]) as $previous)
            if ($clean($previous['body'])===$key) spamRefusal('Posts','Duplicate within five minutes');
    }
    add('feedback',[$type=>$id,'kind'=>$review?'review':'comment','author'=>$uid,'created'=>$now,'body'=>$body,
        'rating'=>$review?(int)$stars:null,'version'=>$review?mb_substr($target['record']['version']??'',0,80):'']);
    $_SESSION['notice']='Thank you. Your '.($review?'review':'comment').' is awaiting approval.';
    return feedbackLocation($type,$id);
}

function feedbackModerate(int $id,int $uid): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $item=one('SELECT * FROM feedback WHERE id=?',[$id]);
    ensure($item,'Feedback not found.',404);
    ensure(field('revision',16)===(string)$item['revision'],'Feedback changed. Reload to see the current decision.',409);
    $decision=field('decision',12);
    $next=match ($decision) {
        'approve'=>$item['state']==='pending'?'published':null,
        'reject'=>$item['state']==='pending'?'rejected':null,
        'hide'=>$item['state']==='published'?'hidden':null,
        'reopen'=>in_array($item['state'],['hidden','rejected'],true)?'pending':null,
        default=>null
    };
    ensure($next!==null,'Choose a valid moderation action.');
    $type=$item['event']?'event':'download';
    $target=$item[$type];
    if ($next==='published') ensure(!feedbackTarget($type,$target)['closed'],'This item is restricted. Keep its feedback private.',403);
    if ($next==='pending' && $item['kind']==='review' && !$item['source_id']) {
        ensure(!value("SELECT 1 FROM feedback WHERE author=? AND download=? AND id<>? AND kind='review'
            AND source_id IS NULL AND state<>'rejected'",[$item['author'],$target,$id]),'This member has submitted a replacement review.',409);
    }
    query('UPDATE feedback SET state=?,revision=revision+1 WHERE id=?',[$next,$id]);
    audit($uid,"Feedback #$id on $type #$target changed to $next");
    $_SESSION['notice']='Feedback updated.';
    $category=field('queue_category',12,false);
    $where=['filter'=>$item['state'],'page'=>max(1,min(1000000,(int)field('queue_page',7,false)))];
    if ($category===$type) {
        $where['category']=$category;
        if (field('queue_id',16,false)===(string)$target) $where['id']=$target;
    }
    return '?p=feedback-review&'.http_build_query($where);
}

function feedbackAction(string $action,int $id,int $uid): string {
    global $db;
    ensure($uid===member() && $db->inTransaction(),'Feedback changes require a signed-in write transaction.',403);
    return match ($action) {
        'feedback-download'=>feedbackSubmit('download',$id,$uid),
        'feedback-event'=>feedbackSubmit('event',$id,$uid),
        'feedback-moderate'=>feedbackModerate($id,$uid),
        default=>throw new Problem('Unknown feedback action.',404)
    };
}

function feedbackEntry(array $item): void {
    $author=$item['anonymous']?cxHtml('Anonymous'):personLink($item);
    echo '<div class="row feedback-meta"><strong>'.$author.'</strong>';
    if ($item['created']) echo '<small>'.ago($item['created']).'</small>';
    if ($item['kind']==='review') {
        $stars=max(0,min(5,(int)$item['rating']));
        if ($stars) echo '<span class="feedback-stars" role="img" aria-label="'.cxHtml('{n} out of 5 stars',['n'=>$stars]).'">'.
            str_repeat('★',$stars).str_repeat('☆',5-$stars).'</span>';
        else echo '<span class="badge">'.cxHtml('Unrated review').'</span>';
        if ($item['version']!=='') echo '<small>'.cxHtml('Version').' '.esc($item['version']).'</small>';
    }
    echo '</div>';
    $plainEvent=$item['source_id'] && !empty($item['event']);
    $download=!empty($item['download']);
    if ($item['body']!=='') echo '<div class="body'.($download?' feedback-text':'').'">'.
        ($plainEvent?esc($item['body']):bodyHtml($item['body'],paragraphs:$download)).'</div>';
    if ($item['response']!=='') echo '<blockquote class="body feedback-text feedback-reply"><strong>'.cxHtml('Response from the download author').'</strong>'.
        bodyHtml($item['response'],paragraphs:true).'</blockquote>';
}

function feedbackPanel(string $type,int $id): void {
    global $admin,$me,$offset;
    $target=feedbackTarget($type,$id);
    $download=$type==='download';
    echo '<section id="feedback" class="card pad stack"><h2>'.($download?cxHtml('Reviews and comments'):cxHtml('Event comments')).'</h2>';
    if ($admin) echo '<div><a class="btn soft" href="?p=feedback-review&amp;category='.$type.'&amp;id='.$id.'">Review feedback</a></div>';
    if ($target['closed']) {
        echo '<p class="muted">'.cxHtml('Feedback is closed for this item.').'</p></section>';
        return;
    }
    if (!$download && $target['record']['recurrence']!=='none') echo '<small>'.cxHtml('Comments apply to all occurrences of this event.').'</small>';
    $where="$type=? AND state='published'";
    $stats=one("SELECT count(*) total,count(CASE WHEN kind='review' THEN 1 END) reviews,count(rating) ratings,avg(rating) average FROM feedback WHERE $where",[$id]);
    if ($stats['ratings']) echo '<strong>'.number_format((float)$stats['average'],1).' out of 5 based on '.number_format($stats['ratings']).
        ($stats['ratings']===1?' rating':' ratings').'</strong>';
    if ($download && $stats['total']) {
        $filter=param('filter');
        if (!in_array($filter,['review','comment'],true)) $filter='';
        $counts=[''=>$stats['total'],'review'=>$stats['reviews'],'comment'=>$stats['total']-$stats['reviews']];
        echo '<nav class="row tools" aria-label="Download feedback">';
        foreach ([''=>'All','review'=>'Reviews','comment'=>'Comments'] as $key=>$label) {
            echo '<a class="btn '.($filter===$key?'primary':'soft').'" '.($filter===$key?'aria-current="page" ':'').
                'href="?p=downloads&amp;id='.$id.($key?'&amp;filter='.$key:'').'#feedback">'.cxHtml($label).' · '.number_format($counts[$key]).'</a>';
        }
        echo '</nav>';
        if ($filter!=='') $where.=" AND kind='$filter'";
        $stats['total']=$counts[$filter];
    }
    $pages=pageCount($stats['total']);
    pagination($pages,'Top');
    if (!$stats['total']) echo '<p class="muted">'.cxHtml('No feedback has been published yet.').'</p>';
    foreach (query("SELECT f.*,u.name username FROM feedback f LEFT JOIN users u ON u.id=f.author
        WHERE $where ORDER BY f.created DESC,f.id DESC LIMIT ".PAGE." OFFSET $offset",[$id]) as $item) {
        echo '<article class="stack'.($download?' feedback-entry':'').'" id="feedback-'.$item['id'].'">';
        feedbackEntry($item);
        echo '</article>';
    }
    pagination($pages);
    if (!$target['can_write']) echo '<small>'.cxHtml('Comments are closed for this event.').'</small>';
    elseif (!$me) echo '<p><a href="?p=login">'.cxHtml('Sign in to leave feedback').'</a></p>';
    else {
        echo form('feedback-'.$type,$id);
        $canRate=$download && $me['id']!==$target['record']['author'] && !feedbackReviewExists($id,$me['id']);
        if ($canRate) {
            $choices=[''=>cxText('Comment without rating')];
            for ($n=5;$n>=2;$n--) $choices[$n]=cxText('Review · {n} stars',['n'=>$n]);
            $choices[1]=cxText('Review · 1 star');
            echo '<label>'.cxHtml('Feedback type').'<select name="rating">'.options($choices,'').'</select></label>';
        }
        echo '<label>'.cxHtml('Your feedback').'<textarea name="body" rows="5" maxlength="20000" required></textarea></label>'.
            '<small>'.cxHtml('Feedback appears after administrator approval.').'</small><div><button class="primary">'.cxHtml('Submit feedback').'</button></div></form>';
    }
    echo '</section>';
}

function feedbackReviewPage(): void {
    global $admin,$offset,$page;
    ensure($admin,'Administrator access required.',403);
    $state=param('filter','pending');
    $type=param('category');
    $id=(int)param('id','0');
    ensure(isset(FEEDBACK_STATES[$state]) && ($type==='' || isset(FEEDBACK_TYPES[$type])) &&
        $id>=0 && (!$id || $type!==''),'Invalid feedback filter.',400);
    $where='f.state=?';
    $args=[$state];
    if ($type!=='') {
        if ($id) {
            $where.=" AND f.$type=?";
            $args[]=$id;
        } else $where.=" AND f.$type IS NOT NULL";
    }
    titleBar('Review feedback','<a class="btn soft" href="?p=feedback-review">All pending feedback</a>');
    echo '<section class="card pad stack"><p>Check each comment, rating and author response together before approval. Imported entries without a confirmed approval start in Hidden.</p>'.
        '<form method="get" action="./" class="tools"><input type="hidden" name="p" value="feedback-review">'.
        '<label>Status<select name="filter">'.options(FEEDBACK_STATES,$state).'</select></label>';
    if ($id) {
        $target=feedbackTarget($type,$id);
        echo '<input type="hidden" name="category" value="'.$type.'"><input type="hidden" name="id" value="'.$id.'">'.
            '<a href="'.esc(feedbackLocation($type,$id)).'">'.esc($target['record']['title']).'</a>';
    } else echo '<label>Area<select name="category">'.options([''=>'All areas']+FEEDBACK_TYPES,$type).'</select></label>';
    echo '<button class="soft">Filter</button></form></section>';
    $count=(int)value("SELECT count(*) FROM feedback f WHERE $where",$args);
    $pages=pageCount($count);
    echo '<p class="muted">'.number_format($count).' '.($count===1?'entry':'entries').' · '.FEEDBACK_STATES[$state].'</p>';
    pagination($pages,'Top');
    $sql="SELECT f.*,u.name username,coalesce(d.title,e.title) target,
        coalesce(d.hidden,e.hidden,1) restricted,d.paid
        FROM feedback f LEFT JOIN users u ON u.id=f.author LEFT JOIN downloads d ON d.id=f.download
        LEFT JOIN events e ON e.id=f.event WHERE $where ORDER BY f.created DESC,f.id DESC LIMIT ".PAGE." OFFSET $offset";
    foreach (query($sql,$args) as $item) {
        $kind=$item['event']?'event':'download';
        $restricted=$item['restricted'] || $item['paid'];
        echo '<article class="card pad stack"><h2><a href="'.esc(feedbackLocation($kind,$item[$kind])).'">'.esc($item['target']).'</a></h2>';
        if ($item['source_id']) {
            echo '<small>Imported '.esc($item['kind']).' #'.$item['source_id'].' · Source approval '.esc($item['source_state']??'unknown').'</small>';
            if ($item['source_note']!=='') echo '<p class="notice">'.esc($item['source_note']).'</p>';
        }
        feedbackEntry($item);
        if ($restricted) echo '<small>This listing or event is restricted. Publication is unavailable.</small>';
        echo form('feedback-moderate',$item['id'],'tools').
            '<input type="hidden" name="revision" value="'.$item['revision'].'"><input type="hidden" name="queue_page" value="'.$page.'">'.
            '<input type="hidden" name="queue_category" value="'.$type.'"><input type="hidden" name="queue_id" value="'.$id.'">';
        if ($state==='pending') {
            if (!$restricted) echo '<button name="decision" value="approve" class="primary">Approve</button>';
            echo '<button name="decision" value="reject" class="soft">Reject</button>';
        } elseif ($state==='published') echo '<button name="decision" value="hide" class="soft">Hide</button>';
        else echo '<button name="decision" value="reopen" class="soft">Return to review</button>';
        echo '</form></article>';
    }
    pagination($pages);
}
