<?php
declare(strict_types=1);
require_once __DIR__.'/LinkedImages.php';

const POST_IMAGE_MIMES=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif','webp'=>'image/webp'];
const POST_IMAGE_FILTERS=['all'=>'All images','visible'=>'Not hidden','hidden'=>'Hidden images'];

function postImageType(string $name): ?string {
    return POST_IMAGE_MIMES[strtolower(pathinfo($name,PATHINFO_EXTENSION))]??null;
}

function requirePostImageVisible(int $id): void {
    ensure(!value('SELECT 1 FROM post_image_moderation WHERE file=? AND hidden=1',[$id]),'File unavailable.',404);
}

// Use the same private file readers and integrity checks as downloads. Keep
// the source bounded before decoding, including databases restored from backup.
function postImageBytes(array $file): string {
    $limit=GALLERY_IMPORT_LIMIT;
    $error='Preview unavailable.';
    if ($file['digest']) {
        $size=$file['bytes'];
        ensure($size>0 && $size<=$limit,$error,404);
        $bytes='';
        foreach (query('SELECT content FROM chunks WHERE digest=? ORDER BY seq',[$file['digest']]) as $chunk) {
            ensure(strlen($bytes)+strlen($chunk['content'])<=$size,$error,404);
            $bytes.=$chunk['content'];
        }
        ensure(strlen($bytes)===$size && hash_equals($file['digest'],hash('sha256',$bytes)),$error,404);
        return $bytes;
    }
    $opened=openLinkedFile($file);
    ensure($opened,$error,404);
    [$stream,$size]=$opened;
    try {
        ensure($size>0 && $size<=$limit,$error,404);
        $bytes=stream_get_contents($stream,$size);
        ensure(is_string($bytes) && strlen($bytes)===$size,$error,404);
        return $bytes;
    } finally {fclose($stream);}
}

function postImageOrPreview(int $id): never {
    global $staff;
    if (isset($_GET['illustration'])) LinkedImages::serve($id);
    // Avatars, private messages and download screenshots keep their own
    // permission checks and separate preview behaviour.
    if (!value('SELECT post FROM files WHERE id=?',[$id])) previewImage($id);
    $file=fileFor($id);
    ProtectedStorage::check($id,'preview');
    $review=$staff && param('review')==='1';
    if (!$review) requirePostImageVisible($id);
    $size=param('size','photo');
    $mime=postImageType($file['name']);
    ensure($mime && in_array($size,['thumb','photo'],true) && galleryGdReady(),'Preview unavailable.',404);
    session_write_close();
    $bytes=postImageBytes($file);
    try {
        // Re-encode just the requested size on a fresh canvas. Never send
        // original metadata, animation or appended data inline.
        [$source,$jpeg]=galleryDecode($bytes,$mime);
        [$image]=galleryRendition($source,$size==='thumb'?480:1920,$jpeg);
        unset($source,$bytes);
    } catch (Problem) {
        throw new Problem('Preview unavailable.',404);
    }
    if (!$review) requirePostImageVisible($id);
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: '.($jpeg?'image/jpeg':'image/png'));
    header('Content-Length: '.strlen($image));
    header('Content-Disposition: inline');
    ob_end_clean();
    echo $image;
    exit;
}

function postImageAction(string $action,int $id): string {
    global $staff;
    ensure($staff,'Moderator access required.',403);
    $actor=member();
    ensure(in_array($action,['post-image-hide','post-image-restore'],true),'Unknown post image action.',400);
    ensure(value('SELECT 1 FROM files WHERE id=? AND post IS NOT NULL',[$id]),'Post image unavailable.',404);
    $file=fileFor($id);
    ensure(postImageType($file['name']),'Post image unavailable.',404);
    $post=(int)$file['post'];
    $current=one('SELECT hidden,revision FROM post_image_moderation WHERE file=?',[$id]);
    $revision=(int)($current['revision']??0);
    $hide=$action==='post-image-hide';
    ensure(field('post',18)===(string)$post && field('revision',18)===(string)$revision &&
        (bool)($current['hidden']??false)!==$hide,'This image changed. Reload before continuing.',409);
    // The shared write transaction locks the revision through the change and
    // audit entry. A restored file retains its revision against stale tabs.
    query('INSERT INTO post_image_moderation(file,hidden,revision,updated) VALUES(?,?,?,?)
        ON CONFLICT(file) DO UPDATE SET hidden=excluded.hidden,revision=excluded.revision,updated=excluded.updated',
        [$id,(int)$hide,$revision+1,time()]);
    audit($actor,($hide?'Hid':'Restored')." image #$id on post #$post");
    $_SESSION['notice']=$hide?'Image hidden. The post is unchanged.':'Image restored to its original post audience.';
    $filter=field('filter',12,false);
    if ($filter==='post') return '?p=jump&id='.$post;
    $page=min(1000000,max(1,(int)field('page',7,false)));
    return '?p=post-images&filter='.(isset(POST_IMAGE_FILTERS[$filter])?$filter:'all').($page>1?'&page='.$page:'');
}

function postImageControl(array $file,string $filter,int $page=1): string {
    $hidden=(bool)$file['image_hidden'];
    return form('post-image-'.($hidden?'restore':'hide'),(int)$file['id'],'inline').
        '<input type="hidden" name="post" value="'.(int)$file['post'].'">'.
        '<input type="hidden" name="revision" value="'.(int)$file['image_revision'].'">'.
        '<input type="hidden" name="filter" value="'.esc($filter).'">'.
        '<input type="hidden" name="page" value="'.$page.'">'.
        '<button class="soft" aria-label="'.($hidden?'Restore ':'Hide ').esc($file['name']).'">'.
        ($hidden?'Restore image':'Hide image').'</button></form>';
}

function postImagesPage(): void {
    global $staff,$page,$offset,$boards;
    ensure($staff,'Moderator access required.',403);
    $scope=implode(',',array_filter(array_map('intval',array_keys($boards)),'forumAttachmentAllowed'))?:'0';
    $filter=param('filter','all');
    ensure(isset(POST_IMAGE_FILTERS[$filter]),'Unknown image filter.',400);
    $only=(int)param('id','0');
    $types=implode(' OR ',array_map(static fn($ext)=>"lower(f.name) GLOB '*.$ext'",array_keys(POST_IMAGE_MIMES)));
    // An inner join on post is essential. Message, avatar and download files
    // must never be counted, listed, or exposed as candidates for moderation.
    $sql=" FROM files f JOIN posts p ON p.id=f.post JOIN topics t ON t.id=p.topic
        LEFT JOIN post_image_moderation m ON m.file=f.id
        WHERE t.board IN ($scope) AND ($types)";
    $args=[];
    if ($only) {
        $sql.=' AND f.id=?';
        $args[]=$only;
    }
    if ($filter!=='all') $sql.=$filter==='hidden'?' AND m.hidden=1':' AND COALESCE(m.hidden,0)=0';
    $total=(int)value('SELECT COUNT(*)'.$sql,$args);
    if ($only) ensure($total,'Post image unavailable.',404);
    $pages=pageCount($total);
    $files=rows('SELECT f.id,f.post,f.name,f.bytes,p.created,p.hidden AS post_hidden,t.board,t.title,t.hidden AS topic_hidden,
        COALESCE(m.hidden,0) AS image_hidden,COALESCE(m.revision,0) AS image_revision'.$sql.
        ' ORDER BY f.id DESC LIMIT '.PAGE.' OFFSET '.$offset,$args);
    echo '<div class="ga-root">';
    titleBar('Post images','<a class="btn soft" href="?p=reports">Reports</a>');
    echo '<p class="ga-intro">Discussion attachments in forums you can moderate. Hiding an image also blocks its download. The post and replies stay intact.</p>';
    $tabs=[];
    foreach (POST_IMAGE_FILTERS as $key=>$label) $tabs[$key]=['?p=post-images&filter='.$key,$label];
    gaTabs($tabs,$only?'':$filter,'Post image visibility');
    if (!galleryGdReady()) echo '<p class="notice">Enable PHP GD with PNG and JPEG support to display re-encoded previews. You can still manage image visibility.</p>';
    if (!$files) gaEmpty('No matching post images','Choose a different visibility filter or check back after the next image upload.');
    else {
        echo '<div class="ga-section"><h2>'.number_format($total).($total===1?' image':' images').'</h2></div>';
        pagination($pages,'Top');
        echo '<div class="ga-grid">';
        foreach ($files as $file) {
            $id=$file['id'];
            $hidden=(bool)$file['image_hidden'];
            $url='?p=preview&amp;id='.$id.($hidden?'&amp;review=1':'');
            if (ProtectedStorage::keyed(value('SELECT store FROM native_files WHERE file=?',[$id])))
                $url.=ProtectedStorage::link($id,'preview');
            $jump='?p=jump&amp;id='.$file['post'];
            $flag=$hidden?'Image hidden':($file['topic_hidden']?'Topic hidden':($file['post_hidden']?'Post hidden':''));
            echo '<figure class="card ga-tile" id="image-'.$id.'">';
            if (galleryGdReady() && $file['bytes']<=GALLERY_IMPORT_LIMIT) {
                echo '<a class="ga-shot" target="_blank" rel="noopener" href="'.$url.'">'.
                    '<img alt="'.esc($file['name']).'" src="'.$url.'&amp;size=thumb" loading="lazy" decoding="async">'.
                    ($flag?'<span class="ga-flag">'.$flag.'</span>':'').'</a>';
            } else echo '<div class="pad">'.esc($flag?:'Preview unavailable').'</div>';
            echo '<figcaption><a class="ga-snippet" href="'.$jump.'">'.esc($file['title']).'</a>'.
                '<div class="muted">'.esc($file['name']).'</div><div class="ga-byline">'.
                esc($boards[$file['board']]['name']).' · '.ago($file['created']).'</div>'.
                '<div class="tools ga-decisions">'.postImageControl($file,$filter,$page).'</div></figcaption></figure>';
        }
        echo '</div>';
        pagination($pages);
    }
    echo '</div>';
}
