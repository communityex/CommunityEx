<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||realpath($_SERVER['SCRIPT_FILENAME']??'')!==__FILE__) {http_response_code(404);exit;}

// Run php SocialLoginTests.php beside the release sources. Only the disposable
// copy has a simulated provider. All HTTP requests go to a random loopback port.
umask(0077);
ini_set('zend.exception_ignore_args','1');
foreach (getenv() as $key=>$value) if (str_starts_with(strtoupper($key),'CX_')) putenv($key);
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-social-'.bin2hex(random_bytes(12));
if (!mkdir($root,0700)) throw new RuntimeException('Temporary folder unavailable.');

function socialPrep(bool $ok,string $step): void {
    if (!$ok) throw new RuntimeException('Social fixture unavailable. '.$step);
}

function socialFixture(string $dir): void {
    // Copy only application sources and static assets, never installation data.
    $files=<<<'FILES'
AccountActivation.php Accounts.php Accounts.sql AchievementImport.php Achievements.php
Achievements.sql Actions.php Activation.sql AdminDownloads.php AdminImports.php AdminMembers.php
AdminNotices.php AdminSession.php Administration.php Ads.php Appearance.php ApprovalPolicy.php
Assurance.php Assurance.sql Backup.php Billing.sql BlockHtml.php Blocks.php BlogImport.php Blogs.php
Blogs.sql Capture.php Catalog.php ClubImport.php Clubs.php Clubs.sql CmsImport.php Commerce.php
Commerce.sql CommerceHistory.php CommerceImport.php CommerceImport.sql CommerceLocation.php
Content.php Content.sql ContentImport.php Courses.php Courses.sql Database.php DatabaseConfig.php
DeleteReply.php Demo.php DemoArt.php Donations.php Donations.sql DownloadApprovals.php
DownloadFollows.php DownloadFollows.sql DownloadHistory.php DownloadTrends.php DownloadsDaily.sql
DumpReader.php Editor.php EmailSettings.php Embeds.php Events.php Events.sql Feedback.php
Feedback.sql Flood.php Forum.php ForumSearch.php FriendlyUrls.php Gallery.php Gallery.sql
GalleryImport.php GalleryViews.php GeneralSettings.php GroupAccess.php GroupAccess.sql
GroupLimits.php GroupLimits.sql Import.php Installer.php LanguageAccount.php LanguageAdmin.php
LanguageContent.php LanguageForum.php Languages.php LoginIdentity.php ManualChecks.php Media.php
MediaSizes.sql MemberPackages.php Moderation.php Moderation.sql MysqlConnection.php MysqlSchema.sql
MysqlWrites.php NativeStorage.php NativeStorage.sql NotificationMail.php NotificationMail.sql
OfflineSource.php Online.php OtherForums.php Pages.php Participation.php Participation.sql
PasswordBridge.php PasswordImport.php PasswordImport.sql PasswordSource.php PayPal.sql
PayPalCheckout.php Payments.sql PgConnection.php PgSchema.sql PhpSafety.php PostApprovals.php
PostImages.php PostImages.sql PostValidation.php Privacy.php Privacy.sql PrivacyErasure.php
PrivacyExport.php ProfileIdentity.php ProfileIdentity.sql PublishingLimits.php ReadableUrls.php
RoutingDownloads.php RssImport.php RssImport.sql RssSchedules.php RssSchedules.sql Seo.php
SetupWeb.php SignupGuard.php SignupNetworks.php SignupPolicies.php SiteCache.php SiteControls.php
SiteControls.sql SocialLogin.php Source.php StatusImport.php Statuses.php Statuses.sql Storage.php
StorageBudgets.php StripeBilling.php StripeBillingEvents.php StripeCheckout.php Subscriptions.php
ThemeBackup.php ThemeImport.php ThemePalette.php Themes.php Themes.sql TimedBans.sql Traffic.php
TwoStep.php UploadTypes.php Views.php admin.css app.js console.php editor.css editor.js gallery.css
gallery.js chat.js chat.css Chat.php ChatSchema.php ChatViews.php VoiceNotes.php TurnRelay.php VoiceCalls.php
voice-notes.js turn-relay.js voice-calls.js Addons.php addons.css landscape.svg mark.svg panels.css schema.sql tests.php theme-studio.css theme-studio.js
theme.css
FILES;
    foreach (preg_split('/\s+/',trim($files)) as $name) {
        $file=__DIR__.'/'.$name;
        socialPrep(is_file($file) && !is_link($file) && copy($file,$dir.'/'.$name),'copy fixture source '.$name);
    }
    $standIn=<<<'PROVIDER'
<?php
declare(strict_types=1);
final class ProviderClient {
    public const NAMES=['google'=>'Google','facebook'=>'Facebook','github'=>'GitHub'];
    public static function ready(string $provider): bool {return isset(self::NAMES[$provider]);}
    public static function clientKey(string $provider): string {return hash('sha256','fixture-'.$provider);}
    public static function authorize(string $provider,string $redirect,string $state,string $verifier): string {
        ensure($redirect==='https://forum.example.test/?p=oauth-return&provider='.$provider,'Unexpected callback.',403);
        ensure(preg_match('/^[a-f0-9]{64}$/D',$state) && preg_match('/^[a-f0-9]{64}$/D',$verifier) && $state!==$verifier,
            'Missing request binding.',403);
        // An opaque receipt lets the test verify that the same verifier and
        // callback are used at both steps, without sending anything externally.
        return 'https://provider.example.test/authorize?state='.$state.'&ticket='.hash('sha256',$redirect.$verifier);
    }
    public static function identity(string $provider,string $redirect,string $code,string $verifier): array {
        $parts=explode('-',$code);
        ensure(count($parts)===2 && ctype_digit($parts[0]) && hash_equals(hash('sha256',$redirect.$verifier),$parts[1]),
            'Unexpected provider code.',403);
        // A changed subject may present the same email. It must not inherit a login.
        return ['subject'=>$parts[0],'email'=>match($provider) {
            'google'=>'writer@example.test','facebook'=>'applicant@example.test','github'=>''
        }];
    }
}
PROVIDER;
    socialPrep(file_put_contents($dir.'/ProviderClient.php',$standIn)===strlen($standIn),'install offline fixture');
    socialPrep(mkdir($dir.'/private',0700),'create private fixture');
    putenv('CX_DATA='.$dir.'/private');
    putenv('CX_DB_DRIVER=sqlite');
    putenv('CX_HTTPS=1');
    putenv('CX_CAPTCHA_MODE=off');
    $process=proc_open([PHP_BINARY,$dir.'/console.php','build'],[1=>['pipe','w'],2=>['redirect',1]],$pipes,$dir,null,['bypass_shell'=>true]);
    socialPrep(is_resource($process),'start asset build');
    $log=stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    socialPrep(proc_close($process)===0 && !preg_match('/PHP (?:Warning|Fatal|Notice|Deprecated)/',$log),'fixture asset build');
}

final class SocialBrowser {
    public string $cookie='';
    public string $token='';
    public string $next='';
    public function __construct(private string $origin) {}
    public function get(string $path,int $expect=200): string {return $this->request($path,null,$expect);}
    public function post(string $action,#[SensitiveParameter] array $data=[],int $expect=303): string {
        check($this->token!=='','form token issued');
        return $this->request('',['action'=>$action]+$data+['csrf'=>$this->token],$expect);
    }
    private function request(#[SensitiveParameter] string $path,#[SensitiveParameter] ?array $data,int $expect): string {
        check($path==='' || str_starts_with($path,'?p='),'only local forum routes');
        $ch=curl_init($this->origin.'/'.$path);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_COOKIE=>$this->cookie,
            CURLOPT_HTTPHEADER=>['Host: forum.example.test','Expect:'],CURLOPT_PROXY=>'',CURLOPT_CONNECTTIMEOUT=>4,
            CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false]);
        if ($data!==null) curl_setopt($ch,CURLOPT_POSTFIELDS,$data);
        $response=curl_exec($ch);
        check(is_string($response),'HTTP connection');
        $length=curl_getinfo($ch,CURLINFO_HEADER_SIZE);
        $headers=substr($response,0,$length);
        $body=substr($response,$length);
        $code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        $step=$data['action']??explode('&',$path)[0];
        check($code===$expect,"$step expected HTTP $expect, received $code");
        if (preg_match('/^Set-Cookie: (__Host-communityex=[^;]+);/mi',$headers,$m)) {
            check((bool)preg_match('/^Set-Cookie: __Host-communityex=.*; secure; HttpOnly; SameSite=Lax/mi',$headers),'protected session cookie');
            $this->cookie=$m[1];
        }
        if (preg_match('/name="csrf" value="([a-f0-9]{64})"/',$body,$m)) $this->token=$m[1];
        $this->next=preg_match('~^Location: \./([^\r\n]*)~mi',$headers,$m)?$m[1]:'';
        if ($code===303) check(str_contains($headers,'Location: ./'),'local redirect only');
        return $body;
    }
    public function start(string $provider,string $purpose='login',#[SensitiveParameter] string $password=''): array {
        if ($purpose==='login') {
            $this->get('?p=login');
            $this->post('login',['identity_login'=>$provider]);
        } elseif ($purpose==='register') {
            $this->get('?p=register');
            $this->post('social-register',['provider'=>$provider]);
        } else {
            $this->get('?p=settings');
            $this->post('social-link',['provider'=>$provider,'password'=>$password]);
        }
        check($this->next==='?p=oauth-continue','continue on local site');
        $page=$this->get($this->next);
        check((bool)preg_match('~href="(https://provider\.example\.test/authorize\?[^"]+)"~',$page,$m),'continue with synthetic provider');
        parse_str(parse_url(html_entity_decode($m[1],ENT_QUOTES|ENT_HTML5,'UTF-8'),PHP_URL_QUERY),$params);
        check(isset($params['state'],$params['ticket']),'authorization round trip');
        return $params+['provider'=>$provider];
    }
    public function finish(array $flow,int $subject,int $expect=303): void {
        $this->get('?'.http_build_query(['p'=>'oauth-return','provider'=>$flow['provider'],
            'state'=>$flow['state'],'code'=>$subject.'-'.$flow['ticket']]),$expect);
    }
    public function localSession(callable $run): void {
        // This process owns its isolated test data. Open just this test client's
        // session to simulate time passing or supply an in-memory mail adapter.
        $id=explode('=',$this->cookie,2)[1]??'';
        check(preg_match('/^[a-z0-9,-]+$/iD',$id)===1,'fixture session identifier');
        session_id($id);
        check(session_start(['cache_limiter'=>'','save_path'=>dataDir().'/sessions']),'read local session');
        try {$run();}
        finally {session_write_close();}
    }
}

function socialBoundaries(string $origin): void {
    $visitor=new SocialBrowser($origin);
    $html=$visitor->get('?p=login');
    check(!str_contains($html,'identity_login'),'providers disabled initially');
    $visitor->post('login',['identity_login'=>'google'],403);
    configure('social_providers','google,facebook,github');
    $html=$visitor->get('?p=login');
    foreach (['google','facebook','github'] as $p)
        check(str_contains($html,'value="'.$p.'"'),'enabled option '.$p);
    $visitor->post('login',['identity_login'=>'google','csrf'=>'expired'],403);
    $visitor->post('social-register',['provider'=>'google'],403);
    $flow=$visitor->start('google');
    $other=new SocialBrowser($origin);
    $other->get('?p=login');
    $other->finish($flow,100,403);
    $visitor->finish(['state'=>str_repeat('0',64)]+$flow,100,403);
    $flow=$visitor->start('github');
    $visitor->localSession(static function() {
        check(isset($_SESSION['oauth']['until']),'authorization expiry recorded');
        $_SESSION['oauth']['until']=time()-1;
    });
    $visitor->finish($flow,100,403);
    $flow=$visitor->start('google');
    $visitor->finish(['provider'=>'facebook']+$flow,100,403);
    $flow=$visitor->start('facebook');
    configure('social_providers','google,github');
    $visitor->finish($flow,100,403);
    configure('social_providers','google,facebook,github');
    $flow=$visitor->start('github');
    configure('seo_url','https://forum.example.test/moved/');
    $visitor->finish($flow,100,403);
    configure('seo_url','https://forum.example.test/');
    $visitor->get('?p=settings',403);
    check((int)value('SELECT count(*) FROM social_accounts')===0,'failed authorizations wrote no identities');
}

function socialRegistration(string $origin,string $pass): int {
    configure('registration','open');
    configure('activation','direct');
    configure('privacy_required','1');
    $new=new SocialBrowser($origin);
    $flow=$new->start('google','register');
    $new->finish($flow,100);
    check($new->next==='?p=register','complete registration through normal form');
    $html=$new->get($new->next);
    check(str_contains($html,'name="social_finish"') && str_contains($html,'writer@example.test'),'provider email offered and proof required');
    check((bool)preg_match('/name="policy_stamp" value="([^"]+)"/',$html,$stamp),'notice revision');
    $registration=['name'=>'Writer','email'=>'writer@example.test','password'=>$pass,'social_finish'=>'1','policy_stamp'=>$stamp[1]];
    $new->post('register',$registration,422);
    check(!value("SELECT 1 FROM users WHERE name='Writer'"),'notice acceptance is mandatory');
    $registration['accept_privacy']='1';
    $new->post('register',['contact_site'=>'robot']+$registration,422);
    check(!value('SELECT 1 FROM social_accounts'),'spam screening precedes account creation');
    $before=$new->cookie;
    $new->post('register',$registration);
    check($new->cookie!==$before,'registration rotates the session');
    $uid=(int)value("SELECT id FROM users WHERE name='Writer'");
    check($uid>0 && (int)value("SELECT owner_id FROM social_accounts WHERE provider='google'")===$uid,'provider bound to the new user');
    check(str_contains($new->get('?p=settings'),'Disconnect Google'),'new member controls its connection');
    $new->finish($flow,100,403);
    configure('privacy_required','0');
    return $uid;
}

function socialSignIn(string $origin,string $pass,int $uid): void {
    // Each set of cases starts with an independent rate-limit budget.
    query('DELETE FROM limits');
    $guest=new SocialBrowser($origin);
    $guest->finish($guest->start('google'),999,403);
    $guest->finish($guest->start('facebook'),100,403);
    $guest->get('?p=settings',403);
    $guest->finish($guest->start('google','register'),100,403);
    check((int)value('SELECT count(*) FROM social_accounts')===1,'email, provider or subject mismatch cannot attach accounts');
    query('UPDATE users SET blocked=1 WHERE id=?',[$uid]);
    $guest->finish($guest->start('google'),100,403);
    query('UPDATE users SET blocked=0 WHERE id=?',[$uid]);
    $flow=$guest->start('google');
    $before=$guest->cookie;
    $guest->finish($flow,100);
    check($guest->cookie!==$before,'provider sign-in rotates the session');
    $settings=$guest->get('?p=settings');
    check(str_contains($settings,'Connect GitHub'),'connection controls');
    $guest->get('?p=admin',403);
    $guest->post('social-link',['provider'=>'github','password'=>'wrong'],403);
    $guest->post('social-link',['provider'=>'github','password'=>$pass,'csrf'=>'expired'],403);
    $guest->finish($guest->start('github','link',$pass),100);
    check($guest->next==='?p=settings#connected','linked account redirect');
    check(str_contains($guest->get('?p=settings'),'Disconnect GitHub'),'link succeeds without provider email');
    $other=new SocialBrowser($origin);
    $access=$other->start('github');
    $other->finish($access,100);
    $other->get('?p=settings');
    $other->finish($access,100,403);
    $other->post('social-unlink',['provider'=>'github','password'=>'wrong'],403);
    check((int)value('SELECT count(*) FROM social_accounts')===2,'password required before unlinking');
    $before=$other->cookie;
    $other->post('social-unlink',['provider'=>'github','password'=>$pass]);
    check($other->cookie!==$before && $other->next==='?p=settings#connected','disconnect rotates current session');
    $other->get('?p=settings');
    $guest->get('?p=settings',403);
    $fresh=new SocialBrowser($origin);
    $fresh->finish($fresh->start('github'),100,403);
    check((int)value('SELECT count(*) FROM social_accounts')===1,'disconnect revokes access');

    $seed=random_bytes(20);
    add('two_step',['user'=>$uid,'secret'=>TwoStep::seal($uid,'seed',$seed,true)]);
    $fresh->finish($fresh->start('google'),100);
    check($fresh->next==='?p=second','provider sign-in preserves two-step verification');
    $fresh->get('?p=settings',403);
    $fresh->get('?p=second');
    $fresh->post('second',['code'=>'invalid'],403);
    $fresh->post('second',['code'=>TwoStep::code($seed,intdiv(time(),30))]);
    $fresh->get('?p=settings');
}

function socialReview(string $origin,string $pass): void {
    query('DELETE FROM limits');
    configure('activation','review');
    $admin=new SocialBrowser($origin);
    $admin->get('?p=login');
    $admin->post('login',['email'=>'admin@example.test','password'=>$pass]);
    $admin->get('?p=admin');
    $admin->post('admin-unlock',['password'=>$pass]);
    $panel=$admin->get('?p=general');
    check(str_contains($panel,'name="oauth_form"') && str_contains($panel,'name="oauth_google" checked')
        && str_contains($panel,'oauth-return&amp;provider=facebook'),'administrator can see explicit callback and enabled providers');
    $form=['zone'=>'UTC','posts_per_page'=>'20','online_minutes'=>'15','oauth_form'=>'1'];
    $admin->post('general-settings',$form+['oauth_google'=>'on']);
    check(setting('social_providers')==='google','administrator can restrict providers');
    $visitor=new SocialBrowser($origin);
    $page=$visitor->get('?p=login');
    check(str_contains($page,'Sign in with Google') && !str_contains($page,'Sign in with Facebook'),'login reflects chosen providers');
    $visitor->post('general-settings',$form,403);
    $admin->post('general-settings',$form);
    check(!str_contains($visitor->get('?p=register'),'social-register'),'disabled provider registration hidden');
    $admin->post('general-settings',$form+['oauth_google'=>'on','oauth_facebook'=>'on','oauth_github'=>'on']);
    check(setting('social_providers')==='google,facebook,github','provider controls restored');
    $pending=new SocialBrowser($origin);
    foreach (['reject-signup','approve-signup'] as $i=>$action) {
        $subject=200+$i;
        $pending->finish($pending->start('facebook','register'),$subject);
        $pending->get('?p=register');
        $pending->post('register',['social_finish'=>'1','name'=>'Applicant','email'=>'applicant@example.test','password'=>$pass]);
        $request=value("SELECT id FROM registration_requests WHERE name='Applicant'");
        check($request && value("SELECT 1 FROM social_accounts WHERE request_id=? AND owner_id IS NULL",[$request]),
            'pending registration holds a reserved identity');
        $pending->finish($pending->start('facebook'),$subject,403);
        $page=$admin->get('?p=guard');
        check((bool)preg_match('/name="review_key" value="([0-9a-f]{64})"/',$page,$review),'administrator approval form');
        $admin->post($action,['id'=>$request,'review_key'=>$review[1]]);
        check(!value("SELECT 1 FROM social_accounts WHERE request_id IS NOT NULL"),'no pending mapping after review');
        if (!$i) check(!value("SELECT 1 FROM social_accounts WHERE provider='facebook'"),'rejection releases the reserved identity');
    }
    $pending->finish($pending->start('facebook'),200,403);
    $pending->finish($pending->start('facebook'),201);
    check(str_contains($pending->get('?p=settings'),'Disconnect Facebook'),'only the approved profile grants access');
}

function socialConfirmation(string $origin,string $pass): void {
    global $secure;
    query('DELETE FROM limits');
    configure('activation','email');
    $secure=true;
    $_SERVER['HTTP_HOST']='forum.example.test';
    $_SERVER['REMOTE_ADDR']='127.0.0.1';
    $signup=new SocialBrowser($origin);
    $signup->finish($signup->start('github','register'),300);
    $signup->get('?p=register');
    $received='';
    $signup->localSession(static function()use($pass,&$received) {
        $_POST=['name'=>'Reader','social_finish'=>'1'];
        $next=registerMember('reader@example.test',$pass,static function($address,$code)use(&$received) {
            $received=$code;
            return $address==='reader@example.test';
        });
        check($next==='?p=confirm' && $received!=='','mailbox confirmation required');
        $_POST=[];
    });
    $reader=new SocialBrowser($origin);
    $reader->finish($reader->start('github'),300,403);
    $signup->get('?p=confirm');
    $signup->post('confirm',['code'=>'wrong'],403);
    $signup->post('confirm',['code'=>$received]);
    $reader->finish($reader->start('github'),300);
    check(str_contains($reader->get('?p=settings'),'Disconnect GitHub'),'confirmed member can use provider');
    $reader->finish($reader->start('google','link',$pass),100,403);
    check((int)value("SELECT count(*) FROM social_accounts WHERE provider='google'")===1,'another member cannot claim an existing connection');
}

function socialChallenge(string $origin): void {
    // Unconfigured verification must fail closed before provider requests begin.
    $guest=new SocialBrowser($origin);
    $guest->get('?p=login');
    $guest->post('login',['identity_login'=>'google'],503);
    $guest->get('?p=oauth-continue',403);
}

try {
    socialFixture($root);
    require_once $root.'/tests.php';
    require_once $root.'/SocialLogin.php';
    require_once $root.'/TwoStep.php';
    require_once $root.'/Actions.php';
    require_once $root.'/Accounts.php';
    require_once $root.'/GeneralSettings.php';
    check(dataDir()===$root.'/private','isolated data location');
    $db=connect(true);
    SocialLogin::install();
    SocialLogin::install();
    check(setting('social_schema')==='1','optional schema installation is idempotent');
    configure('seo_url','https://forum.example.test/');
    configure('registration','closed');
    $pass=bin2hex(random_bytes(20));
    add('users',['name'=>'Admin','role'=>'admin','email'=>'admin@example.test','password'=>passwordFor($pass),'joined'=>time()]);
    withServer($root,static function(string $origin) use ($pass): void {
        socialBoundaries($origin);
        $uid=socialRegistration($origin,$pass);
        socialSignIn($origin,$pass,$uid);
        socialReview($origin,$pass);
        socialConfirmation($origin,$pass);
    });
    putenv('CX_CAPTCHA_MODE=turnstile');
    putenv('CX_CHALLENGE_LOGIN=1');
    withServer($root,socialChallenge(...));
    check(!rows('PRAGMA foreign_key_check'),'no orphaned identities');
    check(value('PRAGMA integrity_check')==='ok','fixture integrity');
    echo "PASS $checks offline social sign-in checks.\n";
} finally {
    $db=null;
    if (function_exists('clearTestDir')) clearTestDir($root);
    else {
        // Setup failed before tests.php loaded. No subdirectories exist yet
        // beyond the private and build folders made in socialFixture().
        foreach ([$root.'/private',$root.'/public',$root] as $dir) {
            if (!is_dir($dir)) continue;
            foreach (new FilesystemIterator($dir) as $file) if ($file->isFile()) unlink($file->getPathname());
            rmdir($dir);
        }
    }
}
