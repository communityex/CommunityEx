<?php
declare(strict_types=1);
require_once __DIR__.'/AddonFields.php';

// Only the server operator can place executable packages here. Parsing a
// manifest and inspecting changes never executes add-on PHP.
final class AddonCatalog {
    public const KEY='addons_registry';
    public const HOOKS=['home.top','home.aside','topic.top','post.footer','member.top','site.footer',
        'board.top','topic.actions','post.actions','profile.actions','download.top','admin.dashboard',
        'avatar.status','editor.formats','member.settings'];
    private static ?array $formats=null;
    private static ?array $active=null;
    private static ?array $verified=null;
    private static ?array $viewer=null;
    private static array $callbacks=[];
    private static array $failed=[];
    private static ?bool $hold=null;

    public static function serverPaused(): bool {
        return Assurance::restricted() || !in_array(getenv('CX_ADDONS_OFF'),[false,'','0'],true);
    }
    public static function paused(): bool {
        return self::serverPaused() || (self::$hold??=setting('addons_paused','0')!=='0');
    }
    public static function slug(mixed $id): bool {
        return is_string($id) && preg_match('/^[a-z][a-z0-9-]{1,39}$/D',$id)===1;
    }
    private static function version(mixed $number): bool {
        return is_string($number) && preg_match('/^\d{1,5}\.\d{1,5}\.\d{1,5}$/D',$number)===1;
    }
    private static function label(mixed $text,int $max=100): bool {
        return is_string($text) && trim($text)!=='' && mb_strlen($text)<=$max && !preg_match('/\p{Cc}/u',$text);
    }
    private static function file(string $dir,string $name,int $limit): string {
        $file=$dir.DIRECTORY_SEPARATOR.$name;
        ensure(!is_link($file) && is_file($file) && realpath($file)===$file,'Missing or linked file.');
        $bytes=@file_get_contents($file,false,null,0,$limit+1);
        ensure(is_string($bytes) && trim($bytes)!=='' && strlen($bytes)<=$limit,'Empty or oversized file.');
        return $bytes;
    }
    public static function validOption(array $spec,mixed $value): bool {
        if (!is_string($value) || !mb_check_encoding($value,'UTF-8') || str_contains($value,"\0")) return false;
        return match($spec['type']) {
            'text','textarea'=>mb_strlen($value)<=$spec['max'] && (trim($value)!=='' || !empty($spec['optional'])),
            'integer'=>preg_match('/^(0|[1-9]\d{0,8})$/D',$value) && (int)$value>=$spec['min'] && (int)$value<=$spec['max'],
            'choice'=>isset($spec['items'][$value]),
            'date'=>($value==='' && !empty($spec['optional'])) ||
                (preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$value,$m) && checkdate((int)$m[2],(int)$m[3],(int)$m[1])),
            'url'=>($value==='' && !empty($spec['optional'])) || (strlen($value)<=1024 &&
                str_starts_with($value,'https://') && !str_contains($value,'\\') &&
                filter_var($value,FILTER_VALIDATE_URL) && parse_url($value,PHP_URL_USER)===null),
            default=>false
        };
    }
    private static function validateSchema(array $settings): void {
        ensure(count($settings)<=20,'Too many options.');
        foreach ($settings as $key=>$spec) {
            ensure(self::slug($key) && is_array($spec) && self::label($spec['label']??null) &&
                is_string($spec['type']??null) && is_bool($spec['optional']??false),'Invalid option.');
            if ($spec['type']==='choice') {
                ensure(is_array($spec['items']??null) && count($spec['items'])<=24,'Invalid choices.');
                foreach ($spec['items'] as $id=>$label) ensure(self::slug($id) && self::label($label),'Invalid choice.');
            }
            if (in_array($spec['type'],['integer','text','textarea'],true)) {
                ensure(is_int($spec['max']??null) && $spec['max']>=1 && $spec['max']<=($spec['type']==='integer'?999999999:2000),'Invalid bounds.');
                if ($spec['type']==='integer') ensure(is_int($spec['min']??null) && $spec['min']>=0 && $spec['min']<=$spec['max'],'Invalid range.');
            }
            ensure(self::validOption($spec,$spec['default']??null),'Invalid option default.');
        }
    }
    public static function package(string $id): array {
        ensure(self::slug($id),'Invalid package identifier.');
        $base=__DIR__.DIRECTORY_SEPARATOR.'addons';
        $dir=$base.DIRECTORY_SEPARATOR.$id;
        ensure(!is_link($base) && !is_link($dir) && is_dir($dir) && realpath($dir)===$dir,'Missing or linked package.');
        $files=@scandir($dir);
        ensure(is_array($files) && !array_diff($files,['.','..','addon.json','addon.php']),'Unexpected package files.');
        $json=self::file($dir,'addon.json',32768);
        $code=self::file($dir,'addon.php',262144);
        return self::manifest($id,$json,$code)+['path'=>$dir.DIRECTORY_SEPARATOR.'addon.php'];
    }
    public static function manifest(string $id,string $json,string $code): array {
        ensure(self::slug($id) && strlen($json)<=32768 && strlen($code)<=262144 && trim($code)!=='','Invalid package.');
        $m=json_decode($json,true,10);
        ensure(is_array($m) && ($m['id']??null)===$id && ($m['api']??null)===1 &&
            self::label($m['name']??null,60) && self::label($m['summary']??null,240) &&
            self::version($m['version']??null) && self::version($m['minimum']??null),'Invalid manifest or API version.');
        ensure(!array_diff(array_keys($m),['id','api','name','summary','version','minimum','maximum','requires','settings','hooks','actions',
            'php','extensions','schema','lifecycle','events','page','phrases','tasks','topicFields']),
            'Unknown manifest field.');
        $m+=['requires'=>[],'actions'=>[],'settings'=>[],'hooks'=>[],'extensions'=>[],'schema'=>1,'lifecycle'=>[],'events'=>[],'phrases'=>[],'tasks'=>[],'topicFields'=>[]];
        ensure(!array_key_exists('maximum',$m) || (self::version($m['maximum']) &&
            version_compare($m['maximum'],$m['minimum'],'>=')),'Invalid application versions.');
        ensure(is_array($m['requires']) && count($m['requires'])<=16 && is_array($m['settings']),'Invalid dependencies or settings.');
        foreach ($m['requires'] as $slug=>$ver) ensure(self::slug($slug) && self::version($ver) && $slug!==$id,'Invalid dependency.');
        ensure(!array_key_exists('php',$m) || self::version($m['php']),'Invalid minimum PHP version.');
        ensure(is_int($m['schema']) && $m['schema']>=1 && $m['schema']<=999999,'Invalid storage version.');
        foreach (['hooks','actions','extensions','events','lifecycle'] as $list) {
            ensure(is_array($m[$list]) && array_is_list($m[$list]) && count($m[$list])<=16 &&
                count(array_filter($m[$list],'is_string'))===count($m[$list]) &&
                count(array_unique($m[$list]))===count($m[$list]),'Invalid or duplicate items in '.$list.'.');
        }
        ensure(!array_diff($m['hooks'],self::HOOKS) && !array_diff($m['events'],['topic.published','reply.published']) &&
            !array_diff($m['lifecycle'],['install','upgrade','uninstall']),'Unknown callback.');
        foreach ($m['actions'] as $action) ensure(self::slug($action),'Invalid action.');
        foreach ($m['extensions'] as $ext) ensure(preg_match('/^[a-z][a-z0-9_]{0,39}$/D',$ext),'Invalid PHP extension.');
        if (array_key_exists('page',$m)) {
            ensure(is_array($m['page']) && self::label($m['page']['title']??null,64) &&
                !array_diff(array_keys($m['page']),['title','menu']) && is_bool($m['page']['menu']??false),'Invalid page.');
        }
        ensure(is_array($m['tasks']) && count($m['tasks'])<=8,'Invalid task schedule.');
        foreach ($m['tasks'] as $task=>$interval)
            ensure(self::slug($task) && is_int($interval) && $interval>=60 && $interval<=31536000,'Invalid task interval.');
        AddonFields::validate($m['topicFields']);
        ensure($m['topicFields'] || $m['hooks'] || $m['events'] || $m['tasks'] || isset($m['page']),'No active entry points.');
        ensure(is_array($m['phrases']) && (!$m['phrases'] || !empty($m['phrases']['en'])),'Include English phrases.');
        foreach ($m['phrases'] as $lang=>$strings) {
            ensure(isset(UiLanguage::NAMES[$lang]) && is_array($strings),'Unknown language.');
            foreach ($strings as $key=>$value) ensure(self::slug($key) && self::label($value,500) &&
                isset($m['phrases']['en'][$key]),'Invalid phrase.');
        }
        self::validateSchema($m['settings']);
        $m['digest']=hash('sha256',hash('sha256',$json).hash('sha256',$code));
        $m['compatible']=version_compare(VERSION,$m['minimum'],'>=') &&
            (!isset($m['maximum']) || version_compare(VERSION,$m['maximum'],'<=')) &&
            (!isset($m['php']) || version_compare(PHP_VERSION,$m['php'],'>=')) &&
            !array_filter($m['extensions'],static fn($ext)=>!extension_loaded($ext));
        return $m;
    }
    public static function discover(): array {
        $base=__DIR__.DIRECTORY_SEPARATOR.'addons';
        $found=[];
        if (!is_link($base) && is_dir($base)) foreach (@scandir($base)?:[] as $id) {
            if (!self::slug($id)) continue;
            try {$found[$id]=self::package($id);}
            catch (Problem $e) {$found[$id]=['error'=>$e->getMessage()];}
        }
        return $found;
    }
    public static function registry(): array {
        $saved=json_decode(setting(self::KEY,'{}'),true,10);
        $error='Add-on registry unreadable. Pause add-ons and restore a verified backup.';
        ensure(is_array($saved) && count($saved)<=64,$error,503);
        foreach ($saved as $id=>$r) {
            ensure(self::slug($id) && is_array($r) && self::version($r['version']??null) &&
                is_int($r['schema']??1) && ($r['schema']??1)>0 &&
                is_bool($r['enabled']??null) && is_int($r['priority']??null) && $r['priority']>=0 && $r['priority']<=999 &&
                is_array($r['options']??null) && is_array($r['requires']??null) && is_string($r['audience']??null) &&
                is_string($r['digest']??null) && preg_match('/^[a-f0-9]{64}$/D',$r['digest']) &&
                is_string($r['revision']??null) && preg_match('/^[a-f0-9]{32}$/D',$r['revision']),$error,503);
            foreach ($r['requires'] as $dep=>$min) ensure(self::slug($dep) && self::version($min),$error,503);
        }
        return $saved;
    }
    public static function defaults(array $m,array $old=[]): array {
        $options=[];
        foreach ($m['settings'] as $key=>$spec)
            $options[$key]=self::validOption($spec,$old[$key]??null)?$old[$key]:$spec['default'];
        return $options;
    }
    // Only approved packages with intact, enabled dependencies may run.
    // Track both the current path and completed nodes to bound graph traversal.
    public static function problems(array $saved,array $found): array {
        $seen=$errors=[];
        $visit=static function(string $id) use (&$visit,&$seen,&$errors,$saved,$found): bool {
            if (isset($seen[$id])) return $seen[$id];
            $seen[$id]=false;
            $r=$saved[$id];
            $m=$found[$id]??[];
            if (!$m || isset($m['error'])) $errors[$id]=$m['error']??'Package files missing.';
            elseif (!$m['compatible']) $errors[$id]='Check the application, PHP and extension requirements.';
            elseif ($r['version']!==$m['version'] || $r['digest']!==$m['digest'] || $r['requires']!==$m['requires'] ||
                ($r['schema']??1)!==$m['schema'])
                $errors[$id]='Package changed. Review the new files before updating.';
            elseif (self::defaults($m,$r['options'])!==$r['options']) $errors[$id]='Invalid saved options.';
            else foreach ($m['requires'] as $key=>$minimum) {
                if (empty($saved[$key]['enabled']) || version_compare($saved[$key]['version'],$minimum,'<') || !$visit($key)) {
                    $errors[$id]="Requires active $key $minimum or later. Check for circular dependencies.";
                    break;
                }
            }
            return $seen[$id]=!isset($errors[$id]);
        };
        foreach ($saved as $id=>$r) $visit($id);
        return $errors;
    }
    public static function reset(): void {
        self::$active=null;
        self::$verified=null;
        self::$viewer=null;
        self::$formats=null;
        self::$hold=null;
        self::$callbacks=self::$failed=[];
    }
    // Fields, navigation and editor formatting share the same package files
    // on a GET. Reuse only verified metadata for an unchanged registry. Each
    // package still passes a separate digest check before its first callback.
    private static function verified(array $saved): array {
        global $db;
        $reuse=PHP_SAPI!=='cli' && ($_SERVER['REQUEST_METHOD']??'')==='GET' && !$db->inTransaction();
        if ($reuse && self::$verified!==null && self::$verified[0]===$saved) return self::$verified[1];
        $found=[];
        foreach ($saved as $id=>$r) if ($r['enabled']) {
            try {$found[$id]=self::package($id);}
            catch (Problem) {continue;}
        }
        $valid=array_diff_key($found,self::problems($saved,$found));
        self::$verified=$reuse?[$saved,$valid]:null;
        return $valid;
    }
    public static function forFields(): array {
        // Re-evaluate pause state, registry and group membership on each field
        // lookup. Never reuse package metadata for a submission or transaction.
        self::$active=null;
        self::$hold=null;
        self::$formats=null;
        return self::active();
    }
    private static function checkViewer(): void {
        global $db,$me,$admin,$staff;
        $viewer=[$db instanceof PDO?spl_object_id($db):null,$me['id']??0,$me['version']??0,(bool)$admin,(bool)$staff];
        if ($viewer!==self::$viewer) {
            self::reset();
            self::$viewer=$viewer;
        }
    }
    public static function active(bool $system=false,bool $fresh=false): array {
        global $me,$admin,$staff;
        self::checkViewer();
        if ($fresh) {self::$active=null;self::$verified=null;self::$hold=null;self::$formats=null;}
        if (self::paused()) return [];
        if (!$system && self::$active!==null) return self::$active;
        $saved=self::registry();
        $active=[];
        $groups=null;
        foreach (self::verified($saved) as $id=>$m) {
            $r=$saved[$id];
            $visible=$system || match ($r['audience']) {
                'everyone'=>true,'members'=>(bool)$me,'guests'=>!$me,'admin'=>(bool)$admin,'staff'=>(bool)$staff,
                default=>$me && isset(($groups??=blockViewerGroups(array_values($saved)))[$r['audience']])
            };
            if ($visible) $active[$id]=$m+['state'=>$r];
        }
        uasort($active,static fn($a,$b)=>[$a['state']['priority'],$a['id']]<=>[$b['state']['priority'],$b['id']]);
        if (!$system) self::$active=$active;
        return $active;
    }
    /** A format describes text, never HTML. Render saved tags for all readers of
     * the post, while the package's audience controls who gets toolbar shortcuts. */
    public static function editorFormats(bool $toolbar=false): array {
        self::checkViewer();
        if (self::paused()) return [];
        if (self::$formats===null) {
            self::$formats=[];
            try {$packages=self::active(true);} catch (Problem) {return [];}
            foreach ($packages as $m) {
                if (!in_array('editor.formats',$m['hooks'],true)) continue;
                $raw=self::run($m,'editor.formats');
                $items=strlen($raw)<=8192?json_decode($raw,true,4):null;
                if (!is_array($items) || count($items)>24) continue;
                foreach ($items as $tag=>$item) {
                    if (count(self::$formats)>=32) break 2;
                    if (!is_string($tag) || !preg_match('/^[a-z][a-z0-9]{0,19}$/D',$tag) || !is_array($item)
                        || !in_array($item['type']??null,['strong','em','del','u','mark','sub','sup','kbd','spoiler','small'],true)
                        || !self::label($item['label']??null,60) || !is_bool($item['button']??null)) continue;
                    self::$formats[$tag]??=['package'=>$m['id'],'type'=>$item['type'],'label'=>$item['label'],'button'=>$item['button']];
                }
            }
        }
        if (!$toolbar || !self::$formats) return self::$formats;
        try {$visible=self::active();} catch (Problem) {return [];}
        return array_slice(array_filter(self::$formats,static fn($item)=>$item['button'] && isset($visible[$item['package']])),0,12,true);
    }
    public static function run(array $m,string $hook,array $data=[],bool $write=false): string {
        $id=$m['id'];
        if (self::paused() || isset(self::$failed[$id])) {
            ensure(!$write,'Add-on unavailable.',503);
            return '';
        }
        $level=ob_get_level();
        ob_start();
        // Do not let a programming error send diagnostics or partial markup
        // to a visitor. Managed hooks are synchronous and return their HTML.
        set_error_handler(static function(int $type): bool {
            if (!(error_reporting() & $type)) return false;
            throw new ErrorException('Add-on failed.',0,$type);
        },E_WARNING|E_NOTICE|E_USER_WARNING|E_USER_NOTICE);
        try {
            if (!isset(self::$callbacks[$id])) {
                // Files may have been replaced since the request started.
                // Only use the approved bytes for the first hook dispatch.
                if (self::package($id)['digest']!==$m['state']['digest']) throw new RuntimeException();
                $handlers=(static fn(string $entry)=>require $entry)($m['path']);
                ensure(is_array($handlers),'Invalid handlers.');
                $names=[...$m['hooks'],...$m['lifecycle'],...$m['events'],
                    ...array_map(static fn($k)=>'action.'.$k,$m['actions']),
                    ...array_map(static fn($k)=>'task.'.$k,array_keys($m['tasks']))];
                if (isset($m['page'])) $names[]='page';
                foreach ($names as $name) ensure(($handlers[$name]??null) instanceof Closure,'Missing handler.');
                self::$callbacks[$id]=$handlers;
            }
            $ctx=new AddonContext($id,$m['state']['options'],$m['state']['revision'],$m['actions'],$write,$m['phrases']);
            $result=(self::$callbacks[$id][$hook])($ctx,$data);
            ensure($write?($result===null):(is_string($result) && strlen($result)<=131072),'Invalid result.');
            return $result??'';
        } catch (Throwable $error) {
            self::$failed[$id]=true;
            if ($write && $error instanceof Problem) throw $error;
            error_log('CommunityEx add-on '.$id.' skipped at '.$hook.' ('.get_class($error).')');
            if ($write) throw new Problem('Add-on unavailable. Please try again later.',503);
            return '';
        } finally {
            restore_error_handler();
            while (ob_get_level()>$level && @ob_end_clean()) {}
        }
    }
}

function addonRender(string $hook,array $data=[]): string {
    // A damaged registry cannot keep administrators out of recovery screens.
    try {$packages=AddonCatalog::active();}
    catch (Problem) {return '';}
    $html='';
    foreach ($packages as $m) if (in_array($hook,$m['hooks'],true)) $html.=AddonCatalog::run($m,$hook,$data);
    return $html;
}

// These conveniences scope small values and forms. PHP packages run with the
// same privileges as the forum itself and must be reviewed before deployment.
final class AddonContext {
    private ?array $storage=null;
    public readonly int $member;
    public function __construct(
        public readonly string $id, public readonly array $options,
        private readonly string $revision, private readonly array $actions, private readonly bool $write,
        private readonly array $phrases=[]
    ) {
        global $me;
        $this->member=(int)($me['id']??0);
    }
    public function text(string $key,array $variables=[]): string {
        $lang=cxLocale();
        $text=$this->phrases[$lang][$key]??$this->phrases[explode('-',$lang,2)[0]][$key]??$this->phrases['en'][$key]??$key;
        $values=[];
        foreach ($variables as $name=>$value) $values['{'.$name.'}']=(string)$value;
        return strtr($text,$values);
    }
    public function get(string $key,string $fallback=''): string {
        ensure(AddonCatalog::slug($key),'Invalid storage key.');
        $this->storage??=json_decode(setting('addon_data_'.$this->id,'{}'),true,3,JSON_THROW_ON_ERROR);
        return $this->storage[$key]??$fallback;
    }
    public function put(string $key,?string $value): void {
        global $db;
        ensure($this->write && $db->inTransaction(),'Add-on storage is read-only.',403);
        $this->get($key);
        if ($value===null) unset($this->storage[$key]); else $this->storage[$key]=$value;
        $encoded=json_encode($this->storage,JSON_THROW_ON_ERROR);
        ensure(strlen($encoded)<=16384,'Add-on storage limit reached.');
        configure('addon_data_'.$this->id,$encoded);
    }
    public function formStart(string $action,int $target=0,string $class='inline'): string {
        if (!$this->member) return '';
        ensure(in_array($action,$this->actions,true),'Unknown action.');
        return form('addon-run',$target,$class).
            '<input type="hidden" name="addon" value="'.esc($this->id).'">'.
            '<input type="hidden" name="operation" value="'.esc($action).'">'.
            '<input type="hidden" name="revision" value="'.esc($this->revision).'">';
    }
    public function button(string $action,string $label,int $target=0): string {
        $start=$this->formStart($action,$target);
        return $start===''?'':$start.'<button class="primary">'.esc($label).'</button></form>';
    }
}

function addonRevision(?array $r,?array $m): string {
    return hash('sha256',($r['revision']??'').':'.($m['digest']??''));
}
function addonChange(string $action,int $target): string {
    global $admin,$db;
    $uid=member();
    ensure($db->inTransaction(),'A write transaction is required.',403);
    ensure($action==='addon-run' || $admin,'Administrator access required.',403);
    AddonCatalog::reset();
    if ($action==='addon-pause' || $action==='addon-resume') {
        ensure($uid===memberAdminActor(),'Administrator access required.',403);
        $pause=$action==='addon-pause';
        $current=setting('addons_paused','0');
        ensure($pause===($current==='0') && hash_equals(hash('sha256',$current),field('revision',64)),
            'The add-on status changed. Reload this page.',409);
        ensure($pause || !AddonCatalog::serverPaused(),'A server-level pause cannot be overridden here.',403);
        configure('addons_paused',$pause?bin2hex(random_bytes(16)):'0');
        audit($uid,$pause?'Paused all add-ons':'Resumed enabled add-ons');
        $_SESSION['notice']=$pause?'All packages paused.':'Enabled packages resumed.';
        return '?p=addons';
    }
    $id=field('addon',40);
    ensure(AddonCatalog::slug($id),'Invalid add-on.');
    if ($action==='addon-run') {
        $m=AddonCatalog::active()[$id]??null;
        $op=field('operation',40);
        ensure($m && in_array($op,$m['actions'],true),'Add-on unavailable.',403);
        ensure(field('revision',32)===$m['state']['revision'],'Settings changed. Reload the page.',409);
        throttle("addon:$id:$uid",15,60);
        AddonCatalog::run($m,'action.'.$op,['target'=>$target],true);
        if ($id==='notification-control') return '?p=settings#addon-notification-control';
        return isset($m['page'])?'?p=addon&slug='.$id:'?p=home#addon-'.$id;
    }
    ensure($uid===memberAdminActor(),'Administrator access required.',403);
    $saved=AddonCatalog::registry();
    $found=AddonCatalog::discover();
    $r=$saved[$id]??null;
    $m=$found[$id]??null;
    ensure(field('revision',64)===addonRevision($r,$m),'Add-on changed. Reload before saving.',409);
    $present=isset($m['digest']);
    $version=$r['version']??'';
    $paused=AddonCatalog::paused();
    if (in_array($action,['addon-install','addon-update'],true)) {
        ensure(!$paused,'Resume add-ons before installing or updating.',403);
        ensure($present && $m['compatible'],'A compatible package is required.');
        ensure($action==='addon-install'?!$r && count($saved)<64:
            $r && !$r['enabled'] && version_compare($m['version'],$version,'>') ,'Choose a new package or a later version of a disabled add-on.');
        // Requiring previously installed dependencies also permits a simple
        // reachability check when an update introduces new dependency edges.
        $queue=$m['requires'];$seen=[];
        while ($queue) {
            $key=array_key_first($queue);
            $min=$queue[$key];unset($queue[$key]);
            ensure($key!==$id,'Circular dependency.');
            ensure(isset($saved[$key]) && version_compare($saved[$key]['version'],$min,'>='),"Install $key $min or later first.");
            $seen[$key]=true;
            $queue+=array_diff_key($saved[$key]['requires'],$seen);
        }
        $version=$m['version'];
        $from=$r?($r['schema']??1):0;
        ensure($m['schema']>=$from,'Cannot downgrade add-on data.',409);
        ensure(!$r || $m['schema']===$from || in_array('upgrade',$m['lifecycle'],true),'A data upgrade callback is required.',409);
        // A replacement within the same timestamp tick can leave the previous
        // PHP program cached even though the verified source digest changed.
        // Invalidate only this entry, before any migration callback can run.
        if (function_exists('opcache_invalidate') && !@opcache_invalidate($m['path'],true)
            && function_exists('opcache_is_script_cached') && @opcache_is_script_cached($m['path']))
            throw new Problem('Refresh the PHP code cache before updating this add-on.',503);
        $saved[$id]=['version'=>$version,'digest'=>$m['digest'],'enabled'=>false,'requires'=>$m['requires'],'schema'=>$m['schema'],
            'revision'=>bin2hex(random_bytes(16)),
            'audience'=>$r['audience']??'everyone','priority'=>$r['priority']??100,
            'options'=>AddonCatalog::defaults($m,$r['options']??[])];
        $hook=$r?'upgrade':'install';
        if (in_array($hook,$m['lifecycle'],true)) AddonCatalog::run($m+['state'=>$saved[$id]],$hook,[
            'from'=>$from,'to'=>$m['schema'],'previousVersion'=>$r['version']??null,'version'=>$version
        ],true);
        query('DELETE FROM settings WHERE name=?',['addon_tasks_'.$id]);
        $event=$r?'Updated':'Installed';
    } else {
        ensure($r,'Add-on not installed.',404);
        if ($action==='addon-disable' || $action==='addon-uninstall') {
            $remove=$action==='addon-uninstall';
            ensure($remove?!$r['enabled']:$r['enabled'],'Check the current status before changing this add-on.',409);
            foreach ($saved as $slug=>$other) {
                if (isset($other['requires'][$id]) && ($remove || $other['enabled']))
                    throw new Problem(($remove?'Uninstall ':'Disable ').$slug.' first. It depends on this add-on.',409);
            }
            if ($remove) {
                ensure(field('confirm',40)===$id,'Type the package identifier to confirm removal.');
                // Recovery must still work if files are missing, changed or
                // broken. Never run unapproved replacement code at removal.
                if (!$paused && $present && $m['compatible'] && $m['digest']===$r['digest'] &&
                    in_array('uninstall',$m['lifecycle'],true)) {
                    AddonCatalog::run($m+['state'=>$r],'uninstall',[
                        'from'=>$r['schema']??1,'to'=>0,'previousVersion'=>$version,'version'=>null
                    ],true);
                }
                AddonFields::removePackage($id);
                // Per-member preferences must be removable even if the package is missing.
                query('DELETE FROM settings WHERE name LIKE ?',["am:$id:%"]);
                unset($saved[$id]);
                query('DELETE FROM settings WHERE name=?',['addon_data_'.$id]);
                query('DELETE FROM settings WHERE name=?',['addon_tasks_'.$id]);
                $event='Uninstalled';
            } else {
                $saved[$id]['enabled']=false;
                $event='Disabled';
            }
        } elseif ($action==='addon-enable') {
            ensure(!$paused,'Add-ons are paused.',403);
            ensure(!$r['enabled'] && $present,'Choose an installed, disabled package.',409);
            $issues=AddonCatalog::problems($saved,$found);
            ensure(!isset($issues[$id]),$issues[$id]??'Package unavailable.',409);
            $saved[$id]['enabled']=true;
            $event='Enabled';
        } elseif ($action==='addon-save') {
            ensure($present && $r['digest']===$m['digest'],'Check the installed package first.',409);
            $audience=field('audience',40);
            $priority=field('priority',3);
            ensure(isset(blockAudienceOptions()[$audience]) && ctype_digit($priority),'Choose a valid audience and order.');
            $options=[];
            foreach ($m['settings'] as $key=>$spec) {
                $v=field('opt-'.$key,2000,false);
                ensure(AddonCatalog::validOption($spec,$v),'Check the field “'.$spec['label'].'”.');
                $options[$key]=$v;
            }
            $saved[$id]['audience']=$audience;
            $saved[$id]['priority']=(int)$priority;
            $saved[$id]['options']=$options;
            $event='Configured';
        } else throw new Problem('Unknown add-on operation.',400);
    }
    if (isset($saved[$id])) $saved[$id]['revision']=bin2hex(random_bytes(16));
    $registry=json_encode($saved,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    ensure(strlen($registry)<=524288,'Add-on settings are full.');
    configure(AddonCatalog::KEY,$registry);
    audit($uid,"$event add-on $id $version");
    $_SESSION['notice']="$event $id $version.";
    return '?p=addons#addon-'.$id;
}

function addonForm(string $action,string $id,string $revision,string $class='inline'): string {
    return form('addon-'.$action,0,$class).'<input type="hidden" name="addon" value="'.esc($id).'">'.
        '<input type="hidden" name="revision" value="'.esc($revision).'">';
}
function addonSettings(array $m,array $r,string $revision,array $audiences): void {
    $id=$m['id'];
    $values=AddonCatalog::defaults($m,$r['options']);
    if (!isset($audiences[$r['audience']])) $audiences[$r['audience']]='Unavailable group · choose a new audience';
    echo '<details class="ax-config"><summary>Settings</summary>'.addonForm('save',$id,$revision,'stack').
        '<div class="ax-fields"><label>Audience<select name="audience">'.options($audiences,$r['audience']).'</select></label>'.
        '<label>Display order · lowest first<input type="number" name="priority" min="0" max="999" value="'.$r['priority'].'" required></label></div>';
    if ($m['topicFields']) echo '<small>Changing the audience also changes who can see and search existing topic details.</small>';
    if ($id==='notification-control') echo '<small>Choose which alerts members can change. Email always requires opt-in. Mail rules use the recipient’s role or group at delivery.</small>';
    if (in_array('editor.formats',$m['hooks'],true)) echo '<small>Audience controls toolbar shortcuts. Everyone who can read a post sees the same formatting. These tags do not limit access to text.</small>';
    foreach ($m['settings'] as $key=>$spec) {
        $v=$values[$key];
        $attrs=' name="opt-'.esc($key).'"'.(empty($spec['optional'])?' required':'');
        echo '<label>'.esc($spec['label']);
        if ($spec['type']==='choice') echo '<select'.$attrs.'>'.options($spec['items'],$v).'</select>';
        elseif ($spec['type']==='textarea') echo '<textarea'.$attrs.' rows="4" maxlength="'.$spec['max'].'">'.esc($v).'</textarea>';
        else {
            $type=$spec['type']==='integer'?'number':$spec['type'];
            if ($type==='number') $attrs.=' min="'.$spec['min'].'" max="'.$spec['max'].'"';
            if ($type==='text') $attrs.=' maxlength="'.$spec['max'].'"';
            echo '<input type="'.$type.'"'.$attrs.' value="'.esc($v).'">';
        }
        echo '</label>';
    }
    echo '<div><button class="primary">Save settings</button></div></form></details>';
}
function addonAdminPage(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $saved=AddonCatalog::registry();
    $found=AddonCatalog::discover();
    $issues=AddonCatalog::problems($saved,$found);
    $paused=AddonCatalog::paused();
    $audiences=blockAudienceOptions();
    $all=array_keys($saved+$found);
    sort($all);
    // Search the public package metadata only. Configuration values, private
    // state and diagnostics never enter the filter index.
    $places=['home.top'=>'Forum directory','home.aside'=>'Sidebar','topic.top'=>'Topics','topic.actions'=>'Topics',
        'board.top'=>'Forums','post.footer'=>'Posts','post.actions'=>'Posts','member.top'=>'Profiles',
        'profile.actions'=>'Profiles','site.footer'=>'Site footer','download.top'=>'Downloads',
        'admin.dashboard'=>'Administration','avatar.status'=>'Avatars','editor.formats'=>'Editor','member.settings'=>'Member settings'];
    $states=['installed'=>'Installed','enabled'=>'Enabled','disabled'=>'Disabled','available'=>'Available','review'=>'Needs review'];
    $totals=array_fill_keys(array_keys($states),0);
    $catalog=$areas=[];
    foreach ($all as $id) {
        $m=$found[$id]??null;
        $r=$saved[$id]??null;
        $valid=isset($m['digest']);
        $issue=$issues[$id]??$m['error']??($valid && !$m['compatible']?'Check the application, PHP and extension requirements.':'');
        $flags=$r?['installed',$r['enabled']?'enabled':'disabled']:[];
        if ($issue) $flags[]='review';
        elseif (!$r) $flags[]='available';
        foreach ($flags as $flag) $totals[$flag]++;
        $tags=[];
        foreach ($m['hooks']??[] as $hook) $tags[]=$places[$hook]??$hook;
        if (!empty($m['topicFields'])) $tags[]='Topic fields';
        if (isset($m['page'])) $tags[]='Custom page';
        if (!$tags && (!empty($m['tasks']) || !empty($m['events']))) $tags[]='Background';
        $tags=array_unique($tags);
        foreach ($tags as $tag) $areas[$tag]=($areas[$tag]??0)+1;
        $catalog[$id]=[$issue,$flags,$tags];
    }
    ksort($areas);
    foreach ($states as $key=>$label) $states[$key]=$label.' ('.$totals[$key].')';
    foreach ($areas as $key=>$total) $areas[$key]=$key.' ('.$total.')';
    titleBar('Add-ons');
    echo '<div class="stack ax-manage"><section class="card pad ax-overview"><h2>'.count($saved).' installed · '.$totals['enabled'].' enabled <span>· '.$totals['available'].' available</span></h2>'.
        '<p>Install a package, choose who sees it, then enable it. Disable an add-on to keep its settings and data.</p>'.
        '<details><summary>Install or update a package from disk</summary>'.
        '<p>Only install PHP you have reviewed. It runs with the forum’s full permissions. Back up the database and package files first.</p>'.
        '<p>Place <code>addon.json</code> and <code>addon.php</code> in <code>addons/package-id/</code> outside the web root. Refresh this page to discover the package.</p>'.
        '<p>For updates, disable dependent add-ons first, then the package. Replace the files with a newer version, refresh PHP’s code cache and select Update. Check the retained options before enabling.</p>'.
        '<p>To pause all packages during recovery, set <code>CX_ADDONS_OFF=1</code> on the server.</p></details>';
    $pause=setting('addons_paused','0');
    if (AddonCatalog::serverPaused()) echo '<p class="notice">The server has paused all add-ons. No add-on code will run.</p>';
    else {
        if ($paused) echo '<p class="notice">All packages are paused. Enabled packages will start again when you resume.</p>';
        echo form($paused?'addon-resume':'addon-pause',0,'inline').
            '<input type="hidden" name="revision" value="'.hash('sha256',$pause).'"><button class="soft">'.
            ($paused?'Resume enabled add-ons':'Pause all add-ons').'</button></form>';
    }
    echo '</section>';
    if (!$all) echo '<p>No local packages found.</p>';
    else echo '<div class="card pad ax-filters" role="search" aria-label="Filter add-ons" hidden>'.
        '<label>Find add-ons<input type="search" autocomplete="off" maxlength="100" placeholder="Name or keyword"></label>'.
        '<label>Status<select data-ax-state>'.options([''=>'All statuses ('.count($all).')']+$states,'').'</select></label>'.
        '<label>Placement<select data-ax-area>'.options([''=>'All placements']+$areas,'').'</select></label>'.
        '<button type="button" class="soft">Clear filters</button><small role="status" aria-atomic="true"></small></div>';
    foreach ($all as $id) {
        $m=$found[$id]??null;
        $r=$saved[$id]??null;
        $revision=addonRevision($r,$m);
        $valid=isset($m['digest']);
        [$issue,$flags,$tags]=$catalog[$id];
        $state=$issue?'Check package':(!$r?'Available':(!$r['enabled']?'Disabled':($paused?'Paused':'Enabled')));
        echo '<section class="card pad ax-package" id="addon-'.$id.'" data-ax-status="'.esc(implode(' ',$flags)).'">'.
            '<div class="ax-head"><h2 tabindex="-1">'.esc($m['name']??$id).'</h2>'.
            '<span class="badge"'.($state==='Enabled'?' data-ax-live':'').'>'.esc($state).'</span></div>';
        if ($r) echo '<div class="muted">Installed '.$r['version'].' · '.esc($audiences[$r['audience']]??'Unavailable group').' · Order '.$r['priority'].'</div>';
        if ($valid) {
            echo '<p class="ax-description">'.esc($m['summary']).'</p>';
            if ($tags) {
                echo '<ul class="ax-places" aria-label="Placements">';
                foreach ($tags as $tag) echo '<li>'.esc($tag).'</li>';
                echo '</ul>';
            }
            echo '<details><summary>Package details · '.esc($id).' '.$m['version'].'</summary>'.
                '<p>CommunityEx '.$m['minimum'].(isset($m['maximum'])?' through '.$m['maximum']:' or later').'</p>'.
                '<p>Storage version '.$m['schema'].'</p>';
            if (isset($m['php'])) echo '<p>Minimum PHP '.$m['php'].'</p>';
            if ($m['extensions']) echo '<p>PHP extensions · '.esc(implode(', ',$m['extensions'])).'</p>';
            if ($m['topicFields']) echo '<p>Optional topic fields · '.esc(implode(', ',array_column($m['topicFields'],'label'))).'</p>';
            if ($m['hooks']) echo '<p>Hooks · '.esc(implode(', ',$m['hooks'])).'</p>';
            if ($m['lifecycle']) echo '<p>Runs code during '.esc(implode(', ',$m['lifecycle'])).'.</p>';
            if ($m['events']) echo '<p>Publication events · '.esc(implode(', ',$m['events'])).'</p>';
            if ($m['phrases']) echo '<p>Languages · '.esc(implode(', ',array_keys($m['phrases']))).'</p>';
            foreach ($m['tasks'] as $task=>$seconds) echo '<p>'.esc($task).' · every '.$seconds.' seconds via the command-line scheduler</p>';
            if (isset($m['page'])) echo '<p>Page · '.esc($m['page']['title']).' · <code>?p=addon&amp;slug='.$id.'</code></p>';
            if ($m['actions']) echo '<p>Member actions · '.esc(implode(', ',$m['actions'])).'</p>';
            foreach ($m['requires'] as $slug=>$min) echo '<p>Requires '.esc($slug).' '.$min.' or later</p>';
            echo '<p>Package SHA-256<br><code>'.$m['digest'].'</code></p></details>';
        }
        if ($issue) echo '<p class="notice">'.esc($issue).'</p>';
        echo '<div class="tools">';
        if (!$paused && !$r && $valid && $m['compatible']) echo addonForm('install',$id,$revision).'<button class="primary">Install</button></form>';
        if ($r && $r['enabled']) echo addonForm('disable',$id,$revision).'<button class="soft">Disable</button></form>';
        elseif ($r && !$issue && !$paused) echo addonForm('enable',$id,$revision).'<button class="primary">Enable</button></form>';
        elseif (!$paused && $r && $valid && $m['compatible'] && version_compare($m['version'],$r['version'],'>'))
            echo addonForm('update',$id,$revision).'<button class="primary">Update to '.$m['version'].'</button></form>';
        if (!$paused && !$issue && !empty($r['enabled']) && isset($m['page'],AddonCatalog::active()[$id]))
            echo '<a class="btn soft" href="?p=addon&amp;slug='.$id.'">View page</a>';
        echo '</div>';
        if ($r && $valid && $m['digest']===$r['digest']) addonSettings($m,$r,$revision,$audiences);
        if ($r && !$r['enabled']) echo '<details class="ax-config"><summary>Uninstall</summary>'.
            addonForm('uninstall',$id,$revision,'stack').'<p>This permanently deletes this add-on’s settings and stored data. Its files remain on disk.</p>'.
            '<label>Type <strong>'.esc($id).'</strong> to confirm<input name="confirm" autocomplete="off" required maxlength="40"></label>'.
            '<div><button class="soft">Uninstall and delete data</button></div></form></details>';
        echo '</section>';
    }
    echo '</div>';
}

function addonPageLabel(array $m): string {
    $lang=cxLocale();
    return $m['phrases'][$lang]['page-title']??$m['phrases'][explode('-',$lang,2)[0]]['page-title']??
        $m['phrases']['en']['page-title']??$m['page']['title'];
}
function addonNavigation(): array {
    $links=[];
    try {
        foreach (AddonCatalog::active() as $id=>$m) if (!empty($m['page']['menu'])) $links[$id]=addonPageLabel($m);
    } catch (Problem) {return [];}
    return $links;
}
function addonPageRecord(): array {
    $id=param('slug');
    $m=AddonCatalog::active()[$id]??null;
    ensure(isset($m['page']),'Page unavailable.',404);
    return $m;
}
function addonPageTitle(): string {
    return addonPageLabel(addonPageRecord());
}
function addonPage(): void {
    $m=addonPageRecord();
    titleBar(addonPageLabel($m));
    $html=AddonCatalog::run($m,'page');
    ensure($html!=='','Add-on page unavailable.',503);
    echo $html;
}

// Events originate only from final publication, including first approval.
// Dispatch public records only. A private forum cannot change an aggregate
// which an extension may later show to a wider audience.
function addonPublished(int $pid,?bool $opening=null): void {
    global $db;
    if (!$db->inTransaction()) return;
    try {$packages=array_filter(AddonCatalog::active(true),static fn($m)=>!empty($m['events']));}
    catch (Problem) {return;}
    if (!$packages) return;
    $post=one('SELECT p.id,p.topic,t.board,p.created FROM posts p JOIN topics t ON t.id=p.topic
        WHERE p.id=? AND p.hidden=0 AND t.hidden=0 AND p.edited IS NULL',[$pid]);
    if (!$post || !isset(accessible(null)[$post['board']])) return;
    $opening??=$pid===(int)value('SELECT id FROM posts WHERE topic=? ORDER BY created,id LIMIT 1',[$post['topic']]);
    $event=$opening?'topic.published':'reply.published';
    $data=['post'=>$pid,'topic'=>(int)$post['topic'],'board'=>(int)$post['board'],'created'=>(int)$post['created']];
    foreach ($packages as $m) {
        if (!in_array($event,$m['events'],true)) continue;
        // Isolate the observer's data without committing the member's post.
        $db->exec('SAVEPOINT addon_event');
        try {AddonCatalog::run($m,$event,$data,true);}
        catch (Throwable) {
            $db->exec('ROLLBACK TO SAVEPOINT addon_event');
            error_log('CommunityEx add-on '.$m['id'].' publication observer rolled back.');
        }
        $db->exec('RELEASE SAVEPOINT addon_event');
    }
}

// Each due task runs in its own application transaction. Recheck the current
// registry and due time under the installation lock for concurrent schedulers.
function addonTasks(): int {
    ensure(PHP_SAPI==='cli','Command-line access required.',403);
    AddonCatalog::reset();
    $now=time();
    $count=0;
    $failures=0;
    foreach (AddonCatalog::active(true) as $id=>$package) {
        if (!$package['tasks']) continue;
        $key='addon_tasks_'.$id;
        $next=json_decode(setting($key,'{}'),true);
        foreach ($package['tasks'] as $task=>$seconds) {
            if (($next[$task]??0)>$now) continue;
            try {
                $count+=atomic(static function() use ($id,$key,$task,$now): int {
                    AddonCatalog::reset();
                    $m=AddonCatalog::active(true)[$id]??null;
                    if (!isset($m['tasks'][$task])) return 0;
                    $schedule=json_decode(setting($key,'{}'),true);
                    ensure(is_array($schedule),'Invalid add-on schedule.');
                    if (($schedule[$task]??0)>$now) return 0;
                    AddonCatalog::run($m,'task.'.$task,['time'=>$now],true);
                    $schedule[$task]=$now+$m['tasks'][$task];
                    configure($key,json_encode($schedule,JSON_THROW_ON_ERROR));
                    return 1;
                });
            } catch (Throwable) {
                ++$failures;
                error_log('CommunityEx scheduled add-on task '.$id.' / '.$task.' rolled back.');
            }
        }
    }
    ensure(!$failures,"$failures add-on tasks failed. See the private server log.",503);
    return $count;
}
