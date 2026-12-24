<?php
declare(strict_types=1);
require_once __DIR__.'/Content.php';
require_once __DIR__.'/Events.php';
require_once __DIR__.'/GroupLimitImport.php';
require_once __DIR__.'/Embeds.php';

function readLines(string $file): Generator {
    $f=fopen($file,'rb');
    ensure($f!==false,'Cannot read '.basename($file));
    try {
        $n=0;
        while (($line=fgets($f))!==false) {
            $n++;
            if (trim($line)==='') continue;
            $row=json_decode($line,true,128,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
            ensure(is_array($row) && !array_is_list($row),'Expected an object at line '.$n);
            yield $n=>$row;
        }
        ensure(feof($f),'Incomplete file.');
    } finally {fclose($f);}
}
function asId(mixed $v): int {
    if (is_array($v)) $v=$v['id']??null;
    ensure($v===null || $v==='' || filter_var($v,FILTER_VALIDATE_INT)!==false,'Invalid numeric reference.');
    return (int)$v;
}
function stamp(mixed $v): int {
    if (is_numeric($v)) return (int)$v;
    ensure(is_string($v) && ($t=strtotime($v))!==false,'Missing or invalid date.');
    return $t;
}
function plain(string $s): string {
    if (!str_contains($s,'<')) return trim(html_entity_decode($s,ENT_QUOTES|ENT_HTML5,'UTF-8'));
    $s=preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is','',$s);
    $s=preg_replace('~<(?:br\b[^>]*|/p|/div|/li|/blockquote|/h[1-6]|/tr)\s*>~i',"\n",$s);
    $s=preg_replace_callback('~<a\b[^>]*?\bhref=["\'](https?://[^"\']+)["\'][^>]*>(.*?)</a>~is',static fn($m)=>$m[2].' ('.$m[1].')',$s);
    return trim(html_entity_decode(strip_tags($s),ENT_QUOTES|ENT_HTML5,'UTF-8'));
}

// Store an ordinary canonical URL, never an iframe or a vendor-specific player.
// No source URL is fetched. Old HTTP and protocol-relative links are upgraded
// only if the resulting URL has a supported YouTube host, path and video ID.
function importedVideoUrl(string $url): string {
    $url=trim($url);
    if (str_starts_with($url,'//')) $url='https:'.$url;
    if (str_starts_with($url,'http://')) $url='https://'.substr($url,7);
    $id=PostEmbeds::video($url);
    return $id===''?'':'https://youtu.be/'.$id;
}
function importedVideoSpacing(string $text): string {
    // Video wrappers can add several empty lines. Avoid altering other text.
    $pattern='~(?:^|\n)[\t \r\n]*+(https://youtu\.be/[A-Za-z0-9_-]{11})(?=[ \t]*(?:\r?\n|$))[\t \r\n]*~';
    return trim(preg_replace($pattern,"\n\n$1\n\n",$text)??$text);
}
function importedVideoMarkup(string $html,bool $markQuotes=true): string {
    if (stripos($html,'youtu')===false || strlen($html)>1000000 || !class_exists(DOMDocument::class)
        || str_contains($html,str_repeat(chr(96),3)) || str_contains($html,'‵‵‵')) return $html;
    $dom=new DOMDocument();
    if (!$dom->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>',
        LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) return $html;
    $xpath=new DOMXPath($dom);
    $changed=false;
    $nodes=$xpath->query('//*[self::iframe or self::object or self::embed or self::oembed or self::a or @data-embed-src or @data-og-user_text]');
    foreach ($nodes as $node) {
        if (!$node->parentNode) continue;
        $quoted=false;
        for ($p=$node->parentNode;$p;$p=$p->parentNode) {
            if ($p->nodeName==='blockquote') $quoted=true;
            if (in_array($p->nodeName,['pre','code','script','style','template','noscript','svg','textarea','object'],true)) continue 2;
        }
        $name=$node->nodeName;
        $attrs=match($name) {
            'a'=>['href'],'object'=>['data'],'oembed'=>['url'],
            'iframe','embed'=>['src','data-src','data-embed-src'],
            default=>['data-embed-src','data-og-user_text']
        };
        $url='';
        foreach ($attrs as $attr) if (($url=importedVideoUrl($node->getAttribute($attr)))!=='') break;
        if ($url==='') continue;
        if (!in_array($name,['iframe','object','embed','oembed'],true)) {
            // Retain labelled prose and let the embedded child handle wrappers.
            $label=trim($node->textContent);
            if (($label!=='' && importedVideoUrl($label)!==$url) || $node->getElementsByTagName('*')->length) continue;
        }
        $block=$dom->createElement('div');
        $block->appendChild($dom->createTextNode("\n".($quoted && $markQuotes?'> ':'').$url));
        $node->parentNode->replaceChild($block,$node);
        $changed=true;
    }
    if (!$changed) return $html;
    $body=$dom->getElementsByTagName('body')->item(0);
    if (!$body) return $html;
    $out='';
    foreach ($body->childNodes as $child) $out.=$dom->saveHTML($child);
    return $out;
}

// Translate editor HTML to the same bounded text syntax as the post editor.
// Source indentation is HTML whitespace. Only real breaks and blocks add lines.
function importedDownloadText(string $html,bool $videos=true): string {
    return importedEditorText($html,$videos,false);
}

// Keep only quoted text and display labels. Do not resolve user or post IDs
// from an old citation. The original may now be private or anonymized.
function importedQuoteText(DOMElement $node,string $body,string $citation): string {
    $body=trim(preg_replace('/\n{3,}/',"\n\n",preg_replace('/ *\n */',"\n",$body)));
    if ($citation==='') {
        $name=trim($node->getAttribute('data-cite'));
        if ($name!=='' && $name===trim($node->getAttribute('data-ipsquote-username'))
            && preg_match('/^[\pL\pM\pN ._()\-]{1,80}$/uD',$name)) $citation=$name.':';
    }
    if ($citation!=='') $body=$citation.($body!==''?"\n".$body:'');
    return $body===''?'':"\n\n> ".str_replace("\n","\n> ",$body)."\n\n";
}

function importedEditorText(string $html,bool $videos,bool $discussion): string {
    if ($videos) $html=importedVideoMarkup($html,!$discussion);
    if (!$discussion && !preg_match('~<(?:p|br|div|li|h[1-6]|strong|b|pre|span|a|img|iframe)\b~i',$html)) return plain($html);
    if (!class_exists(DOMDocument::class)) return previousPostText($html,false);
    $dom=new DOMDocument();
    if (!$dom->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>',
        LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) return previousPostText($html,false);
    $pre=[];
    $visit=static function(DOMNode $node,int $depth=0,int $quotes=0) use(&$visit,&$pre,$discussion):string {
        if ($node instanceof DOMText) return preg_replace('/[ \r\n\t\f\x{a0}]+/u',' ',str_replace("\x1a",'',$node->data))??'';
        if (!$node instanceof DOMElement) return '';
        $tag=strtolower($node->tagName);
        if (in_array($tag,['script','style','object','template','svg','head','noscript'],true)) return '';
        if ($depth>80) return preg_replace('/\s+/u',' ',str_replace("\x1a",'',$node->textContent))??'';
        $quote=$discussion && $tag==='blockquote' && !$node->hasAttribute('data-ipsspoiler');
        if ($tag==='br') return "\n";
        if ($tag==='pre') {
            // Preserve whitespace in this example only, independently of
            // the prose, lists and quotes elsewhere in the same message.
            if ($discussion) {
                foreach (iterator_to_array($node->getElementsByTagName('br')) as $br)
                    $br->parentNode->replaceChild($node->ownerDocument->createTextNode("\n"),$br);
                if ($quotes) return "\n".$node->textContent."\n";
            }
            $key="\x1a".count($pre)."\x1a";
            $fence=str_contains($node->textContent,'‵‵‵')?'```':'‵‵‵';
            $pre[$key]=$fence."\n".trim($node->textContent,"\r\n")."\n".$fence;
            return "\n\n".$key."\n\n";
        }
        if ($tag==='img') {
            $alt=trim($node->getAttribute('alt'));
            return preg_match('/^[^<>\/\\\\\r\n]{1,48}$/uD',$alt) && !preg_match('/\.(?:png|jpe?g|gif|webp)/i',$alt)?$alt:'';
        }
        $s='';$index=1;$citation='';
        foreach ($node->childNodes as $child) {
            if ($quote && $citation==='' && $child instanceof DOMElement &&
                preg_match('/(?:^|\s)ipsQuote_citation(?:\s|$)/i',$child->getAttribute('class'))) {
                $citation=trim(preg_replace('/\s+/u',' ',str_replace("\x1a",'',$child->textContent))??'');
                continue;
            }
            $part=$visit($child,$depth+1,$quotes+(int)$quote);
            if ($child->nodeName==='li') {
                $marker=$tag==='ol'?$index++.'. ':'- ';
                $part="\n".(PostEmbeds::video(trim($part))!==''?'':$marker).trim($part)."\n";
            }
            $s.=$part;
        }
        if ($quote) return importedQuoteText($node,$s,$citation);
        $label=trim($s);
        if ($tag==='iframe' || $tag==='a') {
            // An unsupported player may still contain a human-readable
            // fallback. Keep those words, never its src or embedded markup.
            if ($discussion && $tag==='iframe') return $label===''?'':"\n\n".$label."\n\n";
            $url=trim($node->getAttribute($tag==='a'?'href':'src'));
            if (strlen($url)<=2048 && preg_match('~^https?://~i',$url) && filter_var($url,FILTER_VALIDATE_URL)
                && parse_url($url,PHP_URL_USER)===null && !str_contains($url,'\\')) {
                if ($tag==='iframe') return "\n\n".$url."\n\n";
                if (!$label || $label===$url) return $url;
                if (mb_strlen($label)<=300 && strpbrk($label,"[]\n")===false) return '['.$label.']('.$url.')';
                return $label.' ('.$url.')';
            }
            return $tag==='iframe'?'':$s;
        }
        if ($label==='') return $s;
        if (in_array($tag,['p','div','blockquote','ul','ol','section','h1','h2','h3','h4','h5','h6'],true)) {
            if ($tag==='ul' || $tag==='ol') $label=preg_replace('/\n[ \n]*\n/',"\n",$label);
            return "\n\n".$label."\n\n";
        }
        $mark=match ($tag) {'b','strong'=>'**','em','i'=>'*','u'=>'++',default=>''};
        if ($mark && !str_contains($label,"\n") && !str_contains($label,$mark) && strlen($label)<=2048) {
            return ($s[0]===' '?' ':'').$mark.$label.$mark.(str_ends_with($s,' ')?' ':'');
        }
        return $s;
    };
    $text=$visit($dom->documentElement);
    unset($visit);
    $text=preg_replace('/ *\n */',"\n",preg_replace('/ +/',' ',$text));
    if ($discussion) $text=preg_replace('/^(>(?: >)*)$/m','$1 ',$text);
    $text=preg_replace('/\n{3,}/',"\n\n",trim($text));
    return $pre?strtr($text,$pre):$text;
}

// Parse editor HTML structurally. Plain exports, literal fenced examples
// and oversized input retain the conservative text-only conversion.
function importedPostText(string $html,bool $videos=true): string {
    if (strlen($html)<=1000000 && preg_match('~<(?:blockquote|ul|ol|li|div|p|br)\b~i',$html)
        && !str_contains($html,'```') && !str_contains($html,'‵‵‵')) {
        return importedEditorText($html,$videos,true);
    }
    return previousPostText($html,$videos);
}

// The old projection is needed to distinguish untouched imports from edits.
function previousPostText(string $html,bool $videos=true): string {
    if ($videos && stripos($html,'youtu')!==false) {
        $changed=importedVideoMarkup($html);
        if ($changed!==$html) {
            $s=previousPostText($changed,false);
            return importedVideoSpacing($s);
        }
    }
    if (!preg_match('~<p(?:\s|>)~i',$html) || preg_match('~<(?:pre|code|textarea)\b|```|‵‵‵~i',$html)) return plain($html);
    $s=preg_replace('~</p\s*>\s*<p(?:\s[^>]*)?>~i',"</p>\n<p>",$html);
    $s=preg_replace('~(<(?:p|br)\b[^>]*>)[ \t]*\R[ \t]*~i','$1',$s);
    $s=preg_replace('~\R[ \t]*(?=</p\s*>)~i','',$s);
    $s=preg_replace('~(?:<p\b[^>]*>(?:\s|&nbsp;|<br\s*/?>)*</p>\s*)+~i','',$s);
    return plain($s);
}

// Reconcile only the visible posts on this page. Original HTML never reaches
// the browser. Edits, removed text and posts without an exact match win.
function resolveImportedLayouts(array $candidate,array $boards): array {
    $slots=implode(',',array_fill(0,count($candidate),'?'));
    $out=[];$targets=[];
    foreach (rows("SELECT local_id,original FROM legacy WHERE kind='posts' AND local_id IN ($slots)",array_keys($candidate)) as $r) {
        $id=(int)$r['local_id'];
        $old=json_decode($r['original'],true);
        $html=$old['content']??$old['body']??null;
        if (!is_string($html) || !str_contains($html,'<') || strlen($html)>1000000) continue;
        $text=importedPostText($html);
        if ($candidate[$id]!==$text && $candidate[$id]!==plain($html) && $candidate[$id]!==previousPostText($html)) continue;
        $out[$id]=['text'=>$text];
        // Resolve a trailing internal topic reference by its source ID. Never
        // take a redirect URL from stored markup or expose a restricted title.
        if (preg_match('~<a\s+href=["\']<___base_url___>/topic/([1-9][0-9]{0,17})(?:-[^/"\'<>?#]*)?/?["\'][^>]*>([^<>]{1,150})</a>\s*</p>\s*$~iD',$html,$m)) {
            $label=plain($m[2]);
            if ($label!=='' && str_ends_with($text,"\n".$label)) $targets[$m[1]][$id]=$label;
        }
    }
    if ($targets) {
        $slots=implode(',',array_fill(0,count($targets),'?'));
        foreach (rows("SELECT l.source_id,t.id,t.board FROM legacy l JOIN topics t ON t.id=l.local_id
            WHERE l.kind='topics' AND l.source_id IN ($slots) AND t.hidden=0",array_map('strval',array_keys($targets))) as $t) {
            if (!isset($boards[$t['board']])) continue;
            foreach ($targets[$t['source_id']] as $id=>$label) {
                $out[$id]=['text'=>rtrim(substr($out[$id]['text'],0,-strlen($label))),'label'=>$label,'target'=>(int)$t['id']];
            }
        }
    }
    return $out;
}
function rejectSecrets(array $r): void {
    foreach ($r as $k=>$v) {
        ensure(!preg_match('/^(password|pass_?hash|members_pass_(hash|salt)|api_?key|access_?token|secret|salt|passwordHash)$/iD',(string)$k),'Remove secrets from the export before importing.');
        if (is_array($v)) rejectSecrets($v);
    }
}
final class Migrator {
    private const ORDER=['groups','members','forums','topics','posts','reactions','follows','boardFollows','bookmarks','attachments','conversations','messages','participants','collections','downloads','media','sitePages','menuItems','history'];
    private array $report=[];
    private array $parents=[];
    private string $dir;
    private array $collectionParents=[];
    private array $unavailableTeams=[];
    private int $nextTeam=0;
    private int $highestTeam=0;
    public function __construct(private readonly ?int $ownerSource=null) {}
    private function mapped(string $kind,mixed $ref,bool $optional=false): ?int {
        $id=asId($ref);
        if (!$id && $optional) return null;
        $n=value('SELECT local_id FROM legacy WHERE kind=? AND source_id=?',[$kind,(string)$id]);
        ensure($n!==false && $n!==null,"Missing $kind reference $id.");
        return (int)$n;
    }
    private function remember(string $kind,string $id,?int $local,array $r): void {
        add('legacy',['kind'=>$kind,'source_id'=>$id,'local_id'=>$local,'original'=>json_encode($r,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]);
    }
    private function person(mixed $ref): array {
        $user=$this->mapped('members',$ref,true);
        return ['author'=>$user,'guest'=>$user?null:((is_array($ref)?$ref['name']??null:null)?:'Guest')];
    }
    private function user(array $r,int $id): int {
        $name=trim($r['name']??'')?:"Member $id";
        if ($this->ownerSource!==null && $id===$this->ownerSource) {
            // Bind references as they are inserted. The installed login, MFA,
            // password and administrator role never come from the archive.
            $owner=one("SELECT email FROM users WHERE id=1 AND role='admin' AND blocked=0");
            ensure($owner && validName($name) && empty($r['banned']) && empty($r['validating']) && empty($r['spammer'])
                && emailFor(trim((string)($r['email']??'')))===emailFor($owner['email']),'Installer account no longer matches.',409);
            query('UPDATE users SET name=?,joined=?,listed=0,reputation=? WHERE id=1',
                [$name,stamp($r['joined']??0),(int)($r['reputationPoints']??0)]);
            if (!empty($r['lastLogin'])) {
                $login=stamp($r['lastLogin']);
                if ($login>0 && $login<=time()) query('UPDATE users SET last_login=? WHERE id=1 AND last_login<?',[$login,$login]);
            }
            $user=1;
        } else {
            $user=$this->newMember($r,$id,$name);
        }
        $groups=$r['secondaryGroups']??[];
        if (isset($r['primaryGroup'])) array_unshift($groups,$r['primaryGroup']);
        foreach ($groups as $group) {
            $team=$this->mapped('groups',$group);
            query('INSERT OR IGNORE INTO membership(user,team,main) VALUES(?,?,?)',[$user,$team,(int)(asId($group)===asId($r['primaryGroup']??0))]);
        }
        return $user;
    }
    private function newMember(array $r,int $id,string $name): int {
        if (value('SELECT 1 FROM users WHERE name=?',[$name])) {
            $name.=' [import '.$id.']';
            while (value('SELECT 1 FROM users WHERE name=?',[$name])) $name.='-';
            $this->warn('renamed members');
        }
        $mail=strtolower(trim($r['email']??''));
        if (!filter_var($mail,FILTER_VALIDATE_EMAIL) || value('SELECT 1 FROM users WHERE email=?',[$mail])) {
            $mail=null;
            $this->warn('accounts needing email review');
        }
        return add('users',[
            'name'=>$name,'email'=>$mail,'joined'=>stamp($r['joined']??0),'seen'=>isset($r['lastActivity'])?stamp($r['lastActivity']):0,
            'last_login'=>!empty($r['lastLogin'])?max(0,stamp($r['lastLogin'])):0,
            'blocked'=>(int)(!empty($r['banned'])||!empty($r['validating'])||!empty($r['spammer'])),
            'listed'=>0,'reputation'=>(int)($r['reputationPoints']??0),'bio'=>plain($r['bio']??'')
        ]);
    }
    private function warn(string $message): void {
        $this->report['review'][$message]=1+($this->report['review'][$message]??0);
    }
    private function prepareTeams(): void {
        $this->nextTeam=$this->highestTeam=0;
        $this->unavailableTeams=array_fill_keys(array_column(rows('SELECT id FROM teams'),'id'),true);
        // Do not inherit an orphaned policy or an older import's identity.
        foreach (rows("SELECT local_id FROM legacy WHERE kind='groups'") as $row)
            $this->unavailableTeams[(int)$row['local_id']]=true;
        foreach (rows("SELECT name FROM settings WHERE name LIKE 'group_%'") as $row)
            if (preg_match('/^group_(?:attachment|quota)_([1-9][0-9]*)$/D',$row['name'],$m))
                $this->unavailableTeams[(int)$m[1]]=true;
    }
    private function insertTeam(int $id,string $name): int {
        global $db;
        // Keep ordinary source IDs, but never let a backup exhaust an identity
        // column. PostgreSQL reservations are separately bounded below.
        $limit=isPgsql($db)?1_000_000:4_294_967_295;
        if ($id>$limit || isset($this->unavailableTeams[$id])) {
            if (!$this->nextTeam) {
                // Reserve later groups too, so a collision cannot displace a
                // perfectly usable source ID further down the same snapshot.
                $this->nextTeam=1;
                foreach (readLines($this->dir.'/groups.jsonl') as $group) {
                    $source=asId($group['id']??null);
                    if ($source<=$limit) $this->nextTeam=max($this->nextTeam,$source+1);
                }
            }
            while (isset($this->unavailableTeams[$this->nextTeam])) ++$this->nextTeam;
            $id=$this->nextTeam++;
        }
        query('INSERT INTO teams(id,name) VALUES(?,?)',[$id,$name]);
        $this->highestTeam=max($this->highestTeam,$id);
        return $id;
    }
    private function reserveTeamSequence(): void {
        global $db;
        if (!$this->highestTeam || !isPgsql($db)) return;
        // Explicit PostgreSQL identities do not advance their default sequence.
        // Consume only missing numbers, without resetting or rewinding it.
        $used=(int)value("SELECT nextval(pg_get_serial_sequence('teams','id'))");
        if ($used<$this->highestTeam) {
            $used=(int)value("SELECT MAX(nextval(pg_get_serial_sequence('teams','id')))
                FROM generate_series(1,CAST(? AS INTEGER))",[$this->highestTeam-$used]);
        }
        ensure($used>=$this->highestTeam,'Could not reserve imported group numbers.',500);
    }
    private function reaction(int $post,mixed $member,string $label): void {
        $user=$this->mapped('members',$member,true);
        // Older databases can contain multiple historical ratings for one person and post.
        // Keep every original row in legacy and show only the final rating in the live UI.
        if ($user) {
            if (value('SELECT 1 FROM reactions WHERE post=? AND user=?',[$post,$user])) $this->warn('repeated ratings retained in history');
            query('INSERT OR REPLACE INTO reactions(post,user,label) VALUES(?,?,?)',[$post,$user,$label]);
        }
        else $this->warn('anonymous reactions in archive only');
    }
    private function row(string $kind,array $r,int $line): void {
        rejectSecrets($r);
        $id=asId($r['id']??null);
        $link=in_array($kind,['reactions','follows','boardFollows','bookmarks','participants'],true);
        ensure($id>0 || $link,"Missing $kind ID.");
        $local=null;
        switch ($kind) {
            case 'groups':
                $local=$this->insertTeam($id,$r['name']);
                GroupLimitImport::apply($local,$r,$this->report);
                break;
            case 'members':
                $local=$this->user($r,$id); break;
            case 'forums':
                $local=add('boards',['name'=>$r['name'],'kind'=>$r['type']??'discussions','description'=>plain($r['description']??''),
                    'readonly'=>(int)($r['readonly']??false),'position'=>$r['position']??$line,'destination'=>$r['redirectUrl']??null]);
                $this->parents[$local]=$r['parentId']??$r['parent']??null;
                if (isset($r['acl'])) {
                    $acl=$r['acl'];
                    add('source_acl',['board'=>$local,'visible'=>$acl['visible']??null,'readable'=>$acl['readable']??null,
                        'topics'=>$acl['topics']??null,'replies'=>$acl['replies']??null,'restricted'=>(int)($acl['restricted']??1)]);
                }
                break;
            case 'topics':
                $first=$r['firstPost']??[];
                $created=stamp($first['date']??$r['date']??0);
                $tags=array_unique(array_filter(array_merge([$r['prefix']??null],$r['tags']??[]),'is_string'));
                $local=add('topics',$this->person($first['author']??$r['author']??null)+[
                    'title'=>$r['title'],'board'=>$this->mapped('forums',$r['forum']??$r['forum_id']??null),
                    'created'=>$created,'updated'=>$created,'views'=>(int)($r['views']??0),'tags'=>implode(', ',$tags),
                    'locked'=>(int)!empty($r['locked']),'pinned'=>(int)!empty($r['pinned']),'hidden'=>(int)!empty($r['hidden']),
                    'featured'=>(int)!empty($r['featured']),'archived'=>(int)!empty($r['archived']),
                    'poll'=>isset($r['poll'])?json_encode($r['poll'],JSON_THROW_ON_ERROR):null
                ]);
                break;
            case 'posts':
                $body=importedPostText($r['content']??$r['body']??throw new Problem('Missing post body.'));
                $local=add('posts',$this->person($r['author']??null)+[
                    'topic'=>$this->mapped('topics',$r['item_id']??$r['topic']??$r['topic_id']??null),'body'=>$body,
                    'created'=>stamp($r['date']),'hidden'=>(int)!empty($r['hidden']),'edited'=>isset($r['edited'])?stamp($r['edited']):null
                ]);
                foreach ($r['reactions']??[] as $mid=>$reaction) {
                    $this->reaction($local,$reaction['member']??$mid,(string)($reaction['title']??$reaction[0]??'Like'));
                }
                if (preg_match('~<img\b|data-fileid|data-fileext|/uploads/|<video\b~i',$r['content']??'')) $this->warn('posts with media references to reconcile');
                break;
            case 'reactions':
                $this->reaction($this->mapped('posts',$r['post']),$r['member'],$r['title']??'Like'); break;
            case 'boardFollows':
                add('board_follows',['board'=>$this->mapped('forums',$r['forum']),'user'=>$this->mapped('members',$r['member'])]); break;
            case 'follows': case 'bookmarks':
                if (!query("INSERT OR IGNORE INTO $kind(topic,user) VALUES(?,?)",[$this->mapped('topics',$r['topic']),$this->mapped('members',$r['member'])])->rowCount()) $this->warn('duplicate subscriptions');
                break;
            case 'attachments':
                $root=realpath($this->dir.'/files');
                $path=realpath($this->dir.'/files/'.$r['path']);
                ensure($root && $path && str_starts_with($root,$this->dir.DIRECTORY_SEPARATOR) && str_starts_with($path,$root.DIRECTORY_SEPARATOR) && is_file($path),'Attachment outside files/ or missing.');
                ensure(hash_equals($r['sha256'],hash_file('sha256',$path)),'Attachment checksum mismatch.');
                $stream=fopen($path,'rb');
                try {$local=putObject('post',$this->mapped('posts',$r['post']),$r['name'],$stream,filesize($path),$r['sha256']);}
                finally {fclose($stream);}
                break;
            case 'conversations':
                $local=add('threads',['title'=>$r['title'],'updated'=>stamp($r['date'])]);
                $members=$r['participants']??[];
                foreach ($members as $member) add('participants',['thread'=>$local,'user'=>$this->mapped('members',$member)]);
                if (isset($r['content'])) add('messages',['thread'=>$local,'author'=>$this->mapped('members',$r['author']??null,true),'body'=>importedPostText($r['content'],false),'created'=>stamp($r['date'])]);
                break;
            case 'messages':
                $local=add('messages',['thread'=>$this->mapped('conversations',$r['conversation']??$r['item_id']),'author'=>$this->mapped('members',$r['author']??null,true),'body'=>importedPostText($r['content'],false),'created'=>stamp($r['date'])]);break;
            case 'participants':
                add('participants',['thread'=>$this->mapped('conversations',$r['conversation']),'user'=>$this->mapped('members',$r['member']),'seen'=>(int)($r['seen']??false)]); break;
            case 'collections':
                $local=add('collections',['name'=>$r['name'],'description'=>plain($r['description']??'')]);
                $this->collectionParents[$local]=$r['parent']??null;
                break;
            case 'downloads':
                $local=add('downloads',['collection'=>$this->mapped('collections',$r['collection']),'title'=>$r['title'],
                    'description'=>importedDownloadText($r['content']),'author'=>$this->mapped('members',$r['author']??null,true),
                    'topic'=>$this->mapped('topics',$r['topic']??null,true),'created'=>stamp($r['created']),'updated'=>stamp($r['updated']),
                    'version'=>$r['version']??null,'hits'=>max(0,(int)($r['hits']??0)),'views'=>max(0,(int)($r['views']??0)),
                    'hidden'=>(int)!empty($r['hidden']),'paid'=>(int)!empty($r['paid'])]);
                if (in_array($r['pinned']??null,[true,1,'1'],true)) configure('download_pin_'.$local,'1');
                if (in_array($r['featured']??null,[true,1,'1'],true)) configure('download_feature_'.$local,'1');
                break;
            case 'media':
                $key=$r['kind'];
                ensure(in_array($r['root']??null,$key==='download'?['uploads','downloads','screenshots']:['uploads'],true),
                    'Invalid imported media library.');
                ensure(is_string($r['path']??null) && $r['path']!=='' &&
                    !preg_match('~[\x00-\x1f:\\\\]|(^|/)\.{0,2}(/|$)~',$r['path']),'Invalid relative file path.');
                $entity=match($key){'post'=>'posts','message'=>'messages','avatar'=>'members','download'=>'downloads',default=>throw new Problem('Unsupported association.')};
                $size=max(0,(int)$r['bytes']);
                $filename=trim(preg_replace('/[\x00-\x1f\x7f]/','',basename(str_replace('\\','/',$r['name']))))?:'download';
                $local=add('files',[$key=>$this->mapped($entity,$r['parent']),'name'=>$filename,'bytes'=>$size]);
                add('media',['file'=>$local,'root'=>$r['root'],'relative_path'=>$r['path'],'expected'=>$size]);
                break;
            case 'sitePages':
                $local=stagePage($r);break;
            case 'menuItems':
                $local=stageMenuItem($r);break;
            case 'history':
                if ($r['dataset']==='calendar_events' && is_array($r['data'])) importEvent($r['data']);
                add('history',['dataset'=>$r['dataset'],'item'=>(string)$r['item'],'metadata'=>json_encode($r['data'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
                return;
        }
        $this->remember($kind,$link?"row-$line":(string)$id,$local,$r);
    }
    private function finish(string $source): void {
        if ($n=linkMenuParents()) $this->report['review']['menu parents requiring review']=$n;
        foreach ($this->collectionParents as $local=>$ref)
            query('UPDATE collections SET parent=? WHERE id=?',[$this->mapped('collections',$ref,true),$local]);
        ensure(count(collectionsFor(['role'=>'admin']))===(int)value('SELECT count(*) FROM collections'),'Invalid download category hierarchy.');
        foreach ($this->parents as $local=>$ref) {
            $parent=asId($ref)>0?$this->mapped('forums',$ref):null;
            query('UPDATE boards SET parent=? WHERE id=?',[$parent,$local]);
        }
        $redirects=[];
        foreach (query("SELECT local_id,original FROM legacy WHERE kind='topics'") as $row) {
            $r=json_decode($row['original'],true,128,JSON_THROW_ON_ERROR);
            $topic=$row['local_id'];
            $answer=$this->mapped('posts',$r['bestAnswer']??null,true);
            if ($answer) ensure(value('SELECT 1 FROM posts WHERE id=? AND topic=?',[$answer,$topic]),'Answer belongs to another topic.');
            $first=one('SELECT * FROM posts WHERE topic=? ORDER BY created,id LIMIT 1',[$topic]);
            // Invision can leave a postless move marker in the old forum.
            // Keep its source record only if the exact destination has posts.
            if (!$first && $source==='mysql-backup' && !empty($r['hidden']) && !isset($r['firstPost']['id'])
                && is_string($r['movedTo']??null) && preg_match('/^([1-9][0-9]*)&([1-9][0-9]*)$/D',$r['movedTo'],$target)
                && value("SELECT 1 FROM legacy l JOIN topics t ON t.id=l.local_id
                    JOIN legacy b ON b.local_id=t.board AND b.kind='forums'
                    WHERE l.kind='topics' AND l.source_id=? AND b.source_id=?
                    AND EXISTS(SELECT 1 FROM posts p WHERE p.topic=t.id)",[$target[1],$target[2]])) {
                $redirects[]=$topic;
                continue;
            }
            ensure($first,'Missing posts for topic '.$r['id']);
            if (isset($r['firstPost']['id'])) ensure(value('SELECT 1 FROM posts WHERE id=? AND topic=?',[$this->mapped('posts',$r['firstPost']),$topic]),'Missing first post.');
            if (isset($r['posts']) && (int)$r['posts']!==(int)value('SELECT COUNT(*) FROM posts WHERE topic=?',[$topic])) $this->warn('topic counts differ from API totals');
            query('UPDATE topics SET answer=?,created=?,author=COALESCE(author,?),guest=CASE WHEN author IS NULL THEN ? ELSE guest END WHERE id=?',
                [$answer,$first['created'],$first['author'],$first['guest'],$topic]);
            updateTopic($topic);
        }
        foreach ($redirects as $topic) {
            query("UPDATE legacy SET local_id=NULL WHERE kind='topics' AND local_id=?",[$topic]);
            query('DELETE FROM topics WHERE id=? AND hidden=1',[$topic]);
            $this->warn('postless topic redirects retained in migration records only');
        }
        query('UPDATE threads SET updated=COALESCE((SELECT MAX(created) FROM messages WHERE thread=threads.id),updated)');
        $pending=value('SELECT COUNT(*) FROM threads WHERE NOT EXISTS(SELECT 1 FROM participants WHERE thread=threads.id)');
        if ($pending) $this->report['review']['conversations sealed without participants']=$pending;
        if (value("SELECT 1 FROM history WHERE dataset='core_clubs' LIMIT 1")) {
            require_once __DIR__.'/ClubImport.php';
            $this->report['clubs']=stageImportedClubs();
        }
        if (value("SELECT 1 FROM history WHERE dataset IN ('downloads_comments','downloads_reviews','calendar_event_comments') LIMIT 1")) {
            require_once __DIR__.'/Feedback.php';
            $this->report['feedback']=stageImportedFeedback();
        }
        if (value('SELECT 1 FROM topics WHERE poll IS NOT NULL LIMIT 1')) {
            require_once __DIR__.'/Participation.php';
            $this->report['polls']=stagePolls();
        }
        verifyDatabase();
    }
    public function run(string $dir,bool $preview=true,?callable $beforeImport=null,?callable $afterImport=null): array {
        ensure($dir!=='' && is_file($dir.'/manifest.json'),'Missing manifest.json.');
        $this->dir=realpath($dir);
        $json=file_get_contents($dir.'/manifest.json');
        $m=json_decode($json,true,32,JSON_THROW_ON_ERROR);
        $versions=match($m['source']??'') {'phpbb'=>[3],'xenforo','smf'=>[2],'mybb'=>[1],default=>[4,5]};
        ensure(($m['format']??0)===1 && in_array($m['version']??null,$versions,true) && is_string($m['source']??null) && trim($m['source'])!=='','Invalid manifest or unsupported source.');
        $files=$m['files']??[];
        ensure(!array_diff(['groups','members','forums','topics','posts'],array_keys($files)) && !array_diff(array_keys($files),self::ORDER),'Missing required collections or unsupported collection.');
        $digest=hash('sha256',$json);
        $this->parents=[];
        $this->collectionParents=[];
        $this->report=['version'=>$m['version'],'rows'=>[],'review'=>[],
            'groupLimits'=>GroupLimitImport::summary()];
        return atomic(function() use($m,$files,$digest,$beforeImport,$afterImport,$preview) {
            // The administrator may lose access while a large snapshot is being prepared.
            if ($beforeImport) $beforeImport($digest);
            if ($existing=one('SELECT * FROM imports')) {
                ensure(hash_equals($existing['digest'],$digest),'A different snapshot is installed. Start with a fresh staging database.');
                return ['status'=>'already imported'];
            }
            ensure(!value('SELECT COUNT(*) FROM boards') && value('SELECT COUNT(*) FROM users')===1,'Use a fresh installation with only its original administrator.');
            foreach (self::ORDER as $kind) {
                if (!isset($files[$kind])) continue;
                if (class_exists('ImportJobs',false)) ImportJobs::progress('Processing '.$kind,0,(int)$files[$kind]['rows']);
                $path=$this->dir.'/'.$kind.'.jsonl';
                ensure(is_file($path) && !is_link($path) && hash_file('sha256',$path)===($files[$kind]['sha256']??null),"Bad checksum or missing $kind.");
                if ($kind==='groups') $this->prepareTeams();
                $count=0;
                foreach (readLines($path) as $n=>$row) {
                    try {$this->row($kind,$row,$n);}
                    catch (Throwable $e) {throw new Problem("$kind line $n: ".$e->getMessage(),422,$e);}
                    $count++;
                    if ($count%1000===0 && class_exists('ImportJobs',false)) ImportJobs::progress('Processing '.$kind,$count,(int)$files[$kind]['rows']);
                }
                ensure(($files[$kind]['rows']??null)===$count && hash_file('sha256',$path)===$files[$kind]['sha256'],"Count mismatch or changed $kind.");
                // SMF can create additional local access teams in its preview
                // callback too. Reserve their sequence before that callback.
                if ($kind==='groups' && (!$preview || $afterImport)) $this->reserveTeamSequence();
                $this->report['rows'][$kind]=$count;
            }
            if (class_exists('ImportJobs',false)) ImportJobs::progress('Verifying database');
            $this->finish($m['source']);
            add('imports',['source'=>$m['source'],'version'=>$m['version'],'digest'=>$digest,'completed'=>time()]);
            if ($m['source']==='mysql-backup' && isset($m['inputSha256'])) {
                ensure(is_string($m['inputSha256']) && preg_match('/^[a-f0-9]{64}$/D',$m['inputSha256']) &&
                    is_string($m['prefix']??null) && preg_match('/^[A-Za-z0-9_]*$/D',$m['prefix']),
                    'Invalid SQL backup identity.');
                configure('mysql_import_digest',$m['inputSha256']);
                configure('mysql_import_prefix',$m['prefix']);
            }
            if (in_array($m['source'],['mybb','phpbb','smf','xenforo'],true) && isset($m['inputSha256'])) {
                ensure(is_string($m['inputSha256']) && preg_match('/^[a-f0-9]{64}$/D',$m['inputSha256'])
                    && is_string($m['prefix']??null) && preg_match('/^[A-Za-z0-9_]*$/D',$m['prefix']),
                    'Invalid forum backup identity.');
                add('import_password_sources',['source'=>$m['source'],'digest'=>$m['inputSha256'],'prefix'=>$m['prefix']]);
            }
            if ($afterImport) $this->report['extras']=$afterImport();
            return $this->report;
        },$preview);
    }
}
