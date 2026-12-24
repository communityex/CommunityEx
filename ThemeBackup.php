<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

require_once __DIR__.'/OfflineSource.php';
require_once __DIR__.'/ThemeImport.php';
require_once __DIR__.'/Gallery.php';

function themeBackupCommand(array $args): array {
    $apply=end($args)==='--apply';
    if ($apply) array_pop($args);
    $root=null;
    if (count($args)>=4 && $args[count($args)-2]==='--logos') {
        $root=array_pop($args);
        array_pop($args);
    }
    ensure(in_array(count($args),[2,3],true) && in_array($args[0],['4','5'],true),
        'Expected theme-backup 4|5 FILE [PREFIX] [--logos DIRECTORY] [--apply].');
    $prefix=$args[2]??'';
    ensure(preg_match('/^[A-Za-z0-9_]{0,64}$/D',$prefix),'Use a simple SQL table prefix.');
    return (new ThemeBackup())->run($args[0],$args[1],$prefix,$root,$apply);
}

// Only recognized data keys can enter the design projection. The source
// theme never controls a stylesheet, selector, layout file or PHP callback.
final class ThemeBackup {
    private const SLOTS=[
        'base'=>['base','page','pagebg','pagebackground','bodybackground','bodybg','background','background1','sitebackground','canvas'],
        'paper'=>['paper','card','cardbackground','contentbackground','boxbackground','areabackground','background2','surface','surface1'],
        'ink'=>['ink','text','text1','textprimary','primarytext','bodytext','foreground','foreground1','fontcolor'],
        'accent'=>['accent','link','links','linktext','textlink','hyperlink','linknormal','primarylink'],
        'button'=>['button','buttons','buttonprimary','primarybutton','buttonprimarybackground','primarybuttonbackground','buttonbackground','primary','brand','brandprimary','action'],
        'radius'=>['radius','borderradius','cardradius','boxradius','radius1'],
        'width'=>['width','maxwidth','pagewidth','sitewidth','contentwidth','layoutmaxwidth','containermaxwidth'],
        'font'=>['font','fontfamily','bodyfontfamily','textfont','fontstack','fontbody'],
        'density'=>['density','layoutdensity','contentdensity'],
        'scheme'=>['defaultscheme','colorscheme','scheme']
    ];
    private array $sets=[],$fields=[],$overrides=[],$settings=[],$defaults=[];
    // V4 FLine uses separate upload settings for its header, guest panel
    // and slides. Only these static images can stand in for an absent banner.
    private const COVER_SLOTS=[
        'veilon_header_background_image'=>null,
        'veilon_guestmessage_cover'=>'veilon_guestmessage',
        'veilon_s1i'=>'veilon_slider_enable'
    ];
    private array $coverValues=[];
    private array $languageCounts=[],$localizedNames=[];
    private ?PDO $prepared=null;
    private array $report=['sourceThemes'=>0,'themes'=>0,'mappedSettings'=>0,'contrastAdjustments'=>0,
        'logos'=>0,'logosUnavailable'=>0,'logosNotRequested'=>0,'unsupportedThemes'=>0,'invalidParents'=>0,'alreadyImported'=>0];

    private static function number(mixed $value): int {
        return is_string($value) && ctype_digit($value) && (string)(int)$value===$value?(int)$value:0;
    }
    private static function map(mixed $value): array {
        if (is_array($value)) return $value;
        if (!is_string($value) || strlen($value)>4194304) return [];
        $data=json_decode($value,true,12);
        return is_array($data)?$data:[];
    }
    private static function slot(string $key,string $mode): ?array {
        if (!preg_match('/^[a-z0-9_-]{1,100}$/iD',$key)) return null;
        $key=preg_replace('/^(?:set__|--)?(?:i[-_]|ips[-_])?/','',strtolower($key));
        $key=str_replace(['-','_'],'',$key);
        if (preg_match('/^(dark|light)|(?:dark|light)$/',$key,$m)) {
            $mode=$m[0];
            $key=preg_replace('/^(dark|light)|(?:dark|light)$/','',$key);
        }
        $key=preg_replace('/^(?:colou?rs?)|(?:colou?rs?)$/','',$key);
        foreach (self::SLOTS as $slot=>$names)
            if (in_array($key,$names,true)) return [isset(PALETTE_SWATCHES[$slot])?$mode:'options',$slot];
        return null;
    }
    private static function collect(array &$values,string $name,mixed $value,string $mode='light'): void {
        $slot=self::slot($name,$mode);
        if (!$slot) return;
        [$group,$key]=$slot;
        if (is_array($value)) {
            if (array_is_list($value) && count($value)===3 && count(array_filter($value,'is_int'))===3)
                $value=implode(',',$value);
            else {
                foreach (['default'=>$mode,'value'=>$mode,'light'=>'light','dark'=>'dark'] as $part=>$variant)
                    if (isset($value[$part]) && is_scalar($value[$part])) self::collect($values,$name,$value[$part],$variant);
                return;
            }
        }
        if (!is_string($value) && !is_int($value)) return;
        $raw=trim((string)$value);
        if ($raw==='' || strlen($raw)>160) return;
        if ($key==='scheme') {
            if (in_array($raw,['light','dark'],true)) $values['layout']=$raw==='dark'?'midnight':'classic';
            return;
        }
        if ($group==='options') {
            if (!preg_match('/^[a-z0-9 ,_"\'-]+$/iD',$raw)) return;
        } elseif (!preg_match('/^(?:#[0-9a-f]{3,8}|(?:rgb|hsl)?\(?[0-9 %,\t]+\)?)$/iD',$raw)) return;
        $values[$group][$key]=$raw;
    }
    private static function options(array $map,array &$values,string $mode='light',int $depth=0): void {
        if ($depth>3) return;
        $name=$map['key']??$map['setting_key']??$map['name']??null;
        if (is_string($name)) self::collect($values,$name,$map['value']??$map['default']??null,$mode);
        foreach ($map as $key=>$v) {
            if (is_array($v) && (is_int($key) || in_array($key,['light','dark','palette','colors','variables','settings','design'],true)))
                self::options($v,$values,in_array($key,['light','dark'],true)?$key:$mode,$depth+1);
            elseif (is_string($key)) self::collect($values,$key,$v,$mode);
        }
    }
    // Some custom designs package their artwork in named CSS variables and
    // their support links in the header. Recover data only. Never install the
    // stylesheet, HTML, template code, event handlers or remote assets.
    // A wordmark can have a caption drawn by a theme pseudo-element.
    // Import only a short, unambiguous literal. Never run CSS or copy rules.
    public static function logoCaption(string $css,string $header): string {
        if (strlen($css)>4194304 || strlen($header)>262144 || str_contains($header.$css,'<?')) return '';
        $header=preg_replace('~<!--.*?-->|<(script|template|noscript)\b[^>]*>.*?</\1\s*>~is','',$header)??'';
        preg_match_all('~<style(?:\s[^>]*)?>([^<]*)</style\s*>~i',$header,$styles);
        $combined=preg_replace('~/\*.*?\*/~s','',$css."\n".implode("\n",$styles[1]))??'';
        $label='';
        foreach (explode('}',$combined) as $part) {
            $i=strrpos($part,'{');
            if ($i===false || !preg_match('~\.ipsLogo__text(?:\:has\(\.ipsLogo__name\))?::?after\s*$~iD',substr($part,0,$i))) continue;
            if (!preg_match('~(?:^|;)\s*content\s*:\s*([\'"])([^\'"\\\\<>;{}\p{C}]{1,90})\1\s*(?:!important\s*)?(?:;|$)~iu',substr($part,$i+1),$m)) continue;
            $found=trim($m[2]);
            if ($found==='' || ($label!=='' && $found!==$label)) return '';
            $label=$found;
        }
        return $label;
    }

    private static function customDesign(string $css,string $header,bool $dark): array {
        $out=[];$colors=[];
        if (strlen($css)<=4194304 && !str_contains($css,'<?')) {
            $css=preg_replace('~/\*.*?\*/~s','',$css)??'';
            foreach (explode(';',$css) as $chunk) {
                if (!preg_match('/--(?:[a-z0-9_]+-){0,4}(page|canvas|ink|surface|paper|title|copy|primary|link|accent|button|blue|orange)\s*:\s*(#[a-f0-9]{6})\s*$/iD',$chunk,$m)) continue;
                $colors[strtolower($m[1])]??=$m[2];
            }
            // Reading a data URI from a precise property excludes tile icons,
            // arbitrary background URLs and external resources.
            if (preg_match_all('~--(?:[a-z0-9_]+-){0,4}(logo|wordmark|banner|hero|art)\s*:\s*url\(\s*(["\']?)(data:image/(?:png|jpeg|gif|webp|svg\+xml);base64,[a-z0-9+/=]++)\2\s*\)\s*(?=[;}])~i',$css,$matches,PREG_SET_ORDER)) {
                foreach (array_slice($matches,0,12) as $m) {
                    $key=in_array(strtolower($m[1]),['logo','wordmark'],true)?'logo':'banner';
                    if (isset($out[$key]) || strlen($m[3])>2800000) continue;
                    try {$out[$key]=artwork($m[3]);}
                    catch (Problem) {continue;}
                }
            }
            // Only map clearly contrasting surfaces. Color names alone are
            // ambiguous across light and dark custom palettes.
            $base=$colors['page']??$colors['canvas']??($dark?($colors['ink']??null):null);
            $paper=$colors['surface']??$colors['paper']??null;
            $ink=$colors['copy']??$colors['title']??null;
            $accent=$colors['link']??$colors['accent']??$colors['blue']??null;
            $button=$colors['button']??$colors['orange']??$colors['primary']??null;
            if ($base && $paper && $ink && $accent && $button && ($out || isset($colors['page'])))
                $out['colors']=compact('base','paper','ink','accent','button');
        }
        $caption=self::logoCaption($css,$header);
        if ($caption!=='') $out['fields']['strapline']=$caption;
        $fields=self::headerLinks($header);
        if ($fields) $out['fields']=$fields+($out['fields']??[]);
        return $out;
    }

    private static function headerLabel(DOMElement $anchor): string {
        for ($node=$anchor;$node instanceof DOMElement;$node=$node->parentNode) {
            if ($node->hasAttribute('hidden') || strtolower(trim($node->getAttribute('aria-hidden')))==='true'
                || in_array($node->tagName,['template','noscript','script','style'],true)) return '';
        }
        // Do not import the markup or fetch the image behind a linked logo.
        $images=$anchor->getElementsByTagName('img');
        foreach ([$anchor->textContent,$anchor->getAttribute('aria-label'),
            $images->length===1?$images->item(0)->getAttribute('alt'):'',$anchor->getAttribute('title')] as $raw) {
            $text=trim(preg_replace('/[\p{Z}\p{C}\p{So}\x{FE0E}\x{FE0F}]+/u',' ',$raw)??'');
            if ($text!=='') return mb_strlen($text)<=90 && strpbrk($text,'<>')===false?$text:'';
        }
        return '';
    }

    // Without the support heading, require a product-specific navigation
    // landmark. Ordinary header and footer links must not become products.
    private static function productStrip(DOMElement $anchor): bool {
        for ($node=$anchor->parentNode,$i=0;$node instanceof DOMElement && $i<6;$node=$node->parentNode,$i++) {
            if (preg_match('/(?:^|\s)(?:product|brand)[-_]?(?:links|bar|strip|nav)(?:\s|$)/i',
                $node->getAttribute('class').' '.$node->getAttribute('id'))) return true;
            if (($node->tagName==='nav' || $node->getAttribute('role')==='navigation')
                && preg_match('/^(?:products|product links|our products)$/iD',trim($node->getAttribute('aria-label')))) return true;
        }
        return false;
    }

    public static function headerLinks(string $header): array {
        if ($header==='' || strlen($header)>262144 || str_contains($header,'<?')) return [];
        $header=preg_replace('~<!--.*?-->|<(style|script|template|noscript)\b[^>]*>.*?</\1\s*>~is','',$header)??'';
        if (stripos($header,'<a')===false || !class_exists(DOMDocument::class)) return [];
        $doc=new DOMDocument();
        if (!@$doc->loadHTML('<meta charset="utf-8">'.$header,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) return [];
        $fields=[];$links=[];$products=[];
        foreach ($doc->getElementsByTagName('a') as $anchor) {
            $url=trim($anchor->getAttribute('href'));
            $title=self::headerLabel($anchor);
            if ($title==='' || strlen($url)>350 ||
                !str_starts_with($url,'https://') || !filter_var($url,FILTER_VALIDATE_URL) ||
                preg_match('/[\\\\\s@?#]/',$url) || parse_url($url,PHP_URL_USER)!==null) continue;
            if (preg_match('/\b(?:donat(?:e|ion|ions)|contribute|help fund|support us)\b/iu',$title)) {
                if (preg_match('/\b(?:annual|annually|yearly|recurring|monthly)\b/iu',$title)) $fields['annual_url']??=$url;
                elseif (preg_match('/\b(?:once|lifetime|one[- ]time)\b/iu',$title)) $fields['support_url']??=$url;
                elseif (!isset($fields['support'])) {
                    // The heading can link to the whole category independently
                    // of the one-time and recurring product buttons.
                    $fields['support']=$title;
                    $fields['support_page_url']=$url;
                }
            } elseif (mb_strlen($title)<=30 && in_array(parse_url($url,PHP_URL_PATH),['/',null,''],true)) {
                // A desktop and mobile copy of the same destination use one slot.
                $key=strtolower(rtrim($url,'/'));
                $links[$key]??=[$url,$title];
                if (self::productStrip($anchor)) $products[$key]??=[$url,$title];
            }
        }
        if (empty($fields['support'])) {
            $links=$products;
            $fields=[];
        }
        $slots=['product','second','third'];
        foreach (array_values(array_slice($links,0,count($slots))) as $i=>[$url,$title]) {
            $field=$slots[$i];
            $fields[$field]=$title;$fields[$field.'_url']=$url;
        }
        return $fields;
    }

    private static function paths(array $map): array {
        $paths=[];
        foreach (['front','front-dark','mobile','mobile-dark'] as $variant) {
            $value=$map[$variant]??null;
            // v4 also stores a relative filename under "url". It goes through
            // the same local path checks as every other logo. Never fetch it.
            if (is_array($value)) $value=$value['path']??$value['file']??$value['location']??$value['url']??null;
            if (is_string($value) && $value!=='' && strlen($value)<=1024) $paths[$variant]=$value;
        }
        return $paths;
    }
    private static function coverValue(string $value): string {
        if ($value==='0' || $value==='1') return $value;
        return preg_match('~^monthly_[0-9]{4}_(?:0[1-9]|1[0-2])/[a-z0-9_()-][a-z0-9_. ()-]{0,249}\.(?:png|gif|webp|jpe?g)$~iD',$value)
            ?$value:'';
    }
    // The localized title can be the only name in newer backups. The
    // language table is shared with the forum, group and menu imports.
    public function languageWord(array $row): void {
        $lang=self::number($row['lang_id']??null);
        if (!$lang || (!isset($this->languageCounts[$lang]) && count($this->languageCounts)>=256)) return;
        $this->languageCounts[$lang]=1+($this->languageCounts[$lang]??0);
        if (!preg_match('/^core_theme_set_title_([1-9][0-9]{0,9})$/D',$row['word_key']??'',$m)) return;
        if (count($this->localizedNames[$lang]??[])>=256) return;
        foreach (['word_custom','word_default'] as $field) {
            $raw=$row[$field]??'';
            if (strlen($raw)>1024) continue;
            $name=self::label($raw);
            if ($name!=='') {
                $this->localizedNames[$lang][(int)$m[1]]=$name;
                break;
            }
        }
    }
    private static function label(string $raw): string {
        $name=trim(str_replace("\u{a0}",' ',html_entity_decode($raw,ENT_QUOTES|ENT_HTML5,'UTF-8')));
        return preg_match('/^[\pL\pN\pM _.,()&+\'’:-]{1,60}$/uD',$name)?$name:'';
    }
    private function extract(string $file,string $prefix,string $version): void {
        (new DumpReader())->read($file,fn(string $table)=>$table===$prefix.'core_sys_lang_words'
            ?$this->languageWord(...):$this->reader($table,$prefix,$version));
        ensure($this->sets,'No theme records. Check the prefix and SQL backup.');
    }

    public function reader(string $table,string $prefix,string $version=''): ?Closure {
            if ($table===$prefix.'core_applications') return static function(array $r) use ($version) {
                if (($r['app_directory']??null)==='core' && preg_match('/^([45])\./',$r['app_version']??'',$m))
                    ensure($m[1]===$version,'Theme source version mismatch.');
            };
            if ($table===$prefix.'core_themes') return function(array $r) use ($version) {
                $id=self::number($r['set_id']??null);
                ensure($id && !isset($this->sets[$id]),'Invalid or duplicate theme ID.');
                if (($r['set_is_default']??'')==='1') $this->defaults[]=$id;
                $name=self::label($r['set_name']??'')?:'Imported theme '.$id;
                $values=[];
                foreach (['set_view_options','set_theme_editor_data','set_css_variables'] as $field)
                    self::options(self::map($r[$field]??null),$values);
                $paths=self::paths(self::map($r['set_logo_data']??null));
                $parent=self::number($r['set_parent_id']??null);
                $custom=self::customDesign((string)($r['set_custom_css']??''),(string)($r['set_custom_header']??''),($values['layout']??'')==='midnight');
                if (isset($custom['colors'])) {
                    $mode=($values['layout']??'')==='midnight'?'dark':'light';
                    $values[$mode]=($values[$mode]??[])+$custom['colors'];
                    unset($custom['colors']);
                }
                // Automatic SQL imports supply the table shape before version detection.
                $classicFields=$version==='4' || ($version==='' && array_key_exists('set_skin_gen_data',$r)
                    && !array_key_exists('set_css_variables',$r));
                $this->sets[$id]=compact('name','values','parent','paths','custom','classicFields');
            };
            if ($table===$prefix.'core_theme_settings_values') return function(array $r) {
                $id=self::number($r['sv_id']??null);
                $value=$r['sv_value']??'';
                // Values may precede the field table. A cleared, invalid or
                // ambiguous upload must not revive an old default picture.
                if ($id) $this->coverValues[$id]=isset($this->coverValues[$id])?'':self::coverValue($value);
                if ($id && strlen($value)<=160 && preg_match('/^[a-z0-9 %,#()_"\'-]+$/iD',$value)) {
                    ensure(!isset($this->overrides[$id]),'Duplicate theme value reference.');
                    $this->overrides[$id]=$value;
                }
            };
            if ($table===$prefix.'core_theme_settings_fields' || $table===$prefix.'core_theme_editor_settings') {
                $base=$table===$prefix.'core_theme_settings_fields'?'sc_':'setting_';
                return function(array $r) use ($base) {
                    $set=self::number($r[$base.'set_id']??null);
                    $key=$r[$base.'key']??'';
                    if ($base==='sc_') {
                        if ($key==='body_font') $key='font';
                        if ($key==='theme_width' || preg_match('/^(?:[a-z0-9]{1,32}_)?layout_container_max_width$/D',$key)) $key='width';
                    }
                    $type=strtolower($r[$base.'type']??'');
                    $id=self::number($r[$base.'id']??null);
                    $default=$r[$base.'default']??'';
                    if ($set && $id && $base==='sc_' && (
                        ($type==='upload' && array_key_exists($key,self::COVER_SLOTS)) ||
                        (in_array($type,['other','yesno'],true) && in_array($key,self::COVER_SLOTS,true)))) {
                        ensure(!isset($this->fields[$id]),'Duplicate theme field ID.');
                        $this->fields[$id]=['set'=>$set,'key'=>$key,'default'=>self::coverValue($default),'cover'=>true];
                        return;
                    }
                    if (!$set || !self::slot($key,'light') || !in_array($type,['color','colour','text','number','select','radio','range','font','size'],true)) return;
                    if (strlen($default)>160) $default='';
                    if ($base==='sc_' && $id) {
                        ensure(!isset($this->fields[$id]),'Duplicate theme field ID.');
                        $this->fields[$id]=compact('set','key','default');
                    } else {
                        $this->settings[$set]??=[];
                        self::collect($this->settings[$set],$key,$default);
                    }
                };
            }
            return null;
    }
    private function finishSettings(): void {
        $this->report['sourceThemes']=count($this->sets);
        ksort($this->languageCounts,SORT_NUMERIC);
        arsort($this->languageCounts,SORT_NUMERIC);
        $lang=(int)(getenv('CX_LANGUAGE_ID')?:array_key_first($this->languageCounts));
        foreach ($this->localizedNames[$lang]??[] as $id=>$title)
            if (isset($this->sets[$id])) $this->sets[$id]['name']=$title;
        $bySet=$covers=[];
        foreach ($this->fields as $id=>$field) {
            if (isset($field['cover'])) {
                $set=$field['set'];$slot=$field['key'];
                if (!empty($this->sets[$set]['classicFields'])) {
                    $covers[$set][$slot]=isset($covers[$set][$slot])?'':($this->coverValues[$id]??$field['default']);
                }
                continue;
            }
            $bySet[$field['set']][$field['key']]=$this->overrides[$id]??$field['default'];
        }
        foreach ($covers as $set=>$slots) foreach (self::COVER_SLOTS as $slot=>$gate) {
            if ($gate!==null && ($slots[$gate]??'')!=='1') continue;
            if (str_starts_with($slots[$slot]??'','monthly_')) $this->sets[$set]['covers'][]=$slots[$slot];
        }
        foreach ($bySet as $set=>$settings) {
            $this->settings[$set]??=[];
            $mode='light';
            if (!empty($this->sets[$set]['classicFields']) && isset($settings['page_background'],$settings['area_background'],$settings['text_color'])) {
                // In a single v4 palette, light/dark text and surface fields
                // are secondary shades, not alternate display modes.
                unset($settings['text_light'],$settings['text_dark'],$settings['area_background_light'],$settings['area_background_dark']);
                if (isset($settings['primary_button'])) unset($settings['brand_primary']);
                $page=$settings['page_background'];
                if (!isset($this->sets[$set]['values']['layout']) && preg_match('/^#[0-9a-f]{6}$/iD',$page)
                    && paletteContrast($page,'#ffffff')>paletteContrast($page,'#000000')) {
                    $mode='dark';
                    $this->settings[$set]['layout']='midnight';
                }
            }
            foreach ($settings as $key=>$value) self::collect($this->settings[$set],$key,$value,$mode);
        }
        foreach ($this->sets as $id=>$set)
            $this->sets[$id]['values']=array_replace_recursive($this->settings[$id]??[],$set['values']);
    }

    private static function logoRoot(string $path): string {
        ensure($path!=='' && !preg_match('~[\x00-\x1f]|://|^[/\\\\]{2}~',$path) && !str_contains(substr($path,2),':')
            && (PHP_OS_FAMILY==='Windows'?preg_match('~^[a-z]:[/\\\\]~i',$path):str_starts_with($path,'/')),
            'Choose an absolute local logo directory.');
        $root=realpath($path);
        ensure($root && is_dir($root) && dirname($root)!==$root && !is_link($path) && nativePathKey($root)===nativePathKey($path),
            'Choose an existing dedicated directory without links or traversal.');
        foreach ([__DIR__,realpath(dataDir())?:dataDir()] as $dir)
            ensure(!str_starts_with(nativePathKey($root),nativePathKey($dir)) && !str_starts_with(nativePathKey($dir),nativePathKey($root)),
                'Keep logos separate from the application and database.');
        return $root;
    }
    private static function logo(string $root,string $relative,bool $cover=false): ?string {
        if (!preg_match('~\.(png|gif|webp|jpe?g)$~iD',$relative,$match)) return null;
        $path=$root;
        foreach (explode('/',$relative) as $part) {
            if (!preg_match('/^[\pL\pN_-][\pL\pN _().-]{0,254}$/uD',$part) || rtrim($part,' .')!==$part ||
                preg_match('/^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)/iD',$part)) return null;
            $path.=DIRECTORY_SEPARATOR.$part;
            if (is_link($path)) return null;
        }
        $real=realpath($path);
        if (!$real || nativePathKey($real)!==nativePathKey($path)) return null;
        $stat=@lstat($real);
        if (!$stat || ($stat['mode']&0170000)!==0100000 || $stat['nlink']!==1 || $stat['size']<1 || $stat['size']>2097152) return null;
        $fp=@fopen($real,'rb');
        if (!$fp) return null;
        try {
            $opened=fstat($fp);
            if (!$opened || $opened['dev']!==$stat['dev'] || $opened['ino']!==$stat['ino'] || $opened['nlink']!==1) return null;
            $bytes=stream_get_contents($fp,2097153);
            if (!is_string($bytes) || strlen($bytes)!==$stat['size']) return null;
        } finally {fclose($fp);}
        $ext=strtolower($match[1]);
        $info=@getimagesizefromstring($bytes);
        if (($info['mime']??'')!=='image/'.($ext==='jpg'?'jpeg':$ext)) return null;
        if ($cover && ($info[0]<320 || $info[1]<80)) return null;
        try {
            $image=galleryNormalize($bytes);
            // A fully transparent spacer must not replace the site's title.
            // Inspect only the bounded, normalized truecolor output.
            if ($image['mime']==='image/png') {
                $png=@imagecreatefromstring($image['photo']);
                if (!$png) return null;
                $visible=false;
                for ($y=0;$y<$image['height'];$y++) for ($x=0;$x<$image['width'];$x++)
                    if ((imagecolorat($png,$x,$y)>>24)<127) {$visible=true;break 2;}
                if (!$visible) return null;
            }
            return artwork('data:'.$image['mime'].';base64,'.base64_encode($image['photo']));
        } catch (Problem) {return null;}
    }

    // Reuse the standard palette converter and its contrast checks. Only the
    // small allowlisted scalar map goes into its temporary JSON input.
    private static function palette(array $values): array {
        unset($values['layout']);
        if (!$values) return [[],0,0];
        $fp=tmpfile();
        ensure($fp,'Cannot create temporary theme projection.');
        try {
            $data=json_encode($values,JSON_THROW_ON_ERROR);
            ensure(fwrite($fp,$data)===strlen($data) && fflush($fp),'Cannot write temporary theme projection.');
            $result=ThemeDesignReader::inspect(stream_get_meta_data($fp)['uri'],'json');
            return [$result['palette'],count($result['mapped']),count($result['adjusted'])];
        } catch (Problem $e) {
            if (!str_starts_with($e->getMessage(),'No supported design settings')) throw $e;
            return [[],0,0];
        } finally {fclose($fp);}
    }
    private function design(int $id,?string $root): ?array {
        $values=$paths=$seen=[];
        for ($key=$id;$key;$key=$this->sets[$key]['parent']) {
            if (isset($seen[$key]) || !isset($this->sets[$key])) {
                $this->report['invalidParents']++;
                $values=$this->sets[$id]['values'];
                $paths=$this->sets[$id]['paths'];
                break;
            }
            $seen[$key]=true;
            $values=array_replace_recursive($this->sets[$key]['values'],$values);
            $paths+=$this->sets[$key]['paths'];
        }
        [$palette,$mapped,$adjusted]=self::palette($values);
        $layout=$values['layout']??'classic';
        $mapped+=(int)isset($values['layout']);
        $logo=null;
        if ($paths && $root) {
            $order=$layout==='midnight'?['front-dark','front','mobile-dark','mobile']:['front','front-dark','mobile','mobile-dark'];
            foreach ($order as $type) if (isset($paths[$type]) && ($logo=self::logo($root,$paths[$type]))) break;
            if (!$logo) $this->report['logosUnavailable']++;
        } elseif ($paths) $this->report['logosNotRequested']++;
        $custom=$this->sets[$id]['custom']??[];
        $logo??=$custom['logo']??null;
        if ($root && empty($custom['banner'])) {
            foreach ($this->sets[$id]['covers']??[] as $path) {
                $banner=self::logo($root,$path,true);
                if ($banner) {$custom['banner']=$banner;break;}
            }
        }
        if (!$mapped && !$logo && !$custom) {$this->report['unsupportedThemes']++;return null;}
        return compact('palette','mapped','adjusted','layout','logo')+$custom;
    }
    public function run(string $version,string $file,string $prefix,?string $directory,bool $apply): array {
        $root=$directory===null?null:self::logoRoot($directory);
        if ($root) ensure(galleryGdReady(),'Enable GD and fileinfo for raster logos, or omit --logos.');
        OfflineSource::read($file,function($path) use($root,$prefix,$version) {
            ensure(!$root || !str_starts_with(nativePathKey($path),nativePathKey($root)),'Use a logo folder separate from the SQL backup.');
            $this->extract($path,$prefix,$version);
        });
        $this->prepare($root);
        return atomic(fn()=>$this->save($version,$apply,false),!$apply);
    }

    /** Prepare a bounded, non-executable theme projection before the import transaction. */
    public function prepare(?string $root,?string $sourceDigest=null): string {
        $this->finishSettings();
        if ($root!==null && !galleryGdReady()) $root=null;
        $hash=hash_init('sha256');
        $branding=$sourceDigest!==null?$this->localBranding($sourceDigest):[];
        // Decode files before taking the write lock. Temporary SQLite storage
        // bounds memory when many designs include private artwork.
        $stage=new PDO('sqlite:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $this->prepared=$stage;
        $stage->exec('CREATE TABLE candidates(id INTEGER PRIMARY KEY,data TEXT)');
        $insert=$stage->prepare('INSERT INTO candidates VALUES(?,?)');
        foreach ($this->sets as $id=>$set) {
            $design=$this->design($id,$root);
            if (!$design) continue;
            if ($this->defaults===[$id] && $branding) {
                $design=array_replace($design,$branding);
            }
            $json=json_encode($design,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            hash_update($hash,$id.':'.hash('sha256',$json));
            $insert->execute([$id,$json]);
        }
        return hash_final($hash);
    }

    // A locally maintained logo or banner may be absent from the SQL export.
    // Require a server-side file pinned to the exact source and sole default.
    private function localBranding(string $digest): array {
        $file=dataDir().'/import-branding.json';
        if (!is_file($file) || is_link($file) || filesize($file)>6000000) return [];
        $config=json_decode((string)file_get_contents($file),true,5);
        if (!is_array($config) || !is_string($config['source']??null) ||
            !hash_equals($digest,$config['source']) || $this->defaults!==[$config['theme']??null]) return [];
        $out=[];
        foreach (['logo','banner'] as $key) if (is_string($config[$key]??null)) $out[$key]=artwork($config[$key]);
        if (in_array($config['layout']??'', ['classic','midnight'],true)) $out['layout']=$config['layout'];
        return $out;
    }

    /** Runs inside the caller's transaction, including rollback-only previews. */
    public function save(string $version,bool $apply,bool $activate=false): array {
            $stage=$this->prepared;
            ensure($stage!==null,'Prepare the theme designs first.');
            $count=value('SELECT count(*) FROM themes');
            foreach ($stage->query('SELECT * FROM candidates ORDER BY id') as $row) {
                $id=$row['id'];
                if (value("SELECT 1 FROM legacy WHERE kind='theme-design' AND source_id=?",[(string)$id])) {
                    $this->report['alreadyImported']++;continue;
                }
                ensure(++$count<=50,'The theme library would exceed its capacity. Review existing themes first.');
                $design=json_decode($row['data'],true,12,JSON_THROW_ON_ERROR);
                $label=$name=$this->sets[$id]['name'];
                for ($n=2;value('SELECT 1 FROM themes WHERE name=?',[$name]);$n++) $name=mb_substr($label,0,52).' ('.$n.')';
                $local=add('themes',['name'=>$name,'enabled'=>0,'palette'=>json_encode($design['palette'],JSON_THROW_ON_ERROR)]);
                add('theme_fields',['theme'=>$local,'name'=>'layout','value'=>$design['layout']]);
                if ($design['logo']) {
                    add('theme_fields',['theme'=>$local,'name'=>'art_logo','value'=>$design['logo']]);
                    add('theme_fields',['theme'=>$local,'name'=>'art_logo_key','value'=>substr(hash('sha256',$design['logo']),0,16)]);
                    $this->report['logos']++;
                }
                if (!empty($design['banner'])) {
                    if ($version==='4') add('theme_fields',['theme'=>$local,'name'=>'import_header','value'=>'cover']);
                    add('theme_fields',['theme'=>$local,'name'=>'art_banner','value'=>$design['banner']]);
                    add('theme_fields',['theme'=>$local,'name'=>'art_banner_key','value'=>substr(hash('sha256',$design['banner']),0,16)]);
                }
                foreach ($design['fields']??[] as $key=>$value)
                    add('theme_fields',['theme'=>$local,'name'=>$key,'value'=>$value]);
                if ($this->defaults===[$id]) {
                    $this->report['defaultName']=$name;
                    $this->report['headerFields']=count($design['fields']??[]);
                    $this->report['banner']=!empty($design['banner']);
                    $this->report['linkHosts']=array_values(array_unique(array_map(
                        static fn($url)=>parse_url($url,PHP_URL_HOST),
                        array_filter($design['fields']??[],static fn($k)=>str_ends_with($k,'_url'),ARRAY_FILTER_USE_KEY))));
                    if ($activate) {
                        // Only a successful activation on an initial import
                        // retires the installer choices. Keep every design editable.
                        query('UPDATE themes SET enabled=0,revision=revision+1 WHERE enabled=1 AND id<>?',[$local]);
                        query('UPDATE themes SET enabled=1 WHERE id=?',[$local]);
                        syncDefaultTheme($local);
                        $this->report['activated']=true;
                    }
                }
                add('legacy',['kind'=>'theme-design','source_id'=>(string)$id,'local_id'=>$local,
                    'original'=>json_encode(['version'=>$version,'mapped'=>$design['mapped'],'adjusted'=>$design['adjusted']],JSON_THROW_ON_ERROR)]);
                $this->report['mappedSettings']+=$design['mapped'];
                $this->report['contrastAdjustments']+=$design['adjusted'];
                $this->report['themes']++;
            }
            if ($this->report['themes']) add('audit',['actor'=>null,'event'=>'Staged '.$this->report['themes'].' private theme designs','created'=>time()]);
            return ['status'=>$apply?($activate?'imported':'imported privately'):'preview only','version'=>$version]+$this->report;
    }
}
