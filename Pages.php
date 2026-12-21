<?php
declare(strict_types=1);
require_once __DIR__.'/LoginIdentity.php';
require_once __DIR__.'/MemberActivity.php';

function boardChoices(): array {
    global $boards,$staff;
    $out=[];
    foreach ($boards as $id=>$b) {
        if (in_array($b['kind'],['category','redirect']) || ($b['readonly'] && !$staff) || !($b['can_start']??true)) continue;
        $prefix=$b['parent']?$boards[$b['parent']]['name'].' / ':'';
        $out[$id]=$prefix.$b['name'];
    }
    return $out;
}
// Use a bounded number of index scans on MySQL. The caller binds one ID per
// visible board. Hidden topics and topics without a visible post take no slots.
function recentBoardCandidates(int $count,int $limit): ?string {
    global $db;
    if (!isMysql($db) || $count<2 || $count>96) return null;
    $part="(SELECT t.id,t.title,t.updated,t.board FROM topics t WHERE t.board=? AND t.hidden=0
        AND (SELECT 1 FROM posts p WHERE p.topic=t.id AND p.hidden=0 LIMIT 1)=1
        ORDER BY t.updated DESC,t.id DESC LIMIT $limit)";
    return implode(' UNION ALL ',array_fill(0,$count,$part));
}
function latestBoardPosts(array $ids): array {
    if (!$ids) return [];
    $fields='p.id,p.author,p.guest,p.created,u.name username,t.title';
    $joins='JOIN posts p ON p.id=(SELECT m.id FROM posts m WHERE m.topic=t.id AND m.hidden=0 ORDER BY m.created DESC,m.id DESC LIMIT 1)
        LEFT JOIN users u ON u.id=p.author';
    $candidates=recentBoardCandidates(count($ids),1);
    if ($candidates!==null) {
        return array_column(rows("SELECT t.board,$fields FROM ($candidates) t $joins",array_values($ids)),null,'board');
    }
    $visible=implode(',',array_map('intval',$ids));
    return array_column(rows("SELECT b.id board,$fields
        FROM boards b JOIN topics t ON t.id=(SELECT x.id FROM topics x WHERE x.board=b.id AND x.hidden=0
            AND EXISTS(SELECT 1 FROM posts WHERE topic=x.id AND hidden=0) ORDER BY x.updated DESC,x.id DESC LIMIT 1)
        $joins WHERE b.id IN ($visible)"),null,'board');
}
function boardList(?int $parent=null): void {
    global $boards,$scope,$staff,$me;
    $byParent=[];
    foreach ($boards as $b) $byParent[(int)$b['parent']][]=$b;
    $roots=$byParent[(int)$parent]??[];
    $groups=[];
    foreach ($roots as $b) {
        if ($b['kind']==='category') $groups[$b['id']]=$byParent[$b['id']]??[];
        else $groups[0][]=$b;
    }
    if (!$groups) return;
    // Uncategorised legacy club boards should not displace the main directory.
    if (isset($groups[0])) {
        $loose=$groups[0];
        unset($groups[0]);
        $groups[0]=$loose;
    }
    // Work only on rows displayed at this level of the directory. Keep the
    // latest author and topic live even when public counts are cached.
    $ids=[];
    foreach ($groups as $items) foreach ($items as $item) $ids[]=(int)$item['id'];
    $counts=ForumCounts::forRows($ids,$parent===null);
    $latest=latestBoardPosts($ids);
    ProfileTiles::prepare(array_column($latest,'author'));
    foreach ($groups as $key=>$items) {
        $group=$boards[$key]??null;
        ?><section class="card boards"><div class="sectiontitle"><h2><?=$group?'<a href="?p=board&amp;id='.$key.'">'.esc($group['name']).'</a>':cxHtml('Forums')?></h2>
        <span class="muted"><?=cxHtml('Topics')?></span><span class="muted"><?=cxHtml('Posts')?></span><span class="muted"><?=cxHtml('Latest post')?></span></div>
        <?php if (!$items) echo '<p class="empty">'.cxHtml('No forums here yet.').'</p>';
        foreach ($items as $b):
            $id=$b['id'];
            $last=$latest[$id]??null;
            $href=($b['kind']==='redirect' && str_starts_with($b['destination']??'','https://'))?$b['destination']:'?p=board&id='.$id;
            ?><div class="boardrow">
            <div class="row boardmain"><span class="tile i<?=array_search($b['icon'],ICONS,true)?>"><?=icon($b['icon'],22)?></span>
            <div><a class="subject" href="<?=esc($href)?>"><?=esc($b['name'])?></a>
            <?php if ($b['access']!=='public') echo icon('lock',13);?>
            <div class="muted description"><?=esc($b['description'])?></div>
            <?php if (isset($byParent[$id])): ?><div class="sub"><?php foreach ($byParent[$id] as $child):?><a href="?p=board&amp;id=<?=$child['id']?>"><?=esc($child['name'])?></a><?php endforeach;?></div><?php endif;?>
            </div></div><span class="count"><?=number_format((int)($counts[$id]['topics']??0))?></span><span class="count"><?=number_format((int)($counts[$id]['posts']??0))?></span>
            <div class="row last"><?php if ($last):?><?=avatar($last['username']??'Guest',$last['author']??0)?><div>
            <a class="clip" href="?p=jump&amp;id=<?=$last['id']?>"><?=esc($last['title'])?></a><div class="muted clip"><?=personLink($last)?> · <?=ago($last['created'])?></div></div>
            <?php else:?><span class="muted"><?=cxHtml('No posts yet')?></span><?php endif;?></div>
            </div><?php endforeach;?></section><?php
    }
}
function latestActivityRows(): array {
    global $scope,$boards,$db;
    // The five newest eligible topics can have at most five entries from
    // any one board. Use the board activity index and stop each scan early.
    $ids=array_map('intval',explode(',',$scope));
    $candidates=recentBoardCandidates(count($ids),5);
    if ($candidates!==null) {
        return rows("SELECT id,title,updated,board FROM ($candidates) recent
            ORDER BY updated DESC,id DESC LIMIT 5",$ids);
    }
    $recent=!isServerDb($db) && count($boards)>5
        && value("SELECT 1 FROM sqlite_master WHERE type='index' AND name='latest' AND tbl_name='topics'")
        ?' INDEXED BY latest':'';
    return rows("SELECT t.id,t.title,t.updated,t.board
        FROM topics t$recent WHERE t.board IN ($scope) AND t.hidden=0 AND EXISTS(SELECT 1 FROM posts WHERE topic=t.id AND hidden=0) ORDER BY t.updated DESC,t.id DESC LIMIT 5");
}
function latestActivityPanel(string $title): void {
    global $boards;
    $latest=latestActivityRows();
    ?><section class="card pad highlights"><h2><?=icon('activity')?><?=esc($title)?></h2>
    <?php if (!$latest) echo '<p class="muted">'.cxHtml('New topics will appear here.').'</p>';
    foreach ($latest as $t):?>
    <div class="highlight"><a href="?p=topic&amp;id=<?=$t['id']?>"><?=esc($t['title'])?></a>
    <div class="muted row"><span class="clip"><?=esc($boards[$t['board']]['name'])?></span><span>·</span><?=ago($t['updated'])?></div></div>
    <?php endforeach;?><a class="more" href="?p=activity"><?=cxHtml('All activity')?> <?=icon('next',14)?></a></section>
    <?php
}
function homePage(): void {
    global $me,$admin,$boards;
    $midnight=themeValue('layout')==='midnight';
    $sky=$midnight && !artUrl('banner');
    if ($sky) nightBanner();
    if (!$midnight):?><section class="hero"><div><h1><?=cxHtml('Community forums')?></h1><p><?=esc(setting('intro'))?></p></div></section>
    <div class="row toolbar"><h2><?=cxHtml('Forums')?></h2><div class="tools">
    <?php if ($admin):?><a href="?p=admin" class="btn soft"><?=icon('tool',16)?><?=cxHtml('Manage')?></a><?php endif;?>
    <?php if ($me):?><a href="?p=saved" class="btn soft"><?=icon('save',16)?><?=cxHtml('Saved')?></a><?php endif;?>
    <?php if (boardChoices()) echo newTopic();?></div></div>
    <?php endif;
    $sidebar=sideBar('home');
    if ($sidebar!=='') echo '<div class="columns">';
    ?><div class="stack"><?php
    if ($midnight && !$sky) featureBanner();
    onlinePanel(home:true);
    echo addonRender('home.top');
    if ($boards) boardList();
    elseif (AdminSession::eligible() && !Assurance::restricted() && AdminImport::ready()) {
        echo '<section class="card pad"><h2>Set up your community</h2><p>Import an existing forum before adding members or discussions, or start with a new forum.</p>'.
            '<div class="tools"><a class="btn primary" href="?p=imports">'.cxHtml('Import forums').'</a>'.
            '<a class="btn soft" href="?p=admin#form">Create a forum</a></div></section>';
    } else {
        echo '<section class="card pad"><h2>'.($admin?'Set up your community':'No visible forums yet').'</h2><p>'.($admin?'Create a category and a discussion forum.':'Check back later or sign in to see member areas.').'</p><a class="btn primary" href="?p='.($admin?'admin':'login').'">'.($admin?'Manage forums':'Sign in').'</a></section>';
    }
    ?></div><?php if ($sidebar!=='') echo $sidebar.'</div>';
    echo sideBar('bottom');
}
function forumBoardPage(int $id,string $title): void {
    $sidebar=sideBar('board');
    if ($sidebar!=='') echo '<div class="columns"><div>';
    topicsPage('board',$id,$title);
    if ($sidebar!=='') echo '</div>'.$sidebar.'</div>';
}
function topicsPage(string $route,int $id,string $title): void {
    global $boards,$scope,$staff,$me,$offset;
    $cond="t.board IN ($scope) AND t.hidden=0";
    $params=[];$extra='';$order='t.updated DESC,t.id DESC';
    if ($route==='board') {
        $b=board($id);
        $cond='t.board=?'.($staff?'':' AND t.hidden=0');
        $params[]=$id;
        $extra=isset(boardChoices()[$id])?newTopic($id):'';
        if ($me) $extra.=actionBtn('watch',$id,value('SELECT 1 FROM board_follows WHERE board=? AND user=?',[$id,$me['id']])?'Following forum':'Follow forum','bell');
        $extra.=seoBoardFeedLink($id);
        $order='t.pinned DESC,'.$order;
    } elseif (in_array($route,['saved','following'])) {
        $table=$route==='saved'?'bookmarks':'follows';
        if ($route==='following') $extra=downloadFollowingLink();
        $cond.=" AND EXISTS(SELECT 1 FROM $table WHERE topic=t.id AND user=?)";
        $params[]=member();
    } elseif ($route==='search') {
        $result=forumSearch($scope);
        if (!$result) return;
        [$matches,$ids,$sort]=$result;
        $cond.=' AND t.id IN ('.(implode(',',array_map('intval',$ids))?:'0').')';
        $order='t.'.str_replace(',',',t.',$sort);
    } else {
        $extra=newTopic();
        if (param('filter')==='mine') {$cond.=' AND t.author=?';$params[]=member();}
        if (param('filter')==='unread') {
            $cond.=' AND EXISTS(SELECT 1 FROM posts p WHERE p.topic=t.id AND p.hidden=0 AND p.id>COALESCE((SELECT last_post FROM reads WHERE user=? AND topic=t.id),0))';
            $params[]=member();
        }
    }
    if ($route!=='search') titleBar($title,$extra);
    if ($route==='board') echo addonRender('board.top',['board'=>array_intersect_key($b,array_flip(['id','name','kind']))]);
    if ($route==='following') {
        $watched=rows("SELECT b.id,b.name FROM board_follows f JOIN boards b ON b.id=f.board WHERE f.user=? AND b.id IN ($scope) ORDER BY b.name",[$me['id']]);
        if ($watched) {
            echo '<section class="card pad"><h2>'.cxHtml('Forums you follow').'</h2><div class="tools filters">';
            foreach ($watched as $row) echo '<a class="btn soft" href="?p=board&amp;id='.$row['id'].'">'.esc($row['name']).'</a>';
            echo '</div></section><h2>'.cxHtml('Topics you follow').'</h2>';
        }
    }
    if ($route==='board') {
        echo '<p class="muted">'.esc($b['description']).'</p>';
        boardList($id);
    }
    if ($route==='activity' && $me) {
        echo '<div class="tools filters">';
        foreach ([''=>'Everything','mine'=>'My topics','unread'=>'Unread'] as $key=>$label)
            echo '<a href="?p=activity&amp;filter='.$key.'" class="btn '.(param('filter')===$key?'primary':'soft').'">'.cxHtml($label).'</a>';
        echo '</div>';
    }
    $total=$matches??value("SELECT COUNT(*) FROM topics t WHERE $cond",$params);
    // A former discussion board can retain topics after becoming a category.
    // Only show its topic list if the current viewer can read something in it.
    if ($route==='board' && $b['kind']==='category' && !$total) return;
    $pages=pageCount($total);
    $listOffset=isset($matches)?0:$offset;
    pagination($pages,'Top');
    // Restrict the ordered list first. Joining users and counting replies for
    // discarded activity rows is expensive on large multi-board forums.
    $index=$route==='activity' && param('filter')==='' && count($boards)>5 && !isServerDb($GLOBALS['db'])
        && value("SELECT 1 FROM sqlite_master WHERE type='index' AND name='latest' AND tbl_name='topics'")
        ?' INDEXED BY latest':'';
    $list=rows("SELECT t.*,u.name username,(SELECT COUNT(*) FROM posts p WHERE p.topic=t.id AND p.hidden=0) n,
        CASE WHEN EXISTS(SELECT 1 FROM posts a WHERE a.id=t.answer AND a.topic=t.id AND a.hidden=0) THEN 1 ELSE 0 END solved
        FROM (SELECT t.id FROM topics t$index WHERE $cond ORDER BY $order LIMIT ".(PAGE+1)." OFFSET $listOffset) selected
        JOIN topics t ON t.id=selected.id
        LEFT JOIN users u ON u.id=t.author ORDER BY $order",$params);
    ProfileTiles::prepare(array_column(array_slice($list,0,PAGE),'author'));
    echo '<section class="card list">';
    if (!$list) echo '<p class="empty">'.cxHtml('No topics found.').'</p>';
    foreach (array_slice($list,0,PAGE) as $t):
        ?><article class="row line"><?=avatar($t['username']??'Guest',$t['author']??0)?><div class="grow">
        <a class="subject" href="?p=topic&amp;id=<?=$t['id']?>"><?=$t['pinned']?icon('pin',16):''?><?=$t['locked']?icon('lock',15):''?><?=esc($t['title'])?></a>
        <?php if($t['hidden']) echo '<span class="badge">'.cxHtml(PostApprovals::label($t)).'</span>'; if ($t['solved']) echo '<span class="badge">Solved</span>';?>
        <div class="muted"><?=personLink($t)?> · <a href="?p=board&amp;id=<?=$t['board']?>"><?=esc($boards[$t['board']]['name'])?></a>
        <?php if ($t['tags']) echo ' · '.esc($t['tags']);?></div></div>
        <span class="tiny"><?=icon('chat',15)?> <?=max(0,$t['n']-1)?></span><span class="muted time"><?=ago($t['updated'])?></span></article>
    <?php endforeach;echo '</section>'; pagination($pages);
}
function editorPage(string $route,int $id): void {
    global $staff;
    $uid=member();
    echo '<div class="narrow card pad">';
    if ($route==='edit') {
        $p=post($id,true);
        ensure($staff || $p['author']===$uid,'Access denied.',403);
        PostApprovals::requireOpen($p);
        $review=PostApprovals::required('edits');
        ensure(!$review || (!$p['hidden'] && !topic($p['topic'])['hidden']),'Restore hidden content before submitting an edit for review.',409);
        echo '<h1>'.cxHtml('Edit post').'</h1>'.form('edit',$id);
        if ($review) echo '<p class="notice">Submitting an edit hides this post until an administrator approves it. A declined edit stays hidden.</p>';
        if (Assurance::restricted() || getenv('CX_POST_HISTORY')==='1')
            echo input('edit_reason','Reason for edit','','text',240,Assurance::restricted());
        if (topicFieldsEditable($p,$review)) AddonFields::form((int)$p['topic']);
        editor($review?'Submit edit for approval':'Save changes',$p['body'],false);
    } else {
        $choices=boardChoices();
        ensure($choices,'There are no writable forums yet.');
        echo '<h1>'.cxHtml('Start a topic').'</h1>'.form('create').'<label>'.cxHtml('Forum').'<select name="board" required>'.options([''=>cxText('Select a forum')]+$choices,$id?:'').'</select></label>';
        $review=PostApprovals::required('topics');
        if ($review) echo '<p class="notice">An administrator must approve your topic before other members can see it.</p>';
        echo input('title','Topic title').input('tags','Tags, separated by commas','','text',150,false);
        similarTopicsComposer();
        AddonFields::form();
        pollEditor();
        editor($review?'Submit topic for approval':'Publish topic');
    }
    echo '</div>';
}
function forumBodyHtml(string $body,?array $layout): string {
    if (!$layout) return bodyHtml($body,true);
    $html=bodyHtml($layout['text'],true);
    if (isset($layout['target'])) $html.="\n\n".'<a href="?p=topic&amp;id='.$layout['target'].'">'.esc($layout['label']).'</a>';
    // Keep lists, quotes, code, headings and embeds as standalone blocks.
    if (preg_match('~<(?:pre|blockquote|[ou]l|h[1-6]|div|figure|iframe|section|aside)\b~i',$html)) return $html;
    return '<p class="post-prose">'.str_replace("\n\n",'</p><p class="post-prose">',$html).'</p>';
}
function discussion(array $t): void {
    global $me,$admin,$staff,$boards,$offset,$page;
    // render() already checked this topic and its board for the current viewer.
    $id=(int)$t['id'];
    $b=$boards[$t['board']];
    $managed=PostApprovals::managed($t);
    $write=$me && !$managed && !$t['archived'] && ($b['can_reply']??true) && ($staff || (!$t['locked'] && !$b['readonly']));
    $tools='';
    if ($me && !$managed) {
        $marks=one('SELECT EXISTS(SELECT 1 FROM follows WHERE user=? AND topic=?) following,
            EXISTS(SELECT 1 FROM bookmarks WHERE user=? AND topic=?) saved',[$me['id'],$id,$me['id'],$id]);
        $tools.=actionBtn('follow',$id,$marks['following']?'Following':'Follow','bell');
        $tools.=actionBtn('bookmark',$id,$marks['saved']?'Saved':'Save','save');
    }
    if (!$managed && !$t['hidden']) $tools.=addonRender('topic.actions',['topic'=>$t]);
    titleBar($t['title'],$tools);
    if (!$t['hidden']) AddonFields::display($id);
    echo addonRender('topic.top',['topic'=>$t]);
    ?><p class="muted"><a href="?p=board&amp;id=<?=$b['id']?>"><?=esc($b['name'])?></a> · <?=ago($t['created'])?> · <?=number_format($t['views'])?> views <?=esc($t['tags'])?></p>
    <?php if ($staff && !$managed):?><details class="mod"><summary><?=cxHtml('Moderator tools')?></summary><div class="tools">
    <?php foreach (['locked'=>['Lock','Unlock'],'pinned'=>['Pin','Unpin'],'hidden'=>['Hide','Restore']] as $key=>$labels) echo actionBtn($key,$id,$labels[(int)(bool)$t[$key]]);
    if ($admin && !value('SELECT 1 FROM posts WHERE topic=? AND hidden=2 LIMIT 1',[$id])) echo form('move',$id,'row').'<select name="board" aria-label="'.cxHtml('Destination').'">'.options(boardChoices(),$b['id']).'</select><button class="soft">'.cxHtml('Move').'</button></form>';?>
    </div></details><?php endif;
    if (!$managed) pollPanel($t,$write);
    if ($t['hidden']) echo '<p class="notice">'.cxHtml($managed?PostApprovals::label($t):'Hidden topic').'</p>';
    if ($t['pinned']) echo '<span class="badge">'.cxHtml('Pinned').'</span>';
    $size=postsPerPage();
    $pages=pageCount(value('SELECT COUNT(*) FROM posts WHERE topic=?'.($staff?'':' AND hidden=0'),[$id]),$size);
    pagination($pages,'Top');
    $signatures=!$t['hidden'] && profileSignatureEnabled();
    // Page through narrow index entries before fetching bodies and signatures.
    // Repeat the ordering outside the join, including the tie-breaker for imports.
    $visible=rows('SELECT p.*,u.name username,u.role,pi.signature
        FROM (SELECT id FROM posts WHERE topic=?'.($staff?'':' AND hidden=0')."
            ORDER BY created,id LIMIT $size OFFSET $offset) selected
        JOIN posts p ON p.id=selected.id LEFT JOIN users u ON u.id=p.author
        LEFT JOIN profile_identity pi ON pi.member=u.id AND u.listed=1 AND u.blocked=0 AND pi.signature_visible=1
        ORDER BY p.created,p.id",[$id]);
    ProfileTiles::prepare(array_column($visible,'author'));
    $ids=array_column($visible,'id');
    if (($_SERVER['REQUEST_METHOD']??'')==='GET') {
        if ($page===1) query('UPDATE topics SET views=views+1 WHERE id=?',[$id]);
        if ($me && $ids) query('INSERT INTO reads(topic,user,last_post) VALUES(?,?,?) ON CONFLICT(topic,user) DO UPDATE SET last_post=max(last_post,excluded.last_post)',[$id,$me['id'],max($ids)]);
    }
    // Only fetch metadata for the current page.
    $files=attachmentGroups('post',$ids);
    $layouts=importedLayouts($visible,$boards);
    $reactions=$reacted=[];
    if ($ids) {
        $slots=implode(',',array_fill(0,count($ids),'?'));
        foreach (rows("SELECT r.post,r.label,COUNT(*) n,MAX(CASE WHEN r.user=? THEN 1 ELSE 0 END) AS mine
            FROM reactions r WHERE r.post IN ($slots) GROUP BY r.post,r.label",[$me['id']??null,...$ids]) as $reaction) {
            $reactions[$reaction['post']][]=$reaction;
            if ($reaction['mine']) $reacted[$reaction['post']]=true;
        }
    }
    foreach ($visible as $idx=>$p):
        $pid=$p['id'];
        $likes=$reactions[$pid]??[];
        ?><article class="card pad post" id="post-<?=$pid?>"><div class="row">
        <?=avatar($p['username']??'Guest',$p['author']??0)?><div class="grow"><strong><?=personLink($p)?></strong>
        <?php if (isset($p['role']) && $p['role']!=='member') echo '<span class="badge">'.cxHtml($p['role']).'</span>';
        if ($p['hidden']) echo '<span class="badge">'.cxHtml(PostApprovals::label($p)).'</span>';
        if ($t['answer']===$pid) echo '<span class="badge">'.cxHtml('Solution').'</span>';?>
        <div class="muted"><?=ago($p['created'])?><?=$p['edited']?' · '.cxHtml('Edited'):''?></div></div>
        <a class="muted" href="?p=jump&amp;id=<?=$pid?>">#<?=$offset+$idx+1?></a></div>
        <div class="body"><?=LinkedImages::render(forumBodyHtml($p['body'],$layouts[$pid]??null),$pid)?></div>
        <?php renderAttachmentList('post',$files[$pid]??[]);
        echo addonRender('post.footer',['post'=>$p]);
        if ($signatures && !$p['hidden'] && $p['signature']!==null) echo profileSignatureHtml($p['signature']);?>
        <?php if ($signatures && !$p['hidden'] && !empty($p['author']) && $p['author']===($me['id']??null)) echo $ownSignature??=privateSignatureImage($p['author']);?>
        <div class="tools postbar">
        <?php foreach ($likes as $like) echo '<span class="badge">'.esc($like['label']).' '.$like['n'].'</span>';
        if (!$p['hidden'] && !$t['hidden'] && !$managed) echo addonRender('post.actions',['post'=>$p,'topic'=>$t]);
        if ($admin && (int)$p['hidden']===PostApprovals::PENDING)
            echo '<a href="?p=approvals#pending-posts">Review pending posts</a>';
        if ($me && !$managed && !PostApprovals::managed($p)):
            echo actionBtn('like',$pid,isset($reacted[$pid])?'Undo reaction':'Like','heart','plain');
            if ($write) echo '<button class="plain" data-quote="'.$pid.'">'.cxHtml('Quote').'</button>';
            if ($write && ($staff || $p['author']===$me['id'])) echo '<a href="?p=edit&amp;id='.$pid.'">'.cxHtml('Edit').'</a>';
            if ($staff) echo actionBtn('moderate',$pid,$p['hidden']?'Restore':'Hide','','plain').actionBtn('answer',$pid,$t['answer']===$pid?'Unmark solution':'Mark solution','','plain');
            ?><details><summary><?=cxHtml('Report')?></summary><?=form('report',$pid).input('reason','Reason','','text',500)?><button class="soft"><?=cxHtml('Submit report')?></button></form></details><?php endif;?>
        </div><?php if ($admin) replyRemovalControls($t,$p,$offset+$idx===0);?></article><?php endforeach;
    pagination($pages);
    if ($write) {
        echo '<section class="card pad" id="reply">'.form('reply',$id);
        $review=PostApprovals::required('replies');
        if ($review) echo '<p class="notice">An administrator must approve your reply before other members can see it.</p>';
        editor($review?'Submit reply for approval':'Post reply');echo '</section>';
    } elseif (!$me && !$t['locked'] && !$t['archived'] && !$b['readonly']) echo '<a class="btn primary" href="?p=login&amp;next=reply&amp;id='.$id.'&amp;page='.$page.'">'.cxHtml('Sign in to reply').'</a>';
    else echo '<p class="notice">'.cxHtml('This discussion is closed.').'</p>';
    similarTopicsPanel($t);
}

function authPage(string $route): void {
    global $loginError,$chatPrompt;
    $new=$route==='register';
    $retry=!$new && isset($loginError);
    $identity='';
    // An explicit zero opens the board chooser for a new topic.
    $newBoard=static fn(mixed $v):?int=>$v==='0'?0:(returnDownloadId($v)?:null);
    if ($retry) {
        // Rebuild only the local destinations accepted by authenticate().
        // Neither the identifier nor the failure is saved in a URL or session.
        $value=$_POST['email']??null;
        if (is_string($value) && strlen($value)<=1016 && mb_check_encoding($value,'UTF-8')
            && mb_strlen($value)<=254 && !preg_match('/[\x00-\x1f\x7f]/',$value)) $identity=trim($value);
        $reply=returnDownloadId($_POST['reply']??null);
        $create=$reply?null:$newBoard($_POST['new']??null);
        $page=returnDownloadId($_POST['page']??null);
        $download=$reply || $create!==null?0:returnDownloadId($_POST['return_download']??null);
    } else {
        $next=param('next');
        $reply=!$new && $next==='reply'?returnDownloadId(param('id')):0;
        $create=!$new && $next==='new'?$newBoard(param('id')):null;
        $page=$reply?returnDownloadId(param('page')):1;
        $download=$next==='download'?returnDownloadId(param('id')):0;
    }
    $back=$download?'&amp;next=download&amp;id='.$download:'';
    $open=!Assurance::restricted() && !maintenanceActive() && setting('registration')==='open';
    ensure(!$new || $open,'Registration is closed.',403);
    echo '<div class="card pad auth"><h1>'.(cxHtml($new?'Join the community':'Sign in')).'</h1>';
    $imported=!$new && !Assurance::restricted() && !maintenanceActive() && value('SELECT 1 FROM imports LIMIT 1');
    $direct=$imported && hasDirectImportedSignIns();
    if ($imported && !$direct) {
        $help=importedActivationEnabled()?'<a href="?p=activate">Activate your imported account</a>.':'Contact the site owner if you need help signing in.';
        $advice='Use your CommunityEx password.';
        if (getenv('CX_PASSWORD_IMPORT_KEY')) {
            require_once __DIR__.'/PasswordBridge.php';
            if (PasswordBridge::enabled() && value('SELECT 1 FROM import_credentials WHERE expires>? LIMIT 1',[time()]))
                $advice='Use your CommunityEx password. During migration, eligible members can also sign in with their previous forum password.';
        }
        echo '<p class="notice">Moved here from another forum? '.$advice.' '.$help.'</p>';
    }
    if (!$new) echo privacyCollectionNotice();
    $hint=$new?SocialLogin::signupHint():null;
    if ($new) SocialLogin::choices(true,$download);
    echo form($route);
    if ($retry && !empty($chatPrompt)) echo '<p class="notice" id="login-error">'.cxHtml($loginError).'</p>';
    elseif ($retry) echo '<p class="notice" id="login-error" role="alert">'.cxHtml($loginError).'</p>';
    if ($retry && (!empty($chatPrompt) || ($_POST['return_chat']??null)==='1'))
        echo '<input type="hidden" name="return_chat" value="1">';
    if ($download) echo '<input type="hidden" name="return_download" value="'.$download.'">';
    if ($hint) {
        echo '<input type="hidden" name="social_finish" value="1"><p class="notice">Connected to '.esc(ProviderClient::NAMES[$hint['provider']]).
            '. Complete registration with a community passphrase. If you already have an account, sign in and connect the provider in Account settings.</p>';
    }
    if ($new) echo SignupPolicies::form();
    if ($new) echo input('name','Display name','','text',40);
    $mode=$new?'email':loginIdentityMode();
    if ($mode==='email') echo input('email','Email address',$hint['email']??$identity,'email',254);
    else echo '<label>'.cxHtml(loginIdentityChoices()[$mode]).
        '<input type="text" name="email" value="'.esc($identity).'" maxlength="254" autocomplete="username" autocapitalize="none" spellcheck="false" required></label>';
    ?><label><?=cxHtml('Password')?><input name="password" type="password" <?=$new?'minlength="15" ':''?>maxlength="512" autocomplete="<?=$new?'new':'current'?>-password" <?=$retry?'aria-describedby="login-error" ':''?>required></label>
    <?php if ($new) {
        echo '<small>'.cxHtml('Use a unique passphrase of at least 15 characters.').'</small>';
        echo '<label class="trap" aria-hidden="true">Leave empty<input name="contact_site" tabindex="-1" autocomplete="off"></label>';
    }
    echo challengeMarkup($route);
    if ($reply) echo '<input type="hidden" name="reply" value="'.$reply.'"><input type="hidden" name="page" value="'.max(1,min(1000000,$page)).'">';
    if ($create!==null) echo '<input type="hidden" name="new" value="'.$create.'">';
    ?><button class="primary"><?=cxHtml($new?'Create account':'Sign in')?></button><?php if (!$new) SocialLogin::choices(false);?></form>
    <?php if ($new) echo '<p>'.cxHtml('Already registered?').' <a href="?p=login'.$back.'">'.cxHtml('Sign in').'</a></p>';
    elseif ($open) echo '<p>'.cxHtml('New here?').' <a href="?p=register'.$back.'">'.cxHtml('Create an account').'</a></p>';
    if ($direct && importedActivationEnabled()) echo '<p><a href="?p=activate">Activate your account</a></p>';
    echo '</div>';
}
function peoplePage(string $route,int $id): void {
    global $me,$admin,$scope,$offset;
    if ($route==='settings') {
        member();
        echo '<div class="stack narrow"><section class="card pad"><h1>'.cxHtml('Account settings').'</h1>'.form('profile');
        echo '<label>'.cxHtml('About me').'<textarea name="bio" maxlength="1000" rows="5">'.esc($me['bio']).'</textarea></label>'.box('listed','Show my profile in the member directory',(bool)$me['listed']).'<button class="primary">'.cxHtml('Save changes').'</button></form></section>';
        profileIdentityControls();
        SocialLogin::memberPanel();
        echo '<section class="card pad"><h2>'.cxHtml('Change password').'</h2>'.form('password').input('current','Current password','','password',512).input('password','New password (15 or more characters)','','password',512).'<button class="primary">'.cxHtml('Change and sign out').'</button></form></section>';
        echo '<section class="card pad"><h2>'.cxHtml('Privacy').'</h2>'.privacyFooter().'</section>';
        twoStepSettings();
        notificationMailControls();
        echo '</div>';
    } elseif ($route==='member') {
        // The current forum session identifies administrators. Allow email on
        // readable profiles without granting control-panel or moderation rights.
        $showEmail=$admin || ($me && class_exists(AdminSession::class) && AdminSession::eligible());
        $u=one('SELECT id,name,role,bio,listed,blocked,public_stats,joined,last_login,seen,
            CASE WHEN password IS NULL THEN 0 ELSE 1 END can_message'.($showEmail?',email':'').' FROM users WHERE id=?',[$id]);
        $own=$me && $me['id']===$id;
        $listed=$u && $u['listed'] && !$u['blocked'];
        $portrait=$u && !$listed && !$own && !$admin && importedPortraitVisible($id);
        ensure($u && ($admin || $own || $listed || $portrait),'Profile unavailable.',404);
        if ($portrait) {
            // Unclaimed authors get only a public portrait and readable forum work.
            echo '<div class="stack member-page"><header class="card pad row profile-photo">'.avatar($u['name'],$id).
                '<h1>'.esc($u['name']).'</h1></header>';
            memberFeed($id,memberTimeline($id,true));
            echo '</div>';
            return;
        }
        $stats=$own || $admin || ($listed && $u['public_stats']);
        $feed=$stats?memberTimeline($id):null;
        $role=cxLocale()==='en'?esc(ucfirst($u['role'])):cxHtml($u['role']);
        echo '<div class="stack member-page"><header class="card member-hero">';
        if ($cover=profileCover($id)) echo '<img class="member-cover" src="?p=profile-cover&amp;id='.$id.'" data-cover-offset="'.$cover['offset'].'" alt="" decoding="async">';
        echo '<div class="member-intro">'.
            avatar($u['name'],$id).'<div class="grow"><span class="badge">'.$role.'</span><h1 dir="auto">'.esc($u['name']).'</h1></div><div class="tools">';
        if ($own) echo '<a class="btn primary" href="?p=settings">'.cxHtml('Edit profile').'</a>';
        elseif ($me && $listed && $u['can_message']) echo '<a class="btn primary" href="?p=compose&amp;id='.$id.'">'.icon('mail',16).cxHtml('Send message').'</a>';
        if ($admin) echo '<a class="btn soft" href="?p=admin-members&amp;id='.$id.'">'.cxHtml('Manage account').'</a>';
        if ($listed) echo addonRender('profile.actions',['profile'=>array_intersect_key($u,array_flip(['id','name','role']))]);
        echo '</div></div>';
        if ($stats) {
            $exact=$own || $showEmail;
            memberFacts($u,$exact,$exact || onlinePolicy()!=='off',$showEmail);
        } elseif ($showEmail) {
            echo '<dl class="member-facts">'.memberEmail($u).'</dl>';
        }
        echo '</header><div class="member-columns"><aside class="stack">';
        ob_start();
        if ($u['bio']!=='') echo '<div><h2>'.cxHtml('About me').'</h2><p class="body" dir="auto">'.esc($u['bio']).'</p></div>';
        if ($listed) echo addonRender('member.top',['profile'=>array_intersect_key($u,array_flip(['id','name','role','bio']))]);
        if ($listed && profileSignatureEnabled()) {
            $identity=profileIdentity($id);
            if ($identity['signature_visible']) echo profileSignatureHtml($identity['signature']);
        }
        if ($own) echo privateSignatureImage($id);
        if ($stats) achievementProfile($id);
        if (!$admin) profileModerationControls($u);
        $details=ob_get_clean();
        if ($details!=='') echo '<section class="card pad stack member-about">'.$details.'</section>';
        statusProfile($id);
        echo '</aside>';
        if ($feed) memberFeed($id,$feed);
        echo '</div></div>';
    } else {
        $q=param('q');
        $filter=param('filter');
        $activity=in_array($filter,['online','active'],true);
        $showActivity=onlinePolicy()!=='off';
        if ($activity) ensure($showActivity,'Page not found.',404);
        $links='';
        if ($activity) $links='<a class="btn soft" href="?p=members">'.cxHtml('Members').'</a>';
        elseif ($showActivity) $links='<a class="btn soft" href="?p=members&amp;filter=online">'.cxHtml('Who’s online').'</a>'.
            '<a class="btn soft" href="?p=members&amp;filter=active">'.cxHtml('Active in 24h').'</a>';
        titleBar(cxText(match($filter){'online'=>'Online members','active'=>'Active in 24h','staff'=>'Staff directory',default=>'Members'}),$links);
        if ($activity) onlinePanel(directory:true);
        echo '<form class="row filters"><input name="p" value="members" type="hidden"><input type="hidden" name="filter" value="'.esc($filter).'"><input type="search" name="q" aria-label="'.cxHtml('Find a member').'" placeholder="'.cxHtml('Find a member').'" value="'.esc($q).'"><button class="primary">'.cxHtml('Find').'</button></form>';
        $where=$q===''?'1=1':'instr(lower(name),lower(?))';
        $args=$q===''?[]:[$q];
        if ($activity) $where.=' AND '.visibleActivityScope(time(),$filter==='active');
        elseif (!$admin) {
            $mode=importedDirectoryPolicy();
            $names=$mode==='public' || ($mode==='members' && $me && empty($me['blocked']));
            // Directory entries for unclaimed imports are names only. Never expose
            // a profile, an account that opted out, or a blocked member here.
            $where.=$names?" AND blocked=0 AND (listed=1 OR (password IS NULL AND public_stats=1 AND instr(name,'@')=0
                AND EXISTS(SELECT 1 FROM legacy WHERE kind='members' AND local_id=users.id) AND ".importedDirectoryScope()."))":" AND listed=1 AND blocked=0";
        }
        if ($filter==='staff') $where.=" AND role IN ('admin','moderator')";
        $order=$activity?'seen DESC,id DESC':'name';
        $count=(int)value("SELECT COUNT(*) FROM users WHERE $where",$args);
        $pages=pageCount($count);
        echo '<div class="row tools muted"><span>'.cxHtml('Members').' · '.number_format($count).'</span>';
        if (!$activity && ($me['role']??'')==='admin') echo '<a href="?p=admin-members">'.cxHtml('Manage members').'</a>';
        echo '</div>';
        pagination($pages,'Top');
        $members=rows("SELECT id,name,joined,listed,role,blocked,public_stats FROM users WHERE $where ORDER BY $order LIMIT ".(PAGE+1)." OFFSET $offset",$args);
        ProfileTiles::prepare(array_column(array_slice($members,0,PAGE),'id'));
        echo '<section class="card list">';
        if (!$members) echo '<p class="empty">'.cxHtml('No members found.').'</p>';
        foreach (array_slice($members,0,PAGE) as $u) {
            if (!$admin && !$u['listed']) {
                $card=importedPortraitVisible($u['id']);
                echo '<div class="line row">'.($card?avatar($u['name'],$u['id']):'').'<b class="grow">'.
                    ($card?'<a href="?p=member&amp;id='.$u['id'].'">'.esc($u['name']).'</a>':esc($u['name'])).
                    '</b><span class="badge">'.cxHtml('Imported').'</span></div>';
                continue;
            }
            echo '<a class="line row" href="?p=member&amp;id='.$u['id'].'">'.avatar($u['name'],$u['id']).'<b class="grow">'.esc($u['name']).'</b><span class="badge">'.($u['blocked']?cxHtml('Blocked'):(!$u['listed']?cxHtml('Unlisted'):cxHtml($u['role']))).'</span>'.($u['public_stats']?'<span class="muted">'.cxHtml('Joined').' '.siteDate('M Y',$u['joined']).'</span>':'').'</a>';
        }
        echo '</section>';pagination($pages);
    }
}
function messagesPage(string $route,int $id): void {
    global $offset,$page;
    $uid=member();
    echo '<div class="narrow">';
    if ($route==='compose') {
        $u=one('SELECT name FROM users WHERE id=? AND listed=1 AND blocked=0 AND password IS NOT NULL',[$id]);
        ensure($u && $uid!==$id,'Recipient unavailable.',404);
        titleBar(cxText('Message {name}',['name'=>$u['name']]));
        echo '<section class="card pad">'.form('send').'<input type="hidden" name="recipient" value="'.$id.'">'.input('title','Subject');
        editor('Send message','',false);echo '</section>';
    } elseif ($id) {
        $t=threadFor($id);
        $from=max(1,(int)param('from','1'));
        titleBar($t['title'],'<a href="?p=inbox&amp;page='.$from.'">'.cxHtml('All messages').'</a>');
        $pages=pageCount(value('SELECT COUNT(*) FROM messages WHERE thread=?',[$id]));
        pagination($pages,'Top');
        $messages=rows('SELECT m.*,u.name username FROM messages m LEFT JOIN users u ON u.id=m.author WHERE thread=? ORDER BY created,m.id LIMIT '.(PAGE+1)." OFFSET $offset",[$id]);
        // A concurrent reply after the last row we rendered must stay unread.
        if (!$t['viewer_seen'] && ($_SERVER['REQUEST_METHOD']??'')==='GET' && $messages && count($messages)<=PAGE) {
            $last=end($messages);
            query('UPDATE participants SET seen=1 WHERE thread=? AND user=? AND seen=0
                AND NOT EXISTS (SELECT 1 FROM messages WHERE thread=? AND (created,id)>(?,?))',
                [$id,$uid,$id,$last['created'],$last['id']]);
        }
        foreach (array_slice($messages,0,PAGE) as $index=>$m) {
            echo '<article id="message-'.$m['id'].'" class="card pad post"><div class="row"><b class="grow">'.personLink($m).'</b>'.ago($m['created']).'<a class="muted" href="#message-'.$m['id'].'">#'.($offset+$index+1).'</a></div><div class="body">'.bodyHtml($m['body']).'</div>';
            attachments('message',$m['id']);
            echo '<button type="button" class="plain" data-message-quote="'.$m['id'].'">'.cxHtml('Quote').'</button></article>';
        }
        pagination($pages);
        echo '<div class="card pad">'.form('send',$id);editor('Send reply','',false);echo '</div>';
    } else {
        titleBar(cxText('Inbox'),'<a class="btn soft" href="?p=members">'.cxHtml('Find a member').'</a>');
        $pages=pageCount(value('SELECT COUNT(*) FROM participants WHERE user=?',[$uid]));
        pagination($pages,'Top');
        $list=rows('SELECT t.*,p.seen,(SELECT COUNT(*) FROM messages WHERE thread=t.id) n FROM threads t JOIN participants p ON t.id=p.thread WHERE p.user=? ORDER BY t.updated DESC,t.id DESC LIMIT '.(PAGE+1)." OFFSET $offset",[$uid]);
        echo '<div class="card list">';
        if (!$list) echo '<p class="empty">'.cxHtml('Your inbox is empty.').'</p>';
        foreach (array_slice($list,0,PAGE) as $t) {
            $url='?p=inbox&amp;id='.$t['id'].'&amp;from='.$page;
            $last=max(1,(int)ceil($t['n']/PAGE));
            echo '<div class="line row">'.($t['seen']?'':'<span class="badge">'.cxHtml('New').'</span>').'<a class="grow subject" href="'.$url.'">'.esc($t['title']).'</a><span class="tiny">'.icon('mail',16).' '.$t['n'].'</span><a class="muted" href="'.$url.'&amp;page='.$last.'" title="'.cxHtml('Go to the latest page').'">'.ago($t['updated']).' →</a></div>';
        }
        echo '</div>';pagination($pages);
    }
    echo '</div>';
}
function reviewPage(string $route): void {
    global $staff,$scope,$offset;
    $uid=member();
    $reports=$route==='reports';
    ensure(!$reports || $staff,'Staff only.',403);
    titleBar(cxText($reports?'Reports':'Notifications'),$reports?'':downloadFollowingLink().actionBtn('read',0,'Mark all read'));
    $sql=$reports?'SELECT f.post,f.reason,t.title FROM flags f JOIN posts p ON p.id=f.post JOIN topics t ON t.id=p.topic WHERE f.closed=0':
        "SELECT a.post,a.seen,t.title FROM alerts a JOIN posts p ON p.id=a.post JOIN topics t ON t.id=p.topic WHERE a.user=? AND t.hidden=0 AND p.hidden=0";
    $sql.=" AND t.board IN ($scope)";
    $pages=pageCount(value("SELECT COUNT(*) FROM ($sql) AS visible_items",$reports?[]:[$uid]));
    pagination($pages,'Top');
    $list=rows($sql." ORDER BY p.id DESC LIMIT ".(PAGE+1)." OFFSET $offset",$reports?[]:[$uid]);
    echo '<section class="card list">';
    if (!$list) echo '<p class="empty">'.cxHtml('You’re all caught up.').'</p>';
    foreach (array_slice($list,0,PAGE) as $a) {
        echo '<div class="line row"><div class="grow"><a class="subject" href="?p=jump&amp;id='.$a['post'].'">'.esc($a['title']).'</a><div class="muted">'.esc($a['reason']??cxText('New reply')).'</div></div>';
        echo ($reports?actionBtn('resolve',$a['post'],'Resolve reports'):($a['seen']?'':'<span class="badge">'.cxHtml('New').'</span>')).'</div>';
    }
    echo '</section>';pagination($pages);
}
function boardEditor(int $id): void {
    global $boards;
    $b=$id?board($id):[]; ?>
    <section class="card pad" id="form"><h2><?=$id?'Edit forum':'Add a forum'?></h2><?=form('board',$id)?>
    <?=input('name','Name',$b['name']??'','text',120)?>
    <label>Description<textarea name="description" rows="3" maxlength="3000"><?=esc($b['description']??'')?></textarea></label>
    <label>Type<select name="kind"><?=options(['category'=>'Category','discussions'=>'Discussion forum','questions'=>'Questions','redirect'=>'External link'],$b['kind']??'discussions')?></select></label>
    <label>Parent<select name="parent"><option value="0">Top level</option><?php foreach ($boards as $f) if ($f['id']!==$id) echo options([$f['id']=>$f['name']],$b['parent']??0);?></select></label>
    <label>Who can read<select name="access"><?=options(['admin'=>'Administrators only','groups'=>'Selected groups','members'=>'All signed-in members','public'=>'Everyone'],$b['access']??'admin')?></select></label>
    <small>Parent restrictions also apply. Review imported permissions before opening a forum.</small>
    <?php $teams=rows('SELECT * FROM teams ORDER BY name');
    if ($teams):?><details><summary>Selected groups</summary>
    <?php foreach ($teams as $team) echo '<label class="check"><input type="checkbox" name="teams[]" value="'.$team['id'].'"'.(value('SELECT 1 FROM grants WHERE team=? AND board=?',[$team['id'],$id])?' checked':'').'>'.esc($team['name']).'</label>';?></details><?php endif;?>
    <?=box('readonly','Only staff can post',!empty($b['readonly']))?>
    <label>Icon<select name="icon"><?=options(array_combine(ICONS, array_map('ucfirst',ICONS)),$b['icon']??'chat')?></select></label>
    <?=input('position','Display order',(string)($b['position']??0),'number',8)?>
    <?=input('destination','Destination for external links',$b['destination']??'','url',240,false)?>
    <button class="primary"><?=$id?'Save forum':'Create forum'?></button></form></section><?php
}
