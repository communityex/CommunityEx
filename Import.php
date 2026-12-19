<?php
declare(strict_types=1);
require_once __DIR__.'/Content.php';
require_once __DIR__.'/Events.php';
require_once __DIR__.'/GroupLimitImport.php';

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

// A source editor can pretty-print a single paragraph over many lines. Strip
// indentation at markup boundaries only. Plain text and code keep their layout.
function importedPostText(string $html): string {
    if (!preg_match('~<p(?:\s|>)~i',$html) || preg_match('~<(?:pre|code|textarea)\b|```|‵‵‵~i',$html)) return plain($html);
    $s=preg_replace('~</p\s*>\s*<p(?:\s[^>]*)?>~i',"</p>\n<p>",$html);
    $s=preg_replace('~(<(?:p|br)\b[^>]*>)[ \t]*\R[ \t]*~i','$1',$s);
    $s=preg_replace('~\R[ \t]*(?=</p\s*>)~i','',$s);
    $s=preg_replace('~(?:<p\b[^>]*>(?:\s|&nbsp;|<br\s*/?>)*</p>\s*)+~i','',$s);
    return plain($s);
}

// Reconcile only the visible posts on this page. Original HTML never reaches
// the browser. Edits, removed text and posts without an exact match win.
function importedLayouts(array $posts,array $boards): array {
    $candidate=[];
    foreach ($posts as $p) {
        if (preg_match('~(?:\r?\n){3,}\t|\n\n\t|(?:^|\n)View the full article\s*$~',$p['body'])) $candidate[$p['id']]=$p['body'];
    }
    if (!$candidate) return [];
    $slots=implode(',',array_fill(0,count($candidate),'?'));
    $out=[];$targets=[];
    foreach (rows("SELECT local_id,original FROM legacy WHERE kind='posts' AND local_id IN ($slots)",array_keys($candidate)) as $r) {
        $id=(int)$r['local_id'];
        $old=json_decode($r['original'],true);
        $html=$old['content']??$old['body']??null;
        if (!is_string($html) || !str_contains($html,'<') || strlen($html)>1000000) continue;
        $text=importedPostText($html);
        if ($candidate[$id]!==$text && $candidate[$id]!==plain($html)) continue;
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
        $user=add('users',[
            'name'=>$name,'email'=>$mail,'joined'=>stamp($r['joined']??0),'seen'=>isset($r['lastActivity'])?stamp($r['lastActivity']):0,
            'blocked'=>(int)(!empty($r['banned'])||!empty($r['validating'])||!empty($r['spammer'])),
            'listed'=>0,'reputation'=>(int)($r['reputationPoints']??0),'bio'=>plain($r['bio']??'')
        ]);
        $groups=$r['secondaryGroups']??[];
        if (isset($r['primaryGroup'])) array_unshift($groups,$r['primaryGroup']);
        foreach ($groups as $group) {
            $team=$this->mapped('groups',$group);
            query('INSERT OR IGNORE INTO membership(user,team,main) VALUES(?,?,?)',[$user,$team,(int)(asId($group)===asId($r['primaryGroup']??0))]);
        }
        return $user;
    }
    private function warn(string $message): void {
        $this->report['review'][$message]=1+($this->report['review'][$message]??0);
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
                $local=add('teams',['name'=>$r['name']]);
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
                if (isset($r['content'])) add('messages',['thread'=>$local,'author'=>$this->mapped('members',$r['author']??null,true),'body'=>plain($r['content']),'created'=>stamp($r['date'])]);
                break;
            case 'messages':
                $local=add('messages',['thread'=>$this->mapped('conversations',$r['conversation']??$r['item_id']),'author'=>$this->mapped('members',$r['author']??null,true),'body'=>plain($r['content']),'created'=>stamp($r['date'])]);break;
            case 'participants':
                add('participants',['thread'=>$this->mapped('conversations',$r['conversation']),'user'=>$this->mapped('members',$r['member']),'seen'=>(int)($r['seen']??false)]); break;
            case 'collections':
                $local=add('collections',['name'=>$r['name'],'description'=>plain($r['description']??'')]);
                $this->collectionParents[$local]=$r['parent']??null;
                break;
            case 'downloads':
                $local=add('downloads',['collection'=>$this->mapped('collections',$r['collection']),'title'=>$r['title'],
                    'description'=>plain($r['content']),'author'=>$this->mapped('members',$r['author']??null,true),
                    'topic'=>$this->mapped('topics',$r['topic']??null,true),'created'=>stamp($r['created']),'updated'=>stamp($r['updated']),
                    'version'=>$r['version']??null,'hits'=>(int)($r['hits']??0),'hidden'=>(int)!empty($r['hidden']),'paid'=>(int)!empty($r['paid'])]);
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
    private function finish(): void {
        if ($n=linkMenuParents()) $this->report['review']['menu parents requiring review']=$n;
        foreach ($this->collectionParents as $local=>$ref)
            query('UPDATE collections SET parent=? WHERE id=?',[$this->mapped('collections',$ref,true),$local]);
        ensure(count(collectionsFor(['role'=>'admin']))===(int)value('SELECT count(*) FROM collections'),'Invalid download category hierarchy.');
        foreach ($this->parents as $local=>$ref) {
            $parent=asId($ref)>0?$this->mapped('forums',$ref):null;
            query('UPDATE boards SET parent=? WHERE id=?',[$parent,$local]);
        }
        foreach (query("SELECT local_id,original FROM legacy WHERE kind='topics'") as $row) {
            $r=json_decode($row['original'],true,128,JSON_THROW_ON_ERROR);
            $topic=$row['local_id'];
            $answer=$this->mapped('posts',$r['bestAnswer']??null,true);
            if ($answer) ensure(value('SELECT 1 FROM posts WHERE id=? AND topic=?',[$answer,$topic]),'Answer belongs to another topic.');
            $first=one('SELECT * FROM posts WHERE topic=? ORDER BY created,id LIMIT 1',[$topic]);
            ensure($first,'Missing posts for topic '.$r['id']);
            if (isset($r['firstPost']['id'])) ensure(value('SELECT 1 FROM posts WHERE id=? AND topic=?',[$this->mapped('posts',$r['firstPost']),$topic]),'Missing first post.');
            if (isset($r['posts']) && (int)$r['posts']!==(int)value('SELECT COUNT(*) FROM posts WHERE topic=?',[$topic])) $this->warn('topic counts differ from API totals');
            query('UPDATE topics SET answer=?,created=?,author=COALESCE(author,?),guest=CASE WHEN author IS NULL THEN ? ELSE guest END WHERE id=?',
                [$answer,$first['created'],$first['author'],$first['guest'],$topic]);
            updateTopic($topic);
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
    public function run(string $dir,bool $preview=true,?callable $beforeImport=null): array {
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
        return atomic(function() use($m,$files,$digest,$beforeImport) {
            // The administrator may lose access while a large snapshot is being prepared.
            if ($beforeImport) $beforeImport($digest);
            if ($existing=one('SELECT * FROM imports')) {
                ensure(hash_equals($existing['digest'],$digest),'A different snapshot is installed. Start with a fresh staging database.');
                return ['status'=>'already imported'];
            }
            ensure(!value('SELECT COUNT(*) FROM boards') && value('SELECT COUNT(*) FROM users')===1,'Use a fresh installation with only its original administrator.');
            foreach (self::ORDER as $kind) {
                if (!isset($files[$kind])) continue;
                $path=$this->dir.'/'.$kind.'.jsonl';
                ensure(is_file($path) && !is_link($path) && hash_file('sha256',$path)===($files[$kind]['sha256']??null),"Bad checksum or missing $kind.");
                $count=0;
                foreach (readLines($path) as $n=>$row) {
                    try {$this->row($kind,$row,$n);}
                    catch (Throwable $e) {throw new Problem("$kind line $n: ".$e->getMessage(),422,$e);}
                    $count++;
                }
                ensure(($files[$kind]['rows']??null)===$count && hash_file('sha256',$path)===$files[$kind]['sha256'],"Count mismatch or changed $kind.");
                $this->report['rows'][$kind]=$count;
            }
            $this->finish();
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
            return $this->report;
        },$preview);
    }
}
