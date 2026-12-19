<?php
declare(strict_types=1);

// These views only consume the album and photo records scoped by Gallery.php.
function gaGlyph(string $name,int $size=20): string {
    $path=match ($name) {
        'upload'=>'M12 16V3m-5 5 5-5 5 5M4 15v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4',
        'expand'=>'M3 9V3h6m6 0h6v6m0 6v6h-6m-6 0H3v-6',
        'previous'=>'M15 6l-6 6 6 6',
        'next'=>'M9 6l6 6-6 6',
        default=>'M5 4h14a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2ZM3 17l5-5 4 4 4-5 5 6M13 9a1.4 1.4 0 1 0 0-.1Z',
    };
    return '<svg width="'.$size.'" height="'.$size.'" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="'.$path.'"/></svg>';
}

function gaAudience(string $access): string {
    return match($access) {
        'public'=>cxHtml('Public'), 'members'=>cxHtml('Members only'), default=>cxHtml('Administrators only'),
    };
}

function gaPhotoTotal(int $count): string {
    return number_format($count).' '.cxHtml($count===1?'photo':'photos');
}

function gaTabs(array $tabs,string $current,string $label): void {
    echo '<nav class="ga-tabs" aria-label="'.esc($label).'">';
    foreach ($tabs as $key=>[$url,$title]) {
        echo '<a href="'.esc($url).'"'.($key===$current?' aria-current="page"':'').'>'.esc($title).'</a>';
    }
    echo '</nav>';
}

function gaEmpty(string $heading,string $hint=''): void {
    echo '<div class="card ga-empty">'.gaGlyph('photo',34).'<h2>'.cxHtml($heading).'</h2>';
    if ($hint!=='') echo '<p class="muted">'.cxHtml($hint).'</p>';
    echo '</div>';
}

function gaAlbumCards(array $albums): void {
    echo '<div class="ga-covers">';
    foreach ($albums as $album) {
        $id=(int)$album['id'];
        $count=(int)$album['count'];
        ?>
        <a class="ga-cover" href="?p=album&amp;id=<?=$id?>">
            <?php if ($album['cover']):?>
                <img loading="lazy" decoding="async" alt="" src="?p=gallery-file&amp;id=<?=(int)$album['cover']?>&amp;size=thumb">
            <?php else:?>
                <span class="ga-fallback"><?=gaGlyph('photo',66)?></span>
            <?php endif;?>
            <?php if ($album['archived'] || $album['access']!=='public'):?>
                <span class="ga-flag"><?=icon('lock',14)?><?=$album['archived']?cxHtml('Archived'):gaAudience($album['access'])?></span>
            <?php endif;?>
            <span class="ga-cover-text"><strong><?=esc($album['title'])?></strong>
                <span><?=gaPhotoTotal($count)?></span></span>
        </a>
        <?php
    }
    echo '</div>';
}

function gaAlbumEditor(?array $album=null): void {
    global $admin;
    if (!$admin) return;
    $id=(int)($album['id']??0);
    ?>
    <section class="card pad ga-editor" id="<?=$id?'manage-album':'new-album'?>">
        <h2><?=$id?cxHtml('Album settings'):cxHtml('New album')?></h2>
        <?=form('gallery-album',$id)?>
        <?php if ($id):?><input type="hidden" name="revision" value="<?=(int)$album['revision']?>"><?php endif;?>
        <div class="ga-fields">
            <?=input('title','Album title',$album['title']??'','text',120)?>
            <label><?=cxHtml('Who can see the album?')?>
                <select name="access"><?=options(['admin'=>cxHtml('Administrators only'),'members'=>cxHtml('Members only'),'public'=>cxText('Everyone')],$album['access']??'admin')?></select>
            </label>
        </div>
        <label><?=cxHtml('Description')?> <span class="muted"><?=cxHtml('(optional)')?></span>
            <textarea name="description" rows="3" maxlength="2000"><?=esc($album['description']??'')?></textarea>
        </label>
        <?=box('allow_members','Allow members with access to submit photos for review',!empty($album['allow_members']))?>
        <?php if ($id):?>
            <?=box('archived','Archive this album and hide it from everyone except administrators',!empty($album['archived']))?>
        <?php endif;?>
        <div class="tools"><button class="primary"><?=$id?cxHtml('Save changes'):cxHtml('Create album')?></button></div>
        </form>
    </section>
    <?php
}

function gaUploadForm(int $id,array $choices,array $types): void {
    global $staff;
    if (!$choices) {
        gaEmpty('No albums open for uploads','You can add photos when an album accepts submissions.');
        return;
    }
    if (!$types) {
        gaEmpty('Photo uploads are unavailable','The server needs an enabled image format before it can process new photos.');
        return;
    }
    $extensions=array_map(static fn($ext)=>'.'.ltrim((string)$ext,'.'),array_keys($types));
    $selected=isset($choices[$id])?$id:(count($choices)===1?array_key_first($choices):'');
    ?>
    <section class="card pad ga-editor">
        <h2><?=cxHtml('Upload photo')?></h2>
        <form class="stack" method="post" action="./" enctype="multipart/form-data" data-ga-upload>
            <input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>">
            <input type="hidden" name="action" value="gallery-upload">
            <label><?=cxHtml('Album')?><select name="id" required><?=options([''=>cxText('Choose an album')]+$choices,$selected)?></select></label>
            <div class="ga-pick">
                <label><?=gaGlyph('upload',24)?> <?=cxHtml('Choose an image')?>
                    <input type="file" name="image" required accept="<?=esc(implode(',',$extensions))?>" aria-describedby="ga-rules ga-file-status">
                </label>
                <p id="ga-rules" class="muted"><?=esc(strtoupper(implode(', ',$extensions)))?> · <?=cxHtml('Up to 5 MiB, 12 megapixels and 8,192 px per side. The gallery keeps a still image up to 1,920 px on its longest side.')?></p>
                <p id="ga-file-status" role="status"></p>
            </div>
            <label><?=cxHtml('Caption')?> <span class="muted"><?=cxHtml('(optional)')?></span>
                <textarea name="caption" rows="3" maxlength="1000" placeholder="<?=cxHtml('Describe the photo for people who can’t see it.')?>"></textarea>
            </label>
            <?php if (!$staff):?><p class="notice"><?=cxHtml('An administrator will review your photo. Track its status in My photos.')?></p><?php endif;?>
            <div class="tools"><button class="primary"><?=$staff?cxHtml('Publish photo'):cxHtml('Submit for review')?></button>
                <a class="btn soft" href="<?=isset($choices[$id])?'?p=album&amp;id='.$id:'?p=gallery'?>"><?=cxHtml('Cancel')?></a>
            </div>
        </form>
    </section>
    <?php
}

function gaState(array $photo): string {
    if ($photo['album_archived']) return cxHtml('Archived');
    return match ($photo['state']) {
        'pending'=>cxHtml('Awaiting review'),'hidden'=>cxHtml('Hidden'),'rejected'=>cxHtml('Rejected'),default=>cxHtml('Published'),
    };
}

function gaByline(array $photo): string {
    $author=!empty($photo['username'])?'<span>'.personLink($photo).'</span>':'';
    return '<div class="ga-byline">'.$author.ago((int)$photo['created']).'</div>';
}

// Keep the row revision on every decision so concurrent reviews cannot overwrite each other.
function gaAction(array $photo,string $action,string $label,string $style='soft'): string {
    return form($action,(int)$photo['id'],'inline').'<input type="hidden" name="revision" value="'.(int)$photo['revision'].'"><button class="'.$style.'">'.cxHtml($label).'</button></form>';
}

function gaReviewControls(array $photo): void {
    global $admin;
    if (!$admin || $photo['album_archived'] || $photo['state']==='published') return;
    echo '<div class="tools ga-decisions">';
    echo gaAction($photo,'gallery-approve',$photo['state']==='pending'?'Approve':'Publish','primary');
    if ($photo['state']==='pending') echo gaAction($photo,'gallery-reject','Reject');
    echo '</div>';
}

function gaPhotoCards(array $photos,string $from): void {
    global $page;
    echo '<div class="ga-grid">';
    foreach ($photos as $photo) {
        $id=(int)$photo['id'];
        $href='?p=photo&amp;id='.$id.'&amp;from='.esc($from).'&amp;page='.$page;
        $caption=$photo['caption'];
        $alt=$caption!==''?$caption:cxText('Photo in {album}',['album'=>$photo['album_title']]);
        ?>
        <figure class="card ga-tile" id="photo-<?=$id?>">
            <a class="ga-shot" href="<?=$href?>">
                <img alt="<?=esc($alt)?>" loading="lazy" decoding="async" src="?p=gallery-file&amp;id=<?=$id?>&amp;size=thumb">
                <?php if ($photo['state']!=='published' || $photo['album_archived'] || $from==='mine'):?>
                    <span class="ga-flag"><?=gaState($photo)?></span>
                <?php endif;?>
            </a>
            <figcaption>
                <?php if ($caption!==''):?>
                    <a class="ga-snippet" href="<?=$href?>"><?=esc($caption)?></a>
                <?php endif;?>
                <?php if ($from!=='album'):?>
                    <a class="ga-collection" href="?p=album&amp;id=<?=(int)$photo['album']?>"><?=icon('layers',15)?> <?=esc($photo['album_title'])?></a>
                <?php endif;?>
                <?=gaByline($photo)?>
                <?php if (in_array($from,['pending','hidden','rejected'],true)) gaReviewControls($photo);?>
            </figcaption>
        </figure>
        <?php
    }
    echo '</div>';
}

function gaPhotoList(int $album,string $filter,string $heading,int $count): void {
    global $offset,$page;
    $pages=pageCount($count,24);
    if (!$count) {
        [$title,$message]=match ($filter) {
            'mine'=>['No photos yet','Your submissions and their review status will appear here.'],
            'pending'=>['All caught up','There are no photos waiting for review.'],
            'hidden'=>['No hidden photos',''],
            'rejected'=>['No rejected photos',''],
            default=>['No published photos yet',''],
        };
        gaEmpty($title,$message);
        return;
    }
    echo '<div class="ga-section"><h2>'.esc($heading).'</h2><span class="muted">'.gaPhotoTotal($count).'</span></div>';
    if ($page>1) pagination($pages,'Top');
    gaPhotoCards(galleryImages($album,$filter,24,$offset),$album?'album':$filter);
    pagination($pages);
}

function gaPhotoViewer(int $id): void {
    global $me,$staff,$page;
    $photo=galleryImage($id);
    $album=(int)$photo['album'];
    $neighbours=galleryNeighbours($id);
    $canEdit=!$photo['album_archived'] && ($staff || ($me && (int)$photo['author']===(int)$me['id']));
    // Rebuild a local return link from known views. Never treat a query value as a URL.
    $from=param('from');
    [$back,$label]=match (true) {
        $from==='published'=>['?p=gallery',cxText('Latest photos')],
        $from==='mine' && (int)($me['id']??0)===(int)$photo['author'] && $me=>['?p=gallery&filter=mine',cxText('My photos')],
        $staff && $from===$photo['state'] && in_array($from,['pending','hidden','rejected'],true)
            =>['?p=gallery-review&filter='.$from,cxText('Gallery review')],
        default=>['?p=album&id='.$album,$photo['album_title']],
    };
    $return=$back.'&page='.$page.'#photo-'.$id;
    $caption=$photo['caption'];
    $alt=$caption!==''?$caption:cxText('Photo in {album}',['album'=>$photo['album_title']]);
    $bytes=(int)$photo['bytes'];
    $size=$bytes>=1048576?number_format($bytes/1048576,1).' MiB':number_format(ceil($bytes/1024)).' KiB';
    ?>
    <nav class="ga-back" aria-label="<?=cxHtml('Photo navigation')?>">
        <a data-ga-back href="<?=esc($return)?>"><?=gaGlyph('previous',17)?> <?=esc($label)?></a>
        <?php if ($back!=='?p=gallery'):?><a href="?p=gallery"><?=cxHtml('Gallery')?></a><?php endif;?>
    </nav>
    <figure class="ga-view card" id="viewer">
        <div class="ga-stage" data-ga-viewer>
            <img class="ga-photo" width="<?=(int)$photo['width']?>" height="<?=(int)$photo['height']?>" src="?p=gallery-file&amp;id=<?=$id?>&amp;size=photo" alt="<?=esc($alt)?>">
            <?php foreach ($neighbours as $direction=>$target):
                if (!$target) continue;
                $key=$direction==='previous'?'Left':'Right';
                $title=cxHtml($direction==='previous'?'Previous photo':'Next photo');
                ?>
                <a class="ga-arrow ga-<?=$direction?>" data-ga-nav="<?=$direction?>" aria-keyshortcuts="Arrow<?=$key?>" aria-label="<?=$title?>" title="<?=$title?> (<?=cxHtml($key==='Left'?'Left arrow':'Right arrow')?>)" rel="<?=$key==='Left'?'prev':'next'?>" href="?p=photo&amp;id=<?=(int)$target?>#viewer"><?=gaGlyph($direction,25)?></a>
            <?php endforeach;?>
            <button type="button" class="ga-expand" data-ga-expand hidden aria-label="<?=cxHtml('Full screen')?>" aria-pressed="false" title="<?=cxHtml('Full screen')?>"><?=gaGlyph('expand')?></button>
        </div>
        <figcaption class="pad ga-info">
            <div class="ga-section"><span><?=gaAudience($photo['album_access'])?></span>
                <?php if ($photo['state']!=='published' || $photo['album_archived'] || $canEdit):?><span class="badge"><?=gaState($photo)?></span><?php endif;?>
            </div>
            <h1><a href="?p=album&amp;id=<?=$album?>"><?=esc($photo['album_title'])?></a></h1>
            <?=gaByline($photo)?>
            <?php if ($caption!==''):?><p class="ga-caption"><?=esc($caption)?></p><?php endif;?>
            <p class="ga-meta"><?=(int)$photo['width']?> × <?=(int)$photo['height']?> px · <?=$photo['mime']==='image/jpeg'?'JPEG':'PNG'?> · <?=$size?></p>
            <?php if ($photo['album_archived']):?>
                <p>This album is archived. <a class="more" href="?p=album&amp;id=<?=$album?>#manage-album"><?=cxHtml('Manage album')?></a></p>
            <?php elseif ($canEdit):?>
                <?php gaReviewControls($photo);?>
                <details class="ga-edit"><summary><?=cxHtml('Edit caption')?></summary>
                    <?=form('gallery-caption',$id)?>
                    <input type="hidden" name="revision" value="<?=(int)$photo['revision']?>">
                    <label><?=cxHtml('Caption')?><textarea name="caption" rows="5" maxlength="1000"><?=esc($caption)?></textarea></label>
                    <?php if (!$staff && $photo['state']==='published'):?>
                        <p class="muted"><?=cxHtml('Changing the caption will unpublish this photo until an administrator approves it again.')?></p>
                    <?php endif;?>
                    <button class="primary"><?=cxHtml('Save caption')?></button>
                    </form>
                </details>
                <?php if (in_array($photo['state'],['published','pending'],true)):?>
                    <details class="ga-edit"><summary><?=cxHtml('Hide photo')?></summary>
                        <p><?=cxHtml('Only the owner and staff with album access will see it. An administrator can publish it again.')?></p>
                        <?=gaAction($photo,'gallery-hide','Hide photo')?>
                    </details>
                <?php endif;?>
            <?php endif;?>
        </figcaption>
    </figure>
    <?php
}

function galleryPage(string $route,int $id=0): void {
    global $me,$admin,$staff,$page,$offset;
    $filter=param('filter');
    if ($route==='gallery-review') {
        ensure($staff,'Staff only.',403);
        if ($filter==='') $filter=$admin?'pending':'hidden';
        $queues=$admin?['pending'=>cxText('Awaiting review')]:[];
        $queues+=['hidden'=>cxText('Hidden'),'rejected'=>cxText('Rejected')];
        if ($filter==='pending') ensure($admin,'Administrator access required.',403);
        ensure(isset($queues[$filter]),'Unknown review queue.',400);
    } elseif ($route==='gallery') {
        if ($filter==='') $filter='published';
        ensure(in_array($filter,['published','albums','mine','upload'],true),'Unknown gallery filter.',400);
        if ($filter==='mine' || $filter==='upload') ensure($me,'Sign in to continue.',403);
    }
    echo '<div class="ga-root">';
    if ($route==='photo') {
        gaPhotoViewer($id);
        echo '</div>';
        return;
    }
    $album=$route==='album'?galleryAlbum($id):null;
    $types=$me?galleryUploadTypes():[];
    $choices=$types && !$album?galleryUploadChoices():[];
    $showUpload=$types && ($album?galleryCanUpload($album):$choices);
    $title=$album['title']??($route==='gallery-review'?cxText('Gallery review'):cxText('Gallery'));
    $actions='';
    if ($admin) {
        $actions=$album?'<a class="btn soft" href="#manage-album">'.icon('tool',17).cxHtml('Album settings').'</a>'
            :'<a class="btn soft" href="?p=gallery&amp;filter=albums#new-album">'.icon('plus',17).cxHtml('New album').'</a>';
    }
    if ($showUpload && !($route==='gallery' && $filter==='upload')) {
        $actions.='<a class="btn primary" href="?p=gallery&amp;filter=upload'.($album?'&amp;id='.$id:'').'">'.gaGlyph('upload',17).cxHtml('Upload photo').'</a>';
    }
    titleBar($title,$actions);
    $tabs=['published'=>['?p=gallery',cxText('Latest')],'albums'=>['?p=gallery&filter=albums',cxText('Albums')]];
    if ($me) $tabs['mine']=['?p=gallery&filter=mine',cxText('My photos')];
    if ($staff) $tabs['review']=['?p=gallery-review',cxText('Review')];
    gaTabs($tabs,match ($route) {'gallery-review'=>'review','album'=>'albums',default=>$filter},cxText('Gallery'));
    if ($admin && !$types) {
        echo '<p class="notice">'.(galleryGdReady()?'Enable an image format in upload settings to accept photos.':'Enable PHP GD with JPEG and PNG support and the Fileinfo extension to accept photos.').'</p>';
    }
    if ($route==='gallery-review') {
        $links=[];
        foreach ($queues as $key=>$name) {
            $counts[$key]=galleryImageCount(0,$key);
            $links[$key]=['?p=gallery-review&filter='.$key,$name.' ('.number_format($counts[$key]).')'];
        }
        gaTabs($links,$filter,cxText('Review queues'));
        gaPhotoList(0,$filter,$queues[$filter],$counts[$filter]);
    } elseif ($album) {
        echo '<section class="ga-intro"><strong>'.gaAudience($album['access']).'</strong>';
        if ($album['archived']) echo '<span class="badge">'.cxHtml('Archived').'</span>';
        if ($album['description']!=='') echo '<p class="ga-caption">'.esc($album['description']).'</p>';
        echo '</section>';
        gaPhotoList($id,'published',cxText('Album photos'),(int)$album['count']);
        gaAlbumEditor($album);
    } elseif ($filter==='upload') {
        gaUploadForm($id,$choices,$types);
    } elseif ($filter==='albums') {
        $count=galleryAlbumCount();
        $pages=pageCount($count,12);
        if ($count) {
            echo '<div class="ga-section"><h2>'.cxHtml('Albums').'</h2><span class="muted">'.number_format($count).'</span></div>';
            if ($page>1) pagination($pages,'Top');
            gaAlbumCards(galleryAlbums(12,$offset));
            pagination($pages);
        } else gaEmpty('No albums yet');
        gaAlbumEditor();
    } elseif ($filter==='mine') {
        gaPhotoList(0,'mine',cxText('My photos'),galleryImageCount(0,'mine'));
    } else {
        if ($page===1 && ($albums=galleryAlbums(3))) {
            echo '<div class="ga-section"><h2>'.cxHtml('Albums').'</h2><a class="more" href="?p=gallery&amp;filter=albums">'.cxHtml('All albums').' '.icon('next',16).'</a></div>';
            gaAlbumCards($albums);
        }
        gaPhotoList(0,'published',cxText('Latest photos'),galleryImageCount());
    }
    echo '</div>';
}
