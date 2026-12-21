<?php
declare(strict_types=1);
require_once __DIR__.'/ThemeImport.php';
require_once __DIR__.'/Gallery.php';

/** Shared, bounded theme conversion. Each adapter selects its own source data.
 * Only normalized artwork and values accepted by the theme editor are saved.
 */
abstract class ForumTheme {
    abstract public function prepare(?string $root,?string $sourceDigest=null): string;
    protected array $themes=[];
    private array $prepared=[];
    abstract public function setting(string $key,mixed $value): void;
    abstract public function reader(string $table,string $prefix): ?Closure;
    abstract protected function design(int $id,array $set,?string $root): ?array;

    protected array $report=['sourceThemes'=>0,'themes'=>0,'mappedSettings'=>0,'contrastAdjustments'=>0,
        'logos'=>0,'logosUnavailable'=>0,'logosNotRequested'=>0,'unsupportedThemes'=>0,
        'alreadyImported'=>0,'stylesheets'=>0,'activated'=>false,'inheritedThemes'=>0,'invalidParents'=>0];
    private ?string $digest=null;
    protected int $selected=0;
    private int $remaining=33554432;
    private array $inputs=[];

    private static function root(string $directory): string {
        $path=str_replace('\\','/',$directory);
        ensure(!str_contains($path,'://') && !preg_match('~[\x00-\x1f]|^//|(?:^|/)\.{1,2}(?:/|$)~',$path)
            && !str_contains(substr($path,2),':') && (PHP_OS_FAMILY==='Windows'?preg_match('~^[a-z]:/~i',$path):str_starts_with($path,'/')),
            'Choose an absolute local forum root without traversal.');
        $root=realpath($directory);
        ensure($root && is_dir($root) && dirname($root)!==$root && !is_link($directory)
            && nativePathKey($root)===nativePathKey($directory),'Use an existing root without links.');
        foreach ([__DIR__,realpath(dataDir())?:dataDir()] as $dir) {
            $a=nativePathKey($dir);$b=nativePathKey($root);
            ensure(!str_starts_with($a,$b) && !str_starts_with($b,$a),'Keep the forum root separate from CommunityEx and its data.');
        }
        return $root;
    }

    protected function local(string $root,string $relative,int $max): ?string {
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

    protected function image(string $root,array $paths): ?string {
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
    protected static function stylesheet(string $css): array {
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
                if ($name==='background' || $name==='background-image') {
                    // Match a relative raster beneath this style's own image folder.
                    // A declared but unsupported image must not expose a parent logo.
                    if (preg_match('~^url\(\s*["\x27]?(?:\./)?(images/(?:[a-z0-9_-]+/){0,4}[a-z0-9_-][a-z0-9_. -]*\.(?:jpe?g|png|gif|webp))(?:\?[a-z0-9_.=&-]{1,80})?["\x27]?\s*\)(?:\s|$)~i',$value,$match))
                        $styles['art']=$match[1];
                    elseif (str_contains(strtolower($value),'url(') || strtolower($value)==='none') $styles['art']='';
                }
                if ($name==='background' || $name==='background-color') {
                    $v=self::color($value);
                    if ($name==='background' && preg_match('~^url\\(\\s*["\\x27]?\\.\\./(images/(?:custom/|theme/)?[a-z0-9_-]+\\.(?:jpe?g|png|gif|webp))["\\x27]?\\s*\\)~i',$value,$m))
                        $styles['banner']=$m[1];
                    if (!$v && $name==='background' && preg_match('/(?:^|\s)(#[a-f0-9]{3}(?:[a-f0-9]{3})?)(?:\s|$)/i',$value,$match))
                        $v=self::color($match[1]);
                    if ($v) $styles['bg']=$v;
                } elseif ($name==='color' && ($v=self::color($value))) $styles['color']=$v;
                elseif ($name==='font' && preg_match('~(?:[0-9]+(?:px|em|%))(?:/[^ ]+)?\\s+([a-z ]+)(?:,|$)~i',$value,$m)) $styles['font-family']=$m[1];
                elseif (in_array($name,['max-width','width','border-radius','font-family','font-size','line-height'],true)) $styles[$name]=$value;
            }
            foreach (explode(',',strtolower($selectors)) as $s) {
                $s=trim($s);
                if ($s==='body' || $s==='html') {
                    if (isset($styles['bg'])) $result['base']=$styles['bg'];
                    if (isset($styles['color'])) $result['ink']=$styles['color'];
                    if (isset($styles['font-family'])) $result['font']=$styles['font-family'];
                    if (preg_match('/^(\d{2})px$/iD',$styles['font-size']??'',$m)) $result['font_size']=$m[1];
                    if (preg_match('/^(\d{3})%$/D',$styles['line-height']??'',$m)) $result['line_height']=$m[1];
                    elseif (preg_match('/^1\.\d{1,2}$/D',$styles['line-height']??'')) $result['line_height']=(string)round(100*(float)$styles['line-height']);
                } elseif (in_array($s,['.windowbg','.windowbg2','.roundframe','.content','#content_section','#main_content_section','.post','.postbody','.panel','.forabg','.trow1','.trow2','#content'],true)) {
                    if (isset($styles['bg']) && ($s==='.windowbg' || !isset($result['paper']))) $result['paper']=$styles['bg'];
                    if (isset($styles['color']) && ($s==='.windowbg' || !isset($result['ink']))) $result['ink']=$styles['color'];
                    if (isset($styles['border-radius'])) $result['radius']=$styles['border-radius'];
                } elseif (in_array($s,['a','a:link','a:visited'],true) && isset($styles['color'])) {
                    if (!isset($result['accent']) || $s!=='a:visited') $result['accent']=$styles['color'];
                } elseif (in_array($s,['.button','.button_submit','input.button_submit','.buttonlist li a.active','.cat_bar','h3.catbg','.catbg','.titlebg','.thead','.headerbar','.button1'],true) && isset($styles['bg'])) {
                    if (!isset($result['button']) || str_contains($s,'button') || in_array($s,['.thead','.headerbar'],true))
                        $result['button']=$styles['bg'];
                }
                if (in_array($s,['button','.button','.button1','input.button','input.button_submit'],true)
                    && preg_match('/^(\d{1,2})(?:px)?$/iD',$styles['border-radius']??'',$m)) $result['button_radius']=$m[1];
                if (in_array($s,['.avatar','img.avatar','.avatar img','.postavatar img','.post_author .author_avatar img'],true)
                    && preg_match('/^(\d{1,2})%$/D',$styles['border-radius']??'',$m)) $result['avatar_radius']=$m[1];
                if ($s==='.site_logo' && isset($styles['art'])) $result['logo']=$styles['art'];
                if (in_array($s,['.headerbar','#header','#logo'],true) && isset($styles['art'])) $result['mast']=$styles['art'];
                if (in_array($s,['div.header_back','.header_back','#header','#header_top','.header'],true) && isset($styles['banner'])) $result['banner']=$styles['banner'];
                if (in_array($s,['#wrapper','#wrap','#container','#mainframe','#main_content_section'],true)) {
                    $width=$styles['max-width']??$styles['width']??null;
                    if ($width && preg_match('/^[1-9][0-9]{3}px$/D',$width)) $result['width']=$width;
                }
            }
        }
        return $result;
    }

    protected function project(int $id,array $set,array $css,?string $logo,?string $banner,?string $root): ?array {
        if (!$logo && isset($set['logo'])) $this->report[$root?'logosUnavailable':'logosNotRequested']++;
        $values=[];
        foreach (PALETTE_SWATCHES as $k=>$_) {
            $v=self::color($set[$k]??'')??$css[$k]??null;
            if ($v) $values[$k]=$v;
        }
        $options=[];
        foreach (PALETTE_DIMENSIONS as $k=>[$min,$max]) {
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
        $palette=[];$mapped=1;$adjusted=0;$matched=[];$corrected=[];
        if ($values || $options) {
            // Reuse the normal editor's contrast correction and validation.
            $fp=tmpfile();
            ensure($fp,'Cannot create temporary theme projection.');
            try {
                $json=json_encode([$mode=>$values,'options'=>$options],JSON_THROW_ON_ERROR);
                ensure(fwrite($fp,$json)===strlen($json) && fflush($fp),'Cannot write temporary theme projection.');
                $colors=ThemeDesignReader::inspect(stream_get_meta_data($fp)['uri'],'json');
                $palette=$colors['palette'];$mapped+=count($colors['mapped']);$adjusted=count($colors['adjusted']);
                $matched=$colors['mapped'];$corrected=$colors['adjusted'];
            } finally {fclose($fp);}
        }
        $name=$set['name']??'';
        if (!preg_match('/^[\pL\pM\pN _.,()&+\'’:-]{1,60}$/Du',$name)) $name=static::LABEL.' theme '.$id;
        return compact('name','palette','layout','logo','banner','mapped','adjusted','matched','corrected');
    }

    // Follow validated database relationships only. A missing, private or
    // circular parent invalidates inheritance, never the child's own rules.
    protected function lineage(int $id,array $masters=[]): array {
        $family=[$id=>$this->themes[$id]];
        $parent=$family[$id]['parent']??'0';
        while ($parent!=='0') {
            $row=$this->themes[$parent]??$masters[$parent]??null;
            if (!$row || isset($family[$parent]) || count($family)>=8 || !preg_match('/^[1-9]\d{0,8}$/D',$parent)) {
                $this->report['invalidParents']++;
                return [$id=>$this->themes[$id]];
            }
            $family[$parent]=$row;
            $parent=$row['parent']??'0';
        }
        return $family;
    }

    protected function collect(?string $root,?string $sourceDigest,bool $versionOK=true): string {
        ensure($this->digest===null,'The theme projection has already been prepared.');
        $this->report['sourceThemes']=count($this->themes);
        $root=$root!==null && $root!==''?self::root($root):null;
        $this->report['localFolder']=$root!==null;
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
        ensure($this->digest!==null && $db->inTransaction(),'Prepare designs inside an import workflow.');
        $report=$this->report;
        $count=(int)value('SELECT COUNT(*) FROM themes');
        foreach ($this->prepared as $id=>$design) {
            if (value("SELECT 1 FROM legacy WHERE kind=? AND source_id=?",[static::SOURCE.'-theme',(string)$id])) {
                $report['alreadyImported']++;continue;
            }
            ensure(++$count<=50,'Review existing themes or skip themes. The library holds 50 designs.');
            $name=$design['name'];
            for ($n=2;value('SELECT 1 FROM themes WHERE name=?',[$name]);$n++) $name=mb_substr($design['name'],0,52).' ('.$n.')';
            $use=$activate && $id===$this->selected;
            $local=add('themes',['name'=>$name,'enabled'=>(int)$use,'palette'=>json_encode($design['palette'],JSON_THROW_ON_ERROR)]);
            add('theme_fields',['theme'=>$local,'name'=>'layout','value'=>$design['layout']]);
            add('theme_fields',['theme'=>$local,'name'=>'forum_header','value'=>'compact']);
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
                $report['defaultLogo']=(bool)$design['logo'];
                $report['matched']=$design['matched'];
                $report['corrected']=$design['corrected'];
                // A new default must not revoke anybody's saved theme choice.
                if ($use) {syncDefaultTheme($local);$report['activated']=true;}
            }
            add('legacy',['kind'=>static::SOURCE.'-theme','source_id'=>(string)$id,'local_id'=>$local,
                'original'=>json_encode(['version'=>static::VERSION,'mapped'=>$design['mapped'],'adjusted'=>$design['adjusted']],JSON_THROW_ON_ERROR)]);
            $report['themes']++;$report['mappedSettings']+=$design['mapped'];$report['contrastAdjustments']+=$design['adjusted'];
        }
        if ($report['themes']) add('audit',['actor'=>null,'event'=>'Imported '.$report['themes'].' '.static::LABEL.' theme designs','created'=>time()]);
        return ['status'=>$apply?($report['activated']?'imported':'imported privately'):'preview only',
            'version'=>$version,'themeDigest'=>$this->digest]+$report;
    }

}

/** phpBB 3.3 stores style names in SQL and the actual colours in the forum folder. */
final class PhpbbTheme extends ForumTheme {
    protected const SOURCE='phpbb', LABEL='phpBB', VERSION=3;
    private bool $seenDefault=false;
    private array $rules=[];
    public function setting(string $key,mixed $value): void {
        if ($key!=='default_style') return;
        $this->selected=!$this->seenDefault && preg_match('/^[1-9]\d{0,8}$/D',(string)$value)?(int)$value:0;
        $this->seenDefault=true;
    }
    public function reader(string $table,string $prefix): ?Closure {
        if ($table!==$prefix.'styles') return null;
        return function(array $r): void {
            $id=$r['style_id']??'';
            if (!preg_match('/^[1-9]\d{0,8}$/D',$id) || count($this->themes)>=100) return;
            if (isset($this->themes[$id])) {$this->themes[$id]=[];return;}
            $folder=$r['style_path']??'';
            if (($r['style_active']??'')!=='1' || !preg_match('/^[a-z0-9_-][a-z0-9_. -]{0,95}$/iD',$folder)) return;
            $this->themes[$id]=['name'=>plain(mb_substr($r['style_name']??'',0,120)),
                'folder'=>$folder,'parent'=>(string)($r['style_parent_id']??'0')];
        };
    }
    public function prepare(?string $root,?string $sourceDigest=null): string {
        return $this->collect($root,$sourceDigest);
    }
    private function style(string $root,string $base): array {
        if (isset($this->rules[$base])) return $this->rules[$base];
        $css=[];
        // Never follow @import. Even parent styles use fixed file names.
        foreach (['common.css','colours.css','stylesheet.css','custom.css'] as $file) {
            $bytes=$this->local($root,$base.$file,1048576);
            if ($bytes && ($rules=self::stylesheet($bytes))) {
                $css=array_replace($css,$rules);
                $this->report['stylesheets']++;
            }
        }
        return $this->rules[$base]=$css;
    }
    protected function design(int $id,array $set,?string $root): ?array {
        if (!$set || !$root) return null;
        $css=[];$logo=$banner=null;$logoSource=$bannerSource=null;
        foreach ($this->lineage($id) as $source=>$style) {
            $base='styles/'.$style['folder'].'/theme/';
            $rules=$this->style($root,$base);
            // Resolve each URL against the style that declared it. A child
            // can override individual colors without replacing the logo.
            if ($logoSource===null) {
                $paths=isset($rules['logo'])?[$rules['logo']]:['images/site_logo.png','images/site_logo.gif','images/site_logo.webp','images/site_logo.jpg'];
                if ($paths[0]!=='') $logo=$this->image($root,array_map(static fn($path)=>$base.$path,$paths));
                if ($logo || isset($rules['logo'])) $logoSource=$source;
            }
            if ($bannerSource===null && isset($rules['mast'])) {
                $bannerSource=$source;
                if ($rules['mast']!=='') $banner=$this->image($root,[$base.$rules['mast']]);
            }
            if ($source!==$id && (array_diff_key($rules,$css,['mast'=>1,'logo'=>1]) || ($logo && $logoSource===$source)
                || ($banner && $bannerSource===$source))) $inherited=true;
            $css+=$rules;
        }
        if (!empty($inherited)) $this->report['inheritedThemes']++;
        return $this->project($id,$set+$css,$css,$logo,$banner,$root);
    }
}

/** MyBB 1.8 stores the global stylesheet separately from its theme properties. */
final class MybbTheme extends ForumTheme {
    protected const SOURCE='mybb', LABEL='MyBB', VERSION=1;
    private array $sheets=[];
    private array $seen=[];
    private array $masters=[];
    private bool $seenDefault=false;
    private ?string $forumUrl=null;
    public function setting(string $key,mixed $value): void {
        if ($key!=='bburl') return;
        $this->forumUrl=$this->forumUrl===null && is_string($value) && strlen($value)<=512 &&
            preg_match('~^https?://[a-z0-9.-]+(?::\d{1,5})?(?:/[a-z0-9_-]+)*/?$~iD',$value)?rtrim($value,'/'):'';
    }

    // A URL can identify a local file only by sharing the exact configured
    // forum prefix. It is never passed to a stream wrapper or HTTP client.
    private function imagePath(string $ref): ?string {
        if ($this->forumUrl && str_starts_with($ref,$this->forumUrl.'/'))
            $ref=substr($ref,strlen($this->forumUrl)+1);
        if ($this->forumUrl && str_starts_with($ref,'/')) {
            $prefix=(string)parse_url($this->forumUrl,PHP_URL_PATH).'/';
            if (!str_starts_with($ref,$prefix)) return null;
            $ref=substr($ref,strlen($prefix));
        }
        return preg_match('~^(?:\./)?(images/(?:[a-z0-9_-]+/){0,4}[a-z0-9_-][a-z0-9_. -]*\.(?:gif|png|webp|jpe?g))(?:\?[a-z0-9_.=&-]{1,80})?$~iD',$ref,$m)?$m[1]:null;
    }

    private static function property(string $props,string $key): string {
        $token='s:'.strlen($key).':"'.$key.'";';
        if (strlen($props)>65536 || substr_count($props,$token)!==1 ||
            !preg_match('~'.preg_quote($token,'~').'s:(\d{1,3}):"([^"\x00-\x1f]{1,900})";~',$props,$m)
            || (int)$m[1]!==strlen($m[2])) return '';
        return $m[2];
    }
    public function reader(string $table,string $prefix): ?Closure {
        if ($table===$prefix.'themestylesheets') return function(array $row): void {
            $id=$row['tid']??'';
            if (($row['name']??'')!=='global.css' || !preg_match('/^[1-9]\d{0,8}$/D',$id)
                || count($this->sheets)>=100 || strlen($row['stylesheet']??'')>1048576) return;
            $this->sheets[$id]=array_key_exists($id,$this->sheets)?[]:self::stylesheet($row['stylesheet']??'');
        };
        if ($table!==$prefix.'themes') return null;
        return function(array $row): void {
            $id=$row['tid']??'';
            if (!preg_match('/^[1-9]\d{0,8}$/D',$id) || count($this->themes)>=100) return;
            if (($row['def']??'')==='1') {
                $this->selected=$this->seenDefault?0:(int)$id;
                $this->seenDefault=true;
            }
            if (isset($this->seen[$id])) {
                unset($this->themes[$id],$this->masters[$id]);
                return;
            }
            if (count($this->seen)>=100) return;
            $this->seen[$id]=true;
            if (!isset($row['pid']) || ($row['allowedgroups']??'')!=='all') return;
            $set=['name'=>plain(mb_substr($row['name']??'',0,120)),'parent'=>(string)$row['pid']];
            // Read two bounded strings without ever deserializing the blob.
            $props=$row['properties']??'';
            if (str_contains($props,'s:4:"logo";')) $set['logo']=self::property($props,'logo');
            if (str_contains($props,'s:6:"imgdir";')) $set['imgdir']=self::property($props,'imgdir');
            if ($set['parent']==='0') {
                $this->masters[$id]=$set;
                return;
            }
            $this->themes[$id]=$set;
        };
    }
    public function prepare(?string $root,?string $sourceDigest=null): string {
        return $this->collect($root,$sourceDigest);
    }
    protected function design(int $id,array $set,?string $root): ?array {
        if (!$set) return null;
        // MyBB uses the nearest global.css in the theme hierarchy. A local
        // override replaces the parent sheet. Skip cycles and private parents.
        $css=null;$inherited=false;
        foreach ($this->lineage($id,$this->masters) as $source=>$parent) {
            if ($css===null && isset($this->sheets[$source])) {
                $css=$this->sheets[$source];
                if ($source!==$id && $css) $inherited=true;
            }
            if (!isset($set['logo']) && isset($parent['logo'])) $logoSource=$source;
            $set+=$parent;
        }
        $css??=[];
        if ($css) $this->report['stylesheets']++;
        $logo=$banner=null;
        if ($root && isset($set['logo'])) {
            $ref=$set['logo'];
            $token='{$theme[\'imgdir\']}/';
            if (str_starts_with($ref,$token) && !empty($set['imgdir']))
                $ref=rtrim($set['imgdir'],'/').'/'.substr($ref,strlen($token));
            if ($path=$this->imagePath($ref)) $logo=$this->image($root,[$path]);
            if ($logo && isset($logoSource)) $inherited=true;
        }
        if ($root && !empty($css['mast'])) $banner=$this->image($root,[$css['mast']]);
        if ($inherited) $this->report['inheritedThemes']++;
        return $this->project($id,$set,$css,$logo,$banner,$root);
    }
}
