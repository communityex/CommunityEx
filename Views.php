<?php
declare(strict_types=1);
require_once __DIR__.'/GeneralSettings.php';
require_once __DIR__.'/ProfileIdentity.php';
require __DIR__.'/Pages.php';
require __DIR__.'/Catalog.php';
require_once __DIR__.'/GalleryViews.php';
require_once __DIR__.'/Administration.php';
require_once __DIR__.'/Blocks.php';
require_once __DIR__.'/PageLayouts.php';

function esc(mixed $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');
}
function icon(string $key,int $size=19): string {
    $paths=[
        'chat'=>'M21 11c0 5-4 9-9 9a10 10 0 0 1-4-.8L3 21l1.5-5C.5 10 5 3 12 3c5 0 9 3 9 8ZM8 10h8m-8 4h5',
        'activity'=>'M2 12h5l3-9 4 18 3-9h5',
        'members'=>'M15 20v-2a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v2M9 4a3.5 3.5 0 1 1 0 7 3.5 3.5 0 0 1 0-7Zm8 1a3.5 3.5 0 0 1 0 6m1 3a4 4 0 0 1 3 4v2',
        'search'=>'M10 3a7 7 0 1 1 0 14 7 7 0 0 1 0-14Zm5 12 6 6',
        'plus'=>'M5 12h14M12 5v14','down'=>'m6 9 6 6 6-6','next'=>'m9 6 6 6-6 6',
        'announce'=>'m3 10 14-6v16L3 14Zm2 6 2 5h3l-2-5m12-7 2-1m-2 6 2 1',
        'heart'=>'M12 21 4 13C-2 5 7 1 12 7c5-6 14-2 8 6Z',
        'link'=>'M10 13a5 5 0 0 0 7 .2l3-3a5 5 0 0 0-7-7l-1.7 1.7M14 11a5 5 0 0 0-7-.2l-3 3a5 5 0 0 0 7 7l1.7-1.7',
        'reply'=>'m10 5-7 6 7 6v-4c5 0 8 1 11 6 0-8-4-11-11-11Z',
        'eye'=>'M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Zm13 0a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z',
        'quote'=>'M4 7h6v6l-4 5H4l2-5H4Zm10 0h6v6l-4 5h-2l2-5h-2Z',
        'tick'=>'m4 12 5 5L20 6',
        'coffee'=>'M3 9h14v6c0 7-14 7-14 0V9Zm14 1h2c5 0 3 6-2 6M5 3v2m5-2v2m5-2v2',
        'help'=>'M12 2a10 10 0 1 1 0 20 10 10 0 0 1 0-20ZM9 9c0-4 6-4 6 0 0 2-3 2-3 4v.5m0 3v.2',
        'code'=>'m7 7-5 5 5 5M17 7l5 5-5 5M14 4l-4 16',
        'rocket'=>'M8 11c4-8 9-8 13-8 0 5-1 10-8 13zm0 0-6 1 4-5h5m2 9-1 6 5-4v-5m-11 3-3 5 5-3m7-10 1 1',
        'layers'=>'m12 3 10 5-10 5L2 8Zm-10 9 10 5 10-5M2 16l10 5 10-5',
        'globe'=>'M12 2a10 10 0 1 1 0 20 10 10 0 0 1 0-20Zm0 0c6 6 6 14 0 20-6-6-6-14 0-20ZM2 12h20',
        'book'=>'M12 6C9 4 6 4 2 4v14c4 0 7 0 10 2 3-2 6-2 10-2V4c-4 0-7 0-10 2v14',
        'tool'=>'M21 5a6 6 0 0 1-7 8L6 21a2 2 0 1 1-3-3l8-8a6 6 0 0 1 8-7l-4 4 2 2Z',
        'bell'=>'M4 17c4-4-1-12 8-13 9 1 4 9 8 13ZM10 20q2 3 4 0M12 2v2',
        'mail'=>'M3 5h18v14H3ZM3 6l9 7 9-7','save'=>'M6 3h12v18l-6-4-6 4Z',
        'lock'=>'M5 10h14v11H5Zm3 0V7a4 4 0 0 1 8 0v3m-4 5v2',
        'pin'=>'m14 3 7 7-6 1-4 6-4-4 6-4ZM7 17l-4 4',
        'calendar'=>'M3 5h18v16H3zM3 10h18M7 3v4m10-4v4M8 14h2m4 0h2M8 17h2',
        'moon'=>'M20 15A9 9 0 0 1 9 4a9 9 0 1 0 11 11Z',
        'trend'=>'M3 18l7-7 4 4 7-9m-6 0h6v6',
        'file'=>'M8 13l8-8c5-4 8 1 5 4L10 20C4 25-2 17 4 12l9-9m-6 12 9-9',
    ];
    return '<svg aria-hidden="true" width="'.$size.'" height="'.$size.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round"><path d="'.($paths[$key]??$paths['chat']).'"/></svg>';
}
function ago(int $stamp): string {
    $d=max(0,time()-$stamp);
    $s=match(true) {
        $d<60=>cxHtml('Just now'),$d<3600=>cxHtml('{n} min ago',['n'=>intdiv($d,60)]),
        $d<86400=>cxHtml('{n} hr ago',['n'=>intdiv($d,3600)]),
        $d<172800=>cxHtml('Yesterday'),default=>esc(siteDate('M j, Y',$stamp))
    };
    return '<time datetime="'.gmdate('c',$stamp).'" title="'.esc(siteDate('Y-m-d H:i e',$stamp)).'">'.$s.'</time>';
}
// Request-scoped public profile flags and avatar IDs. Never cache a viewer's
// access decision or reuse any batch in a CLI job, write or media response.
final class ProfileTiles {
    public static array $listed=[],$photos=[];
    private static array $presence=[];
    public static function status(int $id): string {
        return self::$presence[$id]??'';
    }
    public static function prepare(array $authors): void {
        global $admin,$me,$route;
        if (PHP_SAPI==='cli' || ($_SERVER['REQUEST_METHOD']??'')!=='GET') return;
        $ids=array_diff_key(array_fill_keys(array_filter(array_map('intval',$authors)),false),self::$listed);
        if (!$ids) return;
        // Only these pages can request status. Never hand packages names, IDs,
        // last-seen timestamps or private activity. Render one marker per batch.
        $marker='';
        if (in_array($route??'',['home','board','topic','members','search','activity','saved','following'],true)
            && (onlinePolicy()==='all' || ($me && onlinePolicy()==='members'))) {
            $marker=addonRender('avatar.status',['route'=>$route]);
        }
        $presence=$marker!==''?',CASE WHEN '.visibleActivityScope(time(),false).' THEN 1 ELSE 0 END is_recent':'';
        foreach (array_chunk(array_keys($ids),256) as $chunk) {
            $list=implode(',',$chunk);
            // Look up just these primary keys. Putting the flags in WHERE
            // can make SQLite scan the activity index for the whole site.
            foreach (rows("SELECT id,listed,blocked$presence FROM users WHERE id IN ($list)") as $u) {
                $ids[$u['id']]=(int)$u['listed']===1 && (int)$u['blocked']===0;
                if (!empty($u['is_recent'])) self::$presence[$u['id']]=$marker;
            }
            self::$photos+=profileAvatarFiles($chunk)+array_fill_keys($chunk,0);
        }
        self::$listed+=$ids;
        if (!$admin) importedPortraits(array_diff(array_keys($ids,false,true),[$me['id']??0]));
    }
}
function visibleProfile(int $id): bool {
    global $me,$admin;
    if ($id<=0) return false;
    if ($admin || $id===($me['id']??0)) return true;
    if (PHP_SAPI==='cli') return (bool)value('SELECT 1 FROM users WHERE id=? AND listed=1 AND blocked=0',[$id]);
    return ProfileTiles::$listed[$id]??=(bool)value('SELECT 1 FROM users WHERE id=? AND listed=1 AND blocked=0',[$id]);
}
function avatar(string $name,int $id=0): string {
    $image='';
    if ($id && (visibleProfile($id) || importedPortraitVisible($id))) {
        $photo=PHP_SAPI==='cli'?profileAvatarFile($id):(ProfileTiles::$photos[$id]??=profileAvatarFile($id));
        if ($photo) $image='<img loading="lazy" alt="" src="?p=preview&amp;id='.$photo.'">';
    }
    $initials=mb_substr(trim($name),0,1);
    if (str_contains($name,' ')) $initials.=mb_substr($name,mb_strrpos($name,' ')+1,1);
    $status=ProfileTiles::status($id);
    $letters=esc(mb_strtoupper($initials));
    if ($status!=='') $letters='<span aria-hidden="true">'.$letters.'</span>';
    return '<span '.($status===''?'aria-hidden="true" ':'').'class="avatar a'.(($id?:crc32($name))%8).'">'.$letters.$image.$status.'</span>';
}
// Link only by a known account ID. A matching label alone never identifies a member.
function profileName(int $id,string $name): string {
    $label=esc($name);
    if ($id<1 || trim($name)==='' || (!visibleProfile($id) && !importedPortraitVisible($id))) return $label;
    return '<a href="?p=member&amp;id='.$id.'">'.$label.'</a>';
}
function personLink(array $row): string {
    if (!isset($row['username'])) return esc($row['guest']??cxText('Guest'));
    return profileName((int)($row['author']??0),$row['username']);
}
function form(string $action,int $id=0,string $class='stack'): string {
    return '<form method="post" action="./" class="'.esc($class).'"'.(in_array($action,['create','reply','identity-avatar','submit-download','update-upload'],true)?' enctype="multipart/form-data"':'').'><input type="hidden" name="csrf" value="'.esc($_SESSION['csrf']).'"><input type="hidden" name="action" value="'.esc($action).'"><input type="hidden" name="id" value="'.$id.'">';
}
function actionBtn(string $action,int $id,string $label,string $icon='',string $style='soft'): string {
    return form($action,$id,'inline').'<button class="'.esc($style).'">'.($icon?icon($icon,16):'').cxHtml($label).'</button></form>';
}
function input(string $name,string $label,string $value='',string $type='text',int $max=180,bool $required=true): string {
    return '<label>'.cxHtml($label).'<input type="'.$type.'" name="'.$name.'" value="'.esc($value).'" maxlength="'.$max.'"'.($type==='password'?' autocomplete="'.($name==='current'?'current-password':'new-password').'"':'').($required?' required':'').'></label>';
}
function box(string $name,string $label,bool $on): string {
    return '<label class="check"><input type="checkbox" name="'.$name.'"'.($on?' checked':'').'>'.cxHtml($label).'</label>';
}
function options(array $choices,mixed $selected): string {
    $s='';
    foreach ($choices as $k=>$v) $s.='<option value="'.esc($k).'"'.((string)$k===(string)$selected?' selected':'').'>'.esc($v).'</option>';
    return $s;
}
// Get readable paths from the same server-side routing and guest visibility
// checks as links. The numeric form values still work without JavaScript.
function browseCategoryOptions(string $route,array $choices,int $selected): string {
    $out='';
    foreach ($choices as $id=>$name) {
        $url=class_exists(FriendlyUrls::class)
            ?FriendlyUrls::location('?p='.$route.($id?'&category='.(int)$id:''))
            :'';
        $path=str_starts_with($url,'/') && !str_contains($url,'?')?' data-cx-path="'.esc($url).'"':'';
        $out.='<option value="'.(int)$id.'"'.((int)$id===$selected?' selected':'').$path.'>'.esc($name).'</option>';
    }
    return $out;
}
// Count only rows this visitor is allowed to see, then clamp stale bookmarks.
function pageCount(int $total,int $size=PAGE): int {
    global $page,$offset;
    $pages=max(1,(int)ceil($total/$size));
    $page=min($page,$pages);
    $offset=($page-1)*$size;
    return $pages;
}
// List pages can change their density without changing post and message permalinks.
function listPageSize(): int {
    return match ($_GET['per_page']??'') {'10'=>10,'40'=>40,default=>PAGE};
}
function listSizeSelect(int $size): string {
    $label=cxText('Per page');
    $choices=[];
    foreach ([10,PAGE,40] as $n) $choices[$n]=$label.' · '.$n;
    return '<select name="per_page" aria-label="'.esc($label).'">'.options($choices,$size).'</select>';
}
function pagination(int $pages,string $where='Bottom'): void {
    global $page;
    if ($pages<=1) return;
    $params=[];
    foreach (['p','id','category','q','filter','from','area','forum','days','sort','started_by','topic_field','field_value'] as $key) {
        if (isset($_GET[$key]) && is_string($_GET[$key])) $params[$key]=$_GET[$key];
    }
    if (in_array($params['p']??'',['board','activity','search','downloads'],true) &&
        !(($params['p']==='downloads' && isset($params['id'])) || ($params['filter']??'')==='trash')) {
        if (isset($_GET['per_page'])) $params['per_page']=listPageSize();
        if (isset($_GET['period']) && in_array($params['p']??'',['board','downloads'],true))
            $params['period']=downloadPeriod($_GET['period']);
    }
    $link=static function(int $number,string $label,string $rel='') use($params,$page,$pages) {
        $href=esc(http_build_query(['page'=>$number]+$params));
        $attr=$rel?' rel="'.$rel.'"':' aria-label="'.cxHtml('Page').' '.$number.'"';
        if (!$rel && $pages>5 && $number>1 && $number<$pages && abs($number-$page)>1) $attr.=' data-wide';
        echo '<a class="btn soft" href="?'.$href.'"'.$attr.'>'.cxHtml($label).'</a>';
    };
    echo '<nav class="pager" aria-label="'.cxHtml($where.' pagination').'"><div class="steps">';
    if ($page>1) $link($page-1,'← Previous','prev');
    // Keep the two endpoints reachable even in an inbox with thousands of pages.
    $start=max(2,min($page-2,$pages-5));
    $end=min($pages-1,$start+4);
    $numbers=$pages<=8?range(1,$pages):[1,...range($start,$end),$pages];
    $previous=0;
    foreach ($numbers as $n) {
        // On narrow screens retain both ends, adjacent pages and the current page.
        if ($n>$previous+1) echo '<span data-wide aria-hidden="true">…</span>';
        if ($pages>5 && (($n===$page-1 && $page>3) || ($n===$pages && $page<$pages-2)))
            echo '<span data-compact aria-hidden="true">…</span>';
        if ($page===$n) echo '<span class="btn primary" aria-current="page">'.$n.'</span>';
        else $link($n,(string)$n);
        $previous=$n;
    }
    if ($page<$pages) $link($page+1,'Next →','next');
    echo '</div><form method="get" class="pagejump">';
    foreach ($params as $key=>$value) echo '<input type="hidden" name="'.$key.'" value="'.esc($value).'">';
    echo '<label>'.cxHtml('Page').' <input type="number" name="page" aria-label="'.cxHtml('Jump to page').'" inputmode="numeric" min="1" max="'.$pages.'" value="'.$page.'" required> '.cxHtml('of').' '.$pages.'</label><button class="btn soft">'.cxHtml('Go').'</button></form></nav>';
}
function titleBar(string $title,string $actions=''): void {
    echo '<div class="bar"><h1>'.esc($title).'</h1><div class="tools">'.$actions.'</div></div>';
}
function newTopic(int $id=0): string {
    global $me;
    $href=$me?'?p=new&amp;id='.$id:'?p=login&amp;next=new&amp;id='.$id;
    return '<a class="btn primary" href="'.$href.'">'.icon('plus').cxHtml('Start topic').'</a>';
}
// Category paths are built only from boards in this reader's permitted tree.
function sectionTrail(string $route,int $id,string $title,?array $thread=null): string {
    global $boards;
    $sep=icon('next',14);
    $current=static fn(string $text)=>'<span class="trail-file" aria-current="page">'.esc($text).'</span>';
    if ($route==='downloads') return downloadTrail($id);
    if (in_array($route,['board','topic','new','edit'],true)) {
        $path=$sep.'<a href="?p=home">'.cxHtml('Forums').'</a>';
        if ($route==='edit') {
            $post=post($id);
            $thread=topic((int)$post['topic']);
        } elseif ($route==='topic') $thread??=topic($id);
        $parent=(int)($thread['board']??$id);
        $chain=[];
        while ($parent && isset($boards[$parent]) && !isset($chain[$parent])) {
            $chain[$parent]=$boards[$parent]['name'];
            $parent=(int)$boards[$parent]['parent'];
        }
        foreach (array_reverse($chain,true) as $board=>$name) {
            $path.=$sep.($route==='board' && $board===$id?$current($name):
                '<a class="trail-category" href="?p=board&amp;id='.$board.'">'.esc($name).'</a>');
        }
        if ($route==='edit') $path.=$sep.'<a class="trail-category" href="?p=topic&amp;id='.(int)$thread['id'].'">'.esc($thread['title']).'</a>';
        return $path.($route==='board' && $chain?'':$sep.$current($title));
    }
    $section=match($route) {
        'member'=>['members','Members'],'album','photo'=>['gallery','Gallery'],
        'blog'=>['blogs','Blogs'],'club','club-topic'=>['clubs','Clubs'],
        'course','lesson','course-certificate'=>['courses','Courses'],
        'status'=>['statuses','Status updates'],'achievements'=>['leaderboard','Leaderboard'],
        'compose'=>['inbox','Private messages'],
        'product','cart','orders','memberships','subscriptions'=>['shop','Store'],'page'=>['pages','Pages'],'event-edit'=>['events','Events'],
        'events'=>$id?['events','Events']:null,
        'following-downloads','submit-download'=>['downloads','Downloads'],default=>null
    };
    $path=$section?$sep.'<a href="?p='.$section[0].'">'.cxHtml($section[1]).'</a>':'';
    if ($route==='club') $title=clubRecord($id)['name'];
    if ($route==='club-topic') {
        [$thread,$club]=clubDiscussion($id);
        $path.=$sep.'<a class="trail-category" href="?p=club&amp;id='.(int)$club['id'].'">'.esc($club['name']).'</a>';
        $title=$thread['title'];
    }
    if ($route==='blog') {
        $entry=blogEntry($id);
        $path.=$sep.'<a class="trail-category" href="?p=blogs&amp;category='.(int)$entry['category'].'">'.esc($entry['category_name']).'</a>';
        $title=$entry['title'];
    }
    if ($route==='course') $title=courseRecord($id)['title'];
    if ($route==='product') $title=shopProduct($id)['name'];
    if ($route==='lesson') {
        global $admin;
        $lesson=one('SELECT l.title,m.course,m.title module_title FROM course_lessons l
            JOIN course_modules m ON m.id=l.module JOIN courses c ON c.id=m.course
            WHERE l.id=? AND l.enabled=1 AND m.enabled=1 AND '.courseScope(),[$id]);
        if ($lesson && ($admin || courseEnrolled((int)$lesson['course']))) {
            $course=courseRecord((int)$lesson['course']);
            $path.=$sep.'<a class="trail-category" href="?p=course&amp;id='.(int)$course['id'].'">'.esc($course['title']).'</a>'.
                $sep.'<span class="trail-category">'.esc($lesson['module_title']).'</span>';
            $title=$lesson['title'];
        }
    }
    if ($route==='photo' && function_exists('galleryImage')) {
        $photo=galleryImage($id);
        if (isset($photo['album_title'])) $path.=$sep.'<a class="trail-category" href="?p=album&amp;id='.(int)$photo['album'].'">'.esc($photo['album_title']).'</a>';
    }
    if ($route==='events' && $id && function_exists('eventRecord')) $title=eventRecord($id)['title'];
    return $path.$sep.$current($title);
}

// Resolve this after rendering, when we know which forms were actually allowed.
// Keep the script in the head, ahead of URL rewriting and CSP nonce handling.
function composerAssets(string $html): string {
    // The account menu loads the page composer on demand, after admin
    // authentication. Guests and ordinary readers do not need its script.
    if (!str_contains($html,'<a data-page-edit data-page-type="page-')) {
        if (!str_contains($html,'data-composer')) return $html;
        if (!str_contains($html,'<div class="composer" data-composer') &&
            !preg_match('~<[a-zA-Z][^<>]*\sdata-composer(?=[\s=>])~',$html)) return $html;
    }
    $head=strpos($html,'</head>');
    return $head===false?$html:substr_replace($html,'<script src="editor.js?v=16" defer></script>',$head,0);
}

function top(string $title,string $route,int $id,?array $homepage=null,?array $thread=null,string $editType=''): string {
    global $site,$me,$staff,$admin,$scope,$page;
    $open=!Assurance::restricted() && !maintenanceActive() && setting('registration')==='open';
    $midnight=themeValue('layout')==='midnight';
    $logo=artUrl('logo');
    $art=artUrl('banner');
    $mast=$art && in_array(themeValue('import_header'),['mast','cover'],true);
    ?><!doctype html>
<html lang="<?=cxLocale()?>"<?=cxScriptLabels()?><?=$midnight && !artUrl('banner')?' data-night':''?> data-layout="<?=$midnight?'midnight':'classic'?>" data-theme="<?=$midnight?'dark':'light'?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?=esc($title)?> · <?=esc($site)?></title>
<?php $social=seoHead($route,$id,$page,$homepage,$title);?>
<link rel="icon" href="mark.svg"><link rel="stylesheet" href="theme.css?v=37"><link rel="stylesheet" href="editor.css?v=11"><link rel="stylesheet" href="panels.css?v=2"><?php themeHead($route);
if (in_array($route,['chat','chat-admin'],true)) echo '<link rel="stylesheet" href="chat.css?v=3"><script src="chat.js?v=1" defer></script>';
if ($route==='chat' && chatVoiceNotes()) echo '<script src="voice-notes.js?v=1" defer></script>';
if ($route==='chat' && chatCalls()) echo '<script src="turn-relay.js?v=1" defer></script><script src="voice-calls.js?v=1" defer></script>';
echo '<link rel="stylesheet" href="addons.css?v=2">';
if (in_array($route,['gallery','album','photo','gallery-review','post-images'],true)) echo '<link rel="stylesheet" href="gallery.css?v=2"><script src="gallery.js?v=1" defer></script>';
if ($admin && $route==='imports') echo '<script src="import.js?v=5" defer></script>';
if ($editType!=='' || ($admin && adminSection($route))) echo '<link rel="stylesheet" href="admin.css?v=14">';
if (class_exists(ScheduledTasks::class,false)) ScheduledTasks::hint($route);
?><script src="app.js?v=27" defer></script></head>
<body data-cx-page="<?=esc($route)?>"><a class="skip" href="#main"><?=cxHtml('Skip to content')?></a>
<?php themePreviewNotice(); supportBar();?>
<header><?php if($mast):?>
<a href="./" class="source-mast <?=esc(themeValue('import_header'))?>-art">
    <img src="<?=$art?>" alt="" class="source-back" fetchpriority="high">
    <span class="wrap"><?php if ($logo):?><img class="source-mark" alt="<?=esc($site)?>" src="<?=$logo?>"><?php else:?><?=esc($site)?><?php endif;?></span>
</a>
<?php endif;?><div class="wrap row mast" data-menu-label="<?=cxHtml('Menu')?>">
<?php if(!$mast):?>
<a href="./" class="brand"><?php if($logo):?><img class="wordmark" src="<?=$logo?>" alt="<?=esc($site)?>"><?php if (themeValue('strapline')):?><small><?=esc(themeValue('strapline'))?></small><?php endif;?>
<?php else:?><img src="mark.svg" width="35" height="35" alt=""><?php if ($site==='CommunityEx'): ?>Community<span>Ex</span><?php else: ?><?=esc($site)?><?php endif;endif;?></a>
<?php endif;?>
<?php siteNavigation($route,$homepage);?>
<?php ob_start();?><form method="get" class="search"><?=icon('search',18)?><input name="p" type="hidden" value="search"><input id="forum-search" aria-label="<?=cxHtml('Search forums')?>" type="search" name="q" maxlength="150" placeholder="<?=cxHtml('Search forums')?>" data-short="<?=cxHtml('Search')?>" value="<?=esc(param('q'))?>" required><kbd>/</kbd></form><?php $search=ob_get_clean(); if (!$midnight) echo $search;?>
<div class="userbar row">
<?php if (UiLanguage::selectable()):?><a class="language-jump" href="#language-picker" aria-label="<?=cxHtml('Language')?>" title="<?=cxHtml('Language')?>"><?=icon('globe',17)?> <?=strtoupper(cxLocale())?></a><?php endif;?>
<button class="plain theme" aria-label="<?=cxHtml('Toggle color theme')?>"><?=icon('moon',19)?></button>
<?php if ($me):
$alerts=NotificationControl::inApp();
$filterAlerts=NotificationControl::alertFilter($alerts);
$dmCount=$alerts['messages']?'(SELECT COUNT(*) FROM participants WHERE user=? AND seen=0)':'0';
['unread'=>$unread,'dm'=>$dm]=one("SELECT
    (SELECT count(*) FROM alerts a JOIN posts p ON p.id=a.post JOIN topics t ON t.id=p.topic
        WHERE t.board IN ($scope) AND a.user=? AND a.seen=0 AND p.hidden=0 AND t.hidden=0$filterAlerts) unread,
    $dmCount dm",$alerts['messages']?[$me['id'],$me['id']]:[$me['id']]);
$chatPolicy=chatSettings();?>
<?php if ($hasChat=$chatPolicy['enabled']): $freshChat=chatUnreadCount($chatPolicy); ?>
<a aria-label="<?=cxHtml('Chat')?> (<?=$freshChat?>)" title="<?=cxHtml('Chat')?>" class="glyph <?=$freshChat?'dot':''?>" href="?p=chat"><?=icon('chat')?></a>
<?php endif;?>
<a aria-label="<?=$alerts['messages']?cxHtml('Inbox ({count} unread)',['count'=>$dm]):cxHtml('Inbox')?>" class="glyph <?=$dm?'dot':''?>" href="?p=inbox"><?=icon('mail')?></a>
<a aria-label="<?=cxHtml('Notifications ({count} unread)',['count'=>$unread])?>" class="glyph <?=$unread?'dot':''?>" href="?p=alerts"><?=icon('bell')?></a>
<?php if ($admin) echo adminNoticeBadge();?>
<details class="menu"><summary aria-label="<?=cxHtml('Account menu')?>"><?=avatar($me['name'],$me['id'])?><?php if ($midnight) echo '<span class="viewer-name">'.profileName((int)$me['id'],$me['name']).'</span>';?><?=icon('down',14)?></summary>
<div class="panel card"><a href="?p=member&amp;id=<?=$me['id']?>"><strong><?=esc($me['name'])?></strong> · <?=cxHtml('Profile')?></a>
<?php if ($hasChat):?><a href="?p=chat"><?=cxHtml('Chat')?><?=$freshChat?' ('.$freshChat.')':''?></a><?php endif;?>
<a href="?p=warnings"><?=cxHtml('My notices')?><?php if ($n=moderationNoticeCount()) echo ' ('.$n.')';?></a>
<a href="?p=saved"><?=cxHtml('Saved topics')?></a><a href="?p=following"><?=cxHtml('Following')?></a><a href="?p=settings"><?=cxHtml('Account settings')?></a>
<?php if($staff):?><a href="?p=reports"><?=cxHtml('Reports')?></a><a href="?p=post-images"><?=cxHtml('Post images')?></a><?php endif;if(AdminSession::eligible()):?><a href="?p=admin"><?=cxHtml('Administration')?></a><?php if ($editType!=='') pageEditLink($editType);endif;?>
<?=actionBtn('logout',0,'Sign out','','plain')?></div></details>
<?php else:?><a class="signin" href="?p=login"><?=cxHtml('Sign in')?></a><?php if ($open):?><a class="btn primary join" href="?p=register"><?=cxHtml('Join now')?></a><?php endif;endif;?>
</div></div></header>
<?php if ($midnight):?><div class="trail" role="navigation" aria-label="Breadcrumb"><div class="wrap row"><a href="./"><?=icon('layers',16)?> <?=cxHtml('Home')?></a><?php if ($route!==($homepage?'homepage':'home')) echo sectionTrail($route,$id,$title,$thread);echo $search;?></div></div><?php endif;?>
<main class="wrap" id="main">
<?php if ($admin && maintenanceActive()):?><p class="notice">Maintenance mode is on. <a href="?p=general">Reopen the forum</a></p><?php endif;?>
<?php if (!maintenanceActive() && ($announcement=setting('announcement'))!==''):?><p class="notice"><?=esc($announcement)?></p><?php endif;?>
<?php if (!empty($_SESSION['notice'])) { echo '<p class="notice">'.cxHtml($_SESSION['notice']).'</p>'; unset($_SESSION['notice']); }
    if (AdminSession::eligible() && !maintenanceActive() && !in_array($route,['admin','updates'],true))
        UpgradeAdmin::forumNotice();
    if (!$midnight && $route!==($homepage?'homepage':'home')) {
        echo '<div class="crumb" role="navigation" aria-label="Breadcrumb"><a href="./">'.cxHtml('Home').'</a>'.sectionTrail($route,$id,$title,$thread).'</div>';
    }
    return $social;
}
function render(string $route,int $id): void {
    global $boards,$me,$staff,$admin,$scope;
    // The explicit ?p=home route and its /forums/ alias always serve forums.
    // Resolve the root in place, preserving login and maintenance gates.
    $root=$route==='home' && !isset($_GET['p']);
    $homepage=publicHomepage($root);
    if ($root && $homepage) $route='homepage';
    elseif ($route==='homepage') throw new Problem('Page not found.',404);
    $title=match($route) {
        'chat'=>'Chat','chat-admin'=>'Chat settings','addons'=>'Add-ons','addon'=>addonPageTitle(),
        'blocks'=>'Sidebar blocks','layouts'=>'Page layouts','languages'=>'Languages',
        'site-controls'=>'IP blocks & embeds','site-cache'=>'Caching','crawlers'=>'AI crawler preferences','updates'=>'Software updates','posting-controls'=>'Posting controls',
        'rss-import'=>'Import RSS','following-downloads'=>'Following downloads',
        'group-limits'=>'Group limits','permission-analyzer'=>'Permission analyzer','promotions'=>'Group promotions','group-access'=>'Group access',
        'post-images'=>'Post images','submit-download'=>'Submit a download',
        'page'=>($sitePage=pageRecord(param('slug')))['title'],'pages'=>'Pages','page-editor'=>'Edit page','menus'=>'Navigation menus',
        'homepage'=>$homepage['title'],'home'=>'Forums','board'=>board($id)['name'],'topic'=>($thread=topic($id))['title'],'new'=>'New topic',
        'warnings'=>'My notices','moderation'=>'Moderation cases','approvals'=>'Publishing approvals',
        'statuses'=>'Status updates','status'=>'Status','status-review'=>'Review updates',
        'security-review'=>'Security review','polls'=>'Polls','privacy'=>'Privacy & choices','privacy-admin'=>'Privacy management',
        'feedback-review'=>'Review comments','leaderboard'=>'Leaderboard','achievements'=>'Achievements','achievement-admin'=>'Manage achievements',
        'shop'=>'Store','product'=>'Product','cart'=>'Cart','orders'=>'My orders','memberships'=>'Memberships',
        'donate'=>'Donate','commerce-donations'=>'Donation settings','commerce-history'=>'Imported history','commerce-plans'=>'Manage plans','commerce-subscriptions'=>'Customer subscriptions',
        'subscriptions'=>'Subscriptions','commerce-admin'=>'Commerce settings','commerce-products'=>'Products','commerce-orders'=>'Manage orders',
        'clubs'=>'Clubs','club'=>'Club','club-topic'=>'Club topic','club-edit'=>'Club settings','club-members'=>'Club members',
        'courses'=>'Courses','course'=>'Course','lesson'=>'Lesson','course-certificate'=>'Certificate','course-admin'=>'Manage courses',
        'blogs'=>'Blogs','blog'=>'Blog entry','blog-editor'=>'Write entry','blog-review'=>'Blog review','blog-settings'=>'Blog settings',
        'gallery'=>'Gallery','album'=>galleryAlbum($id)['title'],'photo'=>'Image','gallery-review'=>'Gallery review',
        'admin-forums'=>'Manage forums','admin-audit'=>'Activity log','admin-members'=>'Manage members','admin-downloads'=>'Manage downloads',
        'imports'=>'Import forums','tasks'=>'Scheduled tasks','setup-guides'=>'Setup guides','general'=>'General settings','email'=>'Email settings',
        'activity'=>'Latest activity','search'=>'Search results','saved'=>'Saved topics','following'=>'Following',
        'members'=>'Members','member'=>'Member profile','admin'=>'Administration','reports'=>'Reports','edit'=>'Edit post',
        'login'=>'Sign in','register'=>'Create an account','settings'=>'Account settings','alerts'=>'Notifications',
        'inbox'=>'Private messages','compose'=>'New message','downloads'=>'Downloads','migration'=>'Migration review','events'=>'Events','event-edit'=>'Edit event','guard'=>'Registration & spam','activate','activate-confirm'=>'Activate account','confirm'=>'Confirm email','second'=>'Two-step sign-in','storage'=>'File storage','appearance'=>'Appearance',default=>throw new Problem('Page not found.',404)
    };
    if (!in_array($route,['board','topic','page','album','homepage','addon'],true)) $title=cxText($title);
    if (Assurance::restricted() && !$me) {
        echo '<!doctype html><html lang="'.cxLocale().'"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.
            esc($title).'</title><meta name="robots" content="noindex, nofollow"><link rel="stylesheet" href="theme.css"><main class="wrap narrow">';
        if ($route==='privacy') privacyCenter();
        elseif ($route==='second') verificationPage('second');
        else authPage('login');
        UiLanguage::picker();
        echo privacyFooter().'</main></html>';
        return;
    }
    $layoutType=pageLayoutType($route,$id,$sitePage??$homepage);
    $editType=AdminSession::eligible() && !maintenanceActive()?$layoutType:'';
    $social=top($title,$route,$id,$homepage,$thread??null,$editType);
    $panel=$admin && adminSection($route);
    if ($panel) adminNav($route);
    $layout=pageLayoutRender($layoutType,$editType!=='');
    $hidden=$layout['hidden']??[];
    if ($editType!=='') echo '<template data-page-start></template>';
    pageLayoutStart($layout,$route);
    if ($editType!=='') echo '<template data-core-start></template>';
    switch ($route) {
        case 'languages': UiLanguage::settings();break;
        case 'chat': chatPage($id);break;
        case 'chat-admin': chatAdminPage();break;
        case 'addons': addonAdminPage();break;
        case 'addon': addonPage();break;
        case 'blocks': blockAdminPage($id);break;
        case 'layouts': require_once __DIR__.'/PageLayoutAdmin.php';pageLayoutAdmin();break;
        case 'site-controls': siteControlsPage();break;
        case 'updates': UpgradeAdmin::page();break;
        case 'site-cache': siteCachePage();break;
        case 'crawlers': require_once __DIR__.'/CrawlerPolicy.php';CrawlerPolicy::page();break;
        case 'posting-controls': postingControlsPage();break;
        case 'post-images': postImagesPage();break;
        case 'approvals': ApprovalPolicy::render();break;
        case 'warnings': case 'moderation': moderationPage($route,$id);break;
        case 'status': case 'statuses': case 'status-review': statusPage($route,$id);break;
        case 'privacy': privacyCenter();break;
        case 'privacy-admin': privacyAdminPage($id);break;
        case 'security-review': assurancePage();break;
        case 'polls': pollsPage();break;
        case 'shop': case 'product': case 'cart': case 'orders': case 'memberships':
        case 'donate': case 'commerce-donations': case 'commerce-plans': case 'commerce-subscriptions': case 'subscriptions': case 'commerce-history':
        case 'commerce-admin': case 'commerce-products': case 'commerce-orders': commercePage($route,$id);break;
        case 'achievements': case 'achievement-admin': case 'leaderboard': achievementPage($route,$id);break;
        case 'feedback-review': feedbackReviewPage();break;
        case 'clubs': case 'club': case 'club-topic': case 'club-edit': case 'club-members': clubPage($route,$id);break;
        case 'courses': case 'course': case 'lesson': case 'course-certificate': case 'course-admin': coursePage($route,$id);break;
        case 'blogs': case 'blog': case 'blog-editor': case 'blog-review': case 'blog-settings': blogPage($route,$id);break;
        case 'gallery': case 'album': case 'photo': case 'gallery-review': galleryPage($route,$id);break;
        case 'admin-forums': adminForums($id);break;
        case 'admin-audit': adminLog();break;
        case 'admin-members': memberAdminPage($id);break;
        case 'admin-downloads': downloadAdminPage($id);break;
        case 'page': renderSitePage($sitePage);break;
        case 'pages': pagesDirectory($homepage);break;
        case 'page-editor': pageEditor($id);break;
        case 'menus': menuEditor($id);break;
        case 'homepage': renderSitePage($homepage);break;
        case 'home': homePage($layout);break;
        case 'board': forumBoardPage($id,$title,$layout);break;
        case 'activity': case 'search': case 'saved': case 'following': topicsPage($route,$id,$title);break;
        case 'topic': discussion($thread,showSimilar:!in_array('similar',$hidden,true));break;
        case 'new': case 'edit': editorPage($route,$id);break;
        case 'login': case 'register': authPage($route);break;
        case 'members': case 'member': case 'settings': peoplePage($route,$id,!in_array('online',$hidden,true));break;
        case 'inbox': case 'compose': messagesPage($route,$id);break;
        case 'reports': case 'alerts': reviewPage($route);break;
        case 'admin': adminPage($id);break;
        case 'submit-download': MemberPackages::page();break;
        case 'downloads': catalogPage($id,!in_array('discovery',$hidden,true));break;
        case 'migration': migrationPage();break;
        case 'imports': adminImportsPage();break;
        case 'rss-import': rssImportPage();break;
        case 'group-limits': groupLimitsPage();break;
        case 'permission-analyzer':
            ensure($admin,'Administrator access required.',403);
            require_once __DIR__.'/PermissionAnalyzer.php';
            permissionAnalyzerPage($id);break;
        case 'promotions':
            ensure($admin,'Administrator access required.',403);
            require_once __DIR__.'/Promotions.php';
            promotionsPage();break;
        case 'group-access': groupAccessPage();break;
        case 'following-downloads': downloadFollowsPage();break;
        case 'setup-guides': require_once __DIR__.'/AdminSetup.php';adminSetupPage();break;
        case 'general': generalSettingsPage();break;
        case 'email': emailSettingsPage();break;
        case 'events': eventsPage($id);break;
        case 'event-edit': editEventPage($id);break;
        case 'tasks': require_once __DIR__.'/ScheduledTasks.php';ScheduledTasks::page();break;
        case 'guard': guardPage();break;
        case 'activate': case 'activate-confirm': activationPage($route);break;
        case 'second': case 'confirm': verificationPage($route);break;
        case 'storage': storagePage();break;
        case 'appearance': appearancePage($id);break;
    }
    if ($editType!=='') echo '<template data-core-end></template>';
    pageLayoutEnd($layout,$route);
    if ($editType!=='') echo '<template data-page-end></template>';
    if ($panel) echo '</div></div>';
    echo $social;
    if (in_array($route,['home','homepage','page','topic','board','blogs','blog','events','gallery','downloads','members','member','activity'],true))
        echo addonRender('site.footer');
    echo '</main><footer class="wrap row"><span>'.cxHtml('Powered by').' <b>CommunityEx</b> '.VERSION.'</span>';UiLanguage::picker();themePicker();echo privacyFooter();echo '<a href="#main">'.cxHtml('Back to top ↑').'</a></footer>';
    if ($editType!=='') pageEditDialog();
    echo '</body></html>';
}
