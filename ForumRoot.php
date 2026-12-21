<?php
declare(strict_types=1);

/** Link imported files without granting the web administrator arbitrary filesystem access. */
final class ForumRoot {
    private const CONFIG='Check forum-roots.json in the private data folder.';
    private const DENIED='Choose a forum root approved on this server.';
    private const INVALID='Use an absolute forum folder without links or traversal.';
    private const CHANGED='The forum media folders changed. Run a new preview.';
    private const MAP='import_media_folders';

    // Compare the request to the allowlist before doing any filesystem I/O on
    // that path. Even a failed Windows UNC lookup can contact a remote machine.
    private static function parts(string $relative): bool {
        if ($relative==='' || !mb_check_encoding($relative,'UTF-8') ||
            preg_match('~[\x00-\x1f\x7f:\\\\*?"<>|]~',$relative)) return false;
        foreach (explode('/',$relative) as $part) {
            if ($part==='' || $part[0]==='.' || preg_match('/[. ]$/D',$part)) return false;
            if (PHP_OS_FAMILY==='Windows' &&
                preg_match('/^(?:con|nul|prn|aux|com[0-9]|lpt[0-9])(?:\.|$)/iD',$part)) return false;
        }
        return true;
    }

    private static function absolute(string $path): string {
        if (PHP_OS_FAMILY==='Windows') $path=str_replace('\\','/',$path);
        $path=rtrim($path,'/');
        if (PHP_OS_FAMILY!=='Windows') {
            ensure(str_starts_with($path,'/') && self::parts(substr($path,1)),self::INVALID);
        } elseif (str_starts_with($path,'//')) {
            ensure(preg_match('~^//[a-zA-Z0-9_-][a-zA-Z0-9_.-]*/[^/]+/.+~D',$path)
                && self::parts(substr($path,2)),self::INVALID);
        } else {
            ensure(preg_match('~^[A-Za-z]:/~D',$path) && self::parts(substr($path,3)),self::INVALID);
        }
        return str_replace('/',DIRECTORY_SEPARATOR,$path);
    }

    private static function rules(): array {
        $path=dataDir().'/forum-roots.json';
        $entries=[];
        if (is_file($path)) {
            ensure(!is_link($path),self::CONFIG);
            $json=@file_get_contents($path);
            $entries=$json===false?null:json_decode($json,true,8);
            ensure(is_array($entries) && array_is_list($entries),self::CONFIG);
        }
        if ($env=getenv('CX_FORUM_ROOT')) $entries[]=$env;
        $rules=[];
        foreach ($entries as $entry) {
            if (is_string($entry)) $entry=['root'=>$entry];
            ensure(is_array($entry) && !array_diff(array_keys($entry),['root','base','libraries','nearby','constants']) &&
                (isset($entry['root'])!==isset($entry['base'])),self::CONFIG);
            $name=$entry['root']??$entry['base'];
            $libraries=$entry['libraries']??[];
            ensure(is_string($name) && is_array($libraries) &&
                !array_diff_key($libraries,STORAGE),self::CONFIG);
            foreach ($libraries as $folder) ensure(is_string($folder) && self::parts($folder),self::CONFIG);
            // A database hint is never permission to access an arbitrary path.
            // Sibling names and exported constants come from the local operator.
            $nearby=$entry['nearby']??[];
            $constants=$entry['constants']??[];
            ensure(is_array($nearby) && array_is_list($nearby) && count($nearby)<=32 && is_array($constants),self::CONFIG);
            foreach ($nearby as $folder) ensure(is_string($folder) && self::parts($folder),self::CONFIG);
            $fixed=[];
            foreach ($constants as $key=>$path) {
                $kind=match(strtoupper((string)$key)) {
                    'ATTACHMENT_PATH','UPLOAD_PATH','UPLOADS_PATH','UPLOAD_DIR','ATTACHMENTUPLOADDIR','UPLOADSPATH',
                    'INTERNALDATAPATH','INTERNAL_DATA_PATH'=>'uploads',
                    'DOWNLOADS_PATH','DOWNLOAD_PATH','DOWNLOADS_DIR'=>'downloads',
                    'SCREENSHOTS_PATH','SCREENSHOTS_DIR'=>'screenshots',
                    default=>null
                };
                ensure($kind && is_string($path),self::CONFIG);
                $folder=self::absolute($path);
                if (in_array(strtoupper((string)$key),['INTERNALDATAPATH','INTERNAL_DATA_PATH'],true))
                    $folder=self::folder($folder,'attachments');
                $fixed[$kind][]=$folder;
            }
            $rules[]=['path'=>self::absolute($name),'base'=>isset($entry['base'])]+compact('libraries','nearby','fixed');
        }
        return $rules;
    }

    public static function options(): array {
        return array_values(array_unique(array_column(self::rules(),'path')));
    }

    private static function directory(string $path,bool $exactUnc=false): bool {
        // Canonical strings must match the lexical path. This excludes links
        // through intermediate directories as well as a linked final folder.
        $resolved=@realpath($path);
        if ($resolved) return nativePathKey($resolved)===nativePathKey($path)
            && !@is_link($path) && is_dir($resolved);
        // Windows may allow direct access to a share while blocking realpath.
        // This exception is never available to a user-selected base descendant.
        return $exactUnc && !@is_link($path) && @is_dir($path);
    }

    private static function mediaFolder(string $path,string $relative,bool $exactUnc): bool {
        if (!$exactUnc) return self::directory(self::folder($path,$relative));
        foreach (explode('/',$relative) as $part) {
            $path.=DIRECTORY_SEPARATOR.$part;
            if (!self::directory($path,true)) return false;
        }
        return true;
    }

    private static function candidates(string $platform,string $root,?string $only=null): array {
        $best=null;
        $key=nativePathKey($root);
        foreach (self::rules() as $rule) {
            $prefix=nativePathKey($rule['path']);
            if (!$rule['base'] && $key===$prefix) {$best=$rule;break;}
            if ($rule['base'] && str_starts_with($key,$prefix) &&
                (!$best || strlen($rule['path'])>strlen($best['path']))) $best=$rule;
        }
        ensure($best,self::DENIED,403);
        if ($only===null) clearstatcache(true);
        $exactUnc=PHP_OS_FAMILY==='Windows' && !$best['base'] && str_starts_with($root,'\\\\');
        if ($best['base']) ensure(self::directory($best['path']),self::INVALID);
        ensure(self::directory($root,$exactUnc),self::INVALID);
        nativeDisjoint($root,realpath(__DIR__)?:__DIR__);
        nativeDisjoint($root,realpath(dataDir())?:dataDir());
        $sets=match($platform) {
            'invision4','invision5'=>[
                'uploads'=>['uploads'],
                'downloads'=>['downloads','uploads','uploads/downloads'],
                'screenshots'=>['screenshots','uploads','uploads/screenshots','downloads/screenshots']
            ],
            'smf'=>['uploads'=>['attachments'],'downloads'=>['downloads']],
            'mybb'=>['uploads'=>['uploads']],
            'phpbb'=>['uploads'=>['files']],
            'xenforo'=>['uploads'=>['internal_data/attachments']],
            default=>throw new Problem('Choose a supported forum platform.')
        };
        foreach ($sets as $kind=>$paths) {
            if (isset($best['libraries'][$kind])) $sets[$kind]=[$best['libraries'][$kind]];
        }
        if (($only===null || $only==='downloads') && isset($sets['downloads']) && !isset($best['libraries']['downloads'])) {
            // Re-enumerate during preview and apply, not for every linked file
            // in a media scan. The selected directory is still checked below.
            static $discovered=[];
            if ($only===null || !array_key_exists($root,$discovered))
                $discovered[$root]=self::protectedFolder($root,$exactUnc);
            $protected=$discovered[$root];
            if ($protected!==null) array_unshift($sets['downloads'],$protected);
        }
        $outside=[];
        $parent=dirname($root);
        foreach ($sets as $kind=>$paths) {
            if ($only!==null && $only!==$kind) continue;
            foreach ($best['fixed'][$kind]??[] as $path) $outside[$kind][$path]='constant';
            foreach (operatorStorageChoices($kind) as $path) $outside[$kind][self::absolute($path)]??='library';
            if ($parent===$root || ($best['base'] && !str_starts_with(nativePathKey($parent),nativePathKey($best['path'])))) continue;
            $adjacent=$best['nearby'];
            if ($best['base']) {
                foreach ($paths as $path) {
                    $adjacent[]=$path;
                    $adjacent[]='media/'.$path;
                }
            }
            foreach ($adjacent as $relative) {
                $candidate=self::folder($parent,$relative);
                if (nativePathKey($candidate)!==$key) $outside[$kind][$candidate]??='nearby';
            }
        }
        return [$sets,$exactUnc,$outside];
    }

    // Some Downloads installations randomize the package folder name. A
    // second candidate might be a stale copy, so require an explicit choice.
    private static function protectedFolder(string $root,bool $exactUnc): ?string {
        $found=null;
        $handle=@opendir($root);
        if (!$handle) return null;
        try {
            while (($name=readdir($handle))!==false) {
                if (!preg_match('/^downloads_protect_[a-zA-Z0-9_-]+$/D',$name) ||
                    !self::directory(self::folder($root,$name),$exactUnc)) continue;
                ensure($found===null,'Multiple protected download folders found. Choose one in forum-roots.json.');
                $found=$name;
            }
        } finally {closedir($handle);}
        return $found;
    }

    private static function folder(string $root,string $relative): string {
        return $root.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$relative);
    }

    /** The dump can supply relative filenames, never additional directory choices. */
    private static function samples(string $snapshot): array {
        $path=$snapshot.'/media.jsonl';
        $samples=[];
        if (!is_file($path)) return [];
        ensure(!is_link($path),'Unexpected media manifest.');
        foreach (readLines($path) as $row) {
            $file=$row['path']??null;
            $kind=$row['root']??'';
            ensure(is_string($file) && self::parts($file) && isset(STORAGE[$kind]) &&
                !preg_match('~\.(?:php[0-9]*|phtml|phar|phps)(?:/|$)~iD',$file),
                'An imported path is unsuitable for automatic linking. Review the media references or leave the forum root blank.');
            if (count($samples[$kind]??[])<8) $samples[$kind][$file]=(int)($row['bytes']??0);
        }
        return $samples;
    }

    // A common Invision layout puts several libraries in uploads. Prefer exact
    // matches when both a dedicated directory and a shared directory exist.
    private static function sampleScores(string $folder,array $sample): array {
        $score=$evidence=0;
        foreach ($sample as $file=>$expected) {
            $full=self::folder($folder,(string)$file);
            $real=@realpath($full);
            if (!$real || nativePathKey($real)!==nativePathKey($full) || !is_file($real)) continue;
            $exact=$expected>0 && @filesize($real)===$expected;
            $score+=$exact?2:1;
            // A stale copy can locate a library within a known site, but
            // a conflicting size is not evidence for choosing that site.
            if (!$expected || $exact) $evidence+=$exact?2:1;
        }
        return [$score,$evidence];
    }

    // Match portable path suffixes, e.g. an old Linux mount moved to a Windows share.
    // Only compare strings here. The old host's path is never opened.
    private static function affinity(string $root,string $folder,array $hints): int {
        $target=strtolower(str_replace('\\','/',$folder));
        $score=0;
        foreach ($hints as $hint) {
            $path=strtolower(str_replace('\\','/',$hint));
            if ($path===$target) return 6;
            if (str_starts_with($path,'../')) {
                if (strtolower(str_replace('\\','/',dirname($root))).'/'.substr($path,3)===$target) return 6;
                continue;
            }
            if (!str_starts_with($path,'/') && !str_contains($path,':') &&
                strtolower(str_replace('\\','/',$root)).'/'.$path===$target) return 6;
            $a=explode('/',$path);
            $b=explode('/',$target);
            $weight=0;
            while ($a && $b && $weight<4 && array_pop($a)===array_pop($b)) $weight++;
            $score=max($score,$weight);
        }
        return $score;
    }

    private static function externalDirectory(string $path): bool {
        if (!self::directory($path,PHP_OS_FAMILY==='Windows' && str_starts_with($path,'\\\\'))) return false;
        nativeDisjoint($path,realpath(__DIR__)?:__DIR__);
        nativeDisjoint($path,realpath(dataDir())?:dataDir());
        ensureNativeSeparation($path);
        return true;
    }

    /** Return the proposed library => absolute folder map. No files are copied. */
    public static function plan(string $platform,string $root,string $snapshot,array $hints=[]): array {
        if ($root==='') return [];
        $root=self::absolute($root);
        $candidates=self::candidates($platform,$root);
        [$plan]=self::libraries($root,$candidates,self::samples($snapshot),$hints,false);
        ensure($plan,'No media folders found. Choose the original forum root, check read permissions, or configure custom library names.');
        return $plan;
    }

    /** Only try exact operator-approved sites. A base allows manual selection, never discovery. */
    public static function detect(string $platform,string $snapshot,array $hints=[]): array {
        $roots=[];
        foreach (self::rules() as $rule) {
            if (!$rule['base']) $roots[nativePathKey($rule['path'])]??=$rule['path'];
        }
        if (!$roots) return [];
        if (count($roots)===1) {
            $root=reset($roots);
            return ['root'=>$root,'plan'=>self::plan($platform,$root,$snapshot,$hints)];
        }

        // Validate the entire manifest once, regardless of how many sites share
        // a server. Paths from the dump are only used as relative samples or
        // for comparing strings. They never add new candidates.
        $samples=self::samples($snapshot);
        $best=[];$highest=[0,0];$tie=false;
        foreach ($roots as $root) {
            clearstatcache(true);
            if (!self::directory($root,PHP_OS_FAMILY==='Windows' && str_starts_with($root,'\\\\'))) continue;
            [$plan,$rank]=self::libraries($root,self::candidates($platform,$root),$samples,$hints,true);
            if (!$rank[0]) continue;
            if ($rank>$highest) {
                $highest=$rank;
                $best=compact('root','plan');
                $tie=false;
            } elseif ($rank===$highest) $tie=true;
        }
        ensure($best,'No approved forum root matched the sample files. Choose the original forum folder or import without media.');
        ensure(!$tie,'Several approved forum roots match equally well. Choose the original forum folder and preview again.');
        return $best;
    }

    private static function libraries(string $root,array $candidates,array $samples,array $hints,bool $compare): array {
        [$sets,$exactUnc,$outside]=$candidates;
        $plan=[];
        $files=$affinity=0;
        foreach ($sets as $kind=>$paths) {
            $highest=-1;
            $evidence=$hint=0;
            foreach ($paths as $path) {
                $folder=self::folder($root,$path);
                if (!self::mediaFolder($root,$path,$exactUnc)) continue;
                ensureNativeSeparation($folder);
                [$sample,$hits]=($compare || count($paths)>1 || !empty($outside[$kind]))?
                    self::sampleScores($folder,$samples[$kind]??[]):[0,0];
                $match=self::affinity($root,$folder,$hints[$kind]??[]);
                $score=16*$sample+$match;
                if ($score>$highest) {
                    $plan[$kind]=$folder;
                    $highest=$score;
                    $evidence=$hits;$hint=$match;
                }
            }
            $tie=false;
            foreach ($outside[$kind]??[] as $path=>$origin) {
                if (($plan[$kind]??'')===$path) continue;
                $match=self::affinity($root,$path,$hints[$kind]??[]);
                if (!$match && $origin!=='constant' && empty($samples[$kind])) continue;
                if (!self::externalDirectory($path)) continue;
                [$sample,$hits]=self::sampleScores($path,$samples[$kind]??[]);
                if (!$match && !$sample && $origin!=='constant') continue;
                $score=16*$sample+$match+($origin==='constant'?8:0);
                if ($score>$highest) {
                    $highest=$score;
                    $plan[$kind]=$path;
                    $evidence=$hits;$hint=$match;
                    $tie=false;
                } elseif ($score===$highest) $tie=true;
            }
            ensure(!$tie,'Two approved media folders match equally well. Select the intended library in forum-roots.json and preview again.');
            $files+=$evidence;
            $affinity+=$hint;
        }
        return [$plan,[$files,$affinity]];
    }

    private static function checked(string $root,array $candidates,string $kind,string $path): string {
        [$sets,$exactUnc,$outside]=$candidates;
        foreach ($sets[$kind]??[] as $relative) {
            $candidate=self::folder($root,$relative);
            if ($candidate!==$path) continue;
            ensure(self::mediaFolder($root,$relative,$exactUnc),self::CHANGED,409);
            ensureNativeSeparation($candidate);
            return $candidate;
        }
        if (isset($outside[$kind][$path]) && self::externalDirectory($path)) return $path;
        throw new Problem(self::CHANGED,409);
    }

    /** Called inside the migration transaction. A preview rolls back all settings. */
    public static function apply(string $platform,string $root,array $plan): void {
        if ($root==='' && !$plan) return;
        $root=self::absolute($root);
        $sets=self::candidates($platform,$root);
        ensure($plan,self::CHANGED,409);
        foreach ($plan as $kind=>$path) self::checked($root,$sets,$kind,$path);
        configure(self::MAP,json_encode(compact('platform','root','plan'),JSON_THROW_ON_ERROR));
        foreach ($plan as $kind=>$path) saveRoot($kind,$path);
    }

    // Never let a restored database grant access to a path absent from the
    // current host's configuration. Revocation takes effect without a rescan.
    public static function selected(string $kind): ?string {
        global $db;
        if (!isset($db) || (!getenv('CX_FORUM_ROOT') && !is_file(dataDir().'/forum-roots.json'))) return null;
        try {
            $selection=json_decode(setting(self::MAP),true,8);
            if (!is_string($selection['platform']??null) || !is_string($selection['root']??null) ||
                !is_string($selection['plan'][$kind]??null)) return null;
            $root=self::absolute($selection['root']);
            return self::checked($root,self::candidates($selection['platform'],$root,$kind),$kind,$selection['plan'][$kind]);
        } catch (Problem) {
            return null;
        }
    }
}
