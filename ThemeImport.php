<?php
declare(strict_types=1);
require_once __DIR__.'/Themes.php';
require_once __DIR__.'/Appearance.php';

/**
 * Translate design data from an administrator's theme export. No extraction,
 * template engine, external requests or imported CSS in the resulting theme.
 */
final class ThemeDesignReader {
    private const PACKAGE=8388608, TEXT=4194304, IMAGE=2097152;
    private const KEYS=[
        'base'=>['base','page','pagebg','pagebackground','body','bodybg','bodybackground','background','background1','backgroundpage','backgroundbody','sitebackground','canvas'],
        'paper'=>['paper','card','cardbg','cardbackground','panel','panelbackground','boxbackground','areabackground','contentbackground','background2','backgroundcard','surface','surface1','widgetbackground'],
        'ink'=>['ink','text','text1','textprimary','primarytext','bodytext','bodyfont','foreground','foreground1','fontcolor'],
        'accent'=>['accent','link','links','linktext','textlink','hyperlink','linknormal','primarylink'],
        'button'=>['button','buttons','buttonprimary','primarybutton','buttonprimarybackground','primarybuttonbackground','buttonbackground','primary','brand','brandprimary','action'],
        'radius'=>['radius','borderradius','cardradius','boxradius','rounding','radius1'],
        'width'=>['width','maxwidth','pagewidth','sitewidth','containerwidth','contentwidth','layoutwidth','layoutmaxwidth','containermaxwidth','wrapwidth'],
        'font'=>['font','fontfamily','bodyfontfamily','textfont','fontstack','fontbody'],
        'density'=>['density','layoutdensity','spacing','contentdensity'],
        'font_size'=>['fontsize','bodyfontsize'],
        'line_height'=>['lineheight','bodylineheight'],
        'button_radius'=>['buttonradius','buttonborderradius'],
        'avatar_radius'=>['avatarradius','avatarborderradius'],
        'logo'=>['logo','sitelogo','headerlogo','brandlogo','logoimage','logofile','artlogo'],
        'banner'=>['banner','masthead','cover','bannerimage','headerimage','headerbackground','headerbanner','sitebanner','coverimage','artbanner']
    ];
    private const SKIP=['script','scripts','javascript','js','php','template','templates','html','hooks','plugins','extensions','code','markup'];
    private array $values=[], $vars=[], $images=[], $refs=[], $ignored=[], $adjustments=[];
    private string $name='';
    private int $nodes=0;

    public static function inspect(string $file,string $extension): array {
        $ext=strtolower($extension);
        ensure(in_array($ext,['zip','json','xml','css'],true),'Choose a theme ZIP, JSON, XML or CSS file.');
        ensure(!str_contains($file,'://') && !str_starts_with(str_replace('\\','/',$file),'//') && is_file($file)
            && !is_link($file) && filesize($file)>0 && filesize($file)<=self::PACKAGE,'The theme must be a local file up to 8 MiB.');
        $reader=new self();
        if ($ext==='zip') $reader->zip($file);
        else {
            ensure(filesize($file)<=self::TEXT,'A settings file must be 4 MiB or smaller.');
            $data=@file_get_contents($file,false,null,0,self::TEXT+1);
            ensure(is_string($data),'Could not read the upload.');
            $reader->data($ext,$data);
        }
        return $reader->result();
    }

    private static function pathOK(string $name): bool {
        return $name!=='' && strlen($name)<=300 && mb_check_encoding($name,'UTF-8')
            && !preg_match('~[\x00-\x1f\x7f:\\\\%?#]|(?:^|/)\.{0,2}(?:/|$)~',$name);
    }
    private function zip(string $file): void {
        ensure(class_exists(ZipArchive::class),'ZIP support is unavailable. Upload the XML, JSON or CSS settings file instead.');
        $zip=new ZipArchive();
        ensure(@$zip->open($file,ZipArchive::RDONLY|ZipArchive::CHECKCONS)===true,'Cannot read this theme archive.');
        try {
            ensure($zip->numFiles<=300,'The archive has too many entries.');
            $seen=$settings=$images=[];
            $total=0;
            for ($i=0;$i<$zip->numFiles;$i++) {
                $s=$zip->statIndex($i);
                ensure($s!==false,'Cannot inspect the theme archive.');
                $name=$s['name'];
                $dir=str_ends_with($name,'/');
                $path=mb_strtolower($dir?substr($name,0,-1):$name);
                ensure(self::pathOK($path) && !isset($seen[$path]),'Unsafe or duplicate archive path.');
                $seen[$path]=true;
                ensure($zip->getExternalAttributesIndex($i,$os,$attr) &&
                    ($os!==ZipArchive::OPSYS_UNIX || in_array(($attr>>16)&0170000,[0,0040000,0100000],true)),
                    'Archive links and special files are unsupported.');
                ensure(($s['encryption_method']??0)===0 && in_array($s['comp_method'],[0,8],true),'Use an unencrypted, standard ZIP.');
                $size=$s['size'];
                $total+=$size;
                ensure($size>=0 && $total<=24*1024*1024 && $size<=max(1048576,150*$s['comp_size']),'Archive expansion limit exceeded.');
                if ($dir) continue;
                $ext=pathinfo($path,PATHINFO_EXTENSION);
                // Exclude executable and template paths before opening any member.
                if (preg_match('~(?:^|/)(?:templates?|hooks?|scripts?|plugins?|extensions?|__macosx)(?:/|$)|\.(?:php\d*|phtml|phar|js|html?|tpl|inc)(?:\.|/|$)~i',$path)) {
                    $this->ignored['other']=true;
                } elseif (in_array($ext,['css','xml','json'],true)) {
                    $settings[]=[$i,$s,$ext];
                } elseif (in_array($ext,['png','jpeg','jpg','gif','webp','svg'],true)) {
                    $images[$path]=[$i,$s,$ext];
                } else $this->ignored['other']=true;
            }
            // Explicit settings win over defaults from stylesheets.
            usort($settings,static fn($a,$b)=>($a[2]!=='css')<=>($b[2]!=='css'));
            foreach ($settings as [$i,$s,$ext]) {
                $this->data($ext,self::memberBytes($zip,$i,$s,self::TEXT));
            }
            $candidates=[];
            foreach ($images as $path=>[$i,$s,$ext]) {
                $stem=pathinfo($path,PATHINFO_FILENAME);
                $key=self::key($stem,'light')[0];
                foreach (['logo','banner'] as $slot) {
                    $ref=$this->refs[$slot]??'';
                    $rank=$ref && ($ref===$path || str_ends_with($path,'/'.$ref))?3:($stem===$slot?2:($key===$slot?1:0));
                    if ($rank>($candidates[$slot][0]??0)) $candidates[$slot]=[$rank,$i,$s,$ext];
                }
            }
            foreach ($candidates as $slot=>[, $i,$s,$ext]) {
                if (isset($this->images[$slot])) continue;
                $bytes=self::memberBytes($zip,$i,$s,self::IMAGE);
                $mime=match($ext){'svg'=>'svg+xml','jpg'=>'jpeg',default=>$ext};
                $this->images[$slot]=artwork('data:image/'.$mime.';base64,'.base64_encode($bytes));
            }
        } finally { $zip->close(); }
    }
    private static function memberBytes(ZipArchive $zip,int $i,array $s,int $limit): string {
        ensure($s['size']<=$limit,'A theme settings file exceeds 4 MiB or an image exceeds 2 MiB.');
        $fp=@$zip->getStreamIndex($i);
        ensure(is_resource($fp),'Could not open an archive entry.');
        try { $bytes=@stream_get_contents($fp,$limit+1); } finally { fclose($fp); }
        ensure(is_string($bytes) && strlen($bytes)===$s['size'] && crc32($bytes)===$s['crc'],'An archive entry is corrupt.');
        return $bytes;
    }
    private static function token(string $key): string {
        return strlen($key)>128?'':strtolower(preg_replace('/[^a-z0-9]/i','',$key));
    }
    private static function key(string $name,string $mode): array {
        $name=preg_replace('/^--(?:i[-_]|ips[-_])?/i','',$name);
        $key=self::token($name);
        $key=preg_replace('/^(?:ips|theme|setting|design)+/','',$key);
        if (preg_match('/^(light|dark)|(?:light|dark)$/',$key,$m)) {
            $mode=$m[0];
            $key=preg_replace('/^(light|dark)|(?:light|dark)$/','',$key);
        }
        $key=preg_replace('/^(?:colors?|colours?)|(?:colors?|colours?)$/','',$key);
        foreach (self::KEYS as $target=>$aliases) {
            if (in_array($key,$aliases,true)) return [$target,$mode];
        }
        return ['',$mode];
    }
    private function accept(string $name,mixed $value,string $mode): void {
        if (!is_string($value) && !is_int($value)) return;
        $raw=trim((string)$value);
        if ($raw==='') return;
        [$key,$mode]=self::key($name,$mode);
        if ($key==='logo' || $key==='banner') {
            if (str_starts_with($raw,'data:image/')) $this->images[$key]=artwork($raw);
            elseif (self::pathOK($raw)) $this->refs[$key]=mb_strtolower($raw);
            else $this->ignored['external']=true;
        } elseif ($key!=='' && strlen($raw)<=200) {
            $this->values[isset(PALETTE_SWATCHES[$key])?$mode:'options'][$key]=$raw;
        }
    }
    private function title(mixed $name): void {
        if (is_string($name) && trim($name)!=='' && mb_strlen($name)<=60 && !preg_match('/[\p{C}<>]/u',$name)) $this->name=trim($name);
    }
    private function data(string $ext,string $data): void {
        ensure(strlen($data)<=self::TEXT && mb_check_encoding($data,'UTF-8') && !str_contains($data,"\0"),'Use UTF-8 theme settings.');
        if (str_starts_with($data,"\xef\xbb\xbf")) $data=substr($data,3);
        if ($ext==='css') {$this->css($data);return;}
        if ($ext==='xml') {$this->xml($data);return;}
        ensure(substr_count($data,',')+substr_count($data,'[')+substr_count($data,'{')<40000,'Too many theme settings.');
        try { $object=json_decode($data,true,24,JSON_THROW_ON_ERROR); }
        catch (JsonException) {throw new Problem('Invalid or overly nested theme JSON.');}
        ensure(is_array($object),'Expected theme settings in JSON.');
        $this->json($object,'light','',true);
    }
    private function json(array $obj,string $mode,string $inherited,bool $root=false): void {
        if ($root) $this->title($obj['name']??$obj['title']??'');
        $field=$obj['key']??$obj['setting_key']??$obj['settingKey']??($root?null:($obj['name']??null));
        if (!is_string($field)) $field=$inherited;
        if (in_array($obj['mode']??'',['dark','light'],true)) $mode=$obj['mode'];
        foreach ($obj as $key=>$v) {
            ensure(++$this->nodes<=40000,'Too many theme settings.');
            $tag=self::token((string)$key);
            if (in_array($tag,self::SKIP,true)) {$this->ignored['other']=true;continue;}
            $variant=match($tag){'dark','darkmode','darkvalue','valuedark'=>'dark','light','lightmode','lightvalue','valuelight'=>'light',default=>$mode};
            $next=in_array($tag,['value','default','settingvalue','defaultvalue','light','dark','lightvalue','darkvalue','valuedark','valuelight'],true)?$field:(string)$key;
            if (is_array($v)) {
                if (array_is_list($v) && count($v)===3 && count(array_filter($v,'is_int'))===3) $this->accept($next,implode(',',$v),$variant);
                else $this->json($v,$variant,$next,$tag==='theme' || $tag==='metadata');
            } elseif (is_string($v) && in_array($tag,['css','stylesheet','customcss'],true)) $this->css($v,$variant);
            else $this->accept($next,$v,$variant);
        }
    }

    private function xml(string $data): void {
        ensure(class_exists(XMLReader::class),'XML support is unavailable. Upload JSON or CSS instead.');
        ensure(!preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b|<\?(?!xml\s)/i',$data)
            && !preg_match('/<\?xml[^?]*encoding\s*=\s*["\x27](?!utf-8["\x27])/i',$data),
            'Use UTF-8 XML without external entities, document types or processing instructions.');
        $old=libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader=new XMLReader();
        $stack=[];
        try {
            ensure($reader->XML($data,'UTF-8',LIBXML_NONET|(defined('LIBXML_NO_XXE')?LIBXML_NO_XXE:0)),'Invalid theme XML.');
            foreach ([XMLReader::LOADDTD,XMLReader::SUBST_ENTITIES,XMLReader::VALIDATE] as $flag) $reader->setParserProperty($flag,false);
            while ($reader->read()) {
                ensure(++$this->nodes<=40000 && $reader->depth<24 && $reader->attributeCount<50,'Too many nested XML settings.');
                $depth=$reader->depth;
                if ($reader->nodeType===XMLReader::ELEMENT) {
                    $tag=self::token($reader->localName);
                    $parent=$stack[$depth-1]??[];
                    $attrs=[];
                    $empty=$reader->isEmptyElement;
                    if ($reader->moveToFirstAttribute()) {
                        do {$attrs[self::token($reader->localName)]=$reader->value;} while ($reader->moveToNextAttribute());
                        $reader->moveToElement();
                    }
                    $skip=($parent['skip']??false) || in_array($tag,self::SKIP,true);
                    if ($skip) $this->ignored['other']=true;
                    if ($depth===0) $this->title($attrs['name']??$attrs['title']??'');
                    $mode=match(strtolower($attrs['mode']??$attrs['scheme']??$tag)){
                        'dark','darkmode','darkvalue','valuedark'=>'dark',
                        'light','lightmode','lightvalue','valuelight'=>'light',
                        default=>$parent['mode']??'light'
                    };
                    $key=$attrs['key']??$attrs['settingkey']??$attrs['name']??$attrs['id']??$tag;
                    if (in_array($tag,['default','value','settingvalue','light','dark','darkvalue','lightvalue'],true)) $key=$parent['key']??$key;
                    $stack[$depth]=compact('tag','key','mode','skip','attrs')+['text'=>''];
                    if (!$empty) continue;
                } elseif (in_array($reader->nodeType,[XMLReader::TEXT,XMLReader::CDATA],true)) {
                    if ($depth>0 && !$stack[$depth-1]['skip']) $stack[$depth-1]['text'].=$reader->value;
                    continue;
                } elseif ($reader->nodeType!==XMLReader::END_ELEMENT) continue;
                $item=$stack[$depth];
                unset($stack[$depth]);
                if ($item['skip']) continue;
                $tag=$item['tag'];$attrs=$item['attrs'];$key=$item['key'];$mode=$item['mode'];
                $value=trim($attrs['value']??$attrs['default']??$attrs['settingvalue']??$item['text']);
                if ($tag==='key' && $depth>0) $stack[$depth-1]['key']=$value;
                if ($depth===1 && in_array($tag,['name','title'],true)) $this->title($value);
                if (in_array($tag,['css','customcss','stylesheet'],true)) $this->css($value,$mode);
                elseif (in_array($tag,['resource','image','asset'],true) && preg_match('/(?:^|\/)(logo|banner)\.(png|gif|webp|jpe?g|svg)$/iD',$key,$m)) {
                    $ext=strtolower($m[2]);
                    $mime=match($ext){'svg'=>'svg+xml','jpg'=>'jpeg',default=>$ext};
                    if (strtolower($attrs['encoding']??'base64')==='base64' && preg_match('/^[a-z0-9+\/=\s]+$/iD',$value)) {
                        $this->accept($m[1],'data:image/'.$mime.';base64,'.preg_replace('/\s+/','',$value),$mode);
                    }
                } else $this->accept($key,$value,$mode);
                foreach (['dark','light','darkvalue','lightvalue','valuedark','valuelight'] as $variant) {
                    if (isset($attrs[$variant])) $this->accept($key,$attrs[$variant],str_contains($variant,'dark')?'dark':'light');
                }
            }
            ensure(!libxml_get_errors() && !$stack,'Invalid theme XML.');
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }
    }

    // Read custom-property declarations only. Selectors affect light/dark
    // grouping, but no declaration, selector or URL survives as a stylesheet.
    private function css(string $css,string $mode='light'): void {
        ensure(substr_count($css,';')+substr_count($css,'{')+substr_count($css,'}')<=40000,'Too many CSS declarations.');
        $css=preg_replace('~/\*.*?\*/~s','',$css);
        ensure(is_string($css),'Invalid stylesheet.');
        $modes=[];
        $start=0;
        while ($start<strlen($css)) {
            $end=$start+strcspn($css,'{};',$start);
            $part=trim(substr($css,$start,$end-$start));
            $delimiter=$css[$end]??'';
            $start=$end+1;
            if ($delimiter==='{') {
                ensure(count($modes)<24,'Excessively nested CSS.');
                $modes[]=$mode;
                if (preg_match('/(?:^|[^a-z])(dark|light)(?:[^a-z]|$)/i',$part,$m)) $mode=strtolower($m[1]);
                continue;
            }
            if (preg_match('/^(--[\w-]{1,100})\s*:\s*([^{};]{1,200})$/D',$part,$m)) {
                $name=$m[1];
                $v=trim(preg_replace('/\s*!important$/i','',$m[2]));
                if (count($this->vars[$mode]??[])<1500) $this->vars[$mode][$name]=$v;
                $this->accept($name,$v,$mode);
            }
            if ($delimiter==='}' && $modes) $mode=array_pop($modes);
        }
    }
    private function resolve(string $value,string $mode): string {
        for ($i=0;$i<8;$i++) {
            if (!preg_match('/^var\(\s*(--[\w-]+)\s*(?:,\s*(#[a-f0-9]{3,6}))?\s*\)$/iD',$value,$m)) break;
            $value=$this->vars[$mode][$m[1]]??$this->vars['light'][$m[1]]??$m[2]??'';
        }
        return $value;
    }
    private static function color(string $v): ?string {
        if (preg_match('/^#([a-f0-9]{6})(?:ff)?$/iD',$v,$m)) return '#'.strtolower($m[1]);
        if (preg_match('/^#[a-f0-9]{3}$/iD',$v)) return strtolower('#'.$v[1].$v[1].$v[2].$v[2].$v[3].$v[3]);
        if (preg_match('/^(?:rgb\(\s*)?([0-9]{1,3})[,\s]+([0-9]{1,3})[,\s]+([0-9]{1,3})(?:\s*\))?$/iD',$v,$m)
            && max((int)$m[1],(int)$m[2],(int)$m[3])<=255) return sprintf('#%02x%02x%02x',$m[1],$m[2],$m[3]);
        if (preg_match('/^(?:hsl\(\s*)?(\d{1,3})[,\s]+(\d{1,3})%[,\s]+(\d{1,3})%(?:\s*\))?$/iD',$v,$m)
            && $m[1]<=360 && $m[2]<=100 && $m[3]<=100) {
            $h=$m[1]/30;$l=$m[3]/100;$a=$m[2]/100*min($l,1-$l);
            $hex='#';
            foreach ([0,8,4] as $n) {
                $k=fmod($n+$h,12);
                $hex.=sprintf('%02x',(int)round(255*($l-$a*max(-1,min($k-3,9-$k,1)))));
            }
            return $hex;
        }
        return null;
    }
    private function result(): array {
        $palette=palettePresets()['Iris'];
        $mapped=[];
        foreach (['light','dark'] as $mode) {
            foreach ($this->values[$mode]??[] as $key=>$v) {
                $color=self::color($this->resolve($v,$mode));
                if (!$color) {$this->ignored['unsupported']=true;continue;}
                $palette[$mode][$key]=$color;
                $mapped[]=$mode.'.'.$key;
            }
            $c=&$palette[$mode];
            // Preserve the imported surfaces when possible. If their contrast
            // requirements conflict, use a single surface before adjusting text.
            $ratio=static fn(string $fg,array $c)=>min(paletteContrast($fg,$c['base']),paletteContrast($fg,$c['paper']));
            if (max($ratio('#ffffff',$c),$ratio('#000000',$c))<4.5) {
                $c['paper']=$c['base'];
                $this->adjustments[]=$mode.'.paper';
            }
            foreach (['ink','accent'] as $key) {
                if ($ratio($c[$key],$c)>=4.5) continue;
                $toward=$ratio('#ffffff',$c)>$ratio('#000000',$c)?'#ffffff':'#000000';
                for ($i=1;$i<=100;$i++) {
                    $candidate=paletteMix($c[$key],$toward,$i);
                    if ($ratio($candidate,$c)>=4.5) {$c[$key]=$candidate;break;}
                }
                $this->adjustments[]=$mode.'.'.$key;
            }
            unset($c);
        }
        foreach ($this->values['options']??[] as $key=>$value) {
            $v=strtolower($this->resolve($value,'light'));
            if ($key==='font') {
                $v=trim(explode(',',$v)[0]," \t\"'");
                $v=match($v){
                    'system-ui','arial','segoe ui','sans-serif','helvetica','inter','roboto'=>'system',
                    'trebuchet ms'=>'humanist','georgia','cambria','times new roman'=>'serif','ui-rounded'=>'rounded',default=>$v
                };
                if (!isset(PALETTE_FONTS[$v]) || $v==='default') continue;
            } elseif ($key==='density') {
                if (!isset(PALETTE_DENSITY[$v]) || $v==='default') continue;
            } else {
                if (!isset(PALETTE_DIMENSIONS[$key])) continue;
                [$min,$max,$unit]=PALETTE_DIMENSIONS[$key];
                $format=$unit==='percent'?'/^(\d{1,3})%?$/D':'/^(\d{1,4})(?:px)?$/D';
                if (!preg_match($format,$v,$m)) continue;
                $v=(int)$m[1];
                if ($v<$min || $v>$max) continue;
            }
            $palette[$key]=$v;
            $mapped[]=$key;
        }
        if (array_diff_key($this->refs,$this->images)) $this->ignored['missing']=true;
        ensure($mapped || $this->images,'No supported design settings or artwork found. Try the theme settings file or CSS variables.');
        return ['name'=>$this->name?:'Imported theme','palette'=>checkedPalette($palette),'art'=>$this->images,
            'mapped'=>$mapped,'adjusted'=>$this->adjustments,'ignored'=>array_keys($this->ignored)];
    }
}

function themeImportAction(string $action): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    ensure(($_SERVER['REQUEST_METHOD']??'')==='POST' && is_string($_SESSION['csrf']??null)
        && is_string($_POST['csrf']??null) && hash_equals($_SESSION['csrf'],$_POST['csrf']),'Reload the form and try again.',403);
    $uid=member();
    if ($action==='theme-inspect') {
        unset($_SESSION['theme_import']);
        $file=$_FILES['theme_package']??null;
        ensure(is_array($file) && ($file['error']??null)===UPLOAD_ERR_OK && is_string($file['name']??null)
            && is_string($file['tmp_name']??null) && is_uploaded_file($file['tmp_name'])
            && !preg_match('/\.(?:php\d*|phtml|phar|inc|js|tpl)\./i',$file['name']),
            'Choose a theme export within the server upload limit.');
        $candidate=ThemeDesignReader::inspect($file['tmp_name'],pathinfo($file['name'],PATHINFO_EXTENSION));
        // Only the checked design survives the upload request. The single-use
        // identifier prevents another tab from confirming a different design.
        $_SESSION['theme_import']=$candidate+['owner'=>$uid,'token'=>bin2hex(random_bytes(24)),'until'=>time()+900];
        return '?p=appearance#theme-import';
    }
    $item=$_SESSION['theme_import']??null;
    ensure($item && $item['owner']===$uid && $item['until']>time()
        && hash_equals($item['token'],field('theme_token',48)),'Review the theme again before importing.',409);
    if ($action==='theme-cancel') {
        unset($_SESSION['theme_import']);
        return '?p=appearance#theme-import';
    }
    ensure($action==='theme-import','Unknown theme action.');
    ensure(value('SELECT count(*) FROM themes')<50,'The theme library is full.');
    $layout=field('layout',16);
    ensure(in_array($layout,['classic','midnight'],true),'Choose an available layout.');
    $id=add('themes',['name'=>themeName(),'enabled'=>0,'palette'=>json_encode(checkedPalette($item['palette']),JSON_THROW_ON_ERROR)]);
    add('theme_fields',['theme'=>$id,'name'=>'layout','value'=>$layout]);
    foreach (['logo','banner'] as $slot) {
        if (!isset($item['art'][$slot])) continue;
        $data=artwork($item['art'][$slot]);
        add('theme_fields',['theme'=>$id,'name'=>'art_'.$slot,'value'=>$data]);
        add('theme_fields',['theme'=>$id,'name'=>'art_'.$slot.'_key','value'=>substr(hash('sha256',$data),0,16)]);
    }
    audit($uid,"Imported private theme #$id");
    unset($_SESSION['theme_import']);
    $_SESSION['notice']='Private theme imported. Preview it before offering it to members.';
    return '?p=appearance&id='.$id.'#customize';
}

function themeImportPanel(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $item=$_SESSION['theme_import']??null;
    if ($item && ($item['owner']!==member() || $item['until']<=time())) {
        unset($_SESSION['theme_import']);
        $item=null;
    }
    ?><section class="card pad library" id="theme-import">
    <details<?=$item?' open':''?>><summary>Import an Invision Community 5 theme</summary>
    <p>Bring over compatible colors, font families, spacing, corner radius, page width and logo or banner artwork. CommunityEx supplies the layout. Templates, scripts, custom CSS rules, web fonts and external images stay out.</p>
    <?php if (!$item):?>
    <form method="post" action="./" enctype="multipart/form-data" class="stack">
        <input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>">
        <input type="hidden" name="action" value="theme-inspect">
        <label>Theme export<input type="file" name="theme_package" accept=".zip,.xml,.json,.css" required></label>
        <small>Upload your ZIP or a UTF-8 XML, JSON or CSS settings file. ZIPs can be up to 8 MiB, settings files 4 MiB and images 2 MiB each. Your server may set a smaller upload limit.</small>
        <div><button class="soft">Review import</button></div>
    </form>
    <?php else:
        $token='<input type="hidden" name="theme_token" value="'.esc($item['token']).'">';
        $labels=['base'=>'page','paper'=>'cards','ink'=>'text','accent'=>'links','button'=>'buttons'];
        ?>
        <h2>Review design</h2>
        <p>No changes have been saved. Review this selection within 15 minutes. Unmatched colors start with the Iris palette.</p>
        <?php foreach (['light','dark'] as $mode):?>
        <fieldset><legend><?=ucfirst($mode)?> mode</legend><div class="row tools">
        <?php foreach ($labels as $key=>$label):
            $hex=$item['palette'][$mode][$key];
            $source=in_array("$mode.$key",$item['adjusted'],true)?'adjusted for contrast':
                (in_array("$mode.$key",$item['mapped'],true)?'imported':'default');
            ?><label><?=ucfirst($label)?><input type="color" value="<?=esc($hex)?>" disabled><small><?=esc($hex)?> · <?=$source?></small></label>
        <?php endforeach;?></div></fieldset>
        <?php endforeach;
        foreach (['font'=>'Font','density'=>'Spacing','radius'=>'Corner radius','width'=>'Page width',
            'font_size'=>'Font size','line_height'=>'Line height','button_radius'=>'Button corners','avatar_radius'=>'Avatar corners'] as $key=>$title) {
            $suffix=match(PALETTE_DIMENSIONS[$key][2]??null){'pixels'=>' px','percent'=>'%',default=>''};
            if (isset($item['palette'][$key])) echo '<p>'.$title.' · '.esc((string)$item['palette'][$key]).$suffix.'</p>';
        }
        foreach ($item['art'] as $slot=>$data) {
            $type=substr($data,11,strpos($data,';')-11);
            echo '<p>'.esc(ucfirst($slot)).' · '.esc($type).' · '.number_format(strlen($data)*.75/1024,1).' KiB</p>';
        }
        if ($item['ignored']) echo '<p class="notice">Some files, external references or unsupported values were skipped. Only the items shown here will be used.</p>';
        echo form('theme-import').$token.input('theme_name','New theme name',$item['name'],'text',60);
        ?><label>CommunityEx layout<select name="layout"><option value="classic">Classic</option><option value="midnight">Midnight</option></select></label>
        <div><button class="primary">Import private theme</button></div></form>
        <?=form('theme-cancel',0,'inline').$token?><button class="soft">Discard review</button></form>
    <?php endif;?>
    </details></section><?php
}
