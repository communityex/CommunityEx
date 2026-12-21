<?php
declare(strict_types=1);
require_once __DIR__.'/PublishingLimits.php';
require_once __DIR__.'/SignupGuard.php';
require_once __DIR__.'/SocialLogin.php';
require_once __DIR__.'/SignupNetworks.php';
require_once __DIR__.'/SignupPolicies.php';
require_once __DIR__.'/TwoStep.php';
require_once __DIR__.'/AccountActivation.php';

const ACTIVATION=['email'=>'Confirm email with a code','review'=>'Administrator approval','direct'=>'Immediate access'];
const DEFAULT_BLOCKS="mailinator.com\nyopmail.com\nguerillamail.com\nguerrillamail.com\n10minutemail.com\ntempmail.com";
function activationMode(): string {
    global $loopback;
    return setting('activation',$loopback?'direct':'review');
}
function blockedDomain(string $host,string $list): bool {
    $name=strtolower(trim($host,'.'));
    foreach (explode("\n",strtolower($list)) as $rule) {
        $rule=trim($rule," \r\t.");
        if ($rule!=='' && ($name===$rule || str_ends_with($name,'.'.$rule))) return true;
    }
    return false;
}
function spamRefusal(string $area,string $why): never {
    // Store the rule and time, not rejected text, email addresses or message contents.
    add('guard_events',['created'=>time(),'area'=>$area,'reason'=>$why]);
    // Read the cutoff separately because MySQL cannot select from the DELETE target.
    $cutoff=(int)value('SELECT MAX(id) FROM guard_events')-2000;
    query('DELETE FROM guard_events WHERE created<? OR id<=?',[time()-2592000,$cutoff]);
    throw new Problem($area==='Registration'?cxText('Registration declined by the site’s sign-up rules.'):cxText('This submission was declined. Check for repeated text or too many links.'),422);
}
function screenSignup(string $email,string $name): void {
    $refusal=SignupNetworks::reason($_SERVER['REMOTE_ADDR']??'');
    if ($refusal!==null) spamRefusal('Registration',$refusal);
    if (setting('spam','on')!=='on') return;
    if (!empty($_POST['contact_site'])) spamRefusal('Registration','Automated form submission');
    $domain=substr($email,strrpos($email,'@')+1);
    if (blockedDomain($domain,setting('blocked_domains',DEFAULT_BLOCKS))) spamRefusal('Registration','Blocked email domain');
    if (preg_match('/(?:^|\s)(?:www\.|[a-z0-9-]+\.(?:com|net|org|xyz|click|shop|top|info)\b)/i',$name)) spamRefusal('Registration','Promotional display name');
}
function screenPost(string $action): void {
    global $me,$staff;
    if ($staff || setting('spam','on')!=='on' || !in_array($action,['create','reply','send','edit','profile','gallery-upload','gallery-caption','submit-download'],true)) return;
    $uid=member();
    $area=$action==='send'?'Messaging':($action==='profile'?'Profile':'Posts');
    $gallery=str_starts_with($action,'gallery-');
    $body=$gallery?field('caption',1000,false):($action==='profile'?field('bio',1000,false):field('body',$action==='send'?30000:50000));
    $text=field('title',180,false).' '.field('tags',150,false).' '.$body;
    if ($action==='submit-download') $text.=' '.field('version',100,false).' '.(is_string($_FILES['package']['name']??null)?$_FILES['package']['name']:'');
    if ($action==='create') $text.=' '.field('poll_question',180,false).' '.field('poll_choices',2500,false);
    $text=preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u','',$text);
    preg_match_all('~\b(?:https?://|www\.)([a-z0-9.-]+)~i',$text,$links);
    if ($links[0]) {
        $deny=setting('blocked_links');
        foreach ($links[1] as $host) if (blockedDomain($host,$deny)) spamRefusal($area,'Blocked destination');
        if ($me['joined']>time()-604800 && !value('SELECT 1 FROM posts WHERE author=? AND hidden=0 LIMIT 1 OFFSET 4',[$uid])) {
            if (count($links[0])>(int)setting('first_links','2')) spamRefusal($area,'New account link limit');
            if (preg_match('/(.)\1{39,}/u',$text)) spamRefusal($area,'Repeated characters with links');
        }
    }
    if (!$gallery && $action!=='edit' && $action!=='profile') screenRecentContent($action,$uid,$area,$body);
}
function screenRecentContent(string $action,int $uid,string $area,string $body): void {
    if (mb_strlen($body)<24) return;
    $table=match ($action) {'send'=>'messages','submit-download'=>'downloads',default=>'posts'};
    $column=$action==='submit-download'?'description':'body';
    $recent=rows("SELECT $column AS body FROM $table WHERE author=? AND created>? ORDER BY created DESC,id DESC LIMIT 15",[$uid,time()-300]);
    $normalize=static fn(string $v)=>mb_strtolower(preg_replace('/\s+/u',' ',trim($v)));
    $key=$normalize($body);
    foreach ($recent as $row) if ($normalize($row['body'])===$key) spamRefusal($area,'Duplicate within five minutes');
}
function sendSignupCode(string $email,#[SensitiveParameter] string $code): bool {
    return deliverCommunityEmail($email,'Confirm your community registration',"Your registration code is $code. It expires in 15 minutes.\r\nIf you did not request this, ignore this email.");
}
function makeMember(array $row): int {
    ensure(activationMailbox($row['email']),cxText('Enter one valid email address.'));
    ensure(!value('SELECT 1 FROM users WHERE name=? OR email=?',[$row['name'],$row['email']]),cxText('Name or email unavailable.'));
    return add('users',['name'=>$row['name'],'email'=>$row['email'],'password'=>$row['password'],'joined'=>time()]);
}
function registerMember(string $email,#[SensitiveParameter] string $password,?callable $deliver=null): string {
    ensure(setting('registration')==='open',cxText('Registration is closed.'),403);
    ensure(activationMailbox($email),cxText('Enter one valid email address.'));
    $email=strtolower($email);
    $name=field('name',40);
    ensure(validName($name),cxText('Use 2–40 letters, numbers, spaces, periods, underscores or hyphens.'));
    screenSignup($email,$name);
    throttle('register-email:'.$email,3,3600);
    $method=activationMode();
    ensure(isset(ACTIVATION[$method]),cxText('Registration is unavailable.'),503);
    $details=['email'=>$email,'name'=>$name,'password'=>passwordFor($password)];
    $code=$method==='email'?(string)random_int(10000000,99999999):null;
    // SQLite may reuse a deleted integer ID. Bind each manual decision to this application.
    $digest=$code?password_hash($code,PASSWORD_ARGON2ID):($method==='review'?bin2hex(random_bytes(32)):null);
    $identity=SocialLogin::signupProof();
    $id=atomic(function() use($method,$details,&$digest,$identity) {
        ensure(setting('registration')==='open' && activationMode()===$method,cxText('Registration settings changed. Try again.'),403);
        query('DELETE FROM registration_requests WHERE expires<=?',[time()]);
        $receipt=SignupPolicies::validate();
        if ($method==='direct') {
            $uid=makeMember($details);
            SignupPolicies::record($uid,$receipt);
            if ($identity) SocialLogin::save($identity,$uid,null);
            return $uid;
        }
        $digest=SignupPolicies::wrap($digest,$receipt);
        ensure(!value('SELECT 1 FROM users WHERE name=? OR email=?',[$details['name'],$details['email']]),cxText('Name or email unavailable.'));
        if ($method==='review') ensure(!value("SELECT 1 FROM registration_requests WHERE method='review' AND (name=? COLLATE NOCASE OR email=? COLLATE NOCASE)",[$details['name'],$details['email']]),cxText('An application is already pending.'));
        $request=add('registration_requests',$details+['method'=>$method,'digest'=>$digest,'created'=>time(),'expires'=>time()+($method==='email'?900:604800)]);
        if ($identity) SocialLogin::save($identity,null,$request);
        return $request;
    });
    unset($_SESSION['social_signup']);
    $download=returnDownloadId($_POST['return_download']??null);
    if ($method==='direct') {
        sessionFor(one('SELECT * FROM users WHERE id=?',[$id]),true);
        return $download?'?p=downloads&id='.$download:'';
    }
    if ($code) {
        try {
            ensure(($deliver??sendSignupCode(...))($email,$code),cxText('Could not send confirmation. Try later.'),503);
        } catch (Throwable $e) {
            query('DELETE FROM registration_requests WHERE id=? AND digest=?',[$id,$digest]);
            throw $e;
        }
        $_SESSION['activation']=['id'=>$id,'binding'=>hash('sha256',$digest),'download'=>$download];
        return '?p=confirm';
    }
    $_SESSION['notice']=cxText('Your application is pending administrator approval. You can sign in after approval.');
    return '?p=login';
}
function confirmSignup(): string {
    $pending=$_SESSION['activation']??[];
    $code=field('code',12);
    $id=atomic(function() use($pending,$code){
        $row=one("SELECT * FROM registration_requests WHERE id=? AND method='email' AND expires>? AND attempts<5",[$pending['id']??0,time()]);
        ensure($row && setting('registration')==='open' && activationMode()==='email' && hash_equals(hash('sha256',$row['digest']),$pending['binding']??''),cxText('Confirmation expired. Register again.'),403);
        [$original,$receipt]=SignupPolicies::unwrap($row['digest']);
        if (!password_verify($code,$original)) {
            query('UPDATE registration_requests SET attempts=attempts+1 WHERE id=?',[$row['id']]);
            return 0;
        }
        $id=makeMember($row);
        SignupPolicies::record($id,$receipt);
        SocialLogin::activate((int)$row['id'],$id);
        query('DELETE FROM registration_requests WHERE email=?',[$row['email']]);
        return $id;
    });
    ensure($id,cxText('Code not accepted. Go back to try again.'),403);
    sessionFor(one('SELECT * FROM users WHERE id=?',[$id]),true);
    $download=(int)($pending['download']??0);
    return $download?'?p=downloads&id='.$download:'';
}
function secondLogin(): string {
    $task=$_SESSION['second']??[];
    ensure(!empty($task['uid']) && $task['expires']>time(),cxText('Sign in again.'),403);
    throttle('second:'.$task['uid'],6,300);
    $code=field('code',80);
    $user=atomic(function()use($task,$code){
        $row=one('SELECT * FROM users WHERE id=? AND version=? AND blocked=0',[$task['uid'],$task['version']]);
        ensure($row && verifySecondFactor((int)$row['id'],$code),cxText('Code not accepted. Go back to try again.'),403);
        return $row;
    });
    sessionFor($user,true);
    $_SESSION['verified_mfa']=$user['id'];
    return $task['next'];
}
function verificationPage(string $route): void {
    $email=$route==='confirm';
    ensure(isset($_SESSION[$email?'activation':'second']),cxText('Start again from sign-in or registration.'),403);
    echo '<section class="card pad auth"><h1>'.($email?cxHtml('Confirm your email'):cxHtml('Two-step sign-in')).'</h1>';
    echo '<p>'.($email?cxHtml('Enter the code from your email in this browser within 15 minutes.'):cxHtml('Enter the code from your authenticator app or use one recovery code.')).'</p>';
    echo form($route).'<label>'.cxHtml('Verification code').'<input name="code" maxlength="80" autocomplete="one-time-code" required></label><button class="primary">'.cxHtml('Continue').'</button></form></section>';
}
function signupDecisionKey(array $row): string {
    // Older pending requests have a NULL digest. They remain reviewable in this session.
    $application=[$row['id'],$row['digest'],$row['name'],$row['email'],$row['created']];
    return hash_hmac('sha256',json_encode($application,JSON_THROW_ON_ERROR),$_SESSION['csrf']);
}
function registrationAdmin(string $action,int $id): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    if ($action==='guard') {
        savePublishingLimits();
        SignupGuard::adminSave();
        SignupNetworks::save();
        $method=field('activation');
        ensure(isset(ACTIVATION[$method]),'Choose an activation method.');
        if ($method==='email') siteSender();
        $limit=filter_var(field('first_links',2),FILTER_VALIDATE_INT);
        ensure($limit!==false && $limit>=0 && $limit<=30,'Choose a link limit between 0 and 30.');
        foreach (['blocked_domains','blocked_links'] as $key) {
            $domains=[];
            foreach (preg_split('/[\s,]+/',strtolower(field($key,20000,false)),-1,PREG_SPLIT_NO_EMPTY) as $domain) {
                ensure(str_contains($domain,'.') && filter_var($domain,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME),'Enter domain names without paths.');
                $domains[]=$domain;
            }
            configure($key,implode("\n",array_unique($domains)));
        }
        configure('first_links',(string)$limit);
        configure('activation',$method);
        configure('spam',isset($_POST['spam'])?'on':'off');
        audit(member(),'Updated registration and anti-spam settings');
        $_SESSION['notice']='Registration safeguards saved.';
    } else {
        $row=one("SELECT * FROM registration_requests WHERE id=? AND method='review' AND expires>?",[$id,time()]);
        ensure($row,'Application unavailable.',404);
        ensure(hash_equals(signupDecisionKey($row),field('review_key',64,false)),'Application changed. Reload before deciding.',409);
        if ($action==='approve-signup') {
            ensure(setting('registration')==='open' && activationMode()==='review','Manual registration is closed.',403);
            [, $receipt]=SignupPolicies::unwrap($row['digest']);
            $uid=makeMember($row);
            SignupPolicies::record($uid,$receipt);
            SocialLogin::activate($id,$uid);
        }
        query('DELETE FROM registration_requests WHERE id=?',[$id]);
        audit(member(),"$action #$id");
    }
    return '?p=guard';
}
function guardPage(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    titleBar('Registration & spam','<a class="btn soft" href="?p=admin">Administration</a>');
    echo '<div class="columns admin"><section class="card pad"><div class="tools"><h2>New accounts</h2>'.SignupPolicies::adminLink().'</div>';
    echo '<p>Registration is '.esc(setting('registration')).'. '.esc(challengeStatus()).'</p>';
    echo form('guard').'<label>Activation<select name="activation">'.options(ACTIVATION,activationMode()).'</select></label>';
    echo '<small>Check <a href="?p=email">email settings</a> before enabling confirmation. For manual approval verify each applicant’s identity separately.</small>';
    echo box('spam','Filter automated sign-ups and spam submissions',setting('spam','on')==='on');
    echo input('first_links','Maximum links per submission for new members',setting('first_links','2'),'number',2);
    echo '<small>Applies during the first week until a member has five visible posts. Duplicate submissions are refused for five minutes.</small>';
    foreach (['blocked_domains'=>'Refuse these email domains','blocked_links'=>'Refuse links to these domains'] as $key=>$label)
        echo '<label>'.$label.'<textarea name="'.$key.'" rows="5" maxlength="20000">'.esc(setting($key,$key==='blocked_domains'?DEFAULT_BLOCKS:'')).'</textarea></label>';
    SignupGuard::adminFields();
    SignupNetworks::fields();
    publishingLimitFields();
    echo '<small>One domain per line, including its subdomains. Review these lists for your community.</small><button class="primary">Save safeguards</button></form></section>';
    echo '<aside class="stack">'.SignupPolicies::admin().'<section class="card pad"><h2>Applications</h2>';
    $list=rows("SELECT id,name,email,created,digest FROM registration_requests WHERE method='review' AND expires>? ORDER BY created LIMIT 30",[time()]);
    if (!$list) echo '<p class="muted">No sign-ups awaiting approval.</p>';
    foreach ($list as $r) {
        echo '<div class="review"><b>'.esc($r['name']).'</b><p>'.esc($r['email']).' · '.ago($r['created']).'</p><div class="tools">';
        $key='<input type="hidden" name="review_key" value="'.esc(signupDecisionKey($r)).'">';
        foreach (['approve-signup'=>'Approve','reject-signup'=>'Decline'] as $action=>$label)
            echo form($action,$r['id'],'inline').$key.'<button class="soft">'.$label.'</button></form>';
        echo '</div></div>';
    }
    echo '</section><section class="card pad"><h2>Refusals in the last 30 days</h2>';
    $stats=rows('SELECT reason,area,COUNT(*) n FROM guard_events WHERE created>? GROUP BY reason,area ORDER BY n DESC',[time()-2592000]);
    if (!$stats) echo '<p class="muted">No recent refusals.</p>';
    foreach ($stats as $r) echo '<div class="row stat"><span>'.esc($r['area'].' · '.$r['reason']).'</span><b>'.$r['n'].'</b></div>';
    echo '</section></aside></div>';
}
