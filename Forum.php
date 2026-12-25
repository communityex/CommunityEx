<?php
declare(strict_types=1);

if (($_GET['p']??null)==='setup' && (!class_exists('PDO',false) || !function_exists('session_start')
    || !function_exists('mb_strlen') || PHP_VERSION_ID<80300 || PHP_INT_SIZE!==8)) {
    http_response_code(503);
    header('Cache-Control: no-store');
    exit('Setup cannot start. Ask the operator to run php console.php requirements and check web PHP settings.');
}
require_once __DIR__.'/UpgradeEngine.php';
UpgradeEngine::guard();
require __DIR__.'/Database.php';
require_once __DIR__.'/AdminSession.php';
require_once __DIR__.'/SimilarTopics.php';
require_once __DIR__.'/UploadChunks.php';
require_once __DIR__.'/Traffic.php';
require_once __DIR__.'/FriendlyUrls.php';
require __DIR__.'/Actions.php';
require_once __DIR__.'/ForumSearch.php';
require_once __DIR__.'/PostValidation.php';
require_once __DIR__.'/SiteCache.php';
require_once __DIR__.'/NotificationMail.php';
require __DIR__.'/Media.php';
require __DIR__.'/Views.php';
require __DIR__.'/Appearance.php';
require_once __DIR__.'/Themes.php';
require_once __DIR__.'/RssSchedules.php';
require_once __DIR__.'/DownloadFollows.php';
require_once __DIR__.'/GroupLimits.php';
require_once __DIR__.'/ThemeImport.php';
require_once __DIR__.'/Content.php';
require_once __DIR__.'/Events.php';
require_once __DIR__.'/Gallery.php';
require_once __DIR__.'/PostImages.php';
require_once __DIR__.'/Editor.php';
require_once __DIR__.'/Accounts.php';
require_once __DIR__.'/ScheduledTasks.php';
require_once __DIR__.'/AccountActivation.php';
require_once __DIR__.'/Clubs.php';
require_once __DIR__.'/Courses.php';
require_once __DIR__.'/Blogs.php';
require_once __DIR__.'/Feedback.php';
require_once __DIR__.'/Commerce.php';
require_once __DIR__.'/Achievements.php';
require_once __DIR__.'/Privacy.php';
require_once __DIR__.'/Statuses.php';
require_once __DIR__.'/Moderation.php';
require_once __DIR__.'/Participation.php';
require_once __DIR__.'/SiteControls.php';
require_once __DIR__.'/Ads.php';
require_once __DIR__.'/Chat.php';
require_once __DIR__.'/VoiceNotes.php';
require_once __DIR__.'/TurnRelay.php';
require_once __DIR__.'/VoiceCalls.php';
require_once __DIR__.'/ChatViews.php';
require_once __DIR__.'/Addons.php';

header_remove('X-Powered-By');
header('X-CommunityEx: ready');
header('X-CommunityEx-Version: '.VERSION);
function forumBaseCsp(string $challenge='',bool $voice=false): void {
    $media=$voice?" media-src 'self' blob:;":'';
    header("Content-Security-Policy: default-src 'self'; script-src 'self'$challenge;$media object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
}
forumBaseCsp();
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header('Cache-Control: private, no-store');
ini_set('display_errors','0');
ini_set('session.use_strict_mode','1');
ini_set('session.use_only_cookies','1');
ini_set('session.use_trans_sid','0');
$secure=(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off') || getenv('CX_HTTPS')==='1';
$loopback=PHP_SAPI==='cli-server' && in_array($_SERVER['REMOTE_ADDR'],['127.0.0.1','::1'],true)
    && preg_match('/^(?:127\.0\.0\.1|localhost|\[::1\])(?::[0-9]+)?$/iD',$_SERVER['HTTP_HOST']??'');
// Reject an untrusted origin before creating any session files or cookies.
if (!$loopback && (!$secure || getenv('CX_LOCAL_ONLY')==='1')) {
    http_response_code(403);
    header('X-Robots-Tag: noindex, nofollow');
    exit(getenv('CX_LOCAL_ONLY')==='1'?'This installation is local only.':'HTTPS is required.');
}
// Cookies are shared across localhost ports. Keep parallel local installations independent.
$localCookie=PHP_SAPI==='cli-server' && getenv('CX_LOCAL_ONLY')==='1' ? (string)getenv('CX_LOCAL_COOKIE') : '';
// Give sibling installations separate session names. Only the server-side
// installation path supplies the cookie path. Never trust a forwarded prefix.
$sessionScope=$secure?trim((string)getenv('CX_SESSION_SCOPE')):'';
if ($secure && $sessionScope==='' && is_file(dataDir().'/session-scope.txt'))
    $sessionScope=trim((string)file_get_contents(dataDir().'/session-scope.txt',false,null,0,80));
if ($sessionScope!=='' && !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,47}$/D',$sessionScope)) {
    http_response_code(503);exit('Invalid session configuration.');
}
$cookiePath=$sessionScope!==''?FriendlyUrls::installationPath($_SERVER):'/';
$cookieName=$sessionScope!==''?'__Secure-'.$sessionScope:'__Host-communityex';
session_name($secure?$cookieName:(preg_match('/^communityex[A-Za-z0-9]{1,24}$/D',$localCookie)?$localCookie:'communityex'));
ini_set('session.use_cookies','1');
session_set_cookie_params(['lifetime'=>0,'domain'=>'','path'=>$cookiePath,'secure'=>$secure,'httponly'=>true,'samesite'=>'Lax']);
$sessions=dataDir().'/sessions';
if (!is_dir($sessions) && !@mkdir($sessions,0700) && !is_dir($sessions)) {
    http_response_code(503); exit('Private session storage unavailable. Run the installer first.');
}
if (($_SERVER['REQUEST_METHOD']??'')==='POST' && !$_POST && !$_FILES &&
    ($bodyLimit=ini_parse_quantity((string)ini_get('post_max_size')))>0 && (int)($_SERVER['CONTENT_LENGTH']??0)>$bodyLimit) {
    http_response_code(413);exit('The submitted files exceed the server request limit. Choose fewer or smaller files.');
}
Traffic::admit(dataDir(),$sessions);
ini_set('session.save_handler','files');
ini_set('session.gc_probability','1');
ini_set('session.gc_divisor','100');
ini_set('session.gc_maxlifetime',(string)Assurance::idle());
session_save_path($sessions);
if (!session_start()) {http_response_code(503);exit('Session storage unavailable.');}
if (Assurance::expired($_SESSION,time())) sessionFor(null);
// Background transport must not extend a member's authenticated session.
$importPoll=($_SERVER['REQUEST_METHOD']??'')==='POST' && ($_POST['action']??'')==='import-job-status'
    && in_array($_GET['p']??'',['','home','imports'],true);
$backgroundChat=($_GET['p']??'')==='chat-poll' || in_array($_POST['action']??'',['chat-read','chat-typing'],true)
    || (($_POST['action']??'')==='chat-call' && ($_POST['command']??'')==='status');
$watchRequest=isset($_SERVER['HTTP_X_COMMUNITYEX_WATCH']) && $_SERVER['REQUEST_METHOD']==='GET';
$inlineReply=isset($_SERVER['HTTP_X_COMMUNITYEX_REPLY']) && $_SERVER['REQUEST_METHOD']==='POST';
if (!$backgroundChat && !$importPoll && !$watchRequest) $_SESSION['touched']=time();
$_SESSION['csrf']??=bin2hex(random_bytes(32));
$me=null; $boards=[]; $admin=$staff=false; $scope='0'; $site='CommunityEx';
function refreshViewer(): void {
    global $me,$boards,$admin,$staff,$scope,$site;
    $site=setting('title','CommunityEx');
    $me=isset($_SESSION['uid']) ? one('SELECT * FROM users WHERE id=? AND version=? AND blocked=0',[$_SESSION['uid'],$_SESSION['version']]) : null;
    $admin=AdminSession::resolve($me);
    $staff=$admin || ($me['role']??'')==='moderator';
    $boards=accessible($me);
    $scope=implode(',',array_map('intval',array_keys($boards)))?:'0';
}
function param(string $k,string $default=''): string {
    $v=$_GET[$k]??$default;
    ensure(is_string($v) && mb_check_encoding($v) && mb_strlen($v)<=250,'Invalid query.',400);
    return trim($v);
}
function member(): int {
    global $me;
    ensure($me,'Sign in to continue.',403);
    return $me['id'];
}
function board(int $id,bool $writing=false,bool $reply=false): array {
    global $boards,$staff;
    ensure(isset($boards[$id]),'Forum not found.',404);
    $b=$boards[$id];
    if ($writing) {
        member();
        ensure(!in_array($b['kind'],['category','redirect'],true) && (!$b['readonly']||$staff),'This forum is read only.',403);
        ensure($b[$reply?'can_reply':'can_start']??true,'Your group cannot post here.',403);
    }
    return $b;
}
function topic(int $id,bool $writing=false,bool $reply=true): array {
    global $staff;
    $t=one('SELECT * FROM topics WHERE id=?',[$id]);
    ensure($t && (int)$t['hidden']!==PostApprovals::TRASH && (!$t['hidden'] || $staff),'Topic not found.',404);
    board($t['board'],$writing,$reply);
    $t['manual_lock']=(bool)$t['locked'];
    $t['locked']=(int)TopicLocks::locked($t,time());
    if ($writing) ensure(!$t['archived'] && (!$t['locked']||$staff),'This topic is closed.',403);
    return $t;
}
function post(int $id,bool $writing=false): array {
    global $staff;
    $p=one('SELECT * FROM posts WHERE id=?',[$id]);
    ensure($p && (!$p['hidden']||$staff),'Post not found.',404);
    if (!$staff) ensure(!value('SELECT hidden FROM topics WHERE id=?',[$p['topic']]),'Post not found.',404);
    $reply=!$writing || openingPostId((int)$p['topic'])!==$id;
    $p['board']=topic($p['topic'],$writing,$reply)['board'];
    return $p;
}
function threadFor(int $id): array {
    $row=one('SELECT t.*,p.seen viewer_seen FROM threads t JOIN participants p ON p.thread=t.id WHERE t.id=? AND p.user=?',[$id,member()]);
    ensure($row,'Conversation not found.',404);
    return $row;
}
function postUrl(int $id): string {
    global $staff;
    $p=post($id);
    $cond=$staff?'':' AND hidden=0';
    $n=value("SELECT count(*) FROM posts WHERE topic=? AND (created,id)<(?,?) $cond",[$p['topic'],$p['created'],$id]);
    return '?p=topic&id='.$p['topic'].'&page='.(1+intdiv($n,postsPerPage())).'#post-'.$id;
}
function uploadResponse(string $action): bool {
    return ($_SERVER['HTTP_X_COMMUNITYEX_UPLOAD']??'')==='1' && $_SERVER['REQUEST_METHOD']==='POST'
        && in_array($action,['gallery-upload','submit-download','identity-avatar','rss-import-preview','theme-inspect'],true);
}
function redirectTo(string $target): never {
    global $action,$db;
    if ($db instanceof PDO && in_array($action??'',['login','second','register','confirm','activate','activate-confirm','theme-pick','test-email'],true)) {
        $kind=$action==='login' && isset($_SESSION['second'])?'login-challenge':$action;
        Assurance::event($kind,(int)($_SESSION['uid']??0));
    }
    if (($_SERVER['HTTP_X_COMMUNITYEX_PICK']??'')==='1' && in_array($action??'',['language-pick','theme-pick'],true)) {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: private, no-store');
        echo '{"ok":true}';
        exit;
    }
    $url=FriendlyUrls::location($target);
    if (uploadResponse($action??'')) {
        // Resolve against the same form endpoint, including for nested forums.
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['next'=>'./'.$target],JSON_THROW_ON_ERROR|JSON_HEX_TAG);
        exit;
    }
    header('Location: '.$url,true,303);
    exit;
}
function download(int $id): never {
    $f=fileFor($id);
    if ($f['post']) {
        ProtectedStorage::check($id,'file');
        requirePostImageVisible($id);
    }
    session_write_close();
    $stream=null;
    $size=$f['bytes'];
    if (!$f['digest']) {
        $opened=openLinkedFile($f);
        ensure($opened,'Media is not available on this installation.',404);
        [$stream,$size]=$opened;
    }
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Content-Type: application/octet-stream');
    header("Content-Disposition: attachment; filename=\"download\"; filename*=UTF-8''".rawurlencode($f['name']));
    // Reuse the response buffer for the final chunk so that a follow-up
    // request immediately sees the new totals. Earlier chunks flush as we go.
    ob_clean();
    $range=downloadRange($size,$_SERVER['HTTP_RANGE']??null);
    $complete=false;
    if ($range!==null && $_SERVER['REQUEST_METHOD']==='GET') {
        reserveGroupDownload($f,$range[1]);
        $complete=$stream?sendStream($stream,...$range):sendChunks($f['digest'],...$range);
    }
    if ($stream) fclose($stream);
    // Never hold a database write lock while transmitting a package. A failed
    // statistics write must not append an error page to the completed response.
    if ($complete && $size>0 && $f['download'] && !isset($_SERVER['HTTP_RANGE'])) {
        try {recordDownload($f['download'],$id,intdiv(time(),86400));}
        catch (Throwable) {error_log('CommunityEx: unable to save download statistics.');}
    }
    ob_end_flush();
    exit;
}

ob_start();
try {
    Assurance::startup($secure);
    $requestPath=FriendlyUrls::requestPath($_SERVER);
    $importPoll=$importPoll && $requestPath==='';
    if ($requestPath==='' && ($_GET['p']??'')==='setup') {
        ensure(!Assurance::restricted(),'Browser setup is off.',403);
        require_once __DIR__.'/SetupWeb.php';
        setupWeb();
    }
    // Reject unauthenticated polls before touching a potentially busy file.
    // The normal account, admin grant, network and CSRF checks still run.
    if ($importPoll) ensure(isset($_SESSION['uid'],$_SESSION['admin_grant']) && is_string($_POST['csrf']??null)
        && hash_equals($_SESSION['csrf'],$_POST['csrf']),'Refresh and sign in to administration again.',403);
    $sqlitePoll=$importPoll && DatabaseConfig::driver()==='sqlite';
    $db=connect(importPoll:$sqlitePoll);
    checkClientNetwork();
    UiLanguage::start($secure,substr($_SERVER['SCRIPT_NAME'],0,-strlen('index.php')));
    if (!$importPoll) {
        expireTimedBans();
        if (value('SELECT 1 FROM import_credentials WHERE expires<=? LIMIT 1',[time()]))
            query('DELETE FROM import_credentials WHERE expires<=?',[time()]);
    }
    if ($requestPath==='' && ($_GET['p']??'')==='paypal-webhook') PayPalCheckout::webhook($secure);
    if ($requestPath==='' && ($_GET['p']??'')==='stripe-webhook') StripeCheckout::webhook($secure);
    $friendly=setting('friendly_urls','0')==='1';
    FriendlyUrls::dispatch($requestPath,$friendly);
    ReadableUrls::start($friendly && !Assurance::restricted() && !maintenanceActive());
    refreshViewer();
    // Import and update screens have no role in an ordinary page request.
    if (AdminSession::eligible() || in_array($_GET['p']??'',['updates','imports'],true)
        || (is_string($_POST['action']??null) && preg_match('/^(?:update|import)-/',$_POST['action']))) {
        require_once __DIR__.'/AdminImports.php';
        require_once __DIR__.'/UpgradeAdmin.php';
    }
    if ($requestPath==='forums/' && !$friendly && $admin) $_SESSION['notice']??='Friendly URL check passed.';
    $route=param('p','home');
    $adminLookup=$route==='admin' && array_key_exists('settings_search',$_GET);
    if ($adminLookup) ensure($_SERVER['REQUEST_METHOD']==='GET','Use GET for settings search.',405);
    // Provider selection is available only after connecting and routing.
    // Retain the local-only policy for setup, unrelated pages and errors.
    if (in_array($route,['login','register'],true)) forumBaseCsp(challengeCsp($route));
    if ($_SERVER['REQUEST_METHOD']!=='POST') {
        Assurance::gate($route,false);
        if ($adminLookup) {
            // An expired grant gets a denial instead of an HTML password form.
            ensure($admin,'Administrator access required.',403);
            maintenanceGate($route);
            require_once __DIR__.'/AdminSearch.php';
            AdminSearch::respond();
        }
        if (in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true) && AdminSession::promptFor($route)) AdminSession::prompt($route);
        maintenanceGate($route);
    }
    if (in_array($route,['oauth-continue','oauth-return'],true)) {
        ensure($_SERVER['REQUEST_METHOD']==='GET' && $requestPath==='','Not available.',405);
        header('Referrer-Policy: no-referrer');
        if ($route==='oauth-continue') SocialLogin::proceed();
        $action='login';
        redirectTo(SocialLogin::callback());
    }
    $id=(int)param('id','0');
    $page=min(1000000,max(1,(int)param('page','1')));
    $offset=($page-1)*PAGE;
    if ($watchRequest) watchDiscussion($route,$id);
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        ensure(is_string($_POST['csrf']??null) && hash_equals($_SESSION['csrf'],$_POST['csrf']),'Form expired. Reload and try again.',403);
        $action=field('action',40);
        if ($inlineReply) {
            $thread=(int)field('id',16);
            ensure($thread>0 && in_array($action,['reply','send'],true) &&
                hash_equals(discussionWatchKey($action==='send'?'inbox':'topic',$thread),$_SERVER['HTTP_X_COMMUNITYEX_REPLY']),
                'Form expired. Reload and try again.',403);
        }
        Assurance::gate($action,true);
        if ($action==='admin-unlock' || $action==='admin-lock') AdminSession::change($action,Traffic::address($_SERVER['REMOTE_ADDR']));
        $importTransport=str_starts_with($action,'import-upload-') || in_array($action,['import-job-status','import-job-preview','import-job-apply'],true);
        if ($importTransport) ensure($admin,'Administrator access required.',403);
        maintenanceGate($action,true);
        if ($action==='task-tick') ScheduledTasks::visit();
        if ($importTransport) {
            $reply=str_starts_with($action,'import-upload-')?ImportUpload::handle($action):ImportJobs::handle($action);
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: private, no-store');
            echo json_encode($reply,JSON_THROW_ON_ERROR|JSON_HEX_TAG);
            exit;
        }
        $target=(int)field('id',16,false);
        $remote=Traffic::address($_SERVER['REMOTE_ADDR']);
        if ($action==='language-pick') {
            throttle('language:'.$remote,40,300);
            redirectTo(UiLanguage::pick());
        }
        if ($action==='theme-pick') {
            throttle('themes:'.$remote,40,300);
            redirectTo(atomic(function(){refreshViewer();return pickTheme();}));
        }
        if (in_array($action,['login','register'],true)) {
            // Only a form that passed the request and CSRF gates may retry
            // inline. OAuth callbacks and administrator unlocks stay separate.
            $loginForm=$action==='login' && !isset($_POST['identity_login']);
            if ($action==='login') applyFloodRule('login-ip',$remote);
            else throttle('registration-ip:'.$remote,20,600);
            if ($action==='register') throttle('signup:'.$remote,6,3600);
            if ($action==='register') ensure(setting('registration')==='open','Registration is closed.',403);
            requireChallenge($action);
            if ($action==='login' && isset($_POST['identity_login']))
                redirectTo(SocialLogin::begin(field('identity_login',16),'login'));
            redirectTo(authenticate($action));
        }
        if ($action==='social-register') {
            throttle('social-register:'.$remote,12,600);
            redirectTo(SocialLogin::begin(field('provider',16),'register'));
        }
        if ($action==='social-link' || $action==='social-unlink') redirectTo(SocialLogin::manage($action,$remote));
        if ($action==='activate' || $action==='activate-confirm') redirectTo(activationAction($action));
        if ($action==='confirm' || $action==='second') {
            throttle('confirm:'.$remote,15,300);
            redirectTo($action==='confirm'?confirmSignup():secondLogin());
        }
        member();
        if ($action==='layout-block-preview') pageLayoutPreview();
        if ($action==='attachment-chunk' || $action==='attachment-cancel') UploadChunks::handle($action);
        throttle('write:'.$me['id'],70,60);
        if (str_starts_with($action,'update-')) UpgradeAdmin::action($action);
        if ($action==='similar-topics') similarTopicsEndpoint();
        if ($action==='chat-call') callEndpoint($target);
        if ($admin && $action==='manage-download-listing') prepareManagedDownload();
        if ($admin && $action==='approve-download') {
            require_once __DIR__.'/DownloadApprovals.php';
            DownloadApprovals::prepare($target);
        }
        // Migration controls its own transaction, including rollback of a preview.
        // The plain form follows the same background path when JavaScript is unavailable.
        if (in_array($action,['import-preview','import-apply'],true)) {
            ensure($admin,'Administrator access required.',403);
            ImportJobs::handle($action==='import-preview'?'import-job-preview':'import-job-apply');
            redirectTo('?p=imports');
        }
        // The provider request must never hold the forum write transaction.
        if (in_array($action,['commerce-portal','commerce-subscribe'],true)) billingLaunch($action,$target);
        if ($action==='commerce-paypal') hostedPaymentLink(PayPalCheckout::start($target,member()),
            PayPalCheckout::mode()==='sandbox'?'Continue to PayPal sandbox':'Continue to PayPal','?p=orders&id='.$target);
        if ($action==='commerce-capture') redirectTo(PayPalCheckout::capture($target,member()));
        if ($action==='test-email') redirectTo(testAdminEmail());
        if ($action==='editor-preview') editorPreview();
        if (str_starts_with($action,'two-step-') || in_array($action,['password','delete-reply','delete-topic'],true) ||
            ($action==='privacy-case' && ($_POST['decision']??'')==='release')) throttle('security:'.$me['id'],10,300);
        if (in_array($action,['create','reply','send','edit','submit-download','gallery-upload','identity-avatar','identity-signature'],true)) applyFloodRule('publish',(string)$me['id']);
        validatePostInput($action,$target);
        screenPost(in_array($action,['chat-send','chat-edit'],true)?'edit':$action);
        $inlineChoice=($_SERVER['HTTP_X_COMMUNITYEX_CHOICE']??'')==='1'
            && in_array($action,['like','follow','bookmark'],true);
        if ($inlineChoice) ensure(isset($_POST['set_to']),'Missing choice.');
        $dest=atomic(function() use ($action,$target,$inlineChoice){
            refreshViewer();
            member();
            postInterval($action,member());
            Assurance::gate($action,true);
            maintenanceGate($action,true);
            enforcePublishingLimits($action,$target);
            $actor=member();
            $next=change($action,$target);
            if (in_array($action,['create','reply','edit','move','hidden','moderate','delete-topic','delete-reply','trash-topic','recover-topic','approve-post','decline-post'],true))
                ForumCounts::invalidate();
            if (!in_array($action,['chat-read','chat-typing'],true)) Assurance::event($action,$actor,$target);
            return $inlineChoice?topicChoiceResult($action,$target,$actor):$next;
        });
        if ($inlineReply) {
            // Acknowledge only after the ordinary post transaction commits.
            // Pending replies have no public permalink or visible body yet.
            $response=['next'=>FriendlyUrls::location($dest)];
            if ($action==='reply' && !str_contains($dest,'#post-')) {
                $response['pending']=cxText('Your reply is awaiting administrator approval.');
                unset($_SESSION['notice']);
            }
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode($response,JSON_THROW_ON_ERROR|JSON_HEX_TAG);
            exit;
        }
        if ($inlineChoice) {
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: private, no-store');
            echo json_encode($dest,JSON_THROW_ON_ERROR|JSON_HEX_TAG);
            exit;
        }
        if ($action==='commerce-pay') StripeCheckout::launch($target,member());
        if (str_starts_with($action,'chat-') && ($_SERVER['HTTP_X_COMMUNITYEX_CHAT']??'')==='1') {
            header('Location: '.FriendlyUrls::location($dest),true,204);
            exit;
        }
        redirectTo($dest);
    }
    ensure(in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true),'Method not allowed.',405);
    if ($route==='crawlers' && array_key_exists('download',$_GET)) {
        require_once __DIR__.'/CrawlerPolicy.php';
        CrawlerPolicy::download();
    }
    if ($route==='general' && array_key_exists('routing',$_GET)) {
        // Keep downloads behind the same admin unlock and access gates as the form.
        require_once __DIR__.'/RoutingDownloads.php';
        RoutingDownloads::serve();
    }
    if (in_array($route,['chat','chat-admin','chat-poll','chat-audio'],true)) {
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        header('Referrer-Policy: no-referrer');
        // Render a themed login for bookmarked chat pages and expired sessions.
        // Polling, audio, administration and writes keep their original denials.
        if (!$me && $route==='chat' && in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true)) {
            $loginForm=true;
            $chatPrompt=true;
        }
        member();
        if ($_SERVER['REQUEST_METHOD']==='GET' && in_array($route,['chat','chat-poll'],true)) primeDisplaySettings();
        if ($route==='chat-audio') serveVoice($id);
        // Only a signed-in chat page can request the microphone. The browser
        // still asks the member for permission after an explicit action.
        if ($route==='chat' && (chatVoiceNotes() || chatCalls())) {
            header('Permissions-Policy: camera=(), microphone=(self), geolocation=()');
            forumBaseCsp('',true);
        }
        if ($route==='chat-poll') {
            chatPoll($id);
        }
    }
    if ($_SERVER['REQUEST_METHOD']==='GET' && $me && $me['seen']<time()-300) query('UPDATE users SET seen=? WHERE id=?',[time(),$me['id']]);
    if ($route==='sitemap') serveSeoSitemap();
    if ($route==='rss') serveSeoRss();
    if (in_array($route,['art','gallery-file','file','preview','theme-css','profile-cover','event-cover'],true)) header('X-Robots-Tag: noindex, nofollow');
    if ($route==='event-cover') serveEventCover($id);
    if ($route==='block-html') serveRawBlock($id);
    if ($route==='art') serveArt(param('slot'));
    if ($route==='theme-css') themeStylesheet($id);
    if ($route==='gallery-file') {
        // All request gates have run. Let the same browser fetch other
        // thumbnails while this request checks image visibility and reads data.
        session_write_close();
        serveGalleryFile($id,param('size','photo'));
    }
    if ($route==='preview') postImageOrPreview($id);
    if ($route==='profile-cover') serveProfileCover($id);
    if ($route==='signature-image') {
        privateSignatureImage($id,true);
        throw new Problem('File unavailable.',404);
    }
    if ($route==='file') download($id);
    if ($route==='downloads' && array_key_exists('external',$_GET)) ExternalPackages::redirect($id,param('external'));
    if ($route==='jump') redirectTo(postUrl($id));
    header('Content-Language: '.cxLocale());
    touchOnlineGuest();
    if ($_SERVER['REQUEST_METHOD']==='GET' && in_array($route,['home','board','topic','activity','members','member','downloads'],true))
        primeDisplaySettings();
    render($route,$id);
} catch (Throwable $e) {
    ob_clean();
    // SQLite may also report extended BUSY/LOCKED codes. Only a retryable
    // response is safe here because authorization may still be incomplete.
    if (!empty($sqlitePoll) && $e instanceof PDOException && in_array(((int)($e->errorInfo[1]??0)) & 255,[5,6],true)) {
        http_response_code(503);
        header('Retry-After: 2');
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['error'=>'Database busy. Retry the status check shortly.']);
        exit;
    }
    $status=$e instanceof Problem ? (int)$e->getCode() : 500;
    if ($status<400 || $status>599) $status=422;
    if ($status===500) error_log('CommunityEx: request failed in '.basename($e->getFile()).' at line '.$e->getLine());
    if (!$importPoll && isset($db) && $db instanceof PDO && $_SERVER['REQUEST_METHOD']==='POST') {
        $label=in_array($action??'',['login','second','register','activate','confirm','password','admin-unlock','admin-lock'],true)?$action:'write';
        try {Assurance::event($label,(int)($me['id']??0),0,$status>=500?'error':'denied');}
        catch (Throwable) {error_log('CommunityEx: unable to seal request outcome.');}
    }
    if (Assurance::restricted() && isset($action) && $status>=500) sessionFor(null);
    http_response_code($status);
    header('X-Robots-Tag: noindex, nofollow');
    $msg=$e instanceof Problem ? $e->getMessage() : 'Something went wrong. Please try again.';
    if ($inlineReply || $importPoll || uploadResponse($action??'') || str_starts_with($action??'','import-job-') || str_starts_with($action??'','import-upload-') || in_array($action??'',['attachment-chunk','attachment-cancel'],true)) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['error'=>mb_substr($msg,0,200)],JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    if (!empty($loginForm) && $e instanceof Problem && in_array($status,[403,422,429],true)) {
        $level=ob_get_level();
        try {
            // Keep the original failure status, audit event and Retry-After.
            // Both a failed login and a sign-in prompt need the login widget policy.
            $loginError=$msg;
            $route='login';
            forumBaseCsp(challengeCsp($route));
            header('Content-Language: '.cxLocale());
            render($route,0);
            $renderedLogin=true;
        } catch (Throwable) {
            while (ob_get_level()>$level) ob_end_clean();
            ob_clean();
            forumBaseCsp();
        }
    }
    if (empty($renderedLogin)) {
        // Reuse the selected palette without rendering navigation or retrying a failed database.
        $layout='classic';
        $night='';
        $palette='';
        if ($status<500 && isset($db) && $db instanceof PDO) {
            try {
                $theme=currentTheme();
                if (($theme['values']['layout']??'')==='midnight') {
                    $layout='midnight';
                    if (!artUrl('banner',$theme)) $night=' data-night';
                }
                if ($theme['palette']) $palette='<link rel="stylesheet" href="?p=theme-css&amp;id='.(int)$theme['id'].'&amp;v='.(int)$theme['revision'].'">';
            } catch (Throwable) {
                // A missing or unavailable theme must not hide the original error.
            }
        }
        echo '<!doctype html><html lang="'.cxLocale().'" data-layout="'.$layout.'" data-theme="'.($layout==='midnight'?'dark':'light').'"'.$night.'><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.$status.' · CommunityEx</title><link rel="stylesheet" href="theme.css?v=27">'.$palette.'</head><body><main class="wrap narrow request-error"><section class="card pad"><strong class="muted">'.$status.'</strong><h1>'.cxHtml($msg).'</h1><div class="row"><a class="btn primary" href="./">'.cxHtml('Back to forums').'</a>';
        if (empty($me)) echo '<a href="?p=login">'.cxHtml('Sign in').'</a>';
        echo '</div></section></main></body></html>';
    }
}
echo forumContentPolicy(FriendlyUrls::html(composerAssets(ob_get_clean())));
