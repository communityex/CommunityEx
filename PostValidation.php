<?php
declare(strict_types=1);

// Keep source and output concerns separate. Do not strip HTML from user input,
// rewrite links, or change Unicode text, indentation or code samples here.
function postInputText(string $key,string $label,int $limit,bool $multiline=false): string {
    $text=$_POST[$key]??'';
    ensure(is_string($text) && strlen($text)<=4*$limit && mb_check_encoding($text,'UTF-8')
        && mb_strlen($text,'UTF-8')<=$limit,cxText('Use valid text up to {limit} characters for {label}.',['limit'=>$limit,'label'=>cxText($label)]));
    // Permit ordinary tabs, editor line breaks and multilingual joiners.
    // Explicit direction overrides can visually reverse a file name or link.
    ensure(preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x9F\x{202D}\x{202E}]/u',$text)===0,
        cxText('Remove unsupported control characters from {label}.',['label'=>cxText($label)]));
    if (!$multiline) ensure(preg_match('/[\r\n\t\p{Zl}\p{Zp}]/u',$text)===0,cxText('Keep {label} on one line.',['label'=>cxText($label)]));
    return trim($text);
}

function postVisibleText(string $text,string $label,int $minimum=1): void {
    // Count visible base characters. Combining marks, joiners and spacing may
    // accompany words or emoji but cannot satisfy a minimum on their own.
    $visible=preg_replace('/[\p{Z}\p{C}\p{M}\x{115F}\x{1160}\x{2800}\x{3164}\x{FFA0}]+/u','',$text);
    ensure(is_string($visible) && mb_strlen($visible,'UTF-8')>=$minimum,$minimum===1?
        cxText('Enter visible text for {label}.',['label'=>cxText($label)]):cxText('Use at least {minimum} visible characters for {label}.',['minimum'=>$minimum,'label'=>cxText($label)]));
}

function validatePostInput(string $action,int $id): void {
    if (!in_array($action,['create','reply','edit','send'],true)) return;
    $message=$action==='send';
    $maximum=$message?30000:max(1,min(50000,(int)setting('post_max_chars','50000')));
    $minimum=$message?1:max(1,min($maximum,(int)setting('post_min_chars','1')));
    $label=$message?'the message':'the post';
    $body=postInputText('body',$label,$maximum,true);
    // Use the same rendering as the preview, without remote embeds. Ignore
    // generated markup and count link labels instead of their destinations.
    if (function_exists('bodyHtml') && function_exists('esc')) {
        $body=html_entity_decode(strip_tags(bodyHtml($body)),ENT_QUOTES|ENT_HTML5,'UTF-8');
    }
    postVisibleText($body,$label,$minimum);
    if ($action==='create' || ($message && !$id)) {
        $label=$message?'the message subject':'the topic title';
        $required=$message?1:max(1,min(180,(int)setting('title_min_chars','1')));
        postVisibleText(postInputText('title',$label,180),$label,$required);
    }
    if ($action!=='create') return;

    $tags=postInputText('tags','tags',150);
    if ($tags!=='') {
        $found=false;
        foreach (explode(',',$tags) as $tag) {
            if (trim($tag)==='') continue;
            postVisibleText($tag,'each tag');
            $found=true;
        }
        ensure($found,cxText('Enter tags separated by commas or leave the field empty.'));
    }
    $question=postInputText('poll_question','the poll question',180);
    $choices=postInputText('poll_choices','the poll choices',2500,true);
    if ($question!=='' || $choices!=='') {
        postVisibleText($question,'the poll question');
        foreach (preg_split('/\R/u',$choices) as $option) {
            if (trim($option)!=='') postVisibleText($option,'each poll choice');
        }
        // The poll module checks availability, choice count and uniqueness.
    }
}
