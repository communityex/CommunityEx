<?php
declare(strict_types=1);
require_once __DIR__.'/Embeds.php';

/**
 * Parse plain user text, never generated markup. Bound nesting and per-token
 * work so a malformed legacy post still displays as escaped text.
 */
function editorInline(string $text,int $depth=0,bool $links=true,array $formats=[]): string {
    if ($depth>=4 || strpbrk($text,'`[*_~:+')===false) return esc($text);
    $tokens=<<<'PATTERN'
%
  `(?<code>[^`]++)`
 | \[(?<label>[^\[\]]{1,300})\]\((?<url>https?://(?:[^\s<>"()]+|\([^\s<>"()]*\))++)\)
 | (?<bare>https?://[^\s<>"`]++)
 | (?<!\*)\*\*\*(?=\S)(?<both>.{1,2048}?)(?<!\s)\*\*\*(?!\*)
 | (?<!\*)\*\*(?=\S)(?<bold>.{1,2048}?)(?<!\s)\*\*(?!\*)
 | (?<!\*)\*(?=[^\s*])(?<italic>[^*]{1,2048})(?<!\s)\*(?!\*)
 | (?<!\w)_(?=[^\s_])(?<em>[^_]{1,2048})(?<!\s)_(?!\w)
 | ~~(?=\S)(?<strike>.{1,2048}?)(?<!\s)~~
 | (?<!\+)\+\+(?=\S)(?<underline>.{1,2048}?)(?<!\s)\+\+(?!\+)
%ixu
PATTERN;
    $html='';$offset=0;$open=[];
    if ($formats && str_contains($text,'[/')) {
        // Recognize paired tags only in ordinary text, outside Markdown code
        // and link destinations. A bare URL must stop before the closing tag.
        $tokens=str_replace('(?<bare>https?://[^\s<>"`]++)',
            '\[(?<closing>/?)(?<format>[a-z][a-z0-9]{0,19})\] | (?<bare>https?://(?:(?!\[/)[^\s<>"`])++)',$tokens);
    }
    while (preg_match($tokens,$text,$match,PREG_OFFSET_CAPTURE|PREG_UNMATCHED_AS_NULL,$offset)) {
        [$token,$pos]=$match[0];
        $html.=esc(substr($text,$offset,$pos-$offset));
        $offset=$pos+strlen($token);
        if (isset($match['format'][0])) {
            $name=strtolower($match['format'][0]);
            $spec=$formats[$name]??null;
            $last=$open?array_key_last($open):null;
            if ($spec && $match['closing'][0]==='' && count($open)+$depth<4) {
                $open[]=[$name,$html,$token];
                $html='';
            } elseif ($spec && $match['closing'][0]==='/' && $last!==null && $open[$last][0]===$name && $html!=='') {
                [,$before]=array_pop($open);
                $kind=$spec['type'];
                // A fixed vocabulary keeps settings out of markup and styles.
                $html=$before.match($kind) {
                    'spoiler'=>'<span class="bb-spoiler"><label><input type="checkbox" autocomplete="off">'.esc($spec['label']).'</label><span>'.$html.'</span></span>',
                    'strong','em','del','u','mark','sub','sup','kbd','small'=>'<'.$kind.'>'.$html.'</'.$kind.'>',
                    default=>$html
                };
            } else $html.=esc($token);
            continue;
        }
        if ($match['code'][0]!==null) {
            $html.='<code>'.esc($match['code'][0]).'</code>';
            continue;
        }
        $url=$match['url'][0]??$match['bare'][0];
        if ($url!==null) {
            $suffix='';
            if ($match['bare'][0]!==null) {
                $url=rtrim($url,".,!?;:'");
                if (str_ends_with($url,')') && substr_count($url,'(')<substr_count($url,')')) $url=substr($url,0,-1);
                $suffix=substr($token,strlen($url));
            }
            if (!$links || strlen($url)>2048 || !filter_var($url,FILTER_VALIDATE_URL) ||
                str_contains($url,'\\') || parse_url($url,PHP_URL_USER)!==null) {
                $html.=esc($token);
                continue;
            }
            $label=$match['label'][0]??null;
            $caption=$label===null?esc($url):editorInline($label,$depth+1,false);
            $html.='<a href="'.esc($url).'" rel="ugc nofollow noreferrer">'.$caption.'</a>'.esc($suffix);
            continue;
        }
        foreach (['both'=>'strong','bold'=>'strong','italic'=>'em','em'=>'em','strike'=>'del','underline'=>'u'] as $name=>$tag) {
            if ($match[$name][0]===null) continue;
            $content=editorInline($match[$name][0],$depth+1,$links,$formats);
            if ($name==='both') $content='<em>'.$content.'</em>';
            $html.='<'.$tag.'>'.$content.'</'.$tag.'>';
            break;
        }
    }
    while ($open) {
        [,$before,$literal]=array_pop($open);
        $html=$before.esc($literal).$html;
    }
    return $html.esc(substr($text,$offset));
}

// Nest quoted passages without passing them to the embed or list parser.
// A quoted URL must never expand into a card using the reader's access.
function editorQuote(array $lines,array $formats,int $level=1): string {
    $parts=[];$nested=[];
    foreach ($lines as $line) {
        if ($level<5 && str_starts_with($line,'> ')) {
            $nested[]=substr($line,2);
            continue;
        }
        if ($nested) {
            $parts[]='<blockquote>'.editorQuote($nested,$formats,$level+1).'</blockquote>';
            $nested=[];
        }
        $parts[]=editorInline($line,formats:$formats);
    }
    if ($nested) $parts[]='<blockquote>'.editorQuote($nested,$formats,$level+1).'</blockquote>';
    return implode("\n",$parts);
}

function bodyHtml(string $raw,bool $forumPost=false,bool $videosOnly=false,bool $paragraphs=false): string {
    if (str_contains($raw,"\r")) $raw=str_replace(["\r\n","\r"],"\n",$raw);
    // Plain posts preserve line breaks. Escape them once when there are no
    // inline tokens, block markers, code fences or possible embed URLs.
    if (!$paragraphs && preg_match('%[`\[*_~+:/?]|‵‵‵|^(?:[>#-]|\d{1,6}[.)])%m',$raw)===0) return esc($raw);
    $lines=explode("\n",$raw);
    $formats=$forumPost && str_contains($raw,'[/') && class_exists(AddonCatalog::class,false)
        && isset($GLOBALS['db'])?AddonCatalog::editorFormats():[];
    $embeds=$forumPost || $videosOnly?new PostEmbeds():null;
    $blocks=[];$code=null;$group='';$items=[];
    $flush=static function() use(&$blocks,&$group,&$items,$formats): void {
        if (!$group) return;
        $content=$group==='blockquote'?editorQuote($items,$formats):'<li>'.implode('</li><li>',$items).'</li>';
        $blocks[]='<'.$group.'>'.$content.'</'.$group.'>';
        $group='';$items=[];
    };
    foreach ($lines as $line) {
        if ($line==='' && $code===null) {
            $flush();
            $blocks[]='';
            continue;
        }
        if (preg_match('/^(?:```|‵‵‵)(?:[a-z0-9_+.-]{1,24})?$/iD',trim($line))) {
            $flush();
            if ($code===null) $code=[];
            else {
                $blocks[]='<pre><code>'.esc(implode("\n",$code)).'</code></pre>';
                $code=null;
            }
            continue;
        }
        if ($code!==null) { $code[]=$line; continue; }
        if (preg_match('/^(>|[-*+]|\d{1,6}[.)])\s+(.*)$/D',$line,$match)) {
            $kind=match ($match[1]) {'>'=>'blockquote','-','*','+'=>'ul',default=>'ol'};
            if ($group!==$kind) $flush();
            $group=$kind;
            $items[]=$kind==='blockquote'?substr($line,2):editorInline($match[2],formats:$formats);
            continue;
        }
        $flush();
        if (preg_match('/^(#{1,3})\s+(.+)$/D',$line,$match)) {
            $level=1+strlen($match[1]);
            $blocks[]='<h'.$level.'>'.editorInline($match[2],formats:$formats).'</h'.$level.'>';
        } else {
            $embeds?->consider(count($blocks),$line,$videosOnly);
            $blocks[]=editorInline($line,formats:$formats);
        }
    }
    $flush();
    if ($code!==null) $blocks[]='<pre><code>'.esc(implode("\n",$code)).'</code></pre>';
    $embeds?->render($blocks);
    if ($paragraphs) {
        // Classify only the editor's escaped output. Blank lines between
        // blocks set paragraph boundaries, never extra visible blank rows.
        $output='';$prose=[];
        foreach ([...$blocks,''] as $block) {
            if (trim($block)!=='' && !preg_match('~^<(?:ul|ol|blockquote|pre|h[2-4])>~',$block)) {
                $prose[]=$block;
                continue;
            }
            if ($prose) {$output.='<p>'.implode('<br>',$prose).'</p>';$prose=[];}
            if (trim($block)!=='') $output.=$block;
        }
        return $output;
    }
    return implode("\n",$blocks);
}

// Called after the standard POST, CSRF, session and rate checks. Never save a preview.
function editorPreview(): never {
    global $admin;
    member();
    $context=field('context',16,false);
    if ($context==='page') ensure($admin,'Administrator access required.',403);
    $body=field('body',match ($context) {'page'=>250000,'message'=>30000,default=>50000},false);
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    $html=$context==='page'?pageText($body):bodyHtml($body,$context==='post');
    echo json_encode(['html'=>$html],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function editorIcon(string $name): string {
    $paths=[
        'write'=>'M14 5l5 5M4 20l5-1L21 7l-5-5L4 14l-1 6z',
        'preview'=>'M2 12Q12-3 22 12Q12 27 2 12zM15 12a3 3 0 1 1-6 0 3 3 0 1 1 6 0',
        'bold'=>'M7 4h6a4 4 0 0 1 0 8H7zM7 12h7a4 4 0 0 1 0 8H7z',
        'italic'=>'M11 4h8M5 20h8M15 4L9 20',
        'underline'=>'M6 4v7a6 6 0 0 0 12 0V4M4 21h16',
        'source'=>'M8 6l-6 6 6 6M16 6l6 6-6 6M14 3l-4 18',
        'subhead'=>'M3 5v14M13 5v14M3 12h10M17 14c1-4 7-1 3 2l-3 3h5',
        'clear'=>'M5 18l-3-3L14 3l7 7-10 10H7zM8 9l7 7M13 20h9',
        'expand'=>'M3 9V3h6m6 0h6v6m0 6v6h-6m-6 0H3v-6',
        'keyboard'=>'M4 5h16q2 0 2 2v10q0 2-2 2H4q-2 0-2-2V7q0-2 2-2zM6 9h.1m3.9 0h.1m3.9 0h.1m3.9 0h.1M6 12h.1m3.9 0h.1m3.9 0h.1m3.9 0h.1M9 15h6',
        'mark'=>'M6 13l10-10 5 5-10 10zM7 15l-4 4h6m4 2h8',
        'spoiler'=>'M3 3l18 18M10 5c5-1 9 3 12 7l-3 4M6 7l-4 5c4 6 9 8 14 6M9 10a3 3 0 0 0 4 5',
        'sup'=>'M4 9l10 11M4 20l10-11M16 5c1-4 7-2 4 1l-4 4h5',
        'sub'=>'M4 5l10 11M4 16 14 5M16 15c1-4 7-2 4 1l-4 4h5',
        'small'=>'M3 5h11M8.5 5v14M5 19h7m1-9h9m-4.5 0v9M15 19h5',
        'strike'=>'M17 6Q15 3 10 4C5 5 5 10 12 12M16 14c6 6-6 9-10 4M3 12h18',
        'heading'=>'M4 5v14M14 5v14M4 12h10M18 14l2-2v7',
        'bullets'=>'M4 5h.5v.5H4zM4 12h.5v.5H4zM4 19h.5v.5H4zM9 5h12M9 12h12M9 19h12',
        'numbers'=>'M3 6l2-1v5M3 15q1-2 3-1t-3 5h4M10 7h11M10 17h11',
        'quote'=>'M4 11q0-5 6-6M4 11h6v7H4zM14 11q0-5 6-6M14 11h6v7h-6z',
        'inline'=>'M7 7l-5 5 5 5M17 7l5 5-5 5M14 4l-4 16',
        'code'=>'M4 3h16q2 0 2 2v14q0 2-2 2H4q-2 0-2-2V5q0-2 2-2zM6 8l4 4-4 4M13 16h5',
        'link'=>'M10 14l4-4M8 10l4-4a4.25 4.25 0 0 1 6 6l-2 2M16 14l-4 4a4.25 4.25 0 0 1-6-6l2-2',
        'emoji'=>'M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0M8 14q4 5 8 0M9 9h.1M15 9h.1',
        'undo'=>'M9 4L3 10l6 6M4 10h9q7 0 7 9',
        'redo'=>'M15 4l6 6-6 6M20 10h-9q-7 0-7 9',
        'close'=>'M6 6l12 12M6 18L18 6',
        'send'=>'M4 4l17 8-17 8 3-8zM7 12h13'
    ];
    return '<svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="'.($name==='bold'?2.9:1.9).'" stroke-linecap="round" stroke-linejoin="round"><path d="'.$paths[$name].'"/></svg>';
}

// Only public boards offer opt-in, tab-local drafts. Never expose a draft key
// in direct messages, staff-only content, or edits of another member’s post.
function editorDraftKey(): string {
    global $route,$me,$id;
    if (!$me || !in_array($route,['new','topic'],true)) return '';
    $public=PHP_SAPI!=='cli' && ($_SERVER['REQUEST_METHOD']??'')==='GET' && class_exists(ReadableUrls::class)
        ?ReadableUrls::boards():accessible(null);
    $key=substr(hash('sha256',$_SESSION['csrf'].':'.$route),0,20);
    if ($route==='new') {
        $ids=array_intersect(array_keys($public),array_keys(boardChoices()));
        return $ids?' data-save-key="'.$key.'" data-boards="'.implode(',',array_map('intval',$ids)).'"':'';
    }
    $board=value('SELECT board FROM topics WHERE id=? AND hidden=0 AND archived=0',[$id]);
    return isset($public[$board])?' data-save-key="'.$key.'-'.(int)$id.'"':'';
}

// Only expose the strings this page needs. JavaScript reads the escaped JSON
// as text and uses the English literals if the language pack is unavailable.
function cxScriptLabels(bool $composer=false): string {
    if (cxLocale()==='en') return '';
    $keys=$composer?[
        'Message','This would exceed the character limit. Select a shorter passage.',
        'The inserted text exceeds the character limit.',
        'Use a valid HTTP or HTTPS address and a short label without square brackets.','word','words',
        'Please shorten your message.','Enter some text.',
        'Enter a full HTTP or HTTPS web address without sign-in details.',
        'Remove square brackets from the link text.','bold text','italic text','underlined text',
        'struck text','code','Collapse editor','Enter a message.','Preparing preview…',
        'Preview unavailable. Your text is still here. Try again in a moment.','Guest','{author} wrote:',
        'Choose a permitted file.','Use “Attach a file” to choose this file.',
        'Cancel upload','Retry upload','Upload canceled. Your files and text are still here.',
        'Upload failed. Your files and text are still here. Try again.',
        'Your post changed during upload. Review it and submit again.',
        'Uploading','Submitting…','Ready to attach','Files upload when you submit.',
        'Tab storage is unavailable. Your message is still in the editor.',
        'Clear the current text before restoring a draft.','Draft restored. Attach files again if needed.',
        'This draft could not be restored.','Saved draft removed.',
        'Text will stay in this tab until you submit or discard.',
        'Visual editing unavailable. You can still use the text tools.','Expand editor','Grin','Happy',
        'Tears of joy','Smile','Wink','Cool','Thinking','Surprised','Relieved','Sad','Grimace','Star eyes',
        'Thumbs up','Thumbs down','Applause','Celebration','Wave','Thanks','Heart','Idea','Party','Star',
        'Rocket','Fire','Done','Warning','Pin','Gamepad','Joystick','Trophy',
    ]:[
        'Use an image up to 2 MiB.','Reading artwork…','Cannot read this image.','Load YouTube video',
        'YouTube video','Close YouTube player','Preview','Remove file','Previous','Next','Done',
        'Cancel upload','Upload canceled. Your files and text are still here.',
        'Upload failed. Your files and text are still here. Try again.',
        'Uploading','Submitting…','Files upload when you submit.',
    ];
    $labels=[];
    if (!$composer && class_exists(AdminSession::class,false) && AdminSession::eligible()) {
        $keys=array_merge($keys,[
            'Preview','Draft','Edit block','Unavailable','Block content','Block title','Safe HTML',
            'Safe HTML supports paragraphs, headings, lists, quotes and inline formatting. Close paired tags and use quoted HTTPS addresses for links.',
            'Move','Move up','Move down','Edit','Page settings','Back to layout','Save settings before editing blocks.',
            'Select a block type first.','Choose a position','Confirm your password to edit this page. You will return here after signing in.',
            'Sign in and continue editing','Opening editor...','Signing in...','Saving...','Updating the page...',
            'Saved. The page is up to date.','Your edits are ready. Review them and save again.',
            'Administrator session expired. Sign in to continue editing.','Discard unsaved page changes?',
            'Saved. Reload the page to see the changes.','Drop to save. Press Escape to cancel.',
            'Block order saved.','Menu order saved.','Saving order...',
        ]);
    }
    // This label describes the emoji. The forum command “Pin” is a verb.
    foreach ($keys as $key) $labels[$key]=cxText($key==='Pin'?'Pushpin':$key);
    return ' data-cx-labels="'.esc(json_encode($labels,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)).'"';
}

function editor(string $label,string $text='',bool $file=true,?array $attachmentBoards=null): void {
    editorControl($label,$text,$file,$attachmentBoards,false);
    echo '</form>';
}

// Page forms own their publishing controls. Never offer session drafts,
// discussion attachments, quote shortcuts or post-only formatting here.
function pageComposer(string $text): void {
    editorControl('Page content',$text,false,null,true);
}

function editorControl(string $label,string $text,bool $file,?array $attachmentBoards,bool $page): void {
    global $route;
    $private=!$page && (in_array($route,['inbox','compose'],true) || in_array($label,['Send reply','Send message'],true));
    $limit=$page?250000:($private?30000:50000);
    $draft=$file && !$private?editorDraftKey():'';
    $formats=$file && !$private && $attachmentBoards!==[]?postFormats():[];
    $tools=[
        ['undo'=>'Undo','redo'=>'Redo'],
        ['bold'=>'Bold','italic'=>'Italic','underline'=>'Underline','strike'=>'Strikethrough'],
        ['heading'=>'Heading','subhead'=>'Subheading'],
        ['bullets'=>'Bulleted list','numbers'=>'Numbered list','quote'=>'Quote'],
        ['inline'=>'Inline code','code'=>'Code block'],
        ['link'=>'Insert link','emoji'=>'Emoji','clear'=>'Clear formatting']
    ];
    $shortcuts=['bold'=>'B','italic'=>'I','underline'=>'U','strike'=>'Shift+S','link'=>'K','inline'=>'E','undo'=>'Z','redo'=>'Shift+Z'];
    $hint=$page?$label:($private?'Write a private message…':($label==='Publish topic'?'Start the discussion…':'Write your reply…'));
    $context=$page?'page':($private?'message':(in_array($route,['new','topic','edit'],true)?'post':'content'));
    $quick=$route==='topic' && $file && !$private && $text==='';
    ?><div class="composer" data-composer data-context="<?=$context?>"<?=$quick?' data-quick-reply':''?><?=$draft?><?=cxScriptLabels(true)?>>
    <div class="compose-box">
        <div class="compose-tools" hidden>
            <div class="compose-modes" role="group" aria-label="<?=cxHtml('Editor mode')?>">
                <button type="button" data-mode="write" aria-pressed="true" title="<?=cxHtml('Write')?>"><?=editorIcon('write')?><span><?=cxHtml('Write')?></span></button>
                <button type="button" data-mode="source" aria-pressed="false" title="<?=cxHtml(cxLocale()==='en'?'Source':'Source code')?>" hidden><?=editorIcon('source')?><span><?=cxHtml(cxLocale()==='en'?'Source':'Source code')?></span></button>
                <button type="button" data-mode="preview" aria-pressed="false" title="<?=cxHtml('Preview')?>"><?=editorIcon('preview')?><span><?=cxHtml('Preview')?></span></button>
            </div>
            <div class="compose-utilities">
                <button type="button" class="compose-shortcuts" aria-haspopup="dialog" aria-keyshortcuts="Control+/ Meta+/" title="<?=cxHtml('Keyboard shortcuts')?>" aria-label="<?=cxHtml('Keyboard shortcuts')?>" hidden><?=editorIcon('keyboard')?></button>
                <button type="button" class="compose-expand" title="<?=cxHtml('Expand editor')?>" aria-label="<?=cxHtml('Expand editor')?>" aria-pressed="false"><?=editorIcon('expand')?></button>
            </div>
            <div class="compose-bar" role="toolbar" aria-label="<?=cxHtml('Text formatting')?>">
            <?php foreach ($tools as $group):?><div class="compose-group">
            <?php foreach ($group as $key=>$title):
                $keybind=$shortcuts[$key]??'';
                $hintKey=$keybind?' (Ctrl+'.$keybind.')':'';
                $panel=in_array($key,['link','emoji'],true);
                ?><button type="button" data-tool="<?=$key?>" title="<?=cxHtml($title).esc($hintKey)?>" aria-label="<?=cxHtml($title)?>"<?=$keybind?' aria-keyshortcuts="Control+'.$keybind.' Meta+'.$keybind.'"':''?><?=$panel?' aria-expanded="false" aria-controls="compose-'.$key.'"':''?>><?=editorIcon($key)?></button>
            <?php endforeach;?></div><?php endforeach;?>
            <?php if ($context==='post' && class_exists(AddonCatalog::class,false) && ($extra=AddonCatalog::editorFormats(true))):?>
            <div class="compose-group compose-extras">
            <?php foreach ($extra as $tag=>$spec):
                $symbol=['kbd'=>'keyboard','strong'=>'bold','em'=>'italic','del'=>'strike','u'=>'underline'][$spec['type']]??$spec['type'];?>
                <button type="button" data-tool="bb-<?=$tag?>" data-tag="<?=$tag?>" title="<?=esc($spec['label'])?>" aria-label="<?=esc($spec['label'])?>"><?=editorIcon($symbol)?></button>
            <?php endforeach;?></div>
            <?php endif;?>
            </div>
        </div>
        <dialog class="compose-keys" aria-label="<?=cxHtml('Keyboard shortcuts')?>">
            <div class="compose-keys-heading"><?=editorIcon('keyboard')?><strong><?=cxHtml('Keyboard shortcuts')?></strong>
                <button type="button" class="plain" aria-label="<?=cxHtml('Done')?>" autofocus><?=editorIcon('close')?></button>
            </div>
            <dl></dl>
        </dialog>
        <div class="compose-panel" id="compose-link" hidden>
            <label><?=cxHtml('Link text')?><input data-link-label type="text" maxlength="300" autocomplete="off"></label>
            <label><?=cxHtml('Web address')?><input data-link-url type="text" inputmode="url" placeholder="https://" autocomplete="off" maxlength="2048"></label>
            <button type="button" class="soft" data-close><?=cxHtml('Cancel')?></button>
            <button type="button" class="primary" data-insert><?=cxHtml('Add link')?></button>
        </div>
        <div class="compose-panel" id="compose-emoji" role="group" aria-label="<?=cxHtml('Choose an emoji')?>" hidden></div>
        <textarea name="body" rows="<?=$page?14:7?>" aria-label="<?=cxHtml($label)?>" maxlength="<?=$limit?>" placeholder="<?=cxHtml($hint)?>"<?=$private||$page?' autocomplete="off"':''?><?=$page?'':' required'?>><?=esc($text)?></textarea>
        <div class="body compose-preview" role="region" aria-label="<?=cxHtml($page?'Preview':'Message preview')?>" tabindex="0" hidden></div>
        <div class="compose-meta">
        <?php if ($file && !$private && $formats):
            $uid=(int)($GLOBALS['me']['id']??0);
            // These values are only picker hints. The final post rechecks the
            // user's policies and remaining allowances inside the transaction.
            $policy=static function(array $limits) use($formats): array {
                $count=$limits['count'];
                $available=min($count*$limits['bytes'],$limits['total'],$limits['daily']??PHP_INT_MAX,$limits['retained']??PHP_INT_MAX);
                $bytes=min($limits['bytes'],$available);
                $hint=$count.' × '.postUploadSize($bytes).' · '.implode(', ',array_column($formats,0));
                if ($available<$count*$bytes) $hint.=' · '.postUploadSize($available).' total';
                if (isset($formats['zip'])) $hint.=' · '.cxText('ZIP contents must use these file types');
                return compact('count','available','bytes','hint');
            };
            [$limits,$chunkLimits]=postUploadPolicies($uid);
            $native=$policy($limits);
            $piece=function_exists('postChunkSize')?postChunkSize():0;
            $chunk=$piece>0?$policy($chunkLimits):null;
            $chunked=$chunk && $chunk['bytes']>0;
            if ($native['bytes'] || $chunked):?>
            <div class="compose-attachments"<?=$native['bytes']?'':' hidden'?>>
                <label class="compose-file"><?=icon('file',16)?><?=cxHtml('Attach a file')?>
                    <input name="attachment[]" type="file"<?=$limits['count']>1?' multiple':''?> accept=".<?=implode(',.',array_keys(postFileTypes($formats)))?>"
                        data-count="<?=$native['count']?>" data-bytes="<?=$native['bytes']?>" data-total="<?=$native['available']?>"
                        <?php if ($chunked):?>data-chunk-size="<?=$piece?>" data-chunk-count="<?=$chunk['count']?>" data-chunk-bytes="<?=$chunk['bytes']?>" data-chunk-total="<?=$chunk['available']?>" data-chunk-hint="<?=esc($chunk['hint'])?>"<?php endif;?>
                        <?php if ($attachmentBoards!==null):?>data-attachment-boards="<?=implode(',',array_map('intval',$attachmentBoards))?>"<?php endif;?>
                        aria-describedby="attachment-hint">
                </label>
                <input name="attachment_count" type="hidden" value="">
                <span id="attachment-hint" class="compose-hint"><?=esc($native['hint'])?></span>
                <ul class="compose-files" data-files data-remove-label="<?=cxHtml('Remove file')?>" hidden></ul>
                <?php if ($chunked):?>
                <div class="compose-transfer" hidden>
                    <span class="compose-transfer-label" role="status" aria-live="polite"></span>
                    <progress value="0" max="100" aria-label="<?=cxHtml('Uploading')?>" hidden></progress>
                    <button type="button" class="soft" data-upload-cancel hidden><?=cxHtml('Cancel upload')?></button>
                    <button type="button" class="soft" data-upload-retry hidden><?=cxHtml('Retry upload')?></button>
                </div>
                <?php endif;?>
            </div>
            <?php else:?>
                <span class="compose-hint"><?=cxHtml(!$limits['count']?'Uploads are unavailable for your group.':($limits['daily']===0?'Daily upload allowance reached. Try again after midnight UTC.':'No attachment space available.'))?></span>
            <?php endif;?>
        <?php elseif ($private):?><span class="compose-hint"><?=icon('lock',14)?> <?=cxHtml('Private conversation')?></span><?php endif;?>

            <span class="compose-count" hidden></span>
        </div>
    </div>
    <div class="compose-actions">
        <?php if ($draft):?><div class="compose-drafts" hidden>
            <label><input type="checkbox" data-keep> <?=cxHtml('Keep draft in this tab')?></label>
            <button type="button" class="plain" data-restore hidden><?=cxHtml('Restore draft')?></button>
            <button type="button" class="plain" data-discard hidden><?=cxHtml('Discard draft')?></button>
        </div><?php endif;?>
        <span class="compose-note" role="status" aria-live="polite"></span>
        <?php if (!$page):?><button type="submit" class="primary"><?=editorIcon('send')?><?=cxHtml($label)?></button><?php endif;?>
    </div>
    </div><?php
}
