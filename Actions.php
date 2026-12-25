<?php
declare(strict_types=1);
require_once __DIR__.'/DeleteReply.php';
require_once __DIR__.'/PostApprovals.php';
require_once __DIR__.'/LoginIdentity.php';
require_once __DIR__.'/ProfileIdentity.php';

// An edit under review hides only the post. Do not let an unreviewed edit
// publish new field values on the still-visible topic.
function topicFieldsEditable(array $p,bool $review): bool {
    return !$review && !$p['hidden'] && AddonFields::definitions()
        && openingPostId((int)$p['topic'])===(int)$p['id'];
}
function field(string $k,int $max=100,bool $required=true): string {
    $v=$_POST[$k]??'';
    ensure(is_string($v) && mb_check_encoding($v,'UTF-8') && !str_contains($v,"\0") && mb_strlen($v)<=$max,'Invalid or oversized field: '.$k);
    ensure(!$required || trim($v)!=='','Complete the '.$k.' field.');
    return trim($v);
}
require_once __DIR__.'/Flood.php';
function sessionFor(?array $u,bool $signIn=false): void {
    if ($u) forgetOnlineGuest();
    ensure(session_regenerate_id(true),'Unable to renew your session. Sign in again.',503);
    // A session rotation, admin unlock or unfinished MFA challenge is not a login.
    if ($u && $signIn) {
        $now=time();
        query('UPDATE users SET last_login=? WHERE id=? AND version=? AND blocked=0 AND last_login<?',
            [$now,$u['id'],$u['version'],$now]);
    }
    $_SESSION=['csrf'=>bin2hex(random_bytes(32)),'touched'=>time(),'started'=>time()];
    if ($u) $_SESSION+=['uid'=>$u['id'],'version'=>$u['version']];
}
function secretField(string $key): string {
    $p=$_POST[$key]??null;
    ensure(is_string($p) && strlen($p)<=512,'Enter your password.');
    return $p;
}
function loginDestination(): string {
    $reply=isset($_POST['reply'])?(int)field('reply',16):0;
    $page=isset($_POST['page'])?max(1,min(1000000,(int)field('page',7))):1;
    if ($reply>0) return '?p=topic&id='.$reply.'&page='.$page.'#reply';
    if (isset($_POST['new'])) return '?p=new&id='.(int)field('new',16);
    if ($download=returnDownloadId($_POST['return_download']??null)) return '?p=downloads&id='.$download;
    if (($_POST['return_chat']??null)==='1') return '?p=chat';
    return FriendlyUrls::loginReturn($_POST['return_page']??null);
}
function authenticate(string $action): string {
    $identifier=field('email',254);
    $password=secretField('password');
    if ($action==='register') return registerMember(emailFor($identifier),$password);
    $user=loginIdentityUser($identifier,loginIdentityMode());
    // Both identifiers share the existing email budget, including attempts
    // made before a change to the site's sign-in policy.
    applyFloodRule('login-email',strtolower($user['email']??$identifier));
    $next=loginDestination();
    $hash=$user['password']??null;
    if (!$hash) {
        $activated=null;
        if ($user && getenv('CX_PASSWORD_IMPORT_KEY')) {
            require_once __DIR__.'/PasswordBridge.php';
            $activated=PasswordBridge::exchange($user,$password);
        }
        if (!$activated) {
            password_hash('unavailable', PASSWORD_ARGON2ID);
            throw new Problem('Sign-in details were not accepted.',403);
        }
        $user=$activated;
    } elseif (str_starts_with($hash,'cx-smf20:') && getenv('CX_LOCAL_ONLY')==='1') {
        require_once __DIR__.'/SmfLegacyLogin.php';
        ensure(SmfLegacyLogin::exchange($user,$password),'Sign-in details were not accepted.',403);
        $hash=null; // The exchange already installed the current password format.
    } else {
        ensure(password_verify($password,$hash) && !$user['blocked'],'Sign-in details were not accepted.',403);
    }
    if ($hash && password_needs_rehash($hash,PASSWORD_ARGON2ID)) {
        // Rehashing doesn't change the minimum length for an existing account.
        query('UPDATE users SET password=? WHERE id=? AND version=?',[password_hash($password,PASSWORD_ARGON2ID),$user['id'],$user['version']]);
    }
    return completeCommunityLogin($user,$next);
}
// Password and provider sign-ins share session rotation and second-factor checks.
function completeCommunityLogin(array $user,string $next): string {
    if (value('SELECT 1 FROM two_step WHERE user=?',[$user['id']])) {
        sessionFor(null);
        $_SESSION['second']=['uid'=>$user['id'],'version'=>$user['version'],'expires'=>time()+300,'next'=>$next];
        return '?p=second';
    }
    ensure(!Assurance::restricted(),'Sign-in details were not accepted.',403);
    sessionFor($user,true);
    return $next;
}
// PHP sends one scalar file for older clients and parallel arrays for a
// multiple picker. Reject partial batches before adding any file to the post.
function upload(int $pid): void {
    $input=$_FILES['attachment']??null;
    $expected=$_POST['attachment_count']??'';
    ensure(is_string($expected) && ($expected==='' || preg_match('/^(0|[1-9][0-9]?)$/D',$expected)),
        'Invalid attachment count.');
    $files=[];
    if (isset($_POST['attachment_batch'])) {
        ensure(!$input && !$_FILES,'Use one attachment transfer method.');
        $author=(int)value('SELECT author FROM posts WHERE id=?',[$pid]);
        ensure($author===member(),'Cannot attach files to this post.',403);
        UploadChunks::consume(field('attachment_batch',48),$author,(int)$expected,
            static fn($staged)=>savePostBatch($pid,$staged,true));
        return;
    }
    if ($input!==null) {
        ensure(is_array($input) && isset($input['error']),'Invalid attachment selection.');
        $errors=$input['error'];
        $multi=is_array($errors);
        if ($multi) {
            ensure(array_is_list($errors) && count($errors)<=20,'Select up to 20 files.');
            foreach (['name','tmp_name','size'] as $key) {
                ensure(is_array($input[$key]??null) && array_keys($input[$key])===array_keys($errors),
                    'Incomplete file selection.');
            }
        }
        foreach ($multi?$errors:[$errors] as $index=>$error) {
            $f=[];
            foreach (['name','tmp_name','size'] as $key) $f[$key]=$multi?$input[$key][$index]:($input[$key]??null);
            ensure(is_string($f['name']) && is_string($f['tmp_name']) && is_int($f['size']),'Invalid attachment selection.');
            if ($error===UPLOAD_ERR_NO_FILE && $f['name']==='' && $f['size']===0 && $f['tmp_name']==='') continue;
            ensure($error===UPLOAD_ERR_OK && $f['size']>0 && is_uploaded_file($f['tmp_name']),
                'Cannot accept this attachment. Choose a non-empty file within the allowed size.');
            $files[]=$f;
        }
    }
    ensure($expected==='' || (int)$expected===count($files),'Not all selected files arrived. Choose the files again.');
    if (!$files) return;
    savePostBatch($pid,$files,false);
}
function savePostBatch(int $pid,array $files,bool $split): void {
    // Recheck the actual destination inside the publication transaction.
    // A staged batch could have started in another forum or under older rules.
    $target=one('SELECT p.author,t.board FROM posts p JOIN topics t ON t.id=p.topic WHERE p.id=?',[$pid]);
    ensure($target && forumAttachmentAllowed((int)$target['board'],true),'Attachments are unavailable in this forum.',403);
    $author=(int)$target['author'];
    $limits=postUploadLimits($author,$split);
    ensure($limits['count'] && $limits['bytes'],'Uploads are unavailable for your group.',403);
    ensure(count($files)<=$limits['count'],'Too many attachments. Choose up to '.$limits['count'].' files.');
    $bytes=array_sum(array_column($files,'size'));
    ensure($bytes<=$limits['total'],'The combined attachments are too large for one post.');
    ensure($limits['retained']===null || $bytes<=$limits['retained'],'This upload would exceed your stored attachment allowance.');
    ensure($limits['daily']===null || $bytes<=$limits['daily'],'This upload would exceed your daily allowance. Try a smaller file or wait until midnight UTC.',429);
    foreach ($files as $f) {
        ensure($f['size']<=$limits['bytes'],'Each attachment must fit within '.postUploadSize($limits['bytes']).'.');
        $data=file_get_contents($f['tmp_name'],false,null,0,$limits['bytes']+1);
        ensure(is_string($data) && strlen($data)===$f['size'],'Could not read the complete attachment.');
        // All files share the post transaction, including quota accounting.
        if ($split) UploadChunks::save($pid,$f,$data);
        else saveAttachment($pid,$f['name'],$data,$f['tmp_name']);
        unset($data);
    }
}

function saveBoard(int $id): string {
    $parent=(int)field('parent',16,false)?:null;
    $name=field('name',120);
    $kind=field('kind');
    $icon=field('icon');
    $access=field('access');
    ensure(in_array($kind,['category','discussions','questions','redirect'],true) && in_array($icon,ICONS,true) && in_array($access,['public','members','groups','admin'],true),'Invalid forum options.');
    if ($id) {
        board($id);
        if ($kind==='category' || $kind==='redirect') ensure(!value('SELECT 1 FROM topics WHERE board=?',[$id]),'Move topics before changing the forum type.');
    }
    if ($parent) {
        $cur=board($parent);
        while (true) {
            ensure($cur['id']!==$id,'A forum cannot contain itself.');
            if (!$cur['parent']) break;
            $cur=board($cur['parent']);
        }
    }
    $url=field('destination',240,false);
    if ($kind==='redirect') ensure(filter_var($url,FILTER_VALIDATE_URL) && str_starts_with($url,'https://'),'Enter an HTTPS link.');
    $desc=field('description',3000,false);
    $pos=(int)field('position',8,false);
    $read=(int)isset($_POST['readonly']);
    if (!$id) $id=add('boards',['name'=>$name]);
    query('UPDATE boards SET name=?,description=?,parent=?,access=?,kind=?,position=?,icon=?,readonly=?,destination=? WHERE id=?',
        [$name,$desc,$parent,$access,$kind,$pos,$icon,$read,$url,$id]);
    query('DELETE FROM grants WHERE board=?',[$id]);
    if ($access==='groups') {
        $teams=$_POST['teams']??[];
        ensure(is_array($teams) && $teams,'Choose at least one group.');
        $valid=array_column(rows('SELECT id FROM teams'),null,'id');
        $seen=[];
        foreach ($teams as $team) {
            ensure(is_string($team) && (string)(int)$team===$team && isset($valid[$team]) && !isset($seen[$team]),'Select valid groups.');
            $seen[$team]=true;
            add('grants',['board'=>$id,'team'=>(int)$team]);
        }
    }
    audit(member(),"Updated forum #$id ($access)");
    $_SESSION['notice']='Forum saved.';
    return '?p=admin-forums';
}
// Enhanced controls send the intended state. A retry after a lost response
// must never inadvertently undo a save or replace an imported reaction.
function updateTopicChoice(string $action,int $id,int $uid): void {
    $post=$action==='like';
    PostApprovals::requireOpen($post?post($id):topic($id));
    $table=match($action){'like'=>'reactions','follow'=>'follows','bookmark'=>'bookmarks'};
    $key=$post?'post':'topic';
    $wanted=array_key_exists('set_to',$_POST)?field('set_to',1):null;
    ensure(in_array($wanted,[null,'0','1'],true),'Invalid choice.');
    if ($wanted!=='1') {
        $deleted=query("DELETE FROM $table WHERE $key=? AND user=?",[$id,$uid])->rowCount();
        if ($deleted || $wanted==='0') return;
    }
    if ($post) query("INSERT INTO reactions(post,user,label) VALUES(?,?,?) ON CONFLICT(post,user) DO NOTHING",[$id,$uid,'Like']);
    else query("INSERT INTO $table(topic,user) VALUES(?,?) ON CONFLICT(topic,user) DO NOTHING",[$id,$uid]);
}

function topicChoiceResult(string $action,int $id,int $uid): array {
    $result=['action'=>$action,'id'=>$id,'active'=>false];
    if ($action==='like') {
        $result['reactions']=[];
        foreach (rows('SELECT label,COUNT(*) n,MAX(CASE WHEN user=? THEN 1 ELSE 0 END) mine
            FROM reactions WHERE post=? GROUP BY label ORDER BY label',[$uid,$id]) as $row) {
            $result['reactions'][]=$row['label'].' '.$row['n'];
            if ($row['mine']) $result['active']=true;
        }
    } else {
        $table=match($action){'follow'=>'follows','bookmark'=>'bookmarks'};
        $result['active']=(bool)value("SELECT 1 FROM $table WHERE topic=? AND user=?",[$id,$uid]);
    }
    return $result;
}

function change(string $action,int $id): string {
    global $me,$staff,$admin,$scope;
    $uid=member();
    $now=time();
    if ($action==='submit-download') return MemberPackages::submit();
    if (in_array($action,['notification-save','notification-confirm','notification-stop'],true)) return notificationMailAction($action,$uid);
    if (in_array($action,['download-follow','download-unfollow'],true)) return downloadFollowAction($action,$id);
    if (str_starts_with($action,'layout-')) return pageLayoutAction($action,$id);
    if (str_starts_with($action,'block-')) return blockAction($action,$id);
    if (str_starts_with($action,'chat-')) return chatChange($action,$id);
    if (str_starts_with($action,'addon-')) return addonChange($action,$id);
    if (str_starts_with($action,'promotion-')) {
        ensure($admin,'Administrator access required.',403);
        require_once __DIR__.'/Promotions.php';
        return promotionAction($action,$id,$uid);
    }
    if (in_array($action,['post-image-hide','post-image-restore'],true)) return postImageAction($action,$id);
    if (str_starts_with($action,'moderation-')) return moderationAction($action,$id);
    if (str_starts_with($action,'status-')) return statusAction($action,$id);
    if (str_starts_with($action,'privacy-')) return privacyAction($action,$id,$uid);
    if (str_starts_with($action,'identity-')) return profileIdentityAction($action,$id);
    if (str_starts_with($action,'poll-')) {
        if ($action!=='poll-setting') PostApprovals::requireOpen(topic($id));
        return pollAction($action,$id);
    }
    if ($action==='event-rsvp') return attendEvent($id);
    if (str_starts_with($action,'commerce-')) return commerceAction($action,$id);
    if (str_starts_with($action,'achievement-')) return achievementAction($action,$id);
    if (str_starts_with($action,'feedback-')) return feedbackAction($action,$id,$uid);
    if (str_starts_with($action,'blog-')) return blogAction($action,$id);
    if (str_starts_with($action,'club-')) return clubAction($action,$id,$uid);
    if (str_starts_with($action,'course-')) return courseAction($action,$id);
    switch ($action) {
        case 'gallery-album': case 'gallery-upload': case 'gallery-caption':
        case 'gallery-hide': case 'gallery-approve': case 'gallery-reject':
            return galleryAction($action,$id);
        case 'theme-inspect': case 'theme-import': case 'theme-cancel':
            return themeImportAction($action);
        case 'logout':
            sessionFor(null); return '';
        case 'two-step-start': case 'two-step-enable': case 'two-step-disable': case 'two-step-finish':
            return twoStepChange($action);
        case 'profile':
            query('UPDATE users SET bio=?,listed=? WHERE id=?',[field('bio',1000,false),(int)isset($_POST['listed']),$uid]);
            return '?p=member&id='.$uid;
        case 'password':
            ensure(password_verify(secretField('current'),$me['password']),'Current password incorrect.',403);
            query('UPDATE users SET password=?,version=version+1 WHERE id=?',[passwordFor(secretField('password')),$uid]);
            sessionFor(null); return '?p=login';
        case 'create': case 'reply':
            $body=field('body',50000);
            // Two sessions may both pass the initial spam check before either
            // commits. Compare again under the forum's existing writer lock.
            if (!$staff && mb_strlen($body)>=24 && setting('spam','on')==='on')
                screenRecentContent($action,$uid,'Posts',$body);
            $review=PostApprovals::required($action==='create'?'topics':'replies');
            $hidden=$review?PostApprovals::PENDING:0;
            $board=null;
            if ($action==='create') {
                $board=(int)field('board',16);
                board($board,true);
                $expiry=array_key_exists('lock_mode',$_POST)?TopicLocks::fromForm($now):0;
                $id=addForumRecord('topics',['board'=>$board,'title'=>field('title',180),'tags'=>field('tags',150,false),
                    'created'=>$now,'updated'=>$now,'author'=>$uid,'hidden'=>$hidden,'lock_at'=>$expiry]);
                if ($expiry!==0) TopicLocks::record($uid,$id,$expiry);
                createPoll($id);
                AddonFields::save($id);
                add('follows',['topic'=>$id,'user'=>$uid]);
            } else {
                $parent=topic($id,true);
                PostApprovals::requireOpen($parent);
                ensure(!$review || !$parent['hidden'],'Restore the discussion before submitting a reply for review.',409);
            }
            $pid=addForumRecord('posts',['author'=>$uid,'topic'=>$id,'created'=>$now,'body'=>$body,'hidden'=>$hidden]);
            upload($pid);
            if ($review) return PostApprovals::submitted($action,$id,$board);
            PostApprovals::publish($pid,$id,$uid,$board,newTopic:$action==='create');
            return postUrl($pid);
        case 'edit':
            $p=post($id,true);
            ensure($staff || $p['author']===$uid,'Access denied.',403);
            PostApprovals::requireOpen($p);
            $review=PostApprovals::required('edits');
            ensure(!$review || (!$p['hidden'] && !topic($p['topic'])['hidden']),'Restore hidden content before submitting an edit for review.',409);
            if (topicFieldsEditable($p,$review)) AddonFields::save((int)$p['topic']);
            else ensure(!isset($_POST['addon_fields']) && !isset($_POST['addon_fields_revision']),'Reload the edit form.',409);
            Assurance::captureEdit($p,$uid);
            // A second edit in the same second must invalidate any earlier review.
            $edited=max($now,(int)$p['edited']+1);
            query('UPDATE posts SET body=?,edited=?,hidden=? WHERE id=?',
                [field('body',50000),$edited,$review?PostApprovals::PENDING:$p['hidden'],$id]);
            if ($staff && $p['author']!==$uid) audit($uid,"Edited post #$id");
            if ($review) return PostApprovals::submitted($action,$p['topic'],null);
            return postUrl($id);
        case 'like': case 'bookmark': case 'follow':
            updateTopicChoice($action,$id,$uid);
            return $action==='like'?postUrl($id):'?p=topic&id='.$id;
        case 'report':
            PostApprovals::requireOpen(post($id));
            query('INSERT OR REPLACE INTO flags(post,user,reason) VALUES(?,?,?)',[$id,$uid,field('reason',500)]);
            $_SESSION['notice']='Report submitted for review.';return postUrl($id);
        case 'watch':
            board($id);
            if (!query('DELETE FROM board_follows WHERE board=? AND user=?',[$id,$uid])->rowCount())
                add('board_follows',['user'=>$uid,'board'=>$id]);
            return '?p=board&id='.$id;
        case 'read':
            $filter=NotificationControl::alertFilter(NotificationControl::inApp());
            // Match the bell and notification list, including the current board permissions.
            query("UPDATE alerts SET seen=1 WHERE user=? AND seen=0 AND EXISTS
                (SELECT 1 FROM posts p JOIN topics t ON t.id=p.topic WHERE p.id=alerts.post
                 AND p.hidden=0 AND t.hidden=0 AND t.board IN ($scope)$filter)",[$uid]);
            return '?p=alerts';
        case 'send':
            if (!$id) {
                $other=(int)field('recipient',16);
                ensure($uid!==$other && value('SELECT 1 FROM users WHERE id=? AND listed=1 AND blocked=0 AND password IS NOT NULL',[$other]),'Recipient unavailable.');
                $id=add('threads',['title'=>field('title',180),'updated'=>$now]);
                foreach ([$other,$uid] as $person) add('participants',['thread'=>$id,'user'=>$person]);
            } else threadFor($id);
            $message=add('messages',['thread'=>$id,'author'=>$uid,'created'=>$now,'body'=>field('body',30000)]);
            query('UPDATE threads SET updated=? WHERE id=?',[$now,$id]);
            query('UPDATE participants SET seen=(user=?) WHERE thread=?',[$uid,$id]);
            // Match the display order even if several people reply within one second.
            $before=value('SELECT COUNT(*) FROM messages WHERE thread=? AND (created,id)<(?,?)',[$id,$now,$message]);
            return '?p=inbox&id='.$id.'&page='.(1+intdiv($before,PAGE)).'#message-'.$message;
    }
    ensure($staff,'Staff only.',403);
    switch ($action) {
        case 'topic-lock-schedule':
            return TopicLocks::save($id,$uid,$now);
        case 'locked':
            $current=topic($id);
            PostApprovals::requireOpen($current);
            return TopicLocks::toggle($current,$uid);
        case 'pinned': case 'hidden': case 'featured':
            PostApprovals::requireOpen(topic($id));
            query("UPDATE topics SET $action=1-$action WHERE id=?",[$id]);
            audit($uid,"Toggled $action on topic #$id");return '?p=topic&id='.$id;
        case 'move':
            PostApprovals::requireOpen(topic($id));
            $target=(int)field('board',16);
            board($target,true);
            ensure($admin,'Only administrators can move topics across audiences.',403);
            ensure(!value('SELECT 1 FROM posts WHERE topic=? AND hidden=2 LIMIT 1',[$id]),'Review pending posts before moving this discussion.',409);
            query('UPDATE topics SET board=? WHERE id=?',[$target,$id]);
            audit($uid,"Moved topic #$id to forum #$target");return '?p=topic&id='.$id;
        case 'moderate': case 'resolve': case 'answer':
            $p=post($id);
            if ($action!=='resolve') PostApprovals::requireOpen($p);
            if ($action==='moderate') {
                query('UPDATE posts SET hidden=1-hidden WHERE id=?',[$id]);
                updateTopic($p['topic']);
            } elseif ($action==='resolve') query('UPDATE flags SET closed=1 WHERE post=?',[$id]);
            else query('UPDATE topics SET answer=CASE WHEN answer=? THEN NULL ELSE ? END WHERE id=?',[$id,$id,$p['topic']]);
            audit($uid,"$action post #$id");
            return $action==='resolve'?'?p=reports':postUrl($id);
    }
    ensure($admin,'Administrator access required.',403);
    if ($action==='approval-settings') return ApprovalPolicy::save($id);
    if (in_array($action,['approve-post','decline-post'],true)) return PostApprovals::decide($id,$action==='approve-post');
    if (in_array($action,['approve-download','decline-download'],true)) {
        require_once __DIR__.'/DownloadApprovals.php';
        return DownloadApprovals::decide($id,$action==='approve-download');
    }
    if ($action==='languages') return UiLanguage::save();
    if (str_starts_with($action,'manage-member-')) return manageMember($action,$id,$uid);
    if (in_array($action,['manage-download-category','manage-download-listing','manage-download-state'],true)) return manageDownload($action,$id,$uid);
    switch ($action) {
        case 'trash-topic': case 'recover-topic': return trashTopic($id,$action==='recover-topic');
        case 'delete-reply': case 'delete-topic': return deleteForumRecord($action==='delete-topic',$id);
        case 'rss-import-preview': case 'rss-import-apply': case 'rss-import-cancel': return rssImportAction($action,$uid);
        case 'posting-controls': return savePostingControls($uid);
        case 'crawler-settings':
            require_once __DIR__.'/CrawlerPolicy.php';
            return CrawlerPolicy::save();
        case 'site-cache-save': case 'site-cache-purge': case 'forum-cache-save': return siteCacheAction($action,$uid);
        case 'group-limits-save': return saveGroupLimits($id,$uid);
        case 'group-add': case 'group-access-save': return groupAccessAction($action,$id,$uid);
        case 'rss-subscribe': case 'rss-unsubscribe': return rssScheduleAction($action,$id,$uid);
        case 'general-settings': return saveGeneralSettings($uid);
        case 'ip-add': case 'ip-remove': case 'embed-settings': case 'ads-settings': return controlAction($action,$id);
        case 'email-settings': return saveEmailSettings($uid);
        case 'settings':
            configure('title',field('title',60));
            configure('intro',field('intro',200,false));
            configure('registration',isset($_POST['open'])?'open':'closed');
            audit($uid,'Changed site settings');
            return '?p=admin';
        case 'board': return saveBoard($id);
        case 'forum-permissions':
            require_once __DIR__.'/ForumPermissions.php';
            return ForumPermissions::save($id,$uid);
        case 'save-tasks': require_once __DIR__.'/ScheduledTasks.php';return ScheduledTasks::save();
        case 'guard': case 'approve-signup': case 'reject-signup': return registrationAdmin($action,$id);
        case 'event': return saveEvent($id);
        case 'save-page': return savePage($id);
        case 'save-homepage': return saveHomepage();
        case 'menu-order': return menuOrderAction($id);
        case 'save-menu': return changeNavigation($id);
        case 'appearance': case 'theme-default': case 'theme-copy': case 'theme-toggle':
            return themeAdmin($action,$id);
        case 'storage-budgets': return saveStorageBudgets($uid);
        case 'upload-types': return savePostFormats($uid);
        case 'storage':
            foreach (STORAGE as $kind=>$label) saveRoot($kind,field($kind,2000,false));
            if (isset($_POST['attachment_store'])) selectNativeStorage(field('attachment_store',32));
            saveSizePolicy(isset($_POST['allow_different_sizes']));
            audit($uid,'Updated file storage paths');
            $_SESSION['notice']='Storage paths saved. Run the media check after switching libraries.';
            return '?p=storage';
        case 'collection':
            $access=field('access');
            ensure(in_array($access,['public','members','admin'],true),'Invalid audience.');
            query('UPDATE collections SET access=? WHERE id=?',[$access,$id]);
            audit($uid,"Changed download category #$id to $access");
            return '?p=migration';
        case 'account':
            $role=field('role');
            ensure($id!==1 && $id!==$uid && in_array($role,['member','moderator'],true),'Invalid role.');
            // The older combined form carries no account version. Never let a
            // stale profile form remove or replace an administrator's timer.
            ensure(!value('SELECT 1 FROM timed_bans WHERE user=?',[$id]),'Manage the timed ban in Members.',409);
            ensure(query("UPDATE users SET role=?,blocked=?,version=version+1 WHERE id=? AND role!='admin'",[$role,(int)isset($_POST['blocked']),$id])->rowCount(),'Administrator accounts cannot be changed here.');
            query('DELETE FROM activation_requests WHERE user=?',[$id]);
            audit($uid,"Changed access for account #$id");
            return '?p=member&id='.$id;
        default: throw new Problem('Unknown action.',400);
    }
}
