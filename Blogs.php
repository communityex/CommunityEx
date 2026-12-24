<?php
declare(strict_types=1);

const BLOG_AUDIENCES=['admin'=>'Administrators','staff'=>'Staff','members'=>'Members','public'=>'Everyone'];
const BLOG_WRITERS=['admin'=>'Administrators','staff'=>'Staff','members'=>'Members'];
const BLOG_COMMENTS=['off'=>'Closed','review'=>'Review member comments','members'=>'Publish member comments immediately'];
const BLOG_STATES=['published'=>'Published','draft'=>'Draft','pending'=>'Awaiting review','hidden'=>'Hidden',
    'rejected'=>'Declined','staged'=>'Imported for review'];

function blogDirectoryVisible(): bool {
    global $admin,$staff,$me;
    return $admin || match(setting('blogs_access','off')) {
        'public'=>true,'members'=>!!$me,'staff'=>!!$staff,default=>false
    };
}
function blogCanWrite(): bool {
    global $admin,$staff,$me;
    return $admin || ($me && match(setting('blogs_writers','staff')) {
        'members'=>true,'staff'=>!!$staff,default=>false
    });
}
// Use the same category guard before listing, counting, searching, editing or
// showing comments. A moderator can review only categories they can read.
function blogScope(): string {
    global $admin,$staff,$me;
    ensure(blogDirectoryVisible(),'Blogs are unavailable.',404);
    return $admin?'1':($staff?"c.access IN ('public','members','staff')":($me?"c.access IN ('public','members')":"c.access='public'"));
}
function blogCategories(): array {
    return array_column(rows('SELECT c.* FROM blog_categories c WHERE '.blogScope().' ORDER BY name COLLATE NOCASE,id'),null,'id');
}
function blogAudienceAllows(array $item): bool {
    global $admin,$staff,$me;
    if ($item['state']==='published') return true;
    if ($item['source_id'] || $item['state']==='staged') return $admin;
    if ($item['state']==='draft') return $me && $item['author']===$me['id'];
    return $staff || ($me && $item['author']===$me['id']);
}
function blogEntry(int $id): array {
    $row=one('SELECT e.*,u.name username,c.name category_name,c.access,c.locked
        FROM blog_entries e JOIN blog_categories c ON e.category=c.id LEFT JOIN users u ON e.author=u.id
        WHERE e.id=? AND '.blogScope(),[$id]);
    ensure($row && blogAudienceAllows($row),'Blog entry not found.',404);
    return $row;
}
function blogComment(int $id): array {
    $row=one('SELECT * FROM blog_comments WHERE id=?',[$id]);
    ensure($row && blogAudienceAllows($row),'Comment not found.',404);
    return [$row,blogEntry($row['entry'])];
}
function blogCommentScope(): string {
    global $admin,$staff,$me;
    if ($admin) return '1';
    if ($staff) return "(b.state='published' OR (b.source_id IS NULL AND b.state<>'staged'))";
    if (!$me) return "b.state='published'";
    return "(b.state='published' OR (b.source_id IS NULL AND b.state<>'staged' AND b.author=".(int)$me['id'].'))';
}
function blogCommentLink(array $row): string {
    $before=value('SELECT count(*) FROM blog_comments b WHERE b.entry=? AND (b.created,b.id)<(?,?) AND '.blogCommentScope(),
        [$row['entry'],$row['created'],$row['id']]);
    return '?p=blog&id='.$row['entry'].'&page='.(1+intdiv($before,PAGE)).'#comment-'.$row['id'];
}
function blogCanComment(array $entry): bool {
    global $me;
    return $me && $entry['state']==='published' && $entry['comments_open'] && !$entry['locked']
        && in_array(setting('blogs_comments','review'),['review','members'],true);
}
function blogCanEdit(array $row): bool {
    global $me,$admin;
    if ($row['source_id']) return $admin && $row['state']==='staged';
    return $me && $row['author']===$me['id'] && $row['state']!=='hidden';
}
function blogRevision(array $row): string {
    return '<input type="hidden" name="revision" value="'.$row['revision'].'">';
}
function blogCheckRevision(array $row): void {
    ensure(field('revision',16,false)===(string)$row['revision'],'This item changed. Reload before editing.',409);
}
function blogSelect(string $key,array $choices): string {
    $value=field($key,24);
    ensure(isset($choices[$value]),'Choose an available option.');
    return $value;
}

function blogSettingsAction(string $action,int $id,int $uid): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    if ($action==='blog-settings') {
        $access=blogSelect('access',['off'=>'Disabled']+BLOG_AUDIENCES);
        $writers=blogSelect('writers',BLOG_WRITERS);
        $comments=blogSelect('comments',BLOG_COMMENTS);
        configure('blogs_access',$access);
        configure('blogs_writers',$writers);
        configure('blogs_comments',$comments);
        configure('blogs_review',isset($_POST['review'])?'on':'off');
        audit($uid,"Updated blogs ($access, writers $writers, comments $comments)");
        $_SESSION['notice']='Blog settings saved.';
    } else {
        $access=blogSelect('access',BLOG_AUDIENCES);
        $values=['name'=>field('name',120),'description'=>field('description',2000,false),
            'access'=>$access,'locked'=>(int)isset($_POST['locked'])];
        if ($id) {
            $row=one('SELECT * FROM blog_categories WHERE id=?',[$id]);
            ensure($row,'Category not found.',404);
            blogCheckRevision($row);
            $order=array_flip(array_keys(BLOG_AUDIENCES));
            if ($order[$access]>$order[$row['access']]) ensure(isset($_POST['reviewed']),
                'Review existing entries and comments before widening the audience.');
            query('UPDATE blog_categories SET name=?,description=?,access=?,locked=?,revision=revision+1 WHERE id=?',
                [...array_values($values),$id]);
        } else $id=add('blog_categories',$values);
        audit($uid,"Saved blog category #$id ($access)");
        $_SESSION['notice']='Blog category saved.';
    }
    return '?p=blog-settings';
}

function blogScreen(int $uid,bool $comment,bool $editing,string $body): void {
    global $staff;
    screenPost($editing?'edit':($comment?'reply':'create'));
    if ($editing) return;
    throttle('publish:'.$uid,15,60);
    if ($staff || setting('spam','on')!=='on' || mb_strlen($body)<24) return;
    // The main filter checks forum posts. Also compare both blog surfaces.
    $normalize=static fn(string $text)=>mb_strtolower(preg_replace('/\s+/u',' ',trim($text)));
    $text=$normalize($body);
    foreach (['blog_comments','blog_entries'] as $table) {
        foreach (rows("SELECT body FROM $table WHERE author=? AND updated>? ORDER BY updated DESC LIMIT 15",[$uid,time()-300]) as $row)
            if ($normalize($row['body'])===$text) spamRefusal('Posts','Duplicate within five minutes');
    }
}

function blogSaveEntry(int $id,int $uid): string {
    global $staff;
    ensure(blogCanWrite(),'You cannot write blog entries.',403);
    $current=$id?blogEntry($id):null;
    if ($current) {
        ensure(blogCanEdit($current),'You cannot edit this entry.',403);
        blogCheckRevision($current);
    }
    $category=(int)blogSelect('category',blogCategories());
    $target=one('SELECT * FROM blog_categories WHERE id=?',[$category]);
    ensure(!$target['locked'] || $staff,'This category is read-only.',403);
    // Once an entry has appeared, moving it could disclose earlier comments.
    if ($current && ($current['published'] || $current['source_id'] || $current['locked']))
        ensure($category===$current['category'] && (!$current['locked'] || $staff),'Keep this entry in its original category.',403);
    $title=field('title',180);
    $body=field('body',50000);
    $open=(int)isset($_POST['comments_open']);
    $staged=($current['state']??null)==='staged';
    $intent=blogSelect('intent',['draft'=>true,'submit'=>true]);
    $state=$staged?'staged':($intent==='draft'?'draft':
        (!$staff && setting('blogs_review','on')!=='off'?'pending':'published'));
    blogScreen($uid,false,(bool)$current,$body);
    $now=time();
    if ($current) {
        $published=$current['published']??($state==='published'?$now:null);
        query('UPDATE blog_entries SET category=?,title=?,body=?,comments_open=?,state=?,updated=?,published=?,revision=revision+1 WHERE id=?',
            [$category,$title,$body,$open,$state,$now,$published,$id]);
        if ($staged) audit($uid,"Edited staged blog entry #$id");
    } else {
        $id=add('blog_entries',['category'=>$category,'author'=>$uid,'title'=>$title,'body'=>$body,'state'=>$state,
            'created'=>$now,'updated'=>$now,'published'=>$state==='published'?$now:null,'comments_open'=>$open]);
    }
    $_SESSION['notice']=match ($state) {
        'pending'=>'Entry submitted for review.','draft'=>'Private draft saved.',
        'staged'=>'Changes saved. Separate approval is required.','published'=>'Entry published.'
    };
    return '?p=blog&id='.$id;
}

function blogSaveComment(int $id,int $uid,bool $editing): string {
    global $staff;
    if ($editing) {
        [$current,$entry]=blogComment($id);
        ensure(blogCanEdit($current),'You cannot edit this comment.',403);
        blogCheckRevision($current);
    } else $entry=blogEntry($id);
    $staged=($current['state']??null)==='staged';
    ensure($staged || blogCanComment($entry),'Comments are closed.',403);
    $body=field('body',50000);
    blogScreen($uid,true,$editing,$body);
    $state=$staged?'staged':($staff || setting('blogs_comments','review')==='members'?'published':'pending');
    $now=time();
    if ($editing) {
        query('UPDATE blog_comments SET body=?,state=?,updated=?,revision=revision+1 WHERE id=?',[$body,$state,$now,$id]);
        if ($staged) audit($uid,"Edited staged blog comment #$id");
    } else $id=add('blog_comments',['author'=>$uid,'entry'=>$entry['id'],'body'=>$body,'created'=>$now,'updated'=>$now,'state'=>$state]);
    $_SESSION['notice']=match($state) {
        'staged'=>'Changes saved. Separate approval is required.','published'=>'Comment published.','pending'=>'Comment submitted for review.'
    };
    return blogCommentLink(one('SELECT * FROM blog_comments WHERE id=?',[$id]));
}

function blogDecisions(array $row): array {
    return match($row['state']) {
        'pending','staged'=>['published'=>'Approve','rejected'=>'Decline'],
        'published'=>['hidden'=>'Hide'],
        'hidden','rejected'=>['published'=>'Restore'],
        default=>[]
    };
}

// Store only the chosen entry ID. An introduction never gets its own copy of
// the text, so editing, unpublishing or restricting the entry also affects it.
function blogChooseIntroduction(int $id,int $uid): string {
    global $staff;
    $entry=blogEntry($id);
    ensure(blogCanWrite() && $entry['author']===$uid && !$entry['source_id'] && $entry['state']==='published'
        && (!$entry['locked'] || $staff),'Choose a published entry from your own blog.',403);
    blogCheckRevision($entry);
    $key='blog_intro_'.$uid;
    $previous=setting($key,'0');
    ensure(field('previous',20)===$previous,'Your blog introduction changed. Reload and try again.',409);
    if ((int)$previous===$id) {
        query('DELETE FROM settings WHERE name=?',[$key]);
        $_SESSION['notice']='Introduction removed. Your entry is still published.';
    } else {
        configure($key,(string)$id);
        $_SESSION['notice']='Blog introduction updated.';
    }
    return '?p=blogs&id='.$uid;
}

function blogModerate(int $id,int $uid): string {
    global $staff,$admin;
    ensure($staff,'Moderator access required.',403);
    $comment=blogSelect('kind',['entry'=>true,'comment'=>true])==='comment';
    if ($comment) [$row,$entry]=blogComment($id);
    else $row=$entry=blogEntry($id);
    ensure(!$row['source_id'] || $admin,'Administrator access required for imported content.',403);
    blogCheckRevision($row);
    $state=blogSelect('state',blogDecisions($row));
    $now=time();
    if ($comment) {
        ensure($state!=='published' || $entry['state']==='published','Approve the entry before publishing comments.');
        query('UPDATE blog_comments SET state=?,updated=?,revision=revision+1 WHERE id=?',[$state,$now,$id]);
    } else {
        $published=$row['published']??($state==='published'?$now:null);
        query('UPDATE blog_entries SET state=?,updated=?,published=?,revision=revision+1 WHERE id=?',[$state,$now,$published,$id]);
    }
    audit($uid,'Set blog '.($comment?'comment':'entry')." #$id to $state");
    $_SESSION['notice']=($comment?'Comment':'Entry').' updated.';
    return $comment?blogCommentLink($row):'?p=blog&id='.$id;
}

function blogAction(string $action,int $id): string {
    $uid=member();
    if ($action==='blog-settings' || $action==='blog-category') return blogSettingsAction($action,$id,$uid);
    ensure(blogDirectoryVisible(),'Blogs are unavailable.',404);
    return match($action) {
        'blog-save'=>blogSaveEntry($id,$uid),
        'blog-introduction'=>blogChooseIntroduction($id,$uid),
        'blog-comment','blog-edit-comment'=>blogSaveComment($id,$uid,$action==='blog-edit-comment'),
        'blog-moderate'=>blogModerate($id,$uid),
        default=>throw new Problem('Unknown blog action.',400)
    };
}

function blogSettingsPage(int $id): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $categories=blogCategories();
    ensure(!$id || isset($categories[$id]),'Category not found.',404);
    $item=$categories[$id]??[];
    titleBar('Blog settings','<a class="btn soft" href="?p=blogs">View blogs</a><a class="btn soft" href="?p=blog-review">Review submissions</a>');
    ?>
    <div class="columns admin"><div class="stack">
    <section class="card pad"><h2>Publishing</h2>
    <?=form('blog-settings')?>
    <label>Who can read blogs<select name="access"><?=options(['off'=>'Disabled']+BLOG_AUDIENCES,setting('blogs_access','off'))?></select></label>
    <small>Administrators can preview the directory while blogs are disabled. Each category can narrow this audience.</small>
    <label>Who can write entries<select name="writers"><?=options(BLOG_WRITERS,setting('blogs_writers','staff'))?></select></label>
    <?=box('review','Review member entries and changes before publication',setting('blogs_review','on')!=='off')?>
    <label>Comments<select name="comments"><?=options(BLOG_COMMENTS,setting('blogs_comments','review'))?></select></label>
    <small>Staff submissions go live immediately. Existing pending submissions still need review.</small>
    <button class="primary">Save blog settings</button></form></section>

    <section id="category" class="card pad"><h2><?=$id?'Edit':'Add'?> category</h2>
    <?=form('blog-category',$id).($id?blogRevision($item):'')?>
    <?=input('name','Category name',$item['name']??'','text',120)?>
    <label>Description<textarea name="description" rows="3" maxlength="2000"><?=esc($item['description']??'')?></textarea></label>
    <label>Audience<select name="access"><?=options(BLOG_AUDIENCES,$item['access']??'admin')?></select></label>
    <?=box('locked','Read only for members and close new comments',!empty($item['locked']))?>
    <?php if ($id) echo box('reviewed','I reviewed the entries and comments before expanding access.',false);?>
    <button class="primary">Save category</button></form></section></div>

    <aside class="card pad"><h2>Categories</h2>
    <?php foreach ($categories as $category): ?>
        <a class="line row" href="?p=blog-settings&amp;id=<?=$category['id']?>#category">
        <span class="grow"><b><?=esc($category['name'])?></b><br><small><?=BLOG_AUDIENCES[$category['access']]?><?=$category['locked']?' · Read only':''?></small></span>
        <span class="more">Edit</span></a>
    <?php endforeach; ?>
    <a class="btn soft" href="?p=blog-settings#category">Add category</a></aside></div>
    <?php
}

function blogEditorPage(int $id): void {
    global $staff;
    member();
    if (param('from')==='comment') {
        [$comment,$entry]=blogComment($id);
        ensure(blogCanEdit($comment) && ($comment['state']==='staged' || blogCanComment($entry)),'You cannot edit this comment.',403);
        titleBar('Edit comment','<a class="btn soft" href="'.esc(blogCommentLink($comment)).'">Back to entry</a>');
        echo '<section class="card pad">'.form('blog-edit-comment',$id).blogRevision($comment);
        if (!$staff && setting('blogs_comments','review')==='review') echo '<small>Your changes will need review before the comment appears again.</small>';
        editor('Save comment',$comment['body'],false);
        echo '</section>';
        return;
    }
    ensure(blogCanWrite(),'You cannot write blog entries.',403);
    $entry=$id?blogEntry($id):[];
    if ($id) ensure(blogCanEdit($entry) && (!$entry['locked'] || $staff),'You cannot edit this entry.',403);
    $categories=[];
    foreach (blogCategories() as $category) {
        if (!$staff && $category['locked']) continue;
        if ($id && ($entry['published'] || $entry['source_id']) && $category['id']!==$entry['category']) continue;
        $categories[$category['id']]=$category['name'].' · '.BLOG_AUDIENCES[$category['access']];
    }
    titleBar($id?'Edit entry':'Write an entry','<a class="btn soft" href="?p=blogs">Back to blogs</a>');
    if (!$categories) {echo '<p class="empty">No categories are open for entries.</p>';return;}
    $review=!$staff && setting('blogs_review','on')!=='off';
    echo '<section class="card pad">'.form('blog-save',$id).($id?blogRevision($entry):'');
    echo input('title','Entry title',$entry['title']??'');
    echo '<label>Category<select name="category">'.options($categories,$entry['category']??param('category')).'</select></label>';
    if (($entry['state']??'')==='staged') {
        echo '<input type="hidden" name="intent" value="draft"><p class="notice">This import needs separate approval after editing.</p>';
    } else {
        $choices=['draft'=>'Save as a private draft','submit'=>$review?'Submit for review':'Publish'];
        echo '<label>When you save<select name="intent">'.options($choices,($entry['state']??'draft')==='draft'?'draft':'submit').'</select></label>';
        if (!empty($entry['published'])) echo '<small>Changing to a draft or submitting for review removes the entry and its comments from public view.</small>';
    }
    echo box('comments_open','Allow comments when the category and site accept them',(bool)($entry['comments_open']??1));
    editor('Save entry',$entry['body']??'',false);
    echo '</section>';
}

function blogByline(array $item): string {
    $item['guest']=$item['source_id']?'Imported author':'Guest';
    $name=$item['username']??$item['guest'];
    $time=$item['published']??$item['created'];
    return '<div class="row">'.avatar($name,(int)$item['author']).'<div>'.personLink($item).' · '.ago($time)
        .($item['state']!=='published'?' <span class="badge">'.BLOG_STATES[$item['state']].'</span>':'').'</div></div>';
}
function blogTools(array $item,bool $comment,bool $editable): string {
    global $staff,$admin;
    $tools='';
    if ($editable && blogCanEdit($item))
        $tools.='<a class="btn soft" href="?p=blog-editor&amp;id='.$item['id'].($comment?'&amp;from=comment':'').'">Edit '.($comment?'comment':'entry').'</a>';
    if ($staff && (!$item['source_id'] || $admin) && ($choices=blogDecisions($item))) {
        $tools.=form('blog-moderate',$item['id'],'inline').blogRevision($item)
            .'<input type="hidden" name="kind" value="'.($comment?'comment':'entry').'">';
        foreach ($choices as $value=>$label)
            $tools.='<button name="state" value="'.$value.'" class="'.($value==='published'?'primary':'soft').'">'.$label.'</button>';
        $tools.='</form>';
    }
    return $tools?'<div class="tools">'.$tools.'</div>':'';
}

function blogReadPage(int $id): void {
    global $offset,$staff,$me;
    $entry=blogEntry($id);
    $scope=blogCommentScope();
    $count=value("SELECT count(*) FROM blog_comments b WHERE b.entry=? AND $scope",[$id]);
    $pages=pageCount($count);
    $commenting=blogCanComment($entry);
    $actions='<a class="btn soft" href="?p=blogs">'.cxHtml('All blogs').'</a>';
    if ($commenting) $actions.='<a class="btn primary" href="#respond">'.cxHtml('Add comment').'</a>';
    if ($staff) $actions.='<a class="btn soft" href="?p=blog-review">'.cxHtml('Review').'</a>';
    titleBar($entry['title'],$actions);
    echo '<div class="stack"><article class="card pad stack">';
    echo '<a class="more" href="?p=blogs&amp;category='.$entry['category'].'">'.esc($entry['category_name']).'</a>';
    echo blogByline($entry).'<div class="body">'.bodyHtml($entry['body']).'</div>';
    if ($entry['state']==='staged') echo '<p class="notice">Imported privately. Verify the original audience, attribution and contents before approving this entry. Comments need separate review.</p>';
    $editable=blogCanWrite() && (!$entry['locked'] || $staff);
    echo blogTools($entry,false,$editable);
    if ($entry['state']==='published' && $entry['author'] && visibleProfile($entry['author'])) {
        echo '<a class="more" href="?p=blogs&amp;id='.$entry['author'].'">'.cxHtml('Blog by {name}',['name'=>$entry['username']]).' '.icon('next',15).'</a>';
        if ($editable && !$entry['source_id'] && $entry['author']===($me['id']??null)) {
            $previous=(int)setting('blog_intro_'.$me['id'],'0');
            echo form('blog-introduction',$id,'inline').blogRevision($entry)
                .'<input type="hidden" name="previous" value="'.$previous.'">'
                .'<button class="soft">'.cxHtml($previous===$id?'Remove introduction':'Use as my blog introduction').'</button></form>';
            if ($previous!==$id) echo '<small>'.cxHtml('The title and opening lines will introduce your blog to anyone who can read this entry. This replaces any previous introduction.').'</small>';
        }
    }
    echo '</article>';
    echo '<h2>'.number_format($count).' '.($count===1?cxHtml('comment'):cxHtml('comments')).'</h2>';
    pagination($pages,'Top');
    foreach (rows("SELECT b.*,u.name username FROM blog_comments b LEFT JOIN users u ON b.author=u.id
        WHERE b.entry=? AND $scope ORDER BY b.created,b.id LIMIT ".PAGE.' OFFSET '.$offset,[$id]) as $row) {
        echo '<article class="card pad stack" id="comment-'.$row['id'].'">'.blogByline($row);
        echo '<div class="body">'.bodyHtml($row['body']).'</div>';
        echo blogTools($row,true,$commenting || $row['state']==='staged').'</article>';
    }
    pagination($pages);
    if ($commenting) {
        echo '<section class="card pad" id="respond"><h2>'.cxHtml('Join the conversation').'</h2>'.form('blog-comment',$id);
        if (!$staff && setting('blogs_comments','review')==='review') echo '<small>A moderator will review your comment before publication.</small>';
        editor('Post comment','',false);
        echo '</section>';
    } elseif ($entry['state']==='published') {
        echo !$me && !$entry['locked'] && $entry['comments_open'] && setting('blogs_comments','review')!=='off'
            ?'<p><a class="more" href="?p=login">'.cxHtml('Sign in to join the conversation').'</a></p>':'<p class="muted">'.cxHtml('Comments are closed.').'</p>';
    }
    echo '</div>';
}

// Both the writer index and individual blog page count only readable entries.
// Keep private profiles out of discovery even when an entry is public.
function blogWriters(int $author=0,string $q=''): array {
    global $offset;
    $from=" FROM blog_entries e JOIN blog_categories c ON c.id=e.category JOIN users u ON u.id=e.author
        WHERE e.state='published' AND u.blocked=0 AND ".blogScope();
    $args=[];
    if ($author) {
        ensure(visibleProfile($author),'Blog not found.',404);
        $from.=' AND u.id=?';
        $args[]=$author;
    } else {
        $from.=' AND u.listed=1';
        if ($q!=='') {
            $from.=' AND instr(lower(u.name),lower(?))>0';
            $args[]=$q;
        }
    }
    $pages=$author?1:pageCount(value('SELECT count(DISTINCT e.author)'.$from,$args));
    $writers=rows('SELECT e.author,u.name username,count(*) total,max(e.published) latest'.$from.
        ' GROUP BY e.author,u.name ORDER BY latest DESC,e.author LIMIT '.PAGE.' OFFSET '.($author?0:$offset),$args);
    ensure(!$author || $writers,'Blog not found.',404);
    if (!$writers) return [[],1];

    // Resolve selections for this page in two queries. Check the author as
    // well as the entry ID before using any headline or excerpt.
    $keys=array_map(static fn($id)=>'blog_intro_'.$id,array_column($writers,'author'));
    $marks=implode(',',array_fill(0,count($keys),'?'));
    $chosen=array_column(rows("SELECT name,value FROM settings WHERE name IN ($marks)",$keys),'value','name');
    $intro=[];
    if ($chosen) {
        $marks=implode(',',array_fill(0,count($chosen),'?'));
        $sql="SELECT e.id,e.author,e.title,substr(e.body,1,1800) opening FROM blog_entries e
            JOIN blog_categories c ON c.id=e.category WHERE e.id IN ($marks)
            AND e.source_id IS NULL AND e.state='published' AND ".blogScope();
        foreach (rows($sql,array_map('intval',array_values($chosen))) as $row) {
            if ((int)($chosen['blog_intro_'.$row['author']]??0)===$row['id']) $intro[$row['author']]=$row;
        }
    }
    foreach ($writers as $i=>$writer) $writers[$i]['intro']=$intro[$writer['author']]??null;
    return [$writers,$pages];
}

function blogWriterCard(array $writer,bool $directory): void {
    $intro=$writer['intro'];
    $url='?p=blogs&amp;id='.$writer['author'];
    echo '<section class="card pad">';
    if ($directory) echo '<h2><a href="'.$url.'">'.esc($intro['title']??cxText('Blog by {name}',['name'=>$writer['username']])).'</a></h2>';
    echo '<div class="tools">'.avatar($writer['username'],$writer['author']).personLink($writer)
        .'<span class="muted">'.number_format($writer['total']).' '.cxHtml($writer['total']===1?'entry':'entries').' · '.ago($writer['latest']).'</span></div>';
    if ($intro) echo '<p>'.esc(seoSummary($intro['opening'])).'</p>';
    if ($directory) echo '<p><a class="more" href="'.$url.'">'.cxHtml('Read blog').' '.icon('next',15).'</a></p>';
    elseif ($intro) echo '<p><a class="more" href="?p=blog&amp;id='.$intro['id'].'">'.cxHtml('Read introduction').' '.icon('next',15).'</a></p>';
    echo '</section>';
}

function blogWriterIndex(string $q,string $actions): void {
    [$writers,$pages]=blogWriters(0,$q);
    titleBar(cxText('Blog writers'),$actions);
    echo '<form class="tools filters" method="get"><input type="hidden" name="p" value="blogs"><input type="hidden" name="filter" value="writers">'
        .'<label class="grow">'.cxHtml('Writer name').'<input type="search" name="q" maxlength="250" value="'.esc($q).'"></label>'
        .'<button class="primary">'.cxHtml('Search').'</button><a class="btn soft" href="?p=blogs&amp;filter=writers">'.cxHtml('Clear').'</a></form>';
    if (!$writers) {echo '<p class="empty">'.cxHtml('No writers found.').'</p>';return;}
    pagination($pages,'Top');
    echo '<div class="stack">';
    foreach ($writers as $writer) blogWriterCard($writer,true);
    echo '</div>';
    pagination($pages);
}

function blogDirectory(int $author): void {
    global $admin,$staff,$me,$offset;
    $categories=blogCategories();
    $selected=(int)param('category','0');
    ensure(!$selected || isset($categories[$selected]),'Category not found.',404);
    $mine=param('filter')==='mine';
    $writers=param('filter')==='writers';
    if ($mine) $author=0;
    $q=param('q');
    $actions='';
    if (blogCanWrite() && ($staff || array_filter($categories,static fn($c)=>!$c['locked'])))
        $actions.='<a class="btn primary" href="?p=blog-editor'.($selected?'&amp;category='.$selected:'').'">'.icon('plus').cxHtml('Write an entry').'</a>';
    if ($mine || $writers || $author) $actions.='<a class="btn soft" href="?p=blogs">'.cxHtml('All blogs').'</a>';
    if (!$writers) $actions.='<a class="btn soft" href="?p=blogs&amp;filter=writers">'.cxHtml('Blog writers').'</a>';
    if ($me && !$mine) $actions.='<a class="btn soft" href="?p=blogs&amp;filter=mine">'.cxHtml('My entries').'</a>';
    if ($staff) $actions.='<a class="btn soft" href="?p=blog-review">'.cxHtml('Review').'</a>';
    if ($admin) $actions.='<a class="btn soft" href="?p=blog-settings">Blog settings</a>';
    if ($writers) {blogWriterIndex($q,$actions);return;}
    $title=$mine?cxText('My entries'):cxText('Blogs');
    if ($author) {
        $writer=blogWriters($author)[0][0];
        $title=$writer['intro']['title']??cxText('Blog by {name}',['name'=>$writer['username']]);
    }
    titleBar($title,$actions);
    if ($author) blogWriterCard($writer,false);
    if ($mine && blogCanWrite()) {
        $uid=member();
        echo '<p class="muted">'.cxHtml('Open one of your published entries to make its title and opening lines your blog introduction.').'</p>';
        if (value("SELECT 1 FROM blog_entries e JOIN blog_categories c ON e.category=c.id WHERE e.author=? AND e.state='published' AND ".blogScope().' LIMIT 1',[$uid]))
            echo '<p><a class="more" href="?p=blogs&amp;id='.$uid.'">'.cxHtml('View my blog').' '.icon('next',15).'</a></p>';
    }
    if ($admin && setting('blogs_access','off')==='off') echo '<p class="notice">Blogs are disabled. Only administrators can preview this directory.</p>';
    $where=' FROM blog_entries e JOIN blog_categories c ON c.id=e.category LEFT JOIN users u ON u.id=e.author WHERE '.blogScope();
    $args=[];
    if ($mine) {
        $where.=" AND e.author=? AND (e.source_id IS NULL OR e.state='published')";
        $args[]=member();
    } else {
        $where.=" AND e.state='published'";
        if ($author) {$where.=' AND e.author=?';$args[]=$author;}
    }
    if ($selected) {$where.=' AND c.id=?';$args[]=$selected;}
    if ($q!=='') {
        $where.=" AND (instr(lower(e.title),lower(?))>0 OR instr(lower(e.body),lower(?))>0 OR instr(lower(u.name),lower(?))>0)";
        array_push($args,$q,$q,$q);
    }
    echo '<form class="tools filters browse-filters" method="get"><input type="hidden" name="p" value="blogs">';
    if ($mine) echo '<input type="hidden" name="filter" value="mine">';
    elseif ($author) echo '<input type="hidden" name="id" value="'.$author.'">';
    echo '<label class="grow">'.cxHtml('Search entries').'<input type="search" name="q" maxlength="250" value="'.esc($q).'"></label>';
    echo '<label>'.cxHtml('Category').'<select name="category">'.browseCategoryOptions('blogs',[0=>cxText('All categories')]+array_column($categories,'name','id'),(int)$selected).'</select></label>';
    echo '<button class="primary">'.cxHtml('Search').'</button><a class="btn soft" href="?p=blogs'.($mine?'&amp;filter=mine':($author?'&amp;id='.$author:'')).'">'.cxHtml('Clear').'</a></form>';
    if ($selected && $categories[$selected]['description']!=='') echo '<p>'.esc($categories[$selected]['description']).'</p>';
    if ($author && $writer['intro'] && !$selected && $q==='') {
        // The full introduction is already linked in the header.
        $where.=' AND e.id<>?';
        $args[]=$writer['intro']['id'];
        if ($writer['total']===1) return;
    }
    $count=value('SELECT count(*)'.$where,$args);
    $pages=pageCount($count);
    if (!$count) {
        echo '<section class="card pad"><h2>'.($q!==''?cxHtml('No matching entries'):cxHtml('No entries yet')).'</h2><p>'
            .($mine?cxHtml('Your drafts and submissions appear here.'):cxHtml('Published entries appear here for everyone in their audience.')).'</p></section>';
        return;
    }
    $columns='SELECT e.id,e.author,e.category,e.title,e.created,e.published,e.state,e.source_id,u.name username,c.name category_name,
        substr(e.body,1,261) excerpt,(SELECT count(*) FROM blog_comments b WHERE b.entry=e.id AND '.blogCommentScope().') comments';
    pagination($pages,'Top');
    echo '<div class="stack">';
    $order=$mine?'e.updated':'e.published';
    foreach (rows($columns.$where." ORDER BY $order DESC,e.id DESC LIMIT ".PAGE.' OFFSET '.$offset,$args) as $row) {
        $excerpt=$row['excerpt'];
        if (mb_strlen($excerpt)>260) $excerpt=rtrim(mb_substr($excerpt,0,260)).'…';
        $url='?p=blog&amp;id='.$row['id'];
        echo '<article class="card pad"><div class="row"><a class="more" href="?p=blogs&amp;category='.$row['category'].'">'.esc($row['category_name']).'</a>';
        echo '<span class="muted">'.number_format($row['comments']).' '.($row['comments']===1?cxHtml('comment'):cxHtml('comments')).'</span></div>';
        echo '<h2><a href="'.$url.'">'.esc($row['title']).'</a></h2>'.blogByline($row);
        echo '<p>'.esc($excerpt).'</p><div class="tools"><a class="more" href="'.$url.'">'.cxHtml('Read entry').' '.icon('next',15).'</a>';
        if ($row['author'] && visibleProfile($row['author'])) echo '<a class="more" href="?p=blogs&amp;id='.$row['author'].'">More by '.esc($row['username']).'</a>';
        echo '</div></article>';
    }
    echo '</div>';
    pagination($pages);
}

function blogReviewPage(): void {
    global $admin,$staff,$offset;
    ensure($staff,'Moderator access required.',403);
    $choices=['pending'=>'Awaiting review','hidden'=>'Hidden','rejected'=>'Declined'];
    if ($admin) $choices['staged']='Imported for review';
    $filter=param('filter','pending');
    ensure(isset($choices[$filter]),'Unknown review filter.',404);
    titleBar('Blog review','<a class="btn soft" href="?p=blogs">Blogs</a>');
    echo '<div class="tools">';
    foreach ($choices as $key=>$label)
        echo '<a class="btn '.($key===$filter?'primary':'soft').'" href="?p=blog-review&amp;filter='.$key.'">'.$label.'</a>';
    echo '</div>';
    if ($filter==='staged') echo '<p class="notice">Imported content is private. Approve entries first, then review their comments. Check the audience before opening a category.</p>';
    $scope=blogScope();
    $entries=" FROM blog_entries e JOIN blog_categories c ON c.id=e.category WHERE e.state=? AND $scope";
    $comments=" FROM blog_comments b JOIN blog_entries e ON e.id=b.entry JOIN blog_categories c ON c.id=e.category
        WHERE b.state=? AND e.state='published' AND $scope";
    if (!$admin) {$entries.=' AND e.source_id IS NULL';$comments.=' AND b.source_id IS NULL';}
    $total=value('SELECT count(*)'.$entries,[$filter])+value('SELECT count(*)'.$comments,[$filter]);
    $pages=pageCount($total);
    if (!$total) {echo '<p class="empty">Nothing in this queue.</p>';return;}
    pagination($pages,'Top');
    echo '<div class="stack">';
    $sql="SELECT e.id AS id,0 AS comment,e.updated AS updated".$entries." UNION ALL SELECT b.id,1,b.updated".$comments;
    foreach (rows($sql.' ORDER BY updated,comment,id LIMIT '.PAGE.' OFFSET '.$offset,[$filter,$filter]) as $key) {
        if ($key['comment']) {
            [$item,$entry]=blogComment($key['id']);
            $url=blogCommentLink($item);
            $item['username']=value('SELECT name FROM users WHERE id=?',[$item['author']])?:null;
        } else {
            $item=$entry=blogEntry($key['id']);
            $url='?p=blog&id='.$item['id'];
        }
        echo '<article class="card pad stack"><small>'.esc($entry['category_name']).' · '.BLOG_AUDIENCES[$entry['access']].'</small>';
        echo '<h2><a href="'.esc($url).'">'.($key['comment']?'Comment on ':'').esc($entry['title']).'</a></h2>';
        echo blogByline($item).'<div class="body">'.bodyHtml($item['body']).'</div>';
        echo blogTools($item,(bool)$key['comment'],$filter==='staged').'</article>';
    }
    echo '</div>';
    pagination($pages);
}

function blogPage(string $route,int $id): void {
    ensure(blogDirectoryVisible(),'Blogs are unavailable.',404);
    match($route) {
        'blogs'=>blogDirectory($id),'blog'=>blogReadPage($id),'blog-editor'=>blogEditorPage($id),
        'blog-review'=>blogReviewPage(),'blog-settings'=>blogSettingsPage($id),
        default=>throw new Problem('Blog page not found.',404)
    };
}
