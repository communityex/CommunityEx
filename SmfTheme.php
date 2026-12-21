<?php
declare(strict_types=1);
require_once __DIR__.'/ThemeImport.php';
require_once __DIR__.'/Gallery.php';

/**
 * Read the SMF site's global design, never a member's preferences. Folder
 * names from settings identify children of the approved forum root only.
 * Source templates are neither opened nor installed.
 */
final class SmfTheme {
    private const FIELDS=[
        'name'=>'name','theme_url'=>'url','theme_dir'=>'folder','header_logo_url'=>'logo',
        'logo_url'=>'logo','default_variant'=>'variant','theme_variant'=>'variant',
        'theme_width'=>'width','forum_width'=>'width','site_width'=>'width','max_width'=>'width',
        'color_scheme'=>'scheme','scheme'=>'scheme','layout'=>'scheme','dark_mode'=>'dark',
        'body_background'=>'base','background_color'=>'base','page_background'=>'base',
        'windowbg'=>'paper','content_background'=>'paper','panel_color'=>'paper',
        'body_color'=>'ink','text_color'=>'ink','font_color'=>'ink','link_color'=>'accent',
        'accent_color'=>'accent','button_color'=>'button','primary_color'=>'button',
        'border_radius'=>'radius','font_family'=>'font','density'=>'density'
    ];
    private array $settings=[],$themes=[],$prepared=[];
    private array $report=['sourceThemes'=>0,'themes'=>0,'mappedSettings'=>0,'contrastAdjustments'=>0,
        'logos'=>0,'logosUnavailable'=>0,'logosNotRequested'=>0,'unsupportedThemes'=>0,
        'alreadyImported'=>0,'stylesheets'=>0,'activated'=>false];
    private ?string $digest=null;
    private int $selected=0,$remaining=33554432;
    private array $inputs=[];

    public function setting(string $key,mixed $value): void {
        if (!in_array($key,['smfVersion','theme_guests','theme_default','knownThemes','theme_allow'],true)) return;
        $this->settings[$key]=!array_key_exists($key,$this->settings) && is_scalar($value) && strlen((string)$value)<=512
            ?trim((string)$value):'';
    }

    public function themeRow(array $row): void {
        if (!in_array($row['id_member']??null,[0,'0'],true)) return;
        $id=(string)($row['id_theme']??'');
        $key=self::FIELDS[$row['variable']??'']??null;
        if (!$key || !preg_match('/^[1-9][0-9]{0,8}$/D',$id)) return;
        if (!isset($this->themes[$id]) && count($this->themes)>=100) return;
        $val=$row['value']??null;
        if (!is_string($val) || $val==='' || strlen($val)>1024 || !mb_check_encoding($val,'UTF-8')) return;
        $v=trim(html_entity_decode($val,ENT_QUOTES|ENT_HTML5,'UTF-8'));
        if ($v==='' || preg_match('/[\p{C}<>]/u',$v)) return;
        $this->themes[$id]??=[];
        $this->themes[$id][$key]=array_key_exists($key,$this->themes[$id])?null:$v;
    }

    public function reader(string $table,string $prefix): ?Closure {
        if ($table===$prefix.'themes') return $this->themeRow(...);
        if ($table===$prefix.'settings') return fn(array $row)=>$this->setting($row['variable']??'',$row['value']??null);
        return null;
    }

    private static function root(string $directory): string {
        $path=str_replace('\\','/',$directory);
        ensure(!str_contains($path,'://') && !preg_match('~[\x00-\x1f]|^//|(?:^|/)\.{1,2}(?:/|$)~',$path)
            && !str_contains(substr($path,2),':') && (PHP_OS_FAMILY==='Windows'?preg_match('~^[a-z]:/~i',$path):str_starts_with($path,'/')),
            'Choose an absolute local SMF forum root without traversal.');
        $root=realpath($directory);
        ensure($root && is_dir($root) && dirname($root)!==$root && !is_link($directory)
            && nativePathKey($root)===nativePathKey($directory),'Use an existing SMF root without links.');
        foreach ([__DIR__,realpath(dataDir())?:dataDir()] as $dir) {
            $a=nativePathKey($dir);$b=nativePathKey($root);
            ensure(!str_starts_with($a,$b) && !str_starts_with($b,$a),'Keep the SMF forum root separate from CommunityEx and its data.');
        }
        return $root;
    }

    // A URL is metadata, never a location to open. Ignore the original server
    // path and only recognize the conventional Themes/<folder> suffix.
    private static function folder(array $set,int $id): ?string {
        $found=[];
        foreach (['folder','url'] as $key) {
            if (!array_key_exists($key,$set)) continue;
            $v=$set[$key];
            if (!$v || preg_match('~[%?#]|(?:^|[/\\\\])\.\.?(?:[/\\\\]|$)~',$v)) return null;
            if ($key==='folder') $v=str_replace('\\','/',$v);
            if (str_contains($v,'://')) {
                $uri=parse_url($v);
                if (!in_array($uri['scheme']??'',['http','https'],true) || empty($uri['host']) || isset($uri['user'])) return null;
                $v=$uri['path']??'';
            }
            if (!preg_match('~(?:^|/Themes/|^Themes/)([a-z0-9_-][a-z0-9 _.-]{0,95})/?$~iD',$v,$parts)) return null;
            $found[$parts[1]]=true;
        }
        return count($found)===1?(string)array_key_first($found):(!$found && $id===1?'default':null);
    }

    private function local(string $root,string $relative,int $max): ?string {
        if (strlen($relative)>450 || preg_match('~\.(?:php[0-9]*|phtml|phar|inc|js|html?|tpl)(?:[./]|$)~i',$relative)) return null;
        $path=$root;
        foreach (explode('/',$relative) as $part) {
            if (!preg_match('/^[\pL\pN_-][\pL\pN ()._-]{0,159}$/Du',$part) || rtrim($part,' .')!==$part ||
                preg_match('/^(?:con|nul|prn|aux|lpt[1-9]|com[1-9])(?:\.|$)/iD',$part)) return null;
            $path.=DIRECTORY_SEPARATOR.$part;
            if (is_link($path)) return null;
        }
        $real=realpath($path);
        if (!$real || nativePathKey($real)!==nativePathKey($path)) return null;
        $stat=@lstat($real);
        if (!$stat || ($stat['mode']&0170000)!==0100000 || $stat['nlink']!==1 ||
            $stat['size']<1 || $stat['size']>min($this->remaining,$max)) return null;
        $fp=@fopen($real,'rb');
        if (!$fp) return null;
        try {
            $open=fstat($fp);
            if (!$open || $open['dev']!==$stat['dev'] || $open['ino']!==$stat['ino'] || $open['nlink']!==1) return null;
            $bytes=stream_get_contents($fp,$max+1);
            if (!is_string($bytes) || strlen($bytes)!==$stat['size']) return null;
        } finally {fclose($fp);}
        $this->remaining-=strlen($bytes);
        $this->inputs[$relative]=hash('sha256',$bytes);
        return $bytes;
    }

    private function logos(array $set,string $folder): array {
        $ref=$set['logo']??'';
        $prefix='Themes/'.$folder.'/';
        if ($ref==='') {
            if (array_key_exists('logo',$set)) return [];
            return array_map(static fn($n)=>$prefix.'images/'.$n,
                ['logo.png','logo.gif','logo.jpg','logo.webp','bannertitle.png','theme/logo.png','theme/logo.gif']);
        }
        if (preg_match('~[%?#\\\\]|^//|(?:^|/)\.{1,2}(?:/|$)~',$ref)) return [];
        if (str_contains($ref,'://')) {
            $url=parse_url($ref);$theme=parse_url($set['url']??'');
            if (empty($url['host']) || isset($url['user']) || !in_array($url['scheme']??'',['http','https'],true)
                || strcasecmp($url['host'],$theme['host']??'')!==0 || ($url['port']??null)!==($theme['port']??null)) return [];
            $ref=$url['path']??'';
        }
        if (str_starts_with($ref,'/')) {
            $themePath=parse_url($set['url']??'',PHP_URL_PATH)?:'';
            if (!$themePath || !str_starts_with($ref,dirname(rtrim($themePath,'/')).'/')) return [];
            $ref=substr($ref,strlen(dirname(rtrim($themePath,'/')))+1);
            // SMF may reuse artwork belonging to another installed design.
            [$target,$ref]=array_pad(explode('/',$ref,2),2,'');
            if ($target!==$folder) {
                $known=false;
                foreach ($this->themes as $id=>$other) {
                    if ($target===self::folder($other,$id)) {$known=true;break;}
                }
                if (!$known) return [];
                $prefix='Themes/'.$target.'/';
            }
        }
        if (str_starts_with($ref,$prefix)) $ref=substr($ref,strlen($prefix));
        if (!preg_match('~^(?:images/(?:theme/)?)?[^/]+\.(?:gif|png|webp|jpe?g)$~iD',$ref)) return [];
        return str_contains($ref,'/')?[$prefix.$ref]:[$prefix.'images/'.$ref,$prefix.$ref];
    }

    private function image(string $root,array $paths): ?string {
        if (!galleryGdReady()) return null;
        foreach ($paths as $path) {
            $bytes=$this->local($root,$path,2097152);
            if ($bytes===null) continue;
            $ext=strtolower(pathinfo($path,PATHINFO_EXTENSION));
            if ((@getimagesizefromstring($bytes)['mime']??'')!=='image/'.($ext==='jpg'?'jpeg':$ext)) continue;
            try {
                $image=galleryNormalize($bytes);
                if ($image['mime']==='image/png') {
                    $png=@imagecreatefromstring($image['photo']);
                    if (!$png) continue;
                    $visible=false;
                    for ($y=0;$y<$image['height'];$y++) for ($x=0;$x<$image['width'];$x++)
                        if ((imagecolorat($png,$x,$y)>>24)<127) {$visible=true;break 2;}
                    if (!$visible) continue;
                }
                return artwork('data:'.$image['mime'].';base64,'.base64_encode($image['photo']));
            } catch (Problem) {continue;}
        }
        return null;
    }

    private static function color(string $text): ?string {
        $text=strtolower(trim($text));
        if (preg_match('/^#[a-f0-9]{6}$/D',$text)) return $text;
        if (preg_match('/^#([a-f0-9])([a-f0-9])([a-f0-9])$/D',$text,$m)) return '#'.$m[1].$m[1].$m[2].$m[2].$m[3].$m[3];
        if (preg_match('/^rgb\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*\)$/D',$text,$m)
            && max((int)$m[1],(int)$m[2],(int)$m[3])<=255) return sprintf('#%02x%02x%02x',$m[1],$m[2],$m[3]);
        return ['black'=>'#000000','white'=>'#ffffff'][$text]??null;
    }

    // Treat the original stylesheet as data. Only a fixed set of simple
    // selectors can suggest colors and dimensions. No CSS is ever emitted.
    private static function stylesheet(string $css): array {
        if (str_contains($css,'<?') || str_contains($css,"\0")) return [];
        $css=preg_replace('~/\*.*?\*/~s','',$css)??'';
        $css=preg_replace('/@(?:charset|import)\b[^;{}]{1,4096};/i','',$css)??'';
        if (substr_count($css,'{')>6000) return [];
        $result=[];
        foreach (explode('}',$css) as $rule) {
            if (substr_count($rule,'{')!==1 || strlen($rule)>8192) continue;
            [$selectors,$body]=explode('{',$rule,2);
            if (str_contains($selectors,'@') || strlen($selectors)>512) continue;
            $styles=[];
            foreach (explode(';',$body) as $line) {
                if (!str_contains($line,':')) continue;
                [$name,$value]=array_map('trim',explode(':',$line,2));
                $value=trim(preg_replace('/\s*!important\s*$/iD','',$value));
                $name=strtolower($name);
                if ($name==='background' || $name==='background-color') {
                    $v=self::color($value);
                    if ($name==='background' && preg_match('~^url\\(\\s*["\\x27]?\\.\\./(images/(?:custom/|theme/)?[a-z0-9_-]+\\.(?:jpe?g|png|gif|webp))["\\x27]?\\s*\\)~i',$value,$m))
                        $styles['banner']=$m[1];
                    if (!$v && $name==='background' && preg_match('/(?:^|\s)(#[a-f0-9]{3}(?:[a-f0-9]{3})?)(?:\s|$)/i',$value,$match))
                        $v=self::color($match[1]);
                    if ($v) $styles['bg']=$v;
                } elseif ($name==='color' && ($v=self::color($value))) $styles['color']=$v;
                elseif ($name==='font' && preg_match('~(?:[0-9]+(?:px|em|%))(?:/[^ ]+)?\\s+([a-z ]+)(?:,|$)~i',$value,$m)) $styles['font-family']=$m[1];
                elseif (in_array($name,['max-width','width','border-radius','font-family'],true)) $styles[$name]=$value;
            }
            foreach (explode(',',strtolower($selectors)) as $s) {
                $s=trim($s);
                if ($s==='body' || $s==='html') {
                    if (isset($styles['bg'])) $result['base']=$styles['bg'];
                    if (isset($styles['color'])) $result['ink']=$styles['color'];
                    if (isset($styles['font-family'])) $result['font']=$styles['font-family'];
                } elseif (in_array($s,['.windowbg','.windowbg2','.roundframe','.content','#content_section','#main_content_section','.post'],true)) {
                    if (isset($styles['bg']) && ($s==='.windowbg' || !isset($result['paper']))) $result['paper']=$styles['bg'];
                    if (isset($styles['color']) && ($s==='.windowbg' || !isset($result['ink']))) $result['ink']=$styles['color'];
                    if (isset($styles['border-radius'])) $result['radius']=$styles['border-radius'];
                } elseif (in_array($s,['a','a:link','a:visited'],true) && isset($styles['color'])) {
                    if (!isset($result['accent']) || $s!=='a:visited') $result['accent']=$styles['color'];
                } elseif (in_array($s,['.button','.button_submit','input.button_submit','.buttonlist li a.active','.cat_bar','h3.catbg','.catbg','.titlebg'],true) && isset($styles['bg'])) {
                    if (!isset($result['button']) || str_contains($s,'button')) $result['button']=$styles['bg'];
                }
                if (in_array($s,['div.header_back','.header_back','#header','#header_top','.header'],true) && isset($styles['banner'])) $result['banner']=$styles['banner'];
                if (in_array($s,['#wrapper','#mainframe','#main_content_section'],true)) {
                    $width=$styles['max-width']??$styles['width']??null;
                    if ($width && preg_match('/^[1-9][0-9]{3}px$/D',$width)) $result['width']=$width;
                }
            }
        }
        return $result;
    }

    private function design(int $id,array $set,?string $root): ?array {
        $folder=self::folder($set,$id);
        $css=[];$logo=$banner=null;
        if ($root && $folder) {
            $files=['style.css','css/index.css'];
            if (preg_match('/^[a-z0-9_-]{1,48}$/iD',$set['variant']??'')) $files[]='css/index_'.$set['variant'].'.css';
            $files[]='css/custom.css';
            foreach ($files as $file) {
                $bytes=$this->local($root,'Themes/'.$folder.'/'.$file,1048576);
                if (!$bytes || !($mapped=self::stylesheet($bytes))) continue;
                $css=array_replace($css,$mapped);
                $this->report['stylesheets']++;
            }
            $logo=$this->image($root,$this->logos($set,$folder));
            if (isset($css['banner'])) $banner=$this->image($root,['Themes/'.$folder.'/'.$css['banner']]);
        }
        if (!$logo && isset($set['logo'])) $this->report[$root?'logosUnavailable':'logosNotRequested']++;
        $values=[];
        foreach (PALETTE_SWATCHES as $k=>$_) {
            $v=self::color($set[$k]??'')??$css[$k]??null;
            if ($v) $values[$k]=$v;
        }
        $options=[];
        foreach (['radius'=>[0,24],'width'=>[1060,1920]] as $k=>[$min,$max]) {
            foreach ([$set[$k]??'',$css[$k]??''] as $v)
                if (preg_match('/^(\d{1,4})(?:px)?$/iD',$v,$m) && $m[1]>=$min && $m[1]<=$max) {
                    $options[$k]=(int)$m[1];break;
                }
        }
        $font=strtolower(trim(explode(',',$set['font']??$css['font']??'')[0]," \"'\t"));
        $font=match($font) {
            'verdana','tahoma','roboto','arial','helvetica','segoe ui','system-ui'=>'system',
            'trebuchet ms'=>'humanist','georgia','times new roman','cambria'=>'serif',default=>$font
        };
        if (isset(PALETTE_FONTS[$font]) && $font!=='default') $options['font']=$font;
        if (in_array($set['density']??null,['compact','relaxed'],true)) $options['density']=$set['density'];
        $mode=match(strtolower($set['scheme']??$set['dark']??'')) {
            'dark','midnight','1'=>'dark','light','classic','0'=>'light',default=>null
        };
        if (!$mode && !$values && !$options && !$logo && !$banner) return null;
        $surface=$values['base']??$values['paper']??null;
        $mode??=$surface && paletteContrast($surface,'#ffffff')>paletteContrast($surface,'#000000')?'dark':'light';
        $layout=$mode==='dark'?'midnight':'classic';
        $palette=[];$mapped=1;$adjusted=0;
        if ($values || $options) {
            // Reuse the normal editor's contrast correction and validation.
            $fp=tmpfile();
            ensure($fp,'Cannot create temporary theme projection.');
            try {
                $json=json_encode([$mode=>$values,'options'=>$options],JSON_THROW_ON_ERROR);
                ensure(fwrite($fp,$json)===strlen($json) && fflush($fp),'Cannot write temporary theme projection.');
                $colors=ThemeDesignReader::inspect(stream_get_meta_data($fp)['uri'],'json');
                $palette=$colors['palette'];$mapped+=count($colors['mapped']);$adjusted=count($colors['adjusted']);
            } finally {fclose($fp);}
        }
        $name=$set['name']??'';
        if (!preg_match('/^[\pL\pM\pN _.,()&+\'’:-]{1,60}$/Du',$name)) $name='SMF theme '.$id;
        return compact('name','palette','layout','logo','banner','mapped','adjusted');
    }

    public function prepare(?string $root,?string $sourceDigest=null): string {
        ensure($this->digest===null,'The SMF theme projection has already been prepared.');
        $settings=$this->settings;
        $versionOK=!isset($settings['smfVersion']) || preg_match('/^2\.[01](?:\.|$)/D',$settings['smfVersion']);
        $default=$settings['theme_guests']??$settings['theme_default']??'';
        $this->selected=preg_match('/^[1-9][0-9]{0,8}$/D',$default)?(int)$default:0;
        $set=$settings['knownThemes']??null;
        if ($set!==null) {
            $known=preg_match('/^[0-9]+(?:,\s*[0-9]+)*$/D',$set)?preg_split('/,\s*/',$set):[];
            if (!in_array($default,$known,true)) $this->selected=0;
        }
        $this->report['sourceThemes']=count($this->themes);
        $root=$root!==null && $root!==''?self::root($root):null;
        $ids=array_keys($this->themes);sort($ids,SORT_NUMERIC);
        // Reserve the file budget for the guest theme before any alternatives.
        if (isset($this->themes[$this->selected])) $ids=array_unique([$this->selected,...$ids]);
        $hash=hash_init('sha256');
        hash_update($hash,($sourceDigest??'').':'.$this->selected);
        foreach ($ids as $id) {
            $design=$versionOK?$this->design($id,$this->themes[$id],$root):null;
            if (!$design) {$this->report['unsupportedThemes']++;continue;}
            hash_update($hash,$id.':'.hash('sha256',json_encode($design,JSON_THROW_ON_ERROR)));
            $this->prepared[$id]=$design;
        }
        hash_update($hash,json_encode($this->inputs,JSON_THROW_ON_ERROR));
        return $this->digest=hash_final($hash);
    }

    /** Like the main importer, previews run inside the caller's rollback transaction. */
    public function save(string $version,bool $apply,bool $activate=false): array {
        global $db;
        ensure($this->digest!==null && $db->inTransaction(),'Prepare SMF designs inside an import workflow.');
        $report=$this->report;
        $count=(int)value('SELECT COUNT(*) FROM themes');
        foreach ($this->prepared as $id=>$design) {
            if (value("SELECT 1 FROM legacy WHERE kind='smf-theme' AND source_id=?",[(string)$id])) {
                $report['alreadyImported']++;continue;
            }
            ensure(++$count<=50,'Review existing themes or skip SMF themes. The library holds 50 designs.');
            $name=$design['name'];
            for ($n=2;value('SELECT 1 FROM themes WHERE name=?',[$name]);$n++) $name=mb_substr($design['name'],0,52).' ('.$n.')';
            $use=$activate && $id===$this->selected;
            $local=add('themes',['name'=>$name,'enabled'=>(int)$use,'palette'=>json_encode($design['palette'],JSON_THROW_ON_ERROR)]);
            add('theme_fields',['theme'=>$local,'name'=>'layout','value'=>$design['layout']]);
            if ($design['banner']) add('theme_fields',['theme'=>$local,'name'=>'import_header','value'=>'mast']);
            foreach (['logo','banner'] as $slot) if ($data=$design[$slot]) {
                add('theme_fields',['theme'=>$local,'name'=>'art_'.$slot,'value'=>$data]);
                add('theme_fields',['theme'=>$local,'name'=>'art_'.$slot.'_key','value'=>substr(hash('sha256',$data),0,16)]);
                if ($slot==='logo') $report['logos']++;
            }
            if ($id===$this->selected) {
                $report['defaultName']=$name;
                $report['layout']=$design['layout'];
                $report['palette']=$design['palette'];
                $report['banner']=(bool)$design['banner'];
                // A new default must not revoke anybody's saved theme choice.
                if ($use) {syncDefaultTheme($local);$report['activated']=true;}
            }
            add('legacy',['kind'=>'smf-theme','source_id'=>(string)$id,'local_id'=>$local,
                'original'=>json_encode(['version'=>2,'mapped'=>$design['mapped'],'adjusted'=>$design['adjusted']],JSON_THROW_ON_ERROR)]);
            $report['themes']++;$report['mappedSettings']+=$design['mapped'];$report['contrastAdjustments']+=$design['adjusted'];
        }
        if ($report['themes']) add('audit',['actor'=>null,'event'=>'Imported '.$report['themes'].' SMF theme designs','created'=>time()]);
        return ['status'=>$apply?($report['activated']?'imported':'imported privately'):'preview only',
            'version'=>$version,'themeDigest'=>$this->digest]+$report;
    }

    // Existing installations may have removed the credential-source marker.
    // Only the exact manifest pinned in imports can substitute for that marker.
    private static function provenance(string $digest,string $prefix,?string $manifest): void {
        $site=rows('SELECT source,version,digest FROM imports');
        ensure(count($site)===1 && $site[0]['source']==='smf' && (int)$site[0]['version']===2,'Expected one SMF 2 import.');
        $saved=rows('SELECT source,digest,prefix FROM import_password_sources');
        $error='Use the original SMF SQL backup and prefix with a matching import identity.';
        ensure(!value("SELECT COUNT(*) FROM settings WHERE name IN ('mysql_import_digest','mysql_import_prefix')"),$error);
        if ($saved) ensure(count($saved)===1 && $saved[0]['source']==='smf' && $saved[0]['prefix']===$prefix
            && hash_equals($saved[0]['digest'],$digest),$error);
        if ($manifest!==null) {
            ensure(hash_equals($site[0]['digest'],hash('sha256',$manifest)),$error);
            $m=json_decode($manifest,true,32,JSON_THROW_ON_ERROR);
            ensure(($m['source']??null)==='smf' && ($m['format']??null)===1 && ($m['version']??null)===2
                && ($m['inputSha256']??null)===$digest && ($m['prefix']??null)===$prefix,$error);
        } else ensure($saved,$error);
    }

    public function run(string $file,string $prefix='smf_',?string $root=null,bool $apply=false,
                        bool $activate=false,?string $expectedDigest=null,?string $snapshot=null): array {
        ensure(PHP_SAPI==='cli' && preg_match('/^[a-z0-9_]{0,64}$/iD',$prefix),'Use the CLI and a simple SQL table prefix.');
        require_once __DIR__.'/OfflineSource.php';
        $manifest=null;
        if ($snapshot!==null) {
            $path=$snapshot.'/manifest.json';
            ensure($snapshot!=='' && !preg_match('~://|^[/\\\\]{2}~',$snapshot) && !is_link($snapshot)
                && is_file($path) && !is_link($path) && filesize($path)<=1048576,'Choose the original SMF snapshot directory.');
            $manifest=file_get_contents($path);
            ensure(is_string($manifest),'Cannot read SMF import manifest.');
        }
        $digest=null;
        OfflineSource::read($file,function(string $path) use (&$digest,$prefix) {
            $digest=(new DumpReader())->read($path,fn(string $table)=>$this->reader($table,$prefix));
        });
        self::provenance($digest,$prefix,$manifest);
        $actual=$this->prepare($root,$digest);
        if ($expectedDigest!==null) ensure(hash_equals($expectedDigest,$actual),'The SMF design changed. Review a fresh preview.');
        return atomic(function() use ($digest,$prefix,$manifest,$apply,$activate) {
            self::provenance($digest,$prefix,$manifest);
            return $this->save('smf',$apply,$activate);
        },!$apply);
    }
}

function smfThemeCommand(array $args): array {
    $options=[];$pos=[];
    while ($args) {
        $key=array_shift($args);
        if (!str_starts_with($key,'--')) {$pos[]=$key;continue;}
        ensure(!isset($options[$key]) && in_array($key,['--apply','--activate','--root','--snapshot','--digest'],true),'Unknown or repeated SMF theme option.');
        if (in_array($key,['--apply','--activate'],true)) {$options[$key]=true;continue;}
        ensure($args && $args[0]!=='' && !str_starts_with($args[0],'--'),'Missing SMF theme option value.');
        $options[$key]=array_shift($args);
    }
    ensure(count($pos)===1 || count($pos)===2,'Expected smf-theme FILE [PREFIX] [--root DIR] [--snapshot DIR] [--digest SHA256] [--activate] [--apply].');
    return (new SmfTheme())->run($pos[0],$pos[1]??'smf_',$options['--root']??null,isset($options['--apply']),
        isset($options['--activate']),$options['--digest']??null,$options['--snapshot']??null);
}
