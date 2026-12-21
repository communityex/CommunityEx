<?php
declare(strict_types=1);
require_once __DIR__.'/ForumTheme.php';

/**
 * Read the SMF site's global design, never a member's preferences. Folder
 * names from settings identify children of the approved forum root only.
 * Source templates are neither opened nor installed.
 */
final class SmfTheme extends ForumTheme {
    protected const SOURCE='smf', LABEL='SMF', VERSION=2;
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
    private array $settings=[];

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

    protected function design(int $id,array $set,?string $root): ?array {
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
        return $this->project($id,$set,$css,$logo,$banner,$root);
    }

    public function prepare(?string $root,?string $sourceDigest=null): string {
        $settings=$this->settings;
        $versionOK=!isset($settings['smfVersion']) || preg_match('/^2\.[01](?:\.|$)/D',$settings['smfVersion']);
        $default=$settings['theme_guests']??$settings['theme_default']??'';
        $this->selected=preg_match('/^[1-9][0-9]{0,8}$/D',$default)?(int)$default:0;
        $set=$settings['knownThemes']??null;
        if ($set!==null) {
            $known=preg_match('/^[0-9]+(?:,\s*[0-9]+)*$/D',$set)?preg_split('/,\s*/',$set):[];
            if (!in_array($default,$known,true)) $this->selected=0;
        }
        return $this->collect($root,$sourceDigest,$versionOK);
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
