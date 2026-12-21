<?php
declare(strict_types=1);

/**
 * SimplePortal stores its pages separately from its sidebar blocks. Stage
 * static pages and literal anchor lists only. Never retain or run templates,
 * PHP, game payloads, search forms, styles or embedded objects from the source.
 */
final class SmfPages {
    private array $blocks=[],$links=[],$pages=[],$publicFormat=[],$seenBlocks=[];
    private ?string $digest=null;
    private ?bool $allowGuests=null;

    public function setting(string $name,mixed $value): void {
        // Missing, conflicting and duplicated source settings all fail closed.
        if ($name==='allow_guestAccess') $this->allowGuests=$this->allowGuests===null && (string)$value==='1';
    }
    private int $budget=8388608,$skipped=0;
    private const ACTIONS=['forum'=>'forums','gallery'=>'gallery','downloads'=>'downloads','calendar'=>'calendar'];

    private static function id(mixed $v): int {
        return preg_match('/^[1-9][0-9]{0,9}$/D',(string)$v)?(int)$v:0;
    }

    private static function label(string $raw): string {
        $s=trim(preg_replace('/\s+/u',' ',strip_tags(html_entity_decode($raw,ENT_QUOTES|ENT_HTML5,'UTF-8')))??'');
        return preg_match('~^[\pL\pN][\pL\pM\pN .,_&!?()\'’-]{0,99}$~uD',$s)?$s:'';
    }

    private static function destination(string $link): ?array {
        // An archived widget may wrap a static SMF query in a script URL
        // placeholder. Only accept this exact placeholder, never expressions.
        if (preg_match('~^\x27,\s*\$scripturl,\s*\x27(\?[^\'"]*)?$~D',$link,$m)) {
            if (!isset($m[1])) return ['homepage',''];
            $link=$m[1];
        }
        if (str_starts_with($link,'index.php?')) $link=substr($link,9);
        if (preg_match('~^\?action=game&game=([a-z0-9][a-z0-9_-]{0,47})$~D',$link,$m)) return ['game',$m[1]];
        if (preg_match('~^\?board=([1-9][0-9]{0,9})(?:\.0)?$~D',$link,$m)) return ['board',$m[1]];
        if (preg_match('~^\?action=([a-z]+)$~D',$link,$m) && isset(self::ACTIONS[$m[1]])) return [self::ACTIONS[$m[1]],''];
        // Only plain HTTPS destinations are clickable. No credentials or query tokens.
        if (!preg_match('~^(https?)://([a-z0-9.-]{3,253})(/[a-z0-9/_.-]{0,512})?$~iD',$link,$m)
            || !filter_var($m[2],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
            || !preg_match('~\.[a-z]{2,63}$~iD',$m[2]) || str_contains($link,'..')
            || preg_match('~\.(?:localhost|internal|local|home|localdomain|lan|test|invalid|example|onion)$~iD',$m[2])) return null;
        return $m[1]==='https'?['external',$link]:['label',''];
    }

    private static function anchors(string $source): array {
        if (strlen($source)>131072) return [];
        $html=html_entity_decode($source,ENT_QUOTES|ENT_HTML5,'UTF-8');
        $html=preg_replace('~<(script|style|object|iframe|template|form)\b[^>]*>.*?</\1\s*>~is','',$html)??'';
        $found=[];
        preg_match_all('~<a\s+([^<>]{1,1500})>([^<>]*(?:<[^<>]{1,500}>[^<>]*){0,8})</a\s*>~isU',$html,$matches,PREG_SET_ORDER);
        foreach ($matches as [, $attrs,$text]) {
            if (count($found)>=100) break;
            if (!preg_match('~(?:^|\s)href\s*=\s*(["\'])(.{1,900}?)\1(?:\s|$)~is',$attrs,$url)) continue;
            $dest=self::destination($url[2]);
            $title=self::label($text);
            if ($dest && $title!=='') $found[]=[$dest[0],$dest[1],$title];
        }
        return $found;
    }

    /**
     * A useful draft may contain a few recoverable links. Publishing it needs
     * stronger evidence: consume the entire block, including the delimiters,
     * and verify that every rendered label and destination is accounted for.
     * No PHP is parsed by the runtime or executed.
     */
    private static function publicList(string $source,array $links): string {
        if (!$links || strlen($source)>131072 || !mb_check_encoding($source,'UTF-8')) return '';
        $text=html_entity_decode($source,ENT_QUOTES|ENT_HTML5,'UTF-8');
        // SimplePortal can store escaped source. Reject partial or repeated
        // encodings that would change the meaning of markup during decoding.
        if ($text!==$source && htmlspecialchars($text,ENT_QUOTES|ENT_HTML401,'UTF-8')!==$source) return '';
        $text=trim($text," \t\r\n");
        $php=preg_match('~\A(?:global\s+(\$settings(?:\s*,\s*\$scripturl)?|\$scripturl)\s*;\s*)?echo\s+\x27(.*)\x27\s*;\z~s',$text,$outer);
        $globals=$outer[1]??'';
        if ($php) $text=$outer[2];
        // Only a script URL in href and an images directory in the discarded
        // icon are allowed to interrupt the one literal string.
        $anchor=<<<'REGEX'
            ~\G<a(?:\s+target="_blank")?\s+href="((?:\x27,\s*\$scripturl,\s*\x27)?[^\x27"<>$\\]{0,900})">(<img border="0" src="\x27,\s*\$settings\[\x27images_url\x27\],\s*\x27/[a-zA-Z0-9_-]{1,80}\.png" width="[1-9][0-9]{0,3}" height="[1-9][0-9]{0,3}"><br>)?([^\x27"<>$\\]{1,200})</a>~
            REGEX;
        $offset=$n=0;$inside=false;$start=0;
        while ($offset<strlen($text)) {
            $offset+=strspn($text," \t\r\n",$offset);
            if ($offset===strlen($text)) break;
            if (!$inside && preg_match('~\G<p(?: align="center")?>~',$text,$m,0,$offset)) {
                $inside=true;$start=$n;
            } elseif ($inside && $n>$start && preg_match('~\G</p>~',$text,$m,0,$offset)) {
                $inside=false;
            } elseif ($n && preg_match('~\G<br\s*/?>~',$text,$m,0,$offset)) {
                // An ordinary separator cannot carry attributes or style.
            } elseif (preg_match($anchor,$text,$m,0,$offset)) {
                if ((str_contains($m[1],'$') && !str_contains($globals,'$scripturl'))
                    || ($m[2]!=='' && !str_contains($globals,'$settings'))) return '';
                $target=self::destination($m[1]);
                $label=self::label($m[3]);
                if (!$target || trim($m[3])!==$label || ($links[$n]??null)!==[$target[0],$target[1],$label]) return '';
                $n++;
            } else return '';
            $offset+=strlen($m[0]);
        }
        return (!$inside && $n===count($links))?($php?'sp_php':'sp_html'):'';
    }

    private static function guest(array $r,string $key): bool {
        return (string)($r[$key]??'')==='1' && (string)($r['permission_set']??'')==='0'
            && preg_match('/^(?:-1|0|[1-9][0-9]{0,9})(?:,(?:-1|0|[1-9][0-9]{0,9}))*$/D',(string)($r['groups_allowed']??''))
            && in_array('-1',explode(',',(string)($r['groups_allowed']??'')),true)
            && isset($r['groups_denied'],$r['display_custom']) && trim((string)$r['groups_denied'])===''
            && trim((string)$r['display_custom'])==='' && in_array($r['display']??'', ['sportal','all'],true);
    }

    public function reader(string $table,string $prefix): ?Closure {
        if (!str_starts_with($table,$prefix)) return null;
        $type=substr($table,strlen($prefix));
        if (!in_array($type,['sp_pages','sp_blocks','sp_parameters'],true)) return null;
        return function(array $row)use($type): void {
            ensure($this->digest===null,'SimplePortal content already prepared.');
            $page=$type==='sp_pages';
            $id=self::id($row[$page?'id_page':'id_block']??null);
            if (!$id || ($type==='sp_parameters' && ($row['variable']??null)!=='content')) return;
            $this->budget-=512+strlen((string)($row['body']??$row['value']??''));
            ensure($this->budget>=0,'SimplePortal metadata exceeds the import budget.');
            if ($type==='sp_parameters') {
                ensure(!isset($this->links[$id]),'Duplicate SimplePortal block content.');
                $source=(string)($row['value']??'');
                $this->links[$id]=self::anchors($source);
                $this->publicFormat[$id]=self::publicList($source,$this->links[$id]);
                return;
            }
            if (!$page) {
                ensure(!isset($this->seenBlocks[$id]),'Duplicate SimplePortal block.');
                $this->seenBlocks[$id]=true;
            }
            $title=self::label((string)($row[$page?'title':'label']??''));
            $kind=strtolower((string)($row['type']??''));
            if ($title==='') {$this->skipped++;return;}
            if (!$page) {
                if (!in_array($kind,['sp_html','sp_php'],true) || (string)($row['state']??'')!=='1') {
                    $this->skipped++;
                    return;
                }
                $this->blocks[$id]=['title'=>$title,'type'=>$kind,
                    'guest'=>self::guest($row,'state') && trim((string)$row['label'])===$title,
                    'members'=>in_array('0',explode(',',(string)($row['groups_allowed']??'')),true)];
                return;
            }
            if (!in_array($kind,['html','bbc','bbcode'],true)) {$this->skipped++;return;}
            $text=html_entity_decode((string)($row['body']??''),ENT_QUOTES|ENT_HTML5,'UTF-8');
            if (strlen($text)>100000 || preg_match('~<\?|<(?:script|object|iframe|style|embed|form)\b|(?:https?:)?//|@~i',$text)) {
                $this->skipped++;
                return;
            }
            $body=trim(strip_tags(preg_replace('~<(?:br\b[^>]*|/p|/li|/div)\s*>~i',"\n",$text)??''));
            if ($body==='') {$this->skipped++;return;}
            ensure(!isset($this->pages[$id]),'Duplicate SimplePortal page.');
            $this->pages[$id]=compact('title','body');
        };
    }

    public function prepare(?string $root,?string $inputSha256=null): string {
        ensure($this->digest===null,'SimplePortal content already prepared.');
        // No filesystem reads are needed. In particular, a games folder does
        // not authorize importing or embedding its old executable files.
        $this->links=array_intersect_key($this->links,$this->blocks);
        foreach ($this->blocks as $id=>$block) {
            if (($this->publicFormat[$id]??'')!==$block['type']) $this->blocks[$id]['guest']=false;
        }
        return $this->digest=hash('sha256',($inputSha256??'').json_encode([$this->allowGuests,$this->blocks,$this->links,$this->pages],JSON_THROW_ON_ERROR));
    }

    private static function remember(string $kind,int $id,int $local,array $meta=[]): void {
        add('legacy',['kind'=>$kind,'source_id'=>(string)$id,'local_id'=>$local,
            'original'=>json_encode($meta+['id'=>$id],JSON_THROW_ON_ERROR)]);
    }

    /** Only sanitized, guest-visible portal lists can be published automatically. */
    public function save(bool $apply): array {
        global $db;
        require_once __DIR__.'/Content.php';
        require_once __DIR__.'/Blocks.php';
        ensure($this->digest!==null && $db->inTransaction(),'Prepare SimplePortal inside an import workflow.');
        $out=['pages'=>0,'blocks'=>0,'menus'=>0,'links'=>0,'games'=>0,'labelsOnly'=>0,'skipped'=>$this->skipped,'alreadyImported'=>0];
        if (setting('smf_portal_import')!=='') {$out['alreadyImported']=1;return $out;}
        if (!$this->pages && !$this->blocks) return $out;
        $layout=blockLayout();
        $next=$layout?max(array_column($layout,'id'))+1:1;
        foreach ($this->pages as $id=>$row) {
            $page=stagePage($row+['id'=>$id,'slug'=>$row['title']]);
            self::remember('smfPortalPages',$id,$page);
            $out['pages']++;
        }
        foreach ($this->blocks as $id=>$block) {
            $lines=$games=[];
            foreach ($this->links[$id]??[] as [$kind,$target,$label]) {
                if ($kind==='external') {
                    $lines[]='- ['.$label.']('.$target.')';
                    $out['links']++;
                } elseif ($kind==='game') {
                    if (isset($games[$target])) continue;
                    $games[$target]=$label;
                    $lines[]='- '.$label;
                    $out['games']++;
                } elseif ($kind==='label') {
                    $lines[]='- '.$label;
                    $out['labelsOnly']++;
                } else {
                    if ($kind==='board' && !value("SELECT 1 FROM legacy l JOIN boards b ON b.id=l.local_id
                        WHERE l.kind='forums' AND l.source_id=? AND b.kind<>'category'",[$target])) {
                        $out['skipped']++;
                        continue;
                    }
                    stageMenuItem(['kind'=>$kind,'target'=>$target,'label'=>$label,'position'=>$out['menus']+1]);
                    $out['menus']++;
                }
            }
            if (!$lines) continue;
            $body=implode("\n",$lines);
            $plain=$lines;
            if ($games) array_unshift($plain,'Game titles from the original arcade. No game player is installed here.','');
            $page=stagePage(['id'=>$id,'title'=>$block['title'],'slug'=>$block['title'],'body'=>implode("\n",$plain)]);
            $out['pages']++;
            $visible=$this->allowGuests===true && $block['guest'];
            $meta=['guest'=>$visible,'games'=>$games];
            if ($layout!==null && count($layout)<BLOCK_LIMIT && $next<=2147483647 && mb_strlen($body)<=4000) {
                $layout[]=['id'=>$next,'kind'=>'text','title'=>$block['title'],'body'=>$body,'format'=>'text',
                    'enabled'=>$visible,'audience'=>$visible?($block['members']?'everyone':'guests'):'admin','placement'=>'bottom'];
                $meta['block']=$next++;
                $out['blocks']++;
            }
            self::remember('smfPortalBlocks',$id,$page,$meta);
        }
        if ($out['blocks']) {
            configure('sidebar_blocks',json_encode($layout,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
            ensure(blockLayout()!==null,'Invalid imported SimplePortal sidebar.');
            configure('sidebar_revision',(string)((int)setting('sidebar_revision','1')+1));
        }
        if ($apply && ($out['pages'] || $out['menus'])) configure('smf_portal_import',$this->digest);
        return $out;
    }
}