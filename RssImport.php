<?php
declare(strict_types=1);
require_once __DIR__.'/Actions.php';

const RSS_UPLOAD_BYTES=1048576;
const RSS_BATCH_SIZE=15;

function rssDestination(int $board): array {
    $tree=boardTree();
    ensure($board>0 && isset($tree[$board]) && in_array($tree[$board]['kind'],['discussions','questions'],true),
        'Choose a discussion or questions forum.');
    $path=[];$labels=[];$public=true;
    $audiences=['public'=>'Everyone','members'=>'Members','groups'=>'Selected groups','admin'=>'Administrators'];
    // Bind approval to the complete audience path, including grants. A move
    // or a permission change invalidates the previously reviewed destination.
    for ($id=$board;$id!==null;$id=$node['parent']) {
        ensure(isset($tree[$id]) && !isset($path[$id]),'The forum hierarchy has changed.',409);
        $node=$tree[$id];
        $access=$node['access'];
        $teams=$access==='groups'?array_column(rows('SELECT team FROM grants WHERE board=? ORDER BY team',[$id]),'team'):[];
        $path[$id]=[$node['name'],$node['kind'],$node['readonly'],$access,$teams];
        $public=$public && $access==='public';
        $labels[]=$node['name'].' ('.$audiences[$access].')';
    }
    return ['label'=>implode(' / ',array_reverse($labels)),'public'=>$public,
        'hash'=>hash('sha256',json_encode($path,JSON_THROW_ON_ERROR))];
}

function rssChild(DOMElement $parent,string $name,string $namespace=''): string {
    foreach ($parent->childNodes as $child) {
        if (!$child instanceof DOMElement || $child->localName!==$name || (string)$child->namespaceURI!==$namespace) continue;
        // RSS text fields may be escaped text or CDATA. Never transplant a
        // nested XML subtree into the post body.
        foreach ($child->childNodes as $part) if ($part instanceof DOMElement) return '';
        return trim($child->textContent);
    }
    return '';
}

function rssText(string $text): string {
    $text=html_entity_decode($text,ENT_QUOTES|ENT_HTML5|ENT_SUBSTITUTE,'UTF-8');
    $text=preg_replace('~<(script|style|iframe|object|template|svg)\b[^>]*>.*?</\1\s*>~is',' ',$text)??'';
    $text=preg_replace('~</?(?:p|div|br|li|h[1-6]|tr)\b[^>]*>~i',"\n",$text)??'';
    $text=strip_tags($text);
    $text=preg_replace('/[\p{Cf}\x00-\x08\x0B-\x1F\x7F]/u','',str_replace("\r","\n",$text))??'';
    // The forum editor auto-links bare URLs and can embed media. Do not
    // create links, import email addresses or expose URL parameters.
    $text=preg_replace_callback('/\S+/u',static fn(array $m)=>
        preg_match('~@|://|www\.|mailto:|data:|javascript:~i',$m[0])?'':$m[0],$text)??'';
    $text=preg_replace('/[^\S\n]+/u',' ',$text)??'';
    $text=preg_replace('/ *(?:\n *)+/u',"\n\n",$text)??'';
    $text=preg_replace('~^(?:\./|/)?(?:topic/|(?:index\.php)?\?p=topic&)\S+\s*$~im','',$text)??'';
    return trim($text);
}

function rssSafeLink(string $url): bool {
    // No credentials, query strings, fragments, port overrides, local IPs
    // or encoded characters. No DNS lookup is needed to render a normal link.
    return strlen($url)<=1024 && preg_match('~^https://([a-z0-9.-]+)(?:/[a-z0-9._/-]*)?$~iD',$url,$parts)
        && filter_var($parts[1],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
        && preg_match('/\.[a-z]{2,}$/iD',$parts[1]) && !preg_match('/\.(local|internal|localhost)$/iD',$parts[1]);
}

function rssBody(string $source): string {
    if (!str_contains($source,'<')) return rssText($source);
    ensure(substr_count($source,'<')<=20000 && !preg_match('~<!\s*(?:DOCTYPE|ENTITY)|<\?~i',$source),
        'Use simple RSS descriptions without document declarations.');
    $html=new DOMDocument();
    $flags=LIBXML_NONET|LIBXML_HTML_NODEFDTD|LIBXML_NOERROR|LIBXML_NOWARNING;
    if (defined('LIBXML_NO_XXE')) $flags|=LIBXML_NO_XXE;
    if (!$html->loadHTML('<html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>'.
        $source.'</body></html>',$flags)) return '';
    $root=$html->getElementsByTagName('body')->item(0);
    if (!$root) return '';
    // Translate a small allowlist to native editor markup. Never serialize
    // the input HTML or retain attributes other than an approved HTTPS href.
    $links=[];$prefix='[[rss:'.bin2hex(random_bytes(12)).':';
    $walk=static function(DOMNode $node,int $depth) use (&$walk,&$links,$prefix): string {
        if ($depth>32) return '';
        if ($node instanceof DOMText) return preg_replace('/[\x00-\x1F\s]+/u',' ',$node->data);
        if (!$node instanceof DOMElement || $node->hasAttribute('hidden')) return '';
        $tag=strtolower($node->tagName);
        if (in_array($tag,['script','style','iframe','object','embed','template','form','svg','math','audio','video','noscript'],true)) return '';
        if ($tag==='br') return "\n";
        $out='';
        foreach ($node->childNodes as $child) $out.=$walk($child,$depth+1);
        if ($tag==='a') {
            $href=$node->getAttribute('href');
            $label=trim(str_replace(['[',']',"\n"],' ',rssText($out)));
            if (!rssSafeLink($href) || count($links)>=100) return $label;
            $label=mb_substr($label!==''?$label:parse_url($href,PHP_URL_HOST),0,250);
            $key=$prefix.count($links).']]';
            $links[$key]='['.$label.']('.$href.')';
            return $key;
        }
        $trim=trim($out);
        if ($trim==='') return $out;
        return match ($tag) {
            'strong','b'=>'**'.$trim.'**',
            'em','i'=>'*'.$trim.'*',
            'li'=>"\n".($node->parentNode->nodeName==='ol'?'1. ':'- ').$trim."\n",
            'p','div','ul','ol','blockquote','h1','h2','h3'=>"\n".$trim."\n",
            default=>$out,
        };
    };
    $body=rssText($walk($root,0));
    $body=preg_replace('/\n\n(?=(?:- |1\. ))/',"\n",$body);
    return strtr($body,$links);
}

function rssParse(string $xml): array {
    ensure(class_exists(DOMDocument::class),'Enable PHP DOM to import RSS.',503);
    ensure($xml!=='' && strlen($xml)<=RSS_UPLOAD_BYTES && substr_count($xml,'<')<=20000,
        'Use a nonempty RSS file up to 1 MiB with up to 20,000 XML tags.');
    // Reject document declarations and non-UTF-8 input before libxml sees
    // any bytes. Never expand entities, validate a DTD or process XInclude.
    ensure(mb_check_encoding($xml,'UTF-8') && !str_contains($xml,"\0")
        && !preg_match('~<!\s*(?:DOCTYPE|ENTITY)|<\?(?!xml\s)|<\?xml\b[^?]*\bencoding\s*=\s*["\'](?!utf-8["\'])~i',$xml),
        'Use UTF-8 RSS without a DTD, external entities or processing instructions.');
    $doc=new DOMDocument();
    $doc->resolveExternals=false;
    $doc->substituteEntities=false;
    $flags=LIBXML_NONET|LIBXML_COMPACT|LIBXML_NOERROR|LIBXML_NOWARNING;
    if (defined('LIBXML_NO_XXE')) $flags|=LIBXML_NO_XXE;
    $loaded=$doc->loadXML($xml,$flags);
    $root=$doc->documentElement;
    ensure($loaded && !$doc->doctype && $root && $root->tagName==='rss' && !$root->namespaceURI
        && $root->getAttribute('version')==='2.0' && !$doc->getElementsByTagNameNS('http://www.w3.org/2001/XInclude','*')->length,
        'Choose a well-formed RSS 2.0 file without external XML references.');
    $channels=$root->getElementsByTagName('channel');
    $channel=$channels->item(0);
    ensure($channels->length===1 && $channel->parentNode===$root && !$channel->namespaceURI,'Use a single RSS channel.');
    $items=[];
    foreach ($channel->childNodes as $node) {
        if (!$node instanceof DOMElement || $node->tagName!=='item' || $node->namespaceURI) continue;
        $title=rssText(rssChild($node,'title'));
        $body=rssBody(rssChild($node,'description'));
        if ($body==='') $body=rssBody(rssChild($node,'encoded','http://purl.org/rss/1.0/modules/content/'));
        if ($title==='' && $body==='') continue;
        if ($title==='') $title=mb_substr(rssText(preg_replace('/\[([^\]]*)\]\([^)]+\)/','$1',$body)),0,100);
        if ($title==='') continue;
        if ($body==='') $body=$title;
        $title=preg_replace('/\s+/u',' ',$title);
        ensure(mb_strlen($title)<=180 && mb_strlen($body)<=50000,
            'A topic exceeds the forum limit of 180 title characters or 50,000 body characters. Shorten the item and preview again.');
        $keys=[hash('sha256',"text\0".$title."\0".$body)];
        $guid=rssChild($node,'guid');
        if ($guid==='') $guid=rssChild($node,'link');
        if ($guid!=='') $keys[]=hash('sha256',"id\0".$guid);
        $items[]=compact('title','body','keys');
        ensure(count($items)<=500,'Use a feed with up to 500 items per preview.');
    }
    ensure($items,'There are no items with usable text in this RSS feed.');
    return $items;
}

function rssPending(int $board,array $items): array {
    $pending=[];$seen=[];
    foreach ($items as $item) {
        foreach ($item['keys'] as $key)
            if (isset($seen[$key]) || value('SELECT 1 FROM rss_imports WHERE board=? AND digest=?',[$board,$key])) continue 2;
        foreach ($item['keys'] as $key) $seen[$key]=true;
        $pending[]=$item;
    }
    return $pending;
}

// Use only rows returned by rssParse(), from the server-side preview or a
// trusted CLI reader. Both entry points share one writer and duplicate check.
function rssPublish(int $board,int $uid,array $items): int {
    global $db;
    ensure($db->inTransaction(),'Publish the feed within a transaction.',500);
    ensure(!Assurance::restricted() && value("SELECT 1 FROM users WHERE id=? AND role='admin' AND blocked=0",[$uid]),
        'An active administrator is required.',403);
    rssDestination($board);
    $items=rssPending($board,$items);
    ensure(count($items)<=RSS_BATCH_SIZE,'Select up to 15 new items at a time.');
    $now=time();
    foreach ($items as $item) {
        $title=$item['title'];$body=$item['body'];
        ensure($title!=='' && mb_strlen($title)<=180 && $body!=='' && mb_strlen($body)<=50000 && !empty($item['keys']),
            'Review the item again.');
        throttle('publish:'.$uid,15,60);
        // Match native topic creation without reading poll, tag or attachment
        // inputs from the apply request. Staff are exempt from member quotas.
        $topic=addForumRecord('topics',['board'=>$board,'title'=>$title,'created'=>$now,'updated'=>$now,'author'=>$uid]);
        $post=addForumRecord('posts',['author'=>$uid,'topic'=>$topic,'created'=>$now,'body'=>$body]);
        add('follows',['topic'=>$topic,'user'=>$uid]);
        query('INSERT INTO alerts(user,post) SELECT user,? FROM board_follows WHERE board=? AND user!=?',[$post,$board,$uid]);
        foreach ($item['keys'] as $digest)
            query('INSERT INTO rss_imports(board,digest,created) VALUES(?,?,?)',[$board,$digest,$now]);
        Assurance::event('create',$uid,$topic);
    }
    $count=count($items);
    if ($count) audit($uid,"Imported $count RSS topics into forum #$board");
    return $count;
}

function rssReview(int $uid): ?array {
    $review=$_SESSION['rss_review']??null;
    if (!$review || $review['uid']!==$uid || $review['expires']<=time() || $review['version']!==$_SESSION['version']) {
        unset($_SESSION['rss_review']);
        return null;
    }
    return $review;
}

function rssImportAction(string $action,int $uid): string {
    global $admin,$db;
    ensure($admin && $uid===member() && !Assurance::restricted() && $db->inTransaction(),'Administrator access required.',403);
    $back='?p=rss-import';
    if ($action==='rss-import-cancel') {
        unset($_SESSION['rss_review']);
        return $back;
    }
    if ($action==='rss-import-preview') {
        unset($_SESSION['rss_review']);
        $board=(int)field('board',16);
        board($board,true);
        $destination=rssDestination($board);
        $file=$_FILES['feed']??[];
        ensure(($file['error']??null)===UPLOAD_ERR_OK && is_string($file['name']) && preg_match('/\.(?:xml|rss)$/iD',$file['name'])
            && is_string($file['tmp_name']) && is_uploaded_file($file['tmp_name']) && $file['size']>0 && $file['size']<=RSS_UPLOAD_BYTES,
            'Choose one local .rss or .xml file up to 1 MiB.');
        $xml=file_get_contents($file['tmp_name'],false,null,0,RSS_UPLOAD_BYTES+1);
        ensure(is_string($xml) && strlen($xml)===$file['size'],'Unable to read the complete file.');
        $parsed=rssParse($xml);
        $items=rssPending($board,$parsed);
        $_SESSION['rss_review']=compact('uid','board','destination','items')+['version'=>$_SESSION['version'],
            'expires'=>time()+900,'token'=>bin2hex(random_bytes(24)),'duplicates'=>count($parsed)-count($items)];
        return $back;
    }
    $review=rssReview($uid);
    ensure($action==='rss-import-apply' && $review && hash_equals($review['token'],field('review',48,false)),
        'The preview changed or expired. Preview your file again.',409);
    $board=$review['board'];
    board($board,true);
    ensure(hash_equals($review['destination']['hash'],rssDestination($board)['hash']),
        'The destination or audience changed. Preview your file again.',409);
    $selected=$_POST['items']??[];
    ensure(field('approved',3,false)==='yes' && is_array($selected) && $selected && count($selected)<=RSS_BATCH_SIZE,
        'Confirm permission and select between 1 and 15 items.');
    $items=[];
    foreach ($selected as $key) {
        ensure(is_string($key) && isset($review['items'][$key]) && !isset($items[$key]),'Choose items from this preview.');
        $items[$key]=$review['items'][$key];
    }
    // No submitted body text, board ID, author or link is used at apply time.
    $count=rssPublish($board,$uid,$items);
    $remaining=rssPending($board,$review['items']);
    if ($remaining) {
        $_SESSION['rss_review']['items']=$remaining;
        $_SESSION['rss_review']['token']=bin2hex(random_bytes(24));
        $_SESSION['rss_review']['duplicates']=0;
    } else unset($_SESSION['rss_review']);
    $_SESSION['notice']="Published $count RSS topics. ".count($remaining).' items remain for review.';
    return $back;
}

function rssImportPage(): void {
    global $admin,$me;
    ensure($admin && !Assurance::restricted(),'Administrator access required.',403);
    titleBar('Import RSS topics','<a class="btn soft" href="?p=admin">Administration</a>');
    $review=rssReview(member());
    if ($review) {
        $count=count($review['items']);
        echo '<section class="card pad stack"><h2>Review before publishing</h2><p><strong>'.
            esc($review['destination']['label']).'</strong></p>';
        echo '<p class="notice">'.($review['destination']['public']?'Anyone can read these topics, including guests.':
            'Access follows the forum and all parent restrictions.').' Each topic will appear under '.esc($me['name']).
            '. Forum followers receive the usual alerts.</p>';
        echo '<p>'.$count.' new · '.$review['duplicates'].' duplicate items skipped</p>';
        if ($count) {
            echo form('rss-import-apply').'<input type="hidden" name="review" value="'.$review['token'].'">'.
                '<p>Choose up to 15 topics. Review the text for personal information. This preview expires after 15 minutes.</p>';
            foreach ($review['items'] as $i=>$row) {
                echo '<fieldset class="stack"><label class="check"><input type="checkbox" name="items[]" value="'.$i.'">'.
                    '<strong>'.esc($row['title']).'</strong></label><div class="prose">'.bodyHtml($row['body']).'</div></fieldset>';
            }
            echo '<label class="check"><input type="checkbox" name="approved" value="yes" required>I have permission to publish this text to the audience shown.</label>'.
                '<div><button class="primary">Publish selected topics</button></div></form>';
        }
        echo actionBtn('rss-import-cancel',0,$count?'Discard preview':'Close preview').'</section>';
        return;
    }
    if (function_exists('rssSchedulesPage')) rssSchedulesPage();
    $choices=boardChoices();
    echo '<section class="card pad stack"><h2>Preview a local RSS file</h2>'.
        '<p>Import selected entries as new forum topics. This tool reads a saved RSS 2.0 file. It never requests URLs or copies external media.</p>';
    if (!$choices) {
        echo '<p><a href="?p=admin-forums">Create a discussion or questions forum</a> to receive the topics.</p></section>';
        return;
    }
    echo str_replace('<form ','<form enctype="multipart/form-data" ',form('rss-import-preview')).
        '<label>Destination forum<select name="board" required>'.options([''=>'Choose a forum']+$choices,'').'</select></label>'.
        '<label>Saved RSS 2.0 feed<input type="file" name="feed" accept=".xml,.rss" required></label>'.
        '<small>UTF-8 XML, up to 1 MiB and 500 items. Basic formatting and validated HTTPS links are kept. Media and source authors are omitted.</small>'.
        '<div><button class="primary">Preview topics</button></div></form></section>';
}
