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
    private array $sets=[],$fields=[],$overrides=[],$settings=[];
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
    private static function paths(array $map): array {
        $paths=[];
        foreach (['front','front-dark','mobile','mobile-dark'] as $variant) {
            $value=$map[$variant]??null;
            if (is_array($value)) $value=$value['path']??$value['file']??$value['location']??null;
            if (is_string($value) && $value!=='' && strlen($value)<=1024) $paths[$variant]=$value;
        }
        return $paths;
    }
    private function extract(string $file,string $prefix,string $version): void {
        (new DumpReader())->read($file,function(string $table) use ($prefix,$version) {
            if ($table===$prefix.'core_applications') return static function(array $r) use ($version) {
                if (($r['app_directory']??null)==='core' && preg_match('/^([45])\./',$r['app_version']??'',$m))
                    ensure($m[1]===$version,'Theme source version mismatch.');
            };
            if ($table===$prefix.'core_themes') return function(array $r) {
                $id=self::number($r['set_id']??null);
                ensure($id && !isset($this->sets[$id]),'Invalid or duplicate theme ID.');
                $name=trim($r['set_name']??'');
                if (!preg_match('/^[\pL\pN\pM _.,()&+-]{1,60}$/uD',$name)) $name='Imported theme '.$id;
                $values=[];
                foreach (['set_view_options','set_theme_editor_data','set_css_variables'] as $field)
                    self::options(self::map($r[$field]??null),$values);
                $paths=self::paths(self::map($r['set_logo_data']??null));
                $parent=self::number($r['set_parent_id']??null);
                $this->sets[$id]=compact('name','values','parent','paths');
            };
            if ($table===$prefix.'core_theme_settings_values') return function(array $r) {
                $id=self::number($r['sv_id']??null);
                $value=$r['sv_value']??'';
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
                    $type=strtolower($r[$base.'type']??'');
                    if (!$set || !self::slot($key,'light') || !in_array($type,['color','colour','text','number','select','radio','range','font','size'],true)) return;
                    $id=self::number($r[$base.'id']??null);
                    $default=$r[$base.'default']??'';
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
        });
        ensure($this->sets,'No theme records. Check the prefix and SQL backup.');
        $this->report['sourceThemes']=count($this->sets);
        foreach ($this->fields as $id=>$field) {
            $set=$field['set'];
            $this->settings[$set]??=[];
            self::collect($this->settings[$set],$field['key'],$this->overrides[$id]??$field['default']);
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
    private static function logo(string $root,string $relative): ?string {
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
        if ((@getimagesizefromstring($bytes)['mime']??'')!=='image/'.($ext==='jpg'?'jpeg':$ext)) return null;
        try {
            $image=galleryNormalize($bytes);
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
        if (!$mapped && !$logo) {$this->report['unsupportedThemes']++;return null;}
        return compact('palette','mapped','adjusted','layout','logo');
    }
    public function run(string $version,string $file,string $prefix,?string $directory,bool $apply): array {
        $root=$directory===null?null:self::logoRoot($directory);
        if ($root) ensure(galleryGdReady(),'Enable GD and fileinfo for raster logos, or omit --logos.');
        OfflineSource::read($file,function($path) use($root,$prefix,$version) {
            ensure(!$root || !str_starts_with(nativePathKey($path),nativePathKey($root)),'Use a logo folder separate from the SQL backup.');
            $this->extract($path,$prefix,$version);
        });
        // Decode files before taking the write lock. Temporary SQLite storage
        // bounds memory when many designs include private artwork.
        $stage=new PDO('sqlite:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $stage->exec('CREATE TABLE candidates(id INTEGER PRIMARY KEY,data TEXT)');
        $insert=$stage->prepare('INSERT INTO candidates VALUES(?,?)');
        foreach ($this->sets as $id=>$set) {
            $design=$this->design($id,$root);
            if ($design) $insert->execute([$id,json_encode($design,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]);
        }
        return atomic(function() use ($apply,$version,$stage) {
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
                add('legacy',['kind'=>'theme-design','source_id'=>(string)$id,'local_id'=>$local,
                    'original'=>json_encode(['version'=>$version,'mapped'=>$design['mapped'],'adjusted'=>$design['adjusted']],JSON_THROW_ON_ERROR)]);
                $this->report['mappedSettings']+=$design['mapped'];
                $this->report['contrastAdjustments']+=$design['adjusted'];
                $this->report['themes']++;
            }
            if ($this->report['themes']) add('audit',['actor'=>null,'event'=>'Staged '.$this->report['themes'].' private theme designs','created'=>time()]);
            return ['status'=>$apply?'imported privately':'preview only','version'=>$version]+$this->report;
        },!$apply);
    }
}
