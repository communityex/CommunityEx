<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// The confirmation path rotates the PHP session. Give it a clean output
// buffer and an isolated environment, just as RegistrationTests does.
function signupPoliciesTests(string $dir): void {
    global $checks;
    $child=proc_open([PHP_BINARY,'-d','error_reporting=-1',__FILE__,$dir],[1=>['pipe','w'],2=>['redirect',1]],$pipes,
        __DIR__,null,['bypass_shell'=>true]);
    $output=stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($child)===0 && preg_match('/^PASS (\d+) signup policy checks\.$/D',trim($output),$m)===1,
        'Signup policy tests failed. Run php SignupPoliciesTests.php for diagnostics.');
    $checks+=(int)$m[1];
    echo "Signup policies, consent and delayed activations passed.\n";
}

function signupPolicyField(string $html,string $field,string $pattern): string {
    $match='~<input\b(?=[^>]*\bname="'.preg_quote($field,'~').'")(?=[^>]*\bvalue="('.$pattern.')")~i';
    check(preg_match($match,$html,$parts)===1,'expected form field '.$field);
    return $parts[1];
}

function signupPolicyAudit(string $email): array {
    return rows("SELECT a.event FROM audit a JOIN users u ON u.id=a.actor WHERE u.email=? AND a.event LIKE '%Signup policies%'",[$email]);
}

function signupPolicyHttp(string $base,#[SensitiveParameter] string $password): void {
    $owner=new TestClient($base,false);
    $direct=new TestClient($base,false);
    $review=new TestClient($base,false);
    $defaults=new TestClient($base,false);
    $form=$defaults->request('?p=register');
    check(str_contains($form,'Privacy notice at collection') && !str_contains($form,'name="accept_privacy"')
        && !str_contains($form,'name="accept_terms"'),'default notice and optional registration');
    $defaults->action('register',['name'=>'Legacy client','email'=>'legacy@example.test','password'=>$password]);
    check(value("SELECT 1 FROM users WHERE email='legacy@example.test'") && !signupPolicyAudit('legacy@example.test'),
        'older forms without a stamp can register under the defaults without a consent event');

    $data=['policy_revision'=>'0','privacy_display'=>'expanded','terms_display'=>'collapsed',
        'privacy_required'=>'1','terms_required'=>'1','privacy_intro'=>'Operator <em>introduction</em>',
        'terms_body'=>'Community <b>rules</b> & responsibilities'];
    $defaults->request('?p=settings');
    $defaults->action('privacy-signup',$data,403);
    $owner->request('?p=login');
    $owner->action('login',['email'=>'owner@example.test','password'=>$password]);
    $owner->request('?p=admin');
    $owner->action('privacy-signup',$data,403);
    $owner->unlockAdmin($password);
    $panel=$owner->request('?p=guard');
    check(str_contains($panel,'value="privacy-signup"') && signupPolicyField($panel,'policy_revision','[0-9]+')==='0',
        'only unlocked administrators can edit signup policies');
    foreach ([['privacy_display'=>'hidden'],['terms_display'=>'hidden'],['terms_display'=>'other'],['terms_required'=>'yes'],
        ['privacy_display'=>'other'],['terms_body'=>' '],['terms_body'=>str_repeat('a',30001)],['privacy_intro'=>str_repeat('a',2001)]] as $bad)
        $owner->action('privacy-signup',$bad+$data,422);
    check(signupPolicyField($owner->request('?p=guard'),'policy_revision','[0-9]+')==='0','failed saves preserve revision');
    $owner->action('privacy-signup',$data);
    $owner->action('privacy-signup',$data,409);
    $panel=$owner->request('?p=guard');
    check(signupPolicyField($panel,'policy_revision','[0-9]+')==='1' && !str_contains($panel,$data['terms_body']),
        'admin editor escapes custom text and guards against stale edits');

    $form=$direct->request('?p=register');
    $stamp=signupPolicyField($form,'policy_stamp','[a-f0-9]{64}');
    check(str_contains($form,'<details open><summary>Privacy notice at collection') &&
        str_contains($form,'<details><summary>Terms of use'),'expanded and collapsed notices are independent');
    foreach (['accept_privacy','accept_terms'] as $key) {
        check(signupPolicyField($form,$key,'1')==='1','required checkbox '.$key);
        check(!preg_match('~<input\b(?=[^>]*name="'.$key.'")[^>]*\bchecked\b~i',$form),'checkbox starts unchecked');
    }
    $terms='Community &lt;b&gt;rules&lt;/b&gt; &amp; responsibilities';
    check(str_contains($form,'Operator &lt;em&gt;introduction&lt;/em&gt;') && str_contains($form,$terms)
        && !str_contains($form,$data['privacy_intro']) && !str_contains($form,$data['terms_body']),'signup text rendered safely');
    $privacy=$direct->request('?p=privacy');
    check(str_contains($privacy,'id="terms"') && str_contains($privacy,$terms)
        && !str_contains($privacy,$data['terms_body']),'guest can read escaped terms at the public anchor');

    $details=['name'=>'Direct reader','email'=>'direct@example.test','password'=>$password];
    $agree=['accept_privacy'=>'1','accept_terms'=>'1'];
    $direct->action('register',['policy_stamp'=>$stamp,'accept_privacy'=>'1']+$details,422);
    $notice=['revision'=>'0','controller'=>'Example operator','contact'=>'privacy@example.test',
        'categories'=>'Registration records','purposes'=>'Discussion','retention'=>'Archive schedule',
        'recipients'=>'Service staff','disclosures'=>'No new disclosures'];
    $owner->action('privacy-notice',$notice);
    $direct->action('register',['policy_stamp'=>$stamp]+$agree+$details,409);
    check(!value("SELECT 1 FROM users WHERE email='direct@example.test'") && !value('SELECT 1 FROM registration_requests'),
        'stale notice or missing agreement creates no account or application');
    $fresh=signupPolicyField($direct->request('?p=register'),'policy_stamp','[a-f0-9]{64}');
    check($fresh!==$stamp,'privacy notice revision changes the registration stamp');
    $direct->action('register',['policy_stamp'=>$fresh]+$agree+$details);
    $direct->request('?p=settings');
    $events=signupPolicyAudit('direct@example.test');
    check(count($events)===1 && str_contains($events[0]['event'],$fresh) && str_contains($events[0]['event'],'privacy and terms'),
        'direct activation records both agreements for the new member');

    // The application waits for an administrator. A later edit must neither
    // change what the applicant agreed to nor require retroactive acceptance.
    $termsOnly=['policy_revision'=>'1','privacy_display'=>'hidden','terms_display'=>'link',
        'terms_required'=>'1','terms_body'=>'Terms for review'];
    $owner->action('privacy-signup',$termsOnly);
    $owner->action('guard',['activation'=>'review','first_links'=>2,'spam'=>'on']);
    $form=$review->request('?p=register');
    $reviewStamp=signupPolicyField($form,'policy_stamp','[a-f0-9]{64}');
    check($reviewStamp!==$fresh && !str_contains($form,'name="accept_privacy"') && str_contains($form,'name="accept_terms"')
        && str_contains($form,'?p=privacy#terms') && !str_contains($form,'Terms for review'),'link-only terms and hidden privacy panel');
    $application=['name'=>'Review reader','email'=>'review@example.test','password'=>$password,'policy_stamp'=>$reviewStamp];
    $review->action('register',['accept_terms'=>'0']+$application,422);
    check(!value('SELECT 1 FROM registration_requests'),'wrong agreement never enters manual review');
    $review->action('register',['accept_terms'=>'1']+$application);
    $id=value("SELECT id FROM registration_requests WHERE method='review'");
    check($id && !value("SELECT 1 FROM users WHERE email='review@example.test'"),'valid applicant waits for approval');
    $owner->action('privacy-signup',['policy_revision'=>'2','privacy_display'=>'link','terms_display'=>'hidden',
        'privacy_required'=>'1','privacy_intro'=>'Read the privacy notice','terms_body'=>'Private draft text']);
    $public=$review->request('?p=privacy');
    check(!str_contains($public,'Private draft text') && !str_contains($public,'id="terms"'),'unpublished draft is private');
    $decision=['id'=>$id,'review_key'=>signupPolicyField($owner->request('?p=guard'),'review_key','[a-f0-9]{64}')];
    $owner->action('approve-signup',$decision);
    $owner->action('approve-signup',$decision,404);
    $events=signupPolicyAudit('review@example.test');
    check(count($events)===1 && str_contains($events[0]['event'],$reviewStamp) && str_contains($events[0]['event'],'revision 2')
        && !value('SELECT 1 FROM registration_requests'),
        'approval honors the submitted policy and records acceptance once');
    $old=add('registration_requests',['name'=>'Earlier applicant','email'=>'before-policy@example.test',
        'password'=>passwordFor($password),'method'=>'review','created'=>time()-300,'expires'=>time()+1000]);
    $owner->action('approve-signup',['id'=>$old,'review_key'=>signupPolicyField($owner->request('?p=guard'),'review_key','[a-f0-9]{64}')]);
    check(value("SELECT 1 FROM users WHERE email='before-policy@example.test'") && !signupPolicyAudit('before-policy@example.test'),
        'approval never invents a consent receipt for a legacy application');
    $review->request('?p=login');
    $review->action('login',['email'=>$application['email'],'password'=>$password]);
    $review->request('?p=settings');
}

function signupPolicyEmail(#[SensitiveParameter] string $password): void {
    global $loopback;
    $loopback=false;
    configure('activation','email');
    $form=SignupPolicies::form();
    $stamp=signupPolicyField($form,'policy_stamp','[a-f0-9]{64}');
    check(str_contains($form,'name="accept_privacy"') && !str_contains($form,'name="accept_terms"')
        && !str_contains($form,'Private draft text'),'privacy-only policy for email confirmation');
    $email='pending@example.test';
    $accepted=['name'=>'Mail reader','policy_stamp'=>$stamp,'accept_privacy'=>'1'];
    $mailbox=[];
    $deliver=static function(string $to,string $code) use(&$mailbox): bool {
        $mailbox[$to]=$code;
        return true;
    };
    foreach ([
        [422,['policy_stamp'=>$stamp]],
        [422,['accept_privacy'=>'on','policy_stamp'=>$stamp]],
        [422,['accept_privacy'=>['1'],'policy_stamp'=>$stamp]],
        [409,['accept_privacy'=>'1']],
        [409,['accept_privacy'=>'1','policy_stamp'=>str_repeat('0',64)]]
    ] as $i=>[$status,$fields]) {
        $_POST=$fields+['name'=>'Pending reader'];
        try {
            registerMember("rejected$i@example.test",$password,$deliver);
            throw new RuntimeException('Invalid policy acceptance was accepted.');
        } catch (Problem $e) {
            check($e->getCode()===$status,'email application rejected before queueing or delivery');
        }
    }
    check(!$mailbox && !value('SELECT 1 FROM registration_requests')
        && !value("SELECT 1 FROM users WHERE name='Pending reader'"),'invalid acceptance leaves no message, request or account');
    $_POST=$accepted;
    check(registerMember($email,$password,$deliver)==='?p=confirm' && isset($mailbox[$email]),'valid email signup enters confirmation');
    check(!value('SELECT 1 FROM users WHERE email=?',[$email]) && empty($_SESSION['uid']),'unconfirmed user cannot sign in');
    $code=$mailbox[$email];
    [$digest,$receipt]=SignupPolicies::unwrap(value('SELECT digest FROM registration_requests WHERE email=?',[$email]));
    check(password_verify($code,$digest) && str_contains($receipt,$stamp),'pending confirmation keeps the hashed code and correct notice receipt');
    check(SignupPolicies::unwrap($digest)===[$digest,''],'legacy confirmation hashes remain recognizable');
    rejects(fn()=>SignupPolicies::unwrap('policy1|bad|'.$digest),'Invalid application');
    $_POST=['code'=>'wrong'];
    rejects(fn()=>confirmSignup(),'Code not accepted');
    check(!value('SELECT 1 FROM users WHERE email=?',[$email]),'incorrect code creates no account');
    configure('privacy_revision',(string)((int)setting('privacy_revision')+1));
    $_POST=['code'=>$code];
    confirmSignup();
    $events=signupPolicyAudit($email);
    check(!empty($_SESSION['uid']) && count($events)===1 && str_contains($events[0]['event'],$stamp)
        && str_contains($events[0]['event'],'privacy 1') && !value('SELECT 1 FROM registration_requests'),
        'email confirmation after a notice revision records the original acceptance once');
    check(!str_contains($events[0]['event'],$email) && !str_contains($events[0]['event'],$code)
        && !str_contains($events[0]['event'],$password),'audit omits addresses, passwords and verification codes');
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    require_once __DIR__.'/Actions.php';
    require_once __DIR__.'/Accounts.php';
    require_once __DIR__.'/Views.php';
    require_once __DIR__.'/Privacy.php';
    require_once __DIR__.'/SignupPolicies.php';
    $site=($argv[1]??sys_get_temp_dir()).'/cx-policy-'.bin2hex(random_bytes(12));
    ensure(mkdir($site,0700),'Cannot prepare policy test directory.');
    try {
        foreach (getenv() as $key=>$value) if (str_starts_with($key,'CX_')) putenv($key);
        putenv('CX_DATA='.$site);
        putenv('CX_DB_DRIVER=sqlite');
        putenv('CX_CAPTCHA_MODE=off');
        putenv('CX_LOCAL_ONLY=1');
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        add('users',['name'=>'Owner','role'=>'admin','email'=>'owner@example.test','password'=>passwordFor($password),'joined'=>1]);
        configure('registration','open');
        configure('activation','direct');
        withServer($site,static fn(string $base)=>signupPolicyHttp($base,$password));
        session_save_path($site);
        ensure(session_start(),'Cannot create policy test session.');
        signupPolicyEmail($password);
        echo "PASS $checks signup policy checks.\n";
    } finally {
        if (session_status()===PHP_SESSION_ACTIVE) session_destroy();
        $db=null;
        clearTestDir($site);
    }
}
