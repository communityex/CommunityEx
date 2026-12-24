<?php
declare(strict_types=1);
require_once __DIR__.'/BlockHtml.php';

const BLOCK_PRESETS=[
    'activity'=>['Latest activity','activity'],
    'events'=>['Upcoming Events','calendar'],
    'downloads'=>['Top Downloads','trend'],
    'stats'=>['Member Statistics','members'],
];
const BLOCK_PLACEMENTS=['home'=>'Home page sidebar','bottom'=>'Bottom of home page','board'=>'Forum pages','both'=>'Home and forum pages'];
const BLOCK_AUDIENCES=['everyone'=>'Everyone','guests'=>'Guests only','members'=>'Signed-in members',
    'staff'=>'Moderators and administrators','admin'=>'Administrators only'];
const BLOCK_LIMIT=24;
const BLOCK_CUSTOM=[
    'text'=>['Custom text','book','New text block','Choose post formatting, Safe HTML or isolated Raw HTML.'],
    'sponsor'=>['Sponsored','announce','New sponsored block','Add a local image and a sponsor link.'],
    'adsense'=>['Google AdSense','globe','New AdSense slot','Use a numeric slot with visitor consent.'],
];

// Dates are optional whole UTC days. ISO dates compare chronologically once
// validated, including leap days and inclusive end dates.
function blockDateValid(mixed $date): bool {
    return $date==='' || (is_string($date) && preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$date,$m)
        && checkdate((int)$m[2],(int)$m[3],(int)$m[1]));
}

function blockDatesValid(array $item): bool {
    return blockDateValid($item['start']??null) && blockDateValid($item['end']??null) &&
        ($item['start']==='' || $item['end']==='' || $item['start']<=$item['end']);
}

function blockWindow(array $item): string {
    if (!isset($item['start'],$item['end'])) return '';
    $day=gmdate('Y-m-d');
    if (($item['start']??'')>$day) return 'Starts '.$item['start'].' UTC';
    if (!empty($item['end']) && $item['end']<$day) return 'Ended '.$item['end'].' UTC';
    return '';
}

function blockDestinationValid(mixed $url): bool {
    return $url==='' || (is_string($url) && strlen($url)<=2048 &&
        filter_var($url,FILTER_VALIDATE_URL) && strtolower((string)parse_url($url,PHP_URL_SCHEME))==='https' &&
        !str_contains($url,'\\') && parse_url($url,PHP_URL_USER)===null && parse_url($url,PHP_URL_PASS)===null);
}

function blockPublicPhoto(int $photo): bool {
    // Always require public access, even when the current viewer is an admin.
    return (bool)value("SELECT 1 FROM gallery_images i JOIN gallery_albums a ON a.id=i.album
        WHERE i.id=? AND i.state='published' AND a.access='public' AND a.archived=0",[$photo]);
}

function blockAdValid(array $item): bool {
    if (!blockDatesValid($item)) return false;
    if ($item['kind']==='adsense') return $item['body']==='' && is_string($item['slot']??null) &&
        preg_match('/^[0-9]{10}$/D',$item['slot'])===1;
    return trim($item['body'])!=='' && blockDestinationValid($item['destination']??null) &&
        is_int($item['photo']??null) && $item['photo']>=0;
}

function blockDefaults(): array {
    $items=[];
    foreach (BLOCK_PRESETS as $kind=>[$title]) {
        $items[]=['id'=>count($items)+1,'kind'=>$kind,'title'=>$title,'body'=>'','enabled'=>true,
            'audience'=>'everyone','placement'=>'home'];
    }
    return $items;
}

// The array order is the presentation order. Ignore a damaged layout in full
// rather than displaying a private text block under a guessed audience.
function blockLayout(): ?array {
    $raw=setting('sidebar_blocks');
    if ($raw==='') return blockDefaults();
    $items=json_decode($raw,true,8);
    if (!is_array($items) || !array_is_list($items) || count($items)>BLOCK_LIMIT) return null;
    $seen=[];$builtins=[];
    foreach ($items as $item) {
        if (!is_array($item) || !is_int($item['id']??null) || $item['id']<1 || $item['id']>2147483647 ||
            isset($seen[$item['id']]) || !is_bool($item['enabled']??null) ||
            !is_string($item['kind']??null) || !is_string($item['title']??null) ||
            trim($item['title'])==='' || mb_strlen($item['title'])>100 ||
            !is_string($item['body']??null) || mb_strlen($item['body'])>4000 ||
            !is_string($item['placement']??null) || !isset(BLOCK_PLACEMENTS[$item['placement']]) ||
            !is_string($item['audience']??null) || (!isset(BLOCK_AUDIENCES[$item['audience']]) &&
                !preg_match('/^group-[1-9][0-9]{0,15}$/D',$item['audience']))) return null;
        $seen[$item['id']]=true;
        if ($item['kind']==='text') {
            if (trim($item['body'])==='' || str_contains($item['body'],"\0") || !in_array($item['format']??'text',['text','html','raw'],true) ||
                (($item['format']??'text')==='html' && BlockHtml::render($item['body'])===null)) return null;
        } elseif (in_array($item['kind'],['sponsor','adsense'],true)) {
            if (!blockAdValid($item)) return null;
        } else {
            if (!isset(BLOCK_PRESETS[$item['kind']]) || isset($builtins[$item['kind']]) || $item['body']!=='') return null;
            $builtins[$item['kind']]=true;
        }
    }
    return count($builtins)===count(BLOCK_PRESETS)?$items:null;
}

function blockAudienceOptions(): array {
    $options=BLOCK_AUDIENCES;
    foreach (rows('SELECT id,name FROM teams ORDER BY name COLLATE NOCASE,id') as $team) {
        $options['group-'.$team['id']]='Group · '.$team['name'].' (#'.$team['id'].')';
    }
    return $options;
}

function blockVisible(array $item,string $placement,array $groups): bool {
    global $me,$admin,$staff;
    if (($item['format']??'')==='raw' && Assurance::restricted()) return false;
    // "Both" means the two existing sidebars. A bottom block must opt in.
    $shown=$item['placement']===$placement || ($item['placement']==='both' && in_array($placement,['home','board'],true));
    if (!$item['enabled'] || !$shown || blockWindow($item)!=='') return false;
    return match ($item['audience']) {
        'everyone'=>true,'guests'=>!$me,'members'=>(bool)$me,'staff'=>$staff,'admin'=>$admin,
        default=>$me && isset($groups[$item['audience']]),
    };
}

function blockViewerGroups(array $items): array {
    global $me;
    $groups=[];
    if ($me && array_diff(array_column($items,'audience'),array_keys(BLOCK_AUDIENCES))) {
        foreach (query('SELECT team FROM membership JOIN teams ON teams.id=membership.team WHERE user=?',[$me['id']]) as $row)
            $groups['group-'.$row['team']]=true;
    }
    return $groups;
}

// Generate a local URL rather than interpolating the markup into a parent tag
// or srcdoc. The iframe has no sandbox exceptions and no inherited privileges.
function rawBlockFrame(array $item,string $placement): string {
    $target='?p=block-html&id='.$item['id'].'&placement='.$placement;
    if ($placement==='board') $target.='&board='.(int)param('id');
    return '<iframe class="raw-block" title="'.esc($item['title']).'" loading="lazy" sandbox="" referrerpolicy="no-referrer" src="'.
        esc(FriendlyUrls::location($target)).'"></iframe>';
}

function serveRawBlock(int $id): never {
    global $boards;
    $error='Block unavailable.';
    ensure(in_array($_SERVER['REQUEST_METHOD']??'',['GET','HEAD'],true) && !Assurance::restricted() &&
        $id>0 && param('id')===(string)$id,$error,404);
    $placement=param('placement');
    $board=param('board');
    if ($placement==='board') {
        $forum=(int)$board;
        ensure($forum>0 && (string)$forum===$board && isset($boards[$forum]) && $boards[$forum]['kind']!=='redirect',$error,404);
    } else ensure(in_array($placement,['home','bottom'],true) && $board==='',$error,404);

    // Evaluate the current saved configuration and the viewer on this request.
    // A bookmarked frame cannot bypass a hidden block or revoked membership.
    $items=blockLayout()??[];
    $index=array_search($id,array_column($items,'id'),true);
    ensure($index!==false,$error,404);
    $item=$items[$index];
    ensure($item['kind']==='text' && ($item['format']??'text')==='raw' &&
        blockVisible($item,$placement,blockViewerGroups([$item])),$error,404);

    session_write_close();
    // Apply the sandbox to the response itself as well. It must remain in
    // force if the URL is opened directly without the surrounding iframe.
    header("Content-Security-Policy: sandbox; default-src 'none'; script-src 'none'; style-src 'unsafe-inline' https:; ".
        "img-src https:; object-src 'none'; frame-src 'none'; frame-ancestors 'self'; base-uri 'none'; form-action 'none'; connect-src 'none'");
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: private, no-store');
    header('Content-Type: text/html; charset=UTF-8');
    if ($_SERVER['REQUEST_METHOD']==='GET') echo $item['body'];
    exit;
}

function blockSponsor(array $item): void {
    echo '<section class="card pad"><span class="badge">'.cxHtml('Sponsored').'</span><h2>'.esc($item['title']).'</h2>';
    if ($item['photo'] && blockPublicPhoto($item['photo'])) {
        echo '<span class="thumbnail"><img src="?p=gallery-file&amp;id='.$item['photo'].'&amp;size=thumb" loading="lazy" decoding="async" alt=""></span>';
    }
    echo '<div class="body">'.esc($item['body']).'</div>';
    if ($item['destination']!=='') {
        echo '<a class="more" rel="sponsored nofollow noopener noreferrer" href="'.esc($item['destination']).'">'.cxHtml('Visit').' '.
            esc(parse_url($item['destination'],PHP_URL_HOST)).' '.icon('next',15).'</a>';
    }
    echo '</section>';
}

function blockTextBody(array $item): string {
    return match($item['format']??'text') {
        'text'=>bodyHtml($item['body']),
        'html'=>BlockHtml::render($item['body'])??'',
        default=>''
    };
}

function renderSidebarBlock(array $item,string $placement): void {
    $title=$item['title'];
    // Only localize built-in defaults. Preserve administrator-defined block titles.
    if ($title===(BLOCK_PRESETS[$item['kind']][0]??null)) $title=cxText($title);
    switch ($item['kind']) {
        case 'activity': latestActivityPanel($title);break;
        case 'events': eventPanel($title);break;
        case 'downloads': topDownloadsPanel($title);break;
        case 'stats': memberStatsPanel($title);break;
        case 'sponsor': blockSponsor($item);break;
        case 'adsense':
            // Consent, publisher configuration and restricted mode are all
            // checked by the ad provider. No slot means no reserved space.
            $html=function_exists('adSenseSlot')?adSenseSlot($item['slot']):'';
            if ($html!=='') echo '<section class="card pad"><h2>'.cxHtml('Advertisements').'</h2>'.$html.'</section>';
            break;
        case 'text':
            echo '<section class="card pad"><h2>'.esc($title).'</h2>';
            if (($item['format']??'text')==='raw') echo rawBlockFrame($item,$placement);
            else echo '<div class="body">'.blockTextBody($item).'</div>';
            echo '</section>';
            break;
    }
}

// A panel may be unavailable even when enabled, e.g. no accessible download
// categories. Render only eligible panels and avoid reserving an empty column.
function sideBar(string $placement='home',array $layout=[]): string {
    $bottom=$placement==='bottom';
    $items=in_array($bottom?'bottom':'sidebar',$layout['hidden']??[],true)?[]:blockLayout();
    $aside=$bottom?'':($layout['slots']['side']??'');
    if ($placement==='home' && function_exists('addonRender')) $aside.=addonRender('home.aside');
    if (!$items && $aside==='') return '';
    $items??=[];
    $groups=blockViewerGroups($items);
    ob_start();
    try {
        foreach ($items as $item) {
            if (isset(BLOCK_PRESETS[$item['kind']]) && in_array($item['kind'],$layout['shown']??[],true)) continue;
            if (blockVisible($item,$placement,$groups)) renderSidebarBlock($item,$placement);
        }
        $html=$aside.trim(ob_get_contents());
    } finally {ob_end_clean();}
    if ($placement==='bottom') return $html===''?'':'<div class="home-bottom">'.$html.'</div>';
    return $html===''?'':'<aside class="stack" aria-label="'.cxHtml('Community sidebar').'">'.$html.'</aside>';
}

// A drop can change position, never content or permissions. The browser
// must return the exact current block set once, even for an empty slot.
function blockReorder(array $items,array $slots): array {
    $order=json_decode(field('order',1024),true,4);
    $error='Reload the page and move the block again.';
    ensure(is_array($order) && count($order)===count($slots),$error);
    $remaining=array_column($items,null,'id');
    $result=[];
    foreach ($slots as $slot) {
        $ids=$order[$slot]??null;
        ensure(is_array($ids) && array_is_list($ids),$error);
        foreach ($ids as $key) {
            ensure(is_int($key) && isset($remaining[$key]),$error);
            $row=$remaining[$key];
            if ($slot!=='all') $row['placement']=$slot;
            $result[]=$row;
            unset($remaining[$key]);
        }
    }
    ensure(!$remaining,$error);
    return $result;
}

function blockAction(string $action,int $id): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $revision=setting('sidebar_revision','1');
    ensure(field('revision',18,false)===$revision,'The sidebar changed. Reload before saving.',409);
    $items=blockLayout();
    $period=setting('block_download_period','all');
    $notice='Sidebar saved.';
    if ($action==='block-reset') {
        ensure($items===null && field('confirm',8,false)==='on','Confirm resetting the unreadable configuration.');
        $items=blockDefaults();
        $period='all';
        $id=0;
    } elseif ($action==='block-order') {
        ensure($items!==null,'The saved sidebar needs attention.',409);
        $items=blockReorder($items,['all']);
        $id=0;
    } else {
        ensure($items!==null,'The saved sidebar needs attention.',409);
        $index=array_search($id,array_column($items,'id'),true);
        $new=$action==='block-save' && $id===0;
        ensure($new || $index!==false,'Block not found.',404);
        if ($new) {
            $kind=isset($_POST['kind'])?field('kind',12):'text';
            ensure(isset(BLOCK_CUSTOM[$kind]),'Choose a custom block type.');
            $item=['id'=>max(array_column($items,'id'))+1,'kind'=>$kind];
        } else $item=$items[$index];
        switch ($action) {
            case 'block-save':
                ensure(!$new || count($items)<BLOCK_LIMIT,'The sidebar already has 20 custom blocks.');
                $item['title']=field('title',100);
                $item['body']=in_array($item['kind'],['text','sponsor'],true)?field('body',4000):'';
                if ($item['kind']==='text') {
                    $format=isset($_POST['format'])?field('format',8):($item['format']??'text');
                    ensure(in_array($format,['text','html','raw'],true),'Choose a supported text format.');
                    if ($format==='raw') {
                        ensure(!Assurance::restricted(),'Raw HTML is unavailable in restricted mode.',403);
                        // field() checked UTF-8, size, NULs and nonempty content.
                        // Keep submitted whitespace, including leading newlines.
                        $item['body']=$_POST['body'];
                    }
                    if ($format==='html') ensure(BlockHtml::render($item['body'])!==null,
                        'Check your HTML. Use paired formatting tags and HTTPS links with quoted addresses. See the list of allowed tags.');
                    $item['format']=$format;
                }
                $item['placement']=field('placement',12);
                $item['audience']=field('audience',24);
                $item['enabled']=field('enabled',8,false)==='on';
                ensure(isset(BLOCK_PLACEMENTS[$item['placement']]),'Choose home, forum pages or both.');
                ensure(isset(blockAudienceOptions()[$item['audience']]),'Choose an available audience.');
                if ($item['kind']==='downloads') {
                    $period=field('period',8);
                    ensure(isset(downloadPeriodLabels()[$period]),'Choose a download period.');
                }
                if (in_array($item['kind'],['sponsor','adsense'],true)) {
                    $item['start']=field('start',10,false);
                    $item['end']=field('end',10,false);
                    ensure(blockDatesValid($item),'Use valid dates with the end on or after the start.');
                    if ($item['kind']==='adsense') {
                        ensure(in_array($item['audience'],['guests','everyone'],true),'AdSense is available to guests only.');
                        $item['audience']='guests';
                        $item['slot']=field('slot',10);
                        ensure(blockAdValid($item),'Enter the 10 digits of the AdSense slot.');
                    } else {
                        $item['destination']=field('destination',2048,false);
                        ensure(blockDestinationValid($item['destination']),'Use an HTTPS web address without sign-in details.');
                        $photo=field('photo',16,false);
                        ensure($photo==='' || (ctype_digit($photo) && (int)$photo>0 && blockPublicPhoto((int)$photo)),
                            'Choose a published photo from a public, unarchived gallery album or clear the photo ID.');
                        $item['photo']=(int)$photo;
                    }
                }
                $position=field('position',2);
                ensure(ctype_digit($position) && (int)$position>=1 && (int)$position<=count($items)+(int)$new,'Choose a valid block position.');
                if (!$new) array_splice($items,$index,1);
                array_splice($items,(int)$position-1,0,[$item]);
                $id=$item['id'];
                break;
            case 'block-move':
                $direction=field('direction',4);
                ensure(in_array($direction,['up','down'],true),'Choose a direction.');
                $to=$index+($direction==='up'?-1:1);
                ensure(isset($items[$to]),'The block is already at that end.');
                [$items[$index],$items[$to]]=[$items[$to],$items[$index]];
                break;
            case 'block-toggle':
                ensure($item['enabled'] || ($item['format']??'')!=='raw' || !Assurance::restricted(),
                    'Raw HTML is unavailable in restricted mode.',403);
                $items[$index]['enabled']=!$item['enabled'];
                $notice=$item['enabled']?'Block hidden.':'Block enabled.';
                break;
            case 'block-copy':
                ensure(isset(BLOCK_CUSTOM[$item['kind']]) && count($items)<BLOCK_LIMIT,'Only custom blocks can be copied when space is available.');
                $item['id']=max(array_column($items,'id'))+1;
                $item['title']=mb_substr($item['title'],0,93).' (copy)';
                $item['enabled']=false;
                array_splice($items,$index+1,0,[$item]);
                $id=$item['id'];
                $notice='Hidden copy created. Edit it before making it visible.';
                break;
            case 'block-delete':
                ensure(isset(BLOCK_CUSTOM[$item['kind']]) && field('confirm',8,false)==='on','Confirm removal of a custom block.');
                array_splice($items,$index,1);
                $notice='Block removed.';
                break;
            default: throw new Problem('Unknown sidebar action.',400);
        }
    }
    configure('sidebar_blocks',json_encode($items,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    configure('block_download_period',$period);
    configure('sidebar_revision',(string)((int)$revision+1));
    audit(member(),"$action sidebar block #$id");
    $_SESSION['notice']=$notice;
    if ($action==='block-copy') return '?p=blocks&id='.$id;
    return '?p=blocks'.(!$id || $action==='block-delete'?'':'#block-'.$id);
}

function blockForm(string $action,int $id,string $revision,string $class='inline'): string {
    return form('block-'.$action,$id,$class).'<input type="hidden" name="revision" value="'.esc($revision).'">';
}

function blockDragHandle(string $title): string {
    return '<button type="button" class="soft" data-layout-handle tabindex="-1" title="'.cxHtml('Drag to move').'" aria-label="'.
        cxHtml('Drag {title} to move',['title'=>$title]).'">'.
        '<svg aria-hidden="true" width="16" height="20" viewBox="0 0 16 20" stroke="currentColor" stroke-width="3.5" stroke-linecap="round">'.
        '<path d="M5 4h.1M11 4h.1M5 10h.1M11 10h.1M5 16h.1M11 16h.1"/></svg></button>';
}

function blockAdminPage(int $id=0): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $items=blockLayout();
    $revision=setting('sidebar_revision','1');
    if ($items===null) {
        titleBar('Sidebar blocks');
        echo '<section class="card pad"><h2>Saved configuration unavailable</h2><p>The sidebar is hidden until the invalid configuration is replaced. Back up the private database before restoring the four original blocks.</p>';
        echo blockForm('reset',0,$revision,'stack').box('confirm','Replace the unreadable sidebar configuration',false).
            '<button class="primary">Restore defaults</button></form></section>';
        return;
    }
    $audiences=blockAudienceOptions();
    $add=param('add');
    if ($id || $add!=='') {
        ensure($id || isset(BLOCK_CUSTOM[$add]),'Unknown block type.',404);
        blockEditor($items,$audiences,$id,$revision,$add);
        return;
    }
    titleBar('Sidebar blocks','<a class="btn soft" href="?p=layouts">Page layouts</a><a class="btn soft" href="./">View site</a>');
    $enabled=count(array_filter(array_column($items,'enabled')));
    ?>
    <?php if (count($items)<BLOCK_LIMIT):?>
        <nav class="block-add" aria-label="Add a block">
            <?php foreach (BLOCK_CUSTOM as $kind=>[$label,$glyph,$name,$hint]):?>
                <a class="card" href="?p=blocks&amp;add=<?=$kind?>">
                    <span><?=icon($glyph,19)?><?=icon('plus',17)?></span>
                    <strong><?=esc($name)?></strong>
                    <small class="muted"><?=esc($hint)?></small>
                </a>
            <?php endforeach;?>
        </nav>
    <?php else:?><p class="notice">All 20 custom block spaces are in use. Remove a custom block to add another.</p><?php endif;?>
    <section class="card block-list" aria-labelledby="blocks-title" data-layout-sort>
        <div class="block-intro">
            <div><h2 id="blocks-title">Display order</h2>
                <p>Use the arrows to move a block or choose a position in Edit. Hidden blocks keep their settings.</p></div>
            <span class="badge"><?=$enabled?> of <?=count($items)?> enabled</span>
        </div>
        <?=blockForm('order',0,$revision,'layout-order-form')?><input type="hidden" name="order" value=""></form>
        <p role="status" aria-live="polite" data-layout-status data-empty="<?=cxHtml('Drag a handle to reorder blocks.')?>"></p>
        <ol class="block-rows" data-layout-slot="all" aria-labelledby="blocks-title">
        <?php foreach ($items as $i=>$item):
            $key=$item['id'];
            $name=esc($item['title']);
            [$label,$glyph]=BLOCK_PRESETS[$item['kind']]??BLOCK_CUSTOM[$item['kind']];
            if ($item['kind']==='text' && ($item['format']??'text')==='html') $label='Safe HTML';
            if ($item['kind']==='text' && ($item['format']??'text')==='raw') $label='Raw HTML';
            $window=blockWindow($item);
            ?>
            <li class="block-row" id="block-<?=$key?>" data-layout-item="<?=$key?>">
                <div class="block-order">
                    <?=blockDragHandle($item['title'])?>
                    <?=blockForm('move',$key,$revision,'block-arrows')?>
                    <button class="soft" name="direction" value="up" title="Move up" aria-label="Move <?=$name?> up"<?=$i===0?' disabled':''?>><?=icon('down',16)?></button>
                    <button class="soft" name="direction" value="down" title="Move down" aria-label="Move <?=$name?> down"<?=$i===count($items)-1?' disabled':''?>><?=icon('down',16)?></button>
                    </form>
                </div>
                <div class="block-info">
                    <span class="block-symbol"><?=icon($glyph,22)?></span>
                    <div>
                        <a class="subject" href="?p=blocks&amp;id=<?=$key?>"><?=$name?></a>
                        <div class="muted"><?=esc($label)?><?php if ($item['kind']==='downloads'):?> · <?=esc(downloadPeriodLabels()[setting('block_download_period','all')]??'All time')?><?php endif;?></div>
                        <?php if ($window!==''):?><div class="muted"><?=esc($window)?></div>
                        <?php elseif (!empty($item['end'])):?><div class="muted">Through <?=esc($item['end'])?> UTC</div><?php endif;?>
                    </div>
                </div>
                <div class="block-scope"><strong><?=esc(BLOCK_PLACEMENTS[$item['placement']])?></strong>
                    <div class="muted"><?=esc($audiences[$item['audience']]??'Group unavailable')?></div>
                </div>
                <div class="block-tools">
                    <?=blockForm('toggle',$key,$revision)?>
                    <button class="block-switch" aria-label="Visibility of <?=$name?>" role="switch" aria-checked="<?=$item['enabled']?'true':'false'?>">
                        <span aria-hidden="true"></span><?=$item['enabled']?'Enabled':'Hidden'?>
                    </button></form>
                    <a class="btn soft" href="?p=blocks&amp;id=<?=$key?>" aria-label="Edit <?=$name?>">Edit</a>
                </div>
            </li>
        <?php endforeach;?>
        </ol>
    </section>
    <p class="muted">Each viewer sees only eligible blocks and accessible content. The sidebar moves below the forum on small screens. With no visible blocks the forum uses the full width.</p>
    <?php
}

function blockEditor(array $items,array $audiences,int $id,string $revision,string $add): void {
    $index=array_search($id,array_column($items,'id'),true);
    ensure(!$id || $index!==false,'Block not found.',404);
    ensure($id || count($items)<BLOCK_LIMIT,'The sidebar is full.');
    $item=$id?$items[$index]:['kind'=>$add,'title'=>'','body'=>'','audience'=>'everyone','placement'=>'home','enabled'=>false];
    $kind=$item['kind'];
    $custom=isset(BLOCK_CUSTOM[$kind]);
    if ($kind==='adsense') {
        $audiences=['guests'=>BLOCK_AUDIENCES['guests']];
        $item['audience']='guests';
    }
    $max=count($items)+(int)!$id;
    $positions=array_combine(range(1,$max),range(1,$max));
    $positions[1]='1 · First';
    $positions[$max]=$max.' · Last';
    titleBar($id?'Edit block':BLOCK_CUSTOM[$kind][2],'<a class="btn soft" href="?p=blocks">All blocks</a>');
    ?>
    <div class="stack">
        <section class="card pad">
            <h2><?=esc(BLOCK_PRESETS[$kind][0]??BLOCK_CUSTOM[$kind][0])?></h2>
            <?=blockForm('save',$id,$revision,'stack')?>
            <input type="hidden" name="kind" value="<?=esc($kind)?>">
            <?=input('title',$kind==='adsense'?'Internal name':'Block title',$item['title'],'text',100)?>
            <?php if ($kind==='text'):?>
                <?php $formats=['text'=>'Post formatting','html'=>'Safe HTML'];
                if (!Assurance::restricted() || ($item['format']??'')==='raw') $formats['raw']='Raw HTML';?>
                <label>Format<select name="format"><?=options($formats,$item['format']??'text')?></select></label>
                <label>Text<textarea name="body" rows="7" maxlength="4000" aria-describedby="block-hint" required><?=strspn($item['body'],"\r\n")?"\n":''?><?=esc($item['body'])?></textarea></label>
                <div id="block-hint" class="muted">Post formatting supports **bold**, *italics*, lines starting with - for bullets and [label](https://example.org) for a link. HTML displays as text in this mode.</div>
                <?php if (Assurance::restricted()):?>
                    <small>Raw HTML is disabled in restricted mode. Switch to another format before saving.</small>
                <?php else:?>
                    <small>Raw HTML keeps your markup in a sandboxed frame. Use only trusted HTML. Styles and HTTPS images can contact external servers. Scripts, forms, popups and top navigation are blocked.</small>
                <?php endif;?>
                <details>
                    <summary>Allowed tags in Safe HTML</summary>
                    <p>Use div, p, h3, h4, blockquote, ul, ol, li, pre, hr, b, i, strong, em, u, s, small, mark, sub, sup, code, kbd, a and br. Close every tag except br and hr.</p>
                    <p>Only links accept an attribute. Use a quoted HTTPS address without sign-in details.</p>
                    <code>&lt;p&gt;Read the &lt;a href="https://example.org/guide"&gt;guide&lt;/a&gt;.&lt;/p&gt;</code>
                </details>
            <?php elseif ($kind==='sponsor'):?>
                <label>Sponsor message<textarea name="body" rows="4" maxlength="4000" required><?=esc($item['body'])?></textarea></label>
                <small class="muted">Plain text only. The block is always marked Sponsored. Include all essential details in the message.</small>
                <?=input('destination','HTTPS destination (optional)',$item['destination']??'','url',2048,false)?>
                <label>Gallery photo ID (optional)<input name="photo" inputmode="numeric" pattern="[0-9]+" maxlength="16" value="<?=!empty($item['photo'])?$item['photo']:''?>"></label>
                <small class="muted">Use the ID of a published image in a public <a href="?p=gallery" target="_blank" rel="noopener">gallery album</a>. A private, hidden or archived image will be omitted.</small>
                <?php if (!empty($item['photo']) && !blockPublicPhoto($item['photo'])):?><p class="notice">The saved image is no longer public. Replace or clear the photo ID before saving.</p><?php endif;?>
            <?php elseif ($kind==='adsense'):?>
                <label>AdSense ad slot ID<input name="slot" inputmode="numeric" pattern="[0-9]{10}" maxlength="10" required value="<?=esc($item['slot']??'')?>"></label>
                <small class="muted">Enter the 10 digits of the slot. <a href="?p=site-controls#advertising">Set the publisher ID and check consent requirements</a>. Eligible guests can see ads on the home page or in public forums. No ad loads in this editor.</small>
            <?php endif;?>
            <?php if (in_array($kind,['sponsor','adsense'],true)):?>
                <div class="block-fields">
                    <?=input('start','Start date (UTC)',$item['start']??'','date',10,false)?>
                    <?=input('end','End date (UTC)',$item['end']??'','date',10,false)?>
                </div>
                <small class="muted">Both dates include the whole day. Leave either date blank for no limit on that side.</small>
            <?php endif;?>
            <div class="block-fields">
                <label>Show on<select name="placement"><?=options(BLOCK_PLACEMENTS,$item['placement'])?></select></label>
                <label>Audience<select name="audience" required>
                    <?php if (!isset($audiences[$item['audience']])):?><option value="" selected disabled>Choose a replacement group</option><?php endif;?>
                    <?=options($audiences,$item['audience'])?>
                </select></label>
                <label>Position<select name="position"><?=options($positions,$id?$index+1:$max)?></select></label>
                <?php if ($item['kind']==='downloads'):?>
                    <label>Default download period<select name="period"><?=options(downloadPeriodLabels(),setting('block_download_period','all'))?></select></label>
                <?php endif;?>
            </div>
            <?=box('enabled','Show this block to the selected audience',$item['enabled'])?>
            <div class="tools"><button class="primary"><?=$id?'Save block':'Create block'?></button><a class="btn soft" href="?p=blocks">Cancel</a></div>
            </form>
        </section>
        <?php if ($custom && $id):?>
            <?php if ($kind==='text' && ($item['format']??'')==='raw'):?>
                <section class="card pad"><h2>Raw HTML</h2>
                    <p>The editor shows the saved source above. To review the result, enable the block for administrators only and open its chosen placement.</p>
                </section>
            <?php elseif ($kind==='text'):?><section class="card pad">
                <h2>Saved text preview</h2>
                <div class="body"><?=blockTextBody($item)?></div>
            </section><?php elseif ($kind==='sponsor'):?>
                <div class="block-preview"><h2>Saved sponsor preview</h2><?php blockSponsor($item);?></div>
            <?php endif;?>
            <section class="card pad stack">
                <?php if (count($items)<BLOCK_LIMIT):?>
                    <?=blockForm('copy',$id,$revision)?><button class="soft">Make a hidden copy</button></form>
                <?php endif;?>
                <details>
                    <summary>Remove this block</summary>
                    <?=blockForm('delete',$id,$revision,'stack')?>
                    <?=box('confirm','Permanently remove this block and its settings',false)?>
                    <button class="soft">Remove block</button></form>
                </details>
            </section>
        <?php endif;?>
    </div>
    <?php
}
