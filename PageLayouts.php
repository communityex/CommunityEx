<?php
declare(strict_types=1);
require_once __DIR__.'/Blocks.php';

// Type names are stable setting keys. A route must opt in explicitly. Never
// derive a setting key from a free-form query, a page title or a slug.
const PAGE_LAYOUT_TYPES=[
    'home'=>['Forum directory','?p=home','The list of forums, including when it is the homepage.'],
    'board'=>['Forum','', 'The list of discussions inside each forum.'],
    'topic'=>['Topic','','Individual discussions and replies.'],
    'activity'=>['Latest activity','?p=activity','The activity feed and its filters.'],
    'search'=>['Search results','?p=search','Search across the community.'],
    'members'=>['Member directory','?p=members','Member listings and the staff directory.'],
    'member'=>['Member profile','','Individual profiles and recent activity.'],
    'leaderboard'=>['Leaderboard','?p=leaderboard','Community rankings.'],
    'downloads'=>['All downloads','?p=downloads','The downloads directory and search results.'],
    'download-category'=>['Download category','','Listings within a category.'],
    'download'=>['Download details','','A single file, its description, ratings and comments.'],
    'events'=>['Calendar','?p=events','The calendar and event list.'],
    'event'=>['Event details','','An individual event and its details.'],
    'gallery'=>['Gallery','?p=gallery','The gallery directory.'],
    'album'=>['Album','','The images inside a gallery album.'],
    'photo'=>['Photo','','A full photo page and its comments.'],
    'blogs'=>['Blogs','?p=blogs','Blog listings, including author and category pages.'],
    'blog'=>['Blog entry','','Individual entries and comments.'],
    'clubs'=>['Clubs','?p=clubs','The club directory.'],
    'club'=>['Club','','An individual club and its discussions.'],
    'club-topic'=>['Club topic','','Discussions inside clubs.'],
    'courses'=>['Courses','?p=courses','The course directory.'],
    'course'=>['Course','','The course overview and lessons.'],
    'lesson'=>['Lesson','','Individual course lessons.'],
    'shop'=>['Store','?p=shop','The product catalogue.'],
    'product'=>['Product','','Individual store items.'],
    'donate'=>['Donate','?p=donate','The donation page.'],
    'pages'=>['Page directory','?p=pages','The list of published pages.'],
];
const PAGE_LAYOUT_SECTIONS=[
    'home'=>['intro'=>'Forum introduction','online'=>'Online panel above the forums','sidebar'=>'Standard sidebar blocks','bottom'=>'Standard bottom blocks'],
    'board'=>['sidebar'=>'Standard forum sidebar blocks'],
    'topic'=>['similar'=>'Similar topics'],
    'members'=>['online'=>'Online activity panel'],
    'downloads'=>['discovery'=>'Featured, recent and ranked downloads above the file list'],
];
const PAGE_LAYOUT_SLOTS=['top'=>'Above content','side'=>'Sidebar','bottom'=>'Below content'];
const PAGE_LAYOUT_KINDS=['text'=>'Formatted text','html'=>'Safe HTML','activity'=>'Latest activity',
    'events'=>'Upcoming events','downloads'=>'Top downloads','stats'=>'Member statistics','donations'=>'Donation goal'];
const PAGE_LAYOUT_LIMIT=20;

function pageLayoutTypes(string $type=''): array {
    $types=PAGE_LAYOUT_TYPES;
    // Only the editor needs this lookup. Public rendering uses the page
    // record already authorized by pageRecord() or publicHomepage().
    if (preg_match('/^page-([1-9][0-9]{0,18})$/D',$type,$m) && (string)(int)$m[1]===$m[1]) {
        $row=one('SELECT title,slug FROM site_pages WHERE id=?',[(int)$m[1]]);
        if ($row) $types[$type]=[$row['title'],'?p=page&slug='.rawurlencode($row['slug']),'This custom page only, including when used as the homepage.'];
    }
    return $types;
}

function pageLayoutType(string $route,int $id,?array $row=null): string {
    return match ($route) {
        'page','homepage'=>$row?'page-'.(int)$row['id']:'',
        'downloads'=>$id?'download':((int)param('category')>0?'download-category':'downloads'),
        'events'=>$id?'event':'events',
        // These keys describe subviews, never direct route names.
        'event','download','download-category'=>'',
        default=>isset(PAGE_LAYOUT_TYPES[$route])?$route:'',
    };
}

function pageEditLink(string $type): void {
    $custom=str_starts_with($type,'page-');
    $label=$custom?'Custom page':PAGE_LAYOUT_TYPES[$type][0];
    echo '<a data-page-edit data-page-type="'.esc($type).'" data-page-label="'.cxHtml($label).
        '" aria-haspopup="dialog" href="?p=layouts&amp;type='.rawurlencode($type).($custom?'&amp;content=1':'').'">'.
        cxHtml('Edit page').'</a>';
}

function pageEditDialog(): void {
    ?>
    <dialog class="page-drawer" data-page-drawer aria-labelledby="page-drawer-heading">
        <div class="page-drawer-head">
            <div class="grow"><small><?=cxHtml('Edit page')?></small><h2 id="page-drawer-heading"></h2></div>
            <button type="button" class="soft" data-page-toggle aria-controls="page-drawer-body" aria-expanded="false" hidden>
                <?=icon('down',16)?><span><?=cxHtml('Page settings')?></span>
            </button>
            <button type="button" class="primary" data-page-add hidden><?=icon('plus',16)?><?=cxHtml('Add block')?></button>
            <button type="button" class="primary" data-save-article hidden><?=icon('tick',16)?><?=cxHtml('Save page')?></button>
            <button type="button" class="soft" data-page-close><?=cxHtml('Done')?></button>
        </div>
        <nav class="page-drawer-tabs" aria-label="<?=cxHtml('Edit page')?>" hidden>
            <button type="button" data-page-content><?=cxHtml('Content')?></button>
            <button type="button" data-page-layout><?=cxHtml('Layout and blocks')?></button>
        </nav>
        <p role="status" data-page-status></p>
        <div id="page-drawer-body" class="page-drawer-scroll" tabindex="-1"></div>
        <div class="page-palette" hidden>
            <section class="palette-tools" aria-labelledby="palette-title">
                <div class="row"><h2 class="grow" id="palette-title"><?=cxHtml('Add block')?></h2>
                    <button type="button" class="soft" data-palette-back><?=cxHtml('Back to layout')?></button>
                </div>
                <p><?=cxHtml('Drag a block onto the page or select a type, then choose a position.')?></p>
                <div class="palette-kinds"></div>
                <span role="status" class="palette-status"></span>
            </section>
            <div class="page-move-info"><strong></strong><button type="button" class="soft" data-move-cancel><?=cxHtml('Cancel')?></button></div>
            <div class="palette-page" role="group" aria-label="<?=cxHtml('Choose a position')?>">
                <?php foreach (PAGE_LAYOUT_SLOTS as $key=>$name):?>
                    <button type="button" data-page-drop="<?=$key?>"><span><?=icon('plus',18)?><?=cxHtml($name)?></span></button>
                <?php endforeach;?>
            </div>
            <div class="palette-ghost" aria-hidden="true" hidden></div>
        </div>
    </dialog>
    <?php
}

function pageLayoutDefault(): array {
    return ['revision'=>'1','heading'=>'','intro'=>'','side'=>'right','hidden'=>[],'items'=>[]];
}

function pageLayoutSectionsValid(string $type,mixed $list): bool {
    $available=PAGE_LAYOUT_SECTIONS[$type]??[];
    if (!is_array($list) || !array_is_list($list) || count($list)>count($available)) return false;
    foreach ($list as $key) {
        if (!is_string($key) || !isset($available[$key])) return false;
        unset($available[$key]);
    }
    return true;
}

// Validate saved data on reads too. A damaged audience or unsupported format
// must never silently become an unrestricted block.
function pageLayoutRead(string $type): ?array {
    $raw=setting('page_layout_'.$type);
    if ($raw==='') return pageLayoutDefault();
    $layout=json_decode($raw,true,8);
    if (!is_array($layout) || !is_string($layout['revision']??null) ||
        !preg_match('/^(?:1|[0-9a-f]{16})$/D',$layout['revision']) ||
        !is_string($layout['heading']??null) || mb_strlen($layout['heading'])>120 ||
        !is_string($layout['intro']??null) || mb_strlen($layout['intro'])>2000 ||
        !in_array($layout['side']??null,['left','right'],true) ||
        !pageLayoutSectionsValid($type,$layout['hidden']??null) ||
        !is_array($layout['items']??null) || !array_is_list($layout['items']) ||
        count($layout['items'])>PAGE_LAYOUT_LIMIT) return null;
    $seen=[];$presets=[];
    foreach ($layout['items'] as $item) {
        if (!is_array($item) || !is_int($item['id']??null) || $item['id']<1 || $item['id']>2147483647 ||
            isset($seen[$item['id']]) || !is_bool($item['enabled']??null) ||
            !is_string($item['kind']??null) || !isset(PAGE_LAYOUT_KINDS[$item['kind']]) ||
            !is_string($item['placement']??null) || !isset(PAGE_LAYOUT_SLOTS[$item['placement']]) ||
            !is_string($item['audience']??null) || (!isset(BLOCK_AUDIENCES[$item['audience']]) &&
                !preg_match('/^group-[1-9][0-9]{0,15}$/D',$item['audience'])) ||
            !is_string($item['title']??null) || trim($item['title'])==='' || mb_strlen($item['title'])>100 ||
            !is_string($item['body']??null) || mb_strlen($item['body'])>4000 ||
            str_contains($item['body'],"\0") || !blockDatesValid($item)) return null;
        $seen[$item['id']]=true;
        $kind=$item['kind'];
        if (isset(BLOCK_PRESETS[$kind])) {
            if (isset($presets[$kind]) || $item['body']!=='') return null;
            $presets[$kind]=true;
        } elseif ($kind==='donations') {
            if (!is_int($item['goal']??null) || $item['goal']<1 || $item['body']!=='') return null;
        } elseif (trim($item['body'])==='' || ($kind==='html' && BlockHtml::render($item['body'])===null)) return null;
    }
    return $layout;
}

function pageLayoutRevision(string $type): string {
    // The reset form for unreadable settings is also protected against races.
    return pageLayoutRead($type)['revision']??substr(hash('sha256',setting('page_layout_'.$type)),0,16);
}

function pageLayoutInput(array $items,int $id,bool $draft=false): array {
    $kind=field('kind',12);
    $placement=field('placement',10);
    $audience=field('audience',24);
    ensure(isset(PAGE_LAYOUT_KINDS[$kind]),'Choose a block type.');
    ensure(isset(PAGE_LAYOUT_SLOTS[$placement]),'Choose a block position.');
    ensure(isset(blockAudienceOptions()[$audience]),'Choose an available audience.');
    $preset=isset(BLOCK_PRESETS[$kind]);
    if ($preset) foreach ($items as $other)
        ensure($other['id']===$id || $kind!==$other['kind'],'Edit the existing panel of this type.');
    $usesText=in_array($kind,['text','html'],true);
    $body=$usesText?field('body',4000,!$draft):'';
    if ($draft && $usesText && $body==='') $body=cxText('Block content');
    if ($kind==='html') ensure(BlockHtml::render($body)!==null,'Check the Safe HTML tags and links in this block.');
    $item=['id'=>$id,'kind'=>$kind,'title'=>field('title',100,!$draft),'body'=>$body,'placement'=>$placement,
        'audience'=>$audience,'enabled'=>field('enabled',8,false)==='on',
        'start'=>field('start',10,false),'end'=>field('end',10,false)];
    if ($kind==='donations') {
        $goal=field('goal',16);
        ensure(preg_match('/^[1-9][0-9]*$/D',$goal) && donationGoal((int)$goal,true),'Choose an existing donation goal.');
        $item['goal']=(int)$goal;
    }
    ensure(blockDatesValid($item),'Use valid dates with the end on or after the start.');
    return $item;
}

function pageLayoutAction(string $action,int $id): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $type=field('type',24);
    ensure(isset(pageLayoutTypes($type)[$type]),'Page layout not found.',404);
    // change() runs in the standard serialized installation transaction.
    if ($action==='layout-content') {
        ensure($id>0 && $type==='page-'.$id,'Page not found.',404);
        $row=one('SELECT slug,state,revision FROM site_pages WHERE id=?',[$id]);
        ensure($row && (string)$row['revision']===field('revision',16),'The page changed. Reload before saving.',409);
        $title=field('title',180);
        $body=field('body',250000,false);
        ensure($body!=='' || $row['state']!=='published','Add content before publishing.');
        $now=time();
        ensure(query('UPDATE site_pages SET title=?,body=?,updated=?,revision=revision+1 WHERE id=? AND revision=?',
            [$title,$body,$now,$id,$row['revision']])->rowCount(),'The page changed. Reload before saving.',409);
        add('page_versions',['page'=>$id,'revision'=>$row['revision']+1,'title'=>$title,'slug'=>$row['slug'],
            'body'=>$body,'author'=>member(),'updated'=>$now]);
        audit(member(),"Edited content of page #$id");
        $_SESSION['notice']='Page saved.';
        return '?p=layouts&type='.$type.'&content=1';
    }
    $layout=pageLayoutRead($type);
    ensure(field('revision',18)===($layout['revision']??pageLayoutRevision($type)),'This layout changed. Reload before saving.',409);
    $notice='Layout saved.';
    $focus=0;
    if ($action==='layout-reset') {
        ensure(field('confirm',8,false)==='on','Confirm restoring this page layout.');
        $layout=pageLayoutDefault();
        $notice='Default layout restored.';
    } else {
        ensure($layout!==null,'Reset the unreadable layout before editing.',409);
        if ($action==='layout-order') {
            $layout['items']=blockReorder($layout['items'],array_keys(PAGE_LAYOUT_SLOTS));
            $notice='Block order saved.';
        } elseif ($action==='layout-save') {
            $layout['heading']=field('heading',120,false);
            $layout['intro']=field('intro',2000,false);
            $layout['side']=field('side',5);
            ensure(in_array($layout['side'],['left','right'],true),'Choose left or right for the sidebar.');
            $layout['hidden']=$_POST['hidden']??[];
            ensure(pageLayoutSectionsValid($type,$layout['hidden']),'Choose sections available for this page.');
        } else {
            $items=$layout['items'];
            $index=array_search($id,array_column($items,'id'),true);
            $new=$action==='layout-block-save' && $id===0;
            ensure($new || $index!==false,'Block not found.',404);
            switch ($action) {
                case 'layout-block-save':
                    ensure(!$new || count($items)<PAGE_LAYOUT_LIMIT,'This page layout already has 20 blocks.');
                    if ($new) {
                        $id=max([0,...array_column($items,'id')])+1;
                        ensure($id<=2147483647,'No block numbers are available.');
                        $items[]=pageLayoutInput($items,$id);
                    } else $items[$index]=pageLayoutInput($items,$id);
                    $notice='Block saved.';
                    break;
                case 'layout-block-toggle':
                    $items[$index]['enabled']=!$items[$index]['enabled'];
                    $notice=$items[$index]['enabled']?'Block enabled.':'Block hidden.';
                    break;
                case 'layout-block-move':
                    $direction=field('direction',4);
                    ensure(in_array($direction,['up','down'],true),'Choose a direction.');
                    $step=$direction==='up'?-1:1;
                    $to=$index+$step;
                    while (isset($items[$to]) && $items[$to]['placement']!==$items[$index]['placement']) $to+=$step;
                    ensure(isset($items[$to]),'The block is already at that end.');
                    [$items[$index],$items[$to]]=[$items[$to],$items[$index]];
                    break;
                case 'layout-block-delete':
                    ensure(field('confirm',8,false)==='on','Confirm removing this block.');
                    array_splice($items,$index,1);
                    $notice='Block removed.';
                    break;
                default: throw new Problem('Unknown layout action.',400);
            }
            $focus=$action==='layout-block-delete'?0:$id;
            $layout['items']=$items;
        }
    }
    $layout['revision']=bin2hex(random_bytes(8));
    configure('page_layout_'.$type,json_encode($layout,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    audit(member(),$action.' on '.$type.($id?' block #'.$id:''));
    $_SESSION['notice']=$notice;
    return '?p=layouts&type='.$type.($focus?'#layout-block-'.$focus:'');
}

// The preview and the saved block use the same renderer. No draft is persisted.
function pageLayoutBlockHtml(array $item): string {
    $kind=$item['kind'];
    $place=$item['placement'];
    ob_start();
    try {
        if ($kind==='text' || $kind==='html') {
            // Only allow safe formatting here. Never dispatch stored
            // per-page data to the isolated legacy raw-frame endpoint.
            $body=$kind==='html'?BlockHtml::render($item['body']):bodyHtml($item['body']);
            echo '<section class="card pad"><h2>'.esc($item['title']).'</h2><div class="body">'.$body.'</div></section>';
        } elseif ($kind==='downloads') {
            // The directory owns the interactive #top-downloads anchor.
            topDownloadsPanel($item['title'],true);
        } elseif ($kind==='donations') {
            // A block's audience may narrow, but never broaden, the goal's own visibility.
            $card=donationGoalCard($item['goal']);
            if ($card!=='') echo '<section class="card pad stack"><h2>'.esc($item['title']).'</h2>'.$card.'</section>';
        } else renderSidebarBlock($item,$place);
        $html=trim(ob_get_contents());
    } finally {ob_end_clean();}
    return $html;
}

function pageLayoutPreview(): never {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    throttle('layout-preview:'.member(),150,60);
    $type=field('type',24);
    ensure(isset(pageLayoutTypes($type)[$type]),'Page layout not found.',404);
    $layout=pageLayoutRead($type);
    ensure($layout && field('revision',18)===$layout['revision'],'This layout changed. Reload before saving.',409);
    $raw=field('id',10);
    $id=(int)$raw;
    ensure((string)$id===$raw && ($id===0 || in_array($id,array_column($layout['items'],'id'),true)),'Block not found.',404);
    ensure($id!==0 || count($layout['items'])<PAGE_LAYOUT_LIMIT,'This page layout already has 20 blocks.');
    $item=pageLayoutInput($layout['items'],$id,true);
    if ($item['title']==='') $item['title']=cxText(PAGE_LAYOUT_KINDS[$item['kind']]);
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo json_encode(['html'=>pageLayoutBlockHtml($item)],JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// Resolve visible slots for this request only. The surrounding forum response
// is buffered until the underlying view has completed its own access checks.
function pageLayoutRender(string $type,bool $editable=false): array {
    if ($type==='') return [];
    $layout=pageLayoutRead($type);
    if (!$layout || $layout===pageLayoutDefault()) return [];
    $groups=blockViewerGroups($layout['items']);
    $slots=['top'=>'','side'=>'','bottom'=>''];
    $shown=[];
    foreach ($layout['items'] as $item) {
        $place=$item['placement'];
        if (!blockVisible($item,$place,$groups)) continue;
        $kind=$item['kind'];
        $html=pageLayoutBlockHtml($item);
        if ($html==='') continue;
        // Mark only the rendered outer card. Do not expose the saved layout
        // or a marker for a block the current account cannot see.
        if ($editable) {
            $html=preg_replace('/^<section(?=[\s>])/','<section data-page-block="'.$item['id'].'"',$html,1);
        }
        $slots[$place].=$html;
        $shown[]=$kind;
    }
    $top='';
    if ($layout['heading']!=='' || $layout['intro']!=='') {
        $top='<section class="card pad page-layout-intro">'.
            ($layout['heading']===''?'':'<h2>'.esc($layout['heading']).'</h2>').
            ($layout['intro']===''?'':'<div class="body">'.bodyHtml($layout['intro']).'</div>').'</section>';
    }
    $slots['top']=$top.$slots['top'];
    return ['side'=>$layout['side'],'hidden'=>$layout['hidden'],'slots'=>$slots,'shown'=>$shown];
}

function pageLayoutStart(array $layout,string $route): void {
    if (!$layout) return;
    $slots=$layout['slots'];
    if ($slots['top']!=='') echo '<div class="stack page-layout-top">'.$slots['top'].'</div>';
    // The two forum routes combine the new and existing blocks in one rail.
    if ($slots['side']!=='' && !in_array($route,['home','board'],true))
        echo '<div class="page-layout-grid page-layout-'.$layout['side'].'"><div class="page-layout-content">';
}

function pageLayoutEnd(array $layout,string $route): void {
    if (!$layout) return;
    $slots=$layout['slots'];
    if ($slots['side']!=='' && !in_array($route,['home','board'],true))
        echo '</div><aside class="stack" aria-label="'.cxHtml('Community sidebar').'">'.$slots['side'].'</aside></div>';
    if ($slots['bottom']!=='') echo '<div class="stack page-layout-bottom">'.$slots['bottom'].'</div>';
}
