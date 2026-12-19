<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) require_once __DIR__.'/tests.php';
require_once __DIR__.'/Actions.php';
require_once __DIR__.'/Views.php';
require_once __DIR__.'/Addons.php';
if (!function_exists('member')) {
    function member(): int {
        global $me;
        ensure($me,'Sign in to continue.',403);
        return $me['id'];
    }
}

function addonFieldsTests(string $dir): void {
    global $db,$admin,$staff,$me;
    $old=[$db??null,$admin??false,$staff??false,$me??null,$_SESSION??[],$_POST];
    $work=$dir.'/addon-fields-'.bin2hex(random_bytes(10));
    ensure(mkdir($work,0700),'Cannot create isolated installation.');
    $env=[];
    foreach (['CX_DATA'=>$work,'CX_LOCAL_ONLY'=>'1','CX_ADDONS_OFF'=>null,'CX_DB_DRIVER'=>'sqlite',
        'CX_CAPTCHA_MODE'=>'off','CX_CHALLENGE_LOGIN'=>null,'CX_SECURITY_PROFILE'=>'standard','CX_HTTPS'=>null,'CX_AUDIT_KEY'=>null] as $k=>$v) {
        $env[$k]=getenv($k);
        putenv($v===null?$k:$k.'='.$v);
    }
    try {
        $id='support-details';
        $sample=AddonCatalog::package($id);
        $fields=$sample['topicFields'];
        check($sample['compatible'] && $fields['version']['max']===80 && $fields['platform']['items']['mac']==='macOS',
            'fields-only entry point');
        $manifest=json_decode(file_get_contents(__DIR__.'/addons/support-details/addon.json'),true);
        foreach ([
            null,true,'text',[[]],['BAD'=>$fields['version']],['ok'=>[]],
            ['ok'=>['label'=>'','type'=>'choice','items'=>['aa'=>'A']]],
            ['ok'=>['type'=>'textarea']+$fields['version']],['ok'=>['max'=>0]+$fields['version']],
            ['ok'=>['max'=>201]+$fields['version']],['ok'=>['max'=>'12']+$fields['version']],
            ['ok'=>['required'=>true]+$fields['version']],['ok'=>['items'=>[]]+$fields['platform']],
            ['ok'=>['items'=>['bad.key'=>'A']]+$fields['platform']],
            ['ok'=>['items'=>['aa'=>"First\nSecond"]]+$fields['platform']],
            ['ok'=>['items'=>array_fill(0,25,'A')]+$fields['platform']],
            array_fill_keys(['aa','bb','cc','dd','ee','ff','gg','hh','ii'],$fields['version'])
        ] as $invalid) rejects(fn()=>AddonCatalog::manifest($id,json_encode(['topicFields'=>$invalid]+$manifest),'<?php return [];'),'topic field');
        $db=connect(true);
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Writer'=>'member','Reader'=>'member'] as $name=>$role)
            add('users',['role'=>$role,'name'=>$name,'joined'=>1,'password'=>$hash,'email'=>strtolower($name).'@example.test']);
        add('teams',['name'=>'Writers']);
        add('membership',['user'=>2,'team'=>1]);
        add('boards',['name'=>'Public forum','access'=>'public']);
        add('topics',['board'=>1,'author'=>2,'title'=>'Example','created'=>10,'updated'=>10]);
        $identity=static function(int $uid) {
            global $admin,$staff,$me;
            $me=one('SELECT id,name,role,version FROM users WHERE id=?',[$uid]);
            $admin=$staff=$uid===1;
            $_SESSION=['uid'=>$uid,'version'=>1,'csrf'=>'test'];
        };
        $manage=static function(string $op,array $values=[]) use($id,$identity) {
            $identity(1);
            $r=AddonCatalog::registry()[$id]??null;
            $_POST=$values+['addon'=>$id,'revision'=>addonRevision($r,AddonCatalog::package($id)),'priority'=>'100'];
            atomic(fn()=>addonChange('addon-'.$op,0));
        };
        $markup=static function(string $method,int $topic) {
            ob_start();
            try {AddonFields::$method($topic);return ob_get_contents();}
            finally {ob_end_clean();}
        };
        $token=static function(string $html) {
            check((bool)preg_match('/name="addon_fields_revision" value="([a-f0-9]{64})"/D',$html,$m),'revision field');
            return $m[1];
        };
        $save=static function(array $data,bool $rollback=false) {
            $_POST=$data;
            atomic(fn()=>AddonFields::save(1),$rollback);
        };
        $identity(2);
        check(!AddonFields::definitions() && $markup('form',0)==='','dormant before install');
        $manage('install');
        check(!AddonFields::definitions(),'install requires enable');
        $manage('enable');
        $identity(2);
        check(AddonFields::definitions()===[$id=>$fields],'visible field definitions');
        $new=$markup('form',0);
        check(str_contains($new,'name="addon_fields[support-details][version]"') && str_contains($new,'value="windows"'),'nested field names');
        $data=['addon_fields_revision'=>$token($new),'addon_fields'=>[$id=>['platform'=>'mac','version'=>'1.0 <sample> & "build"']]];
        $key='at:support-details:version:1';
        $choice='at:support-details:platform:1';
        rejects(fn()=>AddonFields::save(1),'topic transaction');
        foreach ([[],['addon_fields_revision'=>'wrong']+$data,['addon_fields'=>[$id=>[]]]+$data,
            ['addon_fields'=>['unknown'=>[]]+$data['addon_fields']]+$data] as $bad)
            rejects(fn()=>$save($bad),'Topic fields changed');
        foreach ([['version'=>[]],['version'=>str_repeat('a',81)],['version'=>"a\r\nb"],['version'=>"bad\0text"],
            ['version'=>"\xff"],['version'=>"\u{202E}spoof"],['platform'=>'Mac'],['platform'=>1]] as $wrong) {
            $bad=$data;
            $bad['addon_fields'][$id]=$wrong+$bad['addon_fields'][$id];
            rejects(fn()=>$save($bad),'Check the value');
        }
        $save($data,true);
        check(!setting($key) && !setting($choice),'invalid batches and preview roll back');
        $save($data);
        add('posts',['topic'=>1,'author'=>2,'body'=>'First post','created'=>10]);
        check(setting($key)===$data['addon_fields'][$id]['version'] && setting($choice)==='mac','unescaped storage');
        rejects(fn()=>$save($data),'Topic fields changed');
        $identity(3);
        check(!$markup('form',1),'a different writer cannot inspect the edit form');
        rejects(fn()=>$save($data),'unavailable');
        $identity(2);
        $edit=$markup('form',1);
        check(str_contains($edit,'&lt;sample&gt;') && str_contains($edit,'value="mac" selected'),'escaped edit fields');
        $editData=['addon_fields_revision'=>$token($edit)]+$data;
        $editData['addon_fields'][$id]['version']='0';
        $save($editData);
        rejects(fn()=>$save($editData),'Topic fields changed');
        check(setting($key)==='0','zero string preserved');
        $identity(0);
        check($markup('form',1)==='' && str_contains($markup('display',1),'macOS'),'guest read only');
        query('UPDATE topics SET hidden=1');
        check($markup('display',1)==='','hidden topic fields excluded');
        query('UPDATE topics SET hidden=0');
        query("UPDATE boards SET access='members'");
        check($markup('display',1)==='','forum audience enforced');
        query("UPDATE boards SET access='public'");
        query("UPDATE boards SET access='admin'");
        $identity(2);
        check(!$markup('form',1) && !$markup('display',1),'revoked forum access hides form and values');
        rejects(fn()=>$save($editData),'unavailable');
        query("UPDATE boards SET access='public'");
        $manage('save',['audience'=>'group-1']);
        $identity(3);
        check(!AddonFields::definitions() && !$markup('display',1) && !$markup('form',1),'group gate');
        rejects(fn()=>$save($editData),'Topic fields changed');
        $identity(2);
        check(str_contains($markup('display',1),'macOS'),'authorized group');
        $editData['addon_fields_revision']=$token($markup('form',1));
        $manage('save',['audience'=>'members']);
        $identity(2);
        rejects(fn()=>$save($editData),'Topic fields changed');
        $blank=['addon_fields_revision'=>$token($markup('form',1)),'addon_fields'=>[$id=>['platform'=>'','version'=>' ']]];
        $save($blank);
        check(!setting($key) && !setting($choice) && $markup('display',1)==='','empty clears fields');
        $data['addon_fields_revision']=$token($markup('form',1));
        $save($data);
        check(str_contains($markup('display',1),'&lt;sample&gt;'),'escaped display text');
        putenv('CX_ADDONS_OFF=1');
        check(!AddonFields::definitions() && !$markup('display',1),'server pause');
        putenv('CX_ADDONS_OFF');
        $manage('disable');
        check(!AddonFields::definitions() && !$markup('display',1) && setting($key)!=='','disabled values retained but hidden');
        $manage('enable');
        $identity(2);
        configure('at:support-details:version:11','second');
        configure('at:other:version:1','other');
        configure('at:other:version:11','unrelated');
        rejects(fn()=>AddonFields::removeTopic(1),'transaction');
        rejects(fn()=>AddonFields::removePackage($id),'transaction');
        atomic(fn()=>AddonFields::removeTopic(1),true);
        check(setting($key)!=='','rollback restores all field rows');
        atomic(fn()=>AddonFields::removeTopic(1));
        check(!setting($key) && !setting('at:other:version:1') && setting('at:support-details:version:11')==='second','exact topic cleanup');
        $manage('disable');
        $manage('uninstall',['confirm'=>$id]);
        check(!setting('at:support-details:version:11') && setting('at:other:version:11')==='unrelated','exact package cleanup');
    } finally {
        AddonCatalog::reset();
        $db=null;
        [$db,$admin,$staff,$me,$_SESSION,$_POST]=$old;
        foreach ($env as $k=>$v) putenv($v===false?$k:$k.'='.$v);
        clearTestDir($work);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    addonFieldsTests(sys_get_temp_dir());
    echo "PASS $checks custom topic field checks.\n";
}
