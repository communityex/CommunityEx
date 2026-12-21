<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

// Keep both transports offline. The CLI fixture disables PHP mail and cURL
// execution before loading the application. HTTP tests use a disabled transport.
function emailSettingsTests(string $dir): void {
    global $checks,$db;
    $site=$dir.'/email-checks';
    ensure(mkdir($site.'/private',0700,true),'Cannot create isolated mail site.');
    $saved=$db??null;
    $env=[];
    foreach (['CX_DATA','CX_HTTPS','CX_LOCAL_ONLY','CX_MAIL_FROM','CX_MAIL_TRANSPORT','CX_SMTP_HOST','CX_SMTP_PORT',
        'CX_SMTP_USERNAME','CX_SMTP_PASSWORD','CX_IMPORT_ACTIVATION','CX_ACTIVATION_REVIEW_GROUPS','CX_CAPTCHA_MODE','CX_CHALLENGE_LOGIN',
        'CX_NOTIFICATION_MAIL','CX_SECURITY_PROFILE'] as $key) {
        $env[$key]=getenv($key);
        putenv($key);
    }
    try {
        putenv('CX_LOCAL_ONLY=1');
        putenv('CX_CAPTCHA_MODE=off');
        putenv('CX_DATA='.$site.'/private');
        putenv('CX_MAIL_TRANSPORT=disabled-test');
        $db=connect(true);
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['admin','member','moderator'] as $role)
            add('users',['name'=>$role,'role'=>$role,'email'=>$role.'@example.test','joined'=>1,'password'=>$hash]);
        withServer($site,static function(string $base) use($password) {
            $login=static function(string $role) use($base,$password): TestClient {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>$role.'@example.test','password'=>$password]);
                $client->request('?p=settings');
                return $client;
            };
            $admin=$login('admin');
            $fields=['mail_from'=>'owner@example.test','mail_name'=>'Workshop & Notes'];
            $guest=new TestClient($base);
            $guest->request('?p=login');
            foreach ([$guest,$login('member'),$login('moderator')] as $actor) {
                $actor->request('?p=email',null,403);
                $actor->action('email-settings',$fields,403);
                $actor->action('email-settings',['mail_design'=>'branded','mail_accent'=>'#012345'],403);
                $actor->action('test-email',[],403);
            }
            check(str_contains($admin->request('?p=admin'),'?p=email'),'administration links to email settings');
            $initial=$admin->request('?p=email');
            check(str_contains($initial,'Sender missing') && !str_contains($initial,'value="test-email"'),'mail unavailable until configured');
            check(str_contains($initial,'id="mail-design"') && str_contains($initial,'name="mail_accent"') &&
                str_contains($initial,'Branded example with saved settings'),'design control and offline preview');
            check(str_contains($initial,'id="mail-transport"') && str_contains($initial,'CX_SMTP_HOST') &&
                str_contains($initial,'CX_SMTP_PORT') && !str_contains($initial,'name="mail_transport"'),'locked relay with setup guidance');
            check(str_contains($initial,'id="mail-updates"') && str_contains($initial,'CX_NOTIFICATION_MAIL=1') &&
                str_contains($initial,'php console.php notification-mail') && !str_contains($initial,'name="mail_updates"'),'notification opt-in instructions');
            check(str_contains($initial,'id="mail-activation"') && str_contains($initial,'php console.php activation-mail') &&
                str_contains($initial,'?p=general') && str_contains($initial,'?p=guard'),'account setup routes');
            $admin->request('',['csrf'=>$guest->csrf,'action'=>'email-settings']+$fields,403);
            $admin->action('email-settings',$fields+['mail_transport'=>'php'],409);
            $admin->action('email-settings',['mail_updates'=>'resume'],409);
            check(setting('mail_transport')==='' && setting('notification_mail_paused')==='','no operator override via form');
            foreach (['two@example.test,other@example.test',"invalid\r\nx",'not-an-address'] as $bad)
                $admin->action('email-settings',['mail_from'=>$bad]+$fields,422);
            $admin->action('email-settings',['mail_name'=>"Team\nList"]+$fields,422);
            check(setting('mail_from')==='' && !value('SELECT count(*) FROM audit'),'invalid settings have no effect');
            $admin->action('email-settings',$fields);
            check($admin->location==='?p=email','save returns to email settings');
            check(setting('mail_from')===$fields['mail_from'] && setting('mail_name')===$fields['mail_name'],'sender saved');
            $saved=$admin->request('?p=email');
            check(str_contains($saved,'Workshop &amp; Notes') && str_contains($saved,'CX_MAIL_TRANSPORT'),'escaped identity and useful diagnostics');
            check(!str_contains($guest->request(),'owner@example.test'),'sender absent from guest view');
            $design=['mail_design'=>'branded','mail_accent'=>'#167F69','mail_footer'=>'Studio & Co.'];
            foreach ([['mail_design'=>'other'],['mail_accent'=>'red'],['mail_accent'=>'#01020Z'],['mail_footer'=>'<a>'],
                ['mail_footer'=>"line\nbreak"],['mail_footer'=>str_repeat('z',121)]] as $invalid)
                $admin->action('email-settings',$invalid+$design,422);
            check(setting('mail_design')==='','invalid design does not persist');
            $admin->action('email-settings',$design);
            check($admin->location==='?p=email#mail-design' && setting('mail_accent')==='#167f69' &&
                setting('mail_name')===$fields['mail_name'],'design changes leave the sender intact');
            $preview=$admin->request('?p=email');
            check(str_contains($preview,'fill="#167f69"') && str_contains($preview,'Studio &amp; Co.'),'saved accent and escaped preview');
            $admin->action('email-settings',['mail_design'=>'plain']+$design);
            $admin->request('',['csrf'=>$guest->csrf,'action'=>'test-email'],403);
            $admin->action('test-email',[],503);
            configure('activation','email');
            $admin->action('email-settings',['mail_from'=>'','mail_name'=>''],422);
            check(setting('mail_from')==='owner@example.test','sender cannot be cleared while confirmation is selected');
        });
        $db=null;
        $proc=proc_open([PHP_BINARY,'-d','disable_functions=mail,curl_exec,curl_getinfo','-d','error_reporting=-1',__FILE__,'--fixture'],
            [1=>['pipe','w'],2=>['redirect',1]],$pipes,__DIR__,null,['bypass_shell'=>true]);
        ensure(is_resource($proc),'Cannot start mail checks.');
        $output=stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        check(proc_close($proc)===0 && preg_match('/^PASS (\d+) mail checks\.$/D',trim($output),$match)===1,'Offline mail subprocess failed.');
        $checks+=(int)$match[1];
        echo "Email settings and offline transport checks passed.\n";
    } finally {
        $db=$saved;
        foreach ($env as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

function emailDesignFixture(): void {
    global $mailbox;
    check(CommunityMailDesign::message('Test','Body')===null,'plain text does not change the original transport');
    configure('title','Test & <Group>');
    configure('seo_url','https://forum.example.test/club/');
    $_POST=['mail_design'=>'branded','mail_accent'=>'#fdef75','mail_footer'=>'Meet, share & learn'];
    saveEmailSettings(1);
    $decode=static function(array $headers,string $message): array {
        check(($headers['MIME-Version']??'')==='1.0' &&
            preg_match('/^multipart\/alternative; boundary="(cx-[a-f0-9]{36})"$/D',$headers['Content-Type']??'',$m)===1,'valid multipart headers');
        $chunks=explode('--'.$m[1],$message);
        check(count($chunks)===4 && $chunks[0]==='' && $chunks[3]==="--\r\n",'closed MIME boundary');
        $parts=[];
        foreach ([1=>'plain',2=>'html'] as $index=>$kind) {
            [$part,$data]=explode("\r\n\r\n",$chunks[$index],2);
            check($part==="\r\nContent-Type: text/$kind; charset=UTF-8\r\nContent-Transfer-Encoding: base64",'MIME part '.$kind);
            check(max(array_map('strlen',explode("\r\n",$data)))<=76,'bounded transmission lines');
            $parts[$kind]=base64_decode($data,true);
            check(is_string($parts[$kind]) && mb_check_encoding($parts[$kind],'UTF-8'),'UTF-8 payload');
        }
        return $parts;
    };
    putenv('CX_MAIL_TRANSPORT=php');
    check(sendSignupCode('test@example.test','01234567'),'branded registration accepted by stub');
    $record=end($mailbox);
    $signup=$decode($record[3],$record[2]);
    check(str_contains($signup['plain'],'Your registration code is 01234567.') &&
        str_contains($signup['html'],'>01234567</p>') && str_contains($signup['html'],'15 minutes') &&
        str_contains($signup['html'],'Test &amp; &lt;Group&gt;') && str_contains($signup['html'],'Meet, share &amp; learn') &&
        str_contains($signup['html'],'color:#000000') && !str_contains($signup['html'],'href='),'readable code, escaped branding, no activation links');
    foreach (['Activate your community account'=>'Your account activation code is 0001234567.',
              'Confirm CommunityEx email updates'=>'Your confirmation code is 99887766. It expires in 15 minutes.'] as $subject=>$body) {
        $parts=$decode(...CommunityMailDesign::message($subject,$body));
        check(preg_match('/>(0001234567|99887766)<\/p>/',$parts['html'])===1 && str_contains($parts['plain'],$body),'worker codes retain leading zeros');
    }
    $base='https://forum.example.test/club/';
    $body="Unread forum activity {$base}?p=alerts\r\nUpdated downloads {$base}?p=following-downloads&filter=updated\r\n".
        "Administration updates {$base}?p=admin#admin-notices\r\n\r\nChange or stop these emails in Account settings.\r\n{$base}?p=settings#email-updates";
    $digest=CommunityMailDesign::message('CommunityEx updates',$body);
    $parts=$decode(...$digest);
    check(str_contains($parts['plain'],$body) && substr_count($parts['html'],'href="'.$base)===4 &&
        str_contains($parts['html'],'?p=following-downloads&amp;filter=updated') &&
        str_contains($parts['html'],'?p=settings#email-updates') && !preg_match('/<(?:img|script|form|iframe|link)\b/i',$parts['html']),
        'digest has equivalent content and links with no remote dependencies');
    $foreign=$decode(...CommunityMailDesign::message('CommunityEx updates',"Unread forum activity https://other.example.test/?p=alerts\r\n<b>Text</b>"));
    check(!str_contains($foreign['html'],'href=') && str_contains($foreign['html'],'&lt;b&gt;Text&lt;/b&gt;'),'no arbitrary link or markup conversion');
    putenv('CX_MAIL_TRANSPORT=starttls');
    if (mailTransportIssue()==='') {
        $options=smtpMailOptions('reader@example.test','CommunityEx updates',$body,siteSender());
        $read=$options[CURLOPT_READFUNCTION];
        $wire='';
        while (($chunk=$read(null,null,101))!=='') $wire.=$chunk;
        [$header,$payload]=explode("\r\n\r\n",$wire,2);
        check(preg_match('/Content-Type: (.+)$/D',$header,$m)===1 && strlen($wire)===$options[CURLOPT_INFILESIZE],'multipart SMTP wire length');
        check($decode(['Content-Type'=>$m[1],'MIME-Version'=>'1.0'],$payload)===$parts,'SMTP matches the PHP message parts');
    }
    putenv('CX_SECURITY_PROFILE=restricted');
    rejects(fn()=>saveEmailSettings(1),'unavailable');
    putenv('CX_SECURITY_PROFILE=standard');
    check(!str_contains(json_encode(rows('SELECT event FROM audit')),'Meet, share'),'private footer absent from audit');
}

function emailSettingsFixture(): void {
    global $admin,$mailbox,$smtpCalls,$me;
    $admin=true;
    $_SESSION=['uid'=>1,'version'=>1,'csrf'=>bin2hex(random_bytes(32))];
    $mailbox=[];
    $smtpCalls=0;
    putenv('CX_MAIL_TRANSPORT=php');
    check(siteSender()==='owner@example.test','database sender by default');
    check(sendSignupCode('signup@example.test','12345678'),'synthetic registration code');
    check($mailbox[0][3]['From']==='"Workshop & Notes" <owner@example.test>','name and sender in verification mail');
    $id=add('users',['name'=>'Imported','email'=>'imported@example.test','joined'=>1,'listed'=>0]);
    add('legacy',['kind'=>'members','local_id'=>$id,'source_id'=>123,'original'=>'{"email":"imported@example.test"}']);
    check(!importedActivationEnabled(),'sender never opts into imported activation');
    putenv('CX_IMPORT_ACTIVATION=1');
    queueActivation('imported@example.test');
    check(processActivationMail()===1 && $mailbox[1][3]===$mailbox[0][3],'imported activation shares sender');
    putenv('CX_MAIL_FROM=server@example.test');
    check(siteSender()==='server@example.test','server sender overrides private setting');
    $_POST=['mail_from'=>'ignored@example.test','mail_name'=>'Test'];
    rejects(fn()=>saveEmailSettings(1),'server controls');
    $_POST=['mail_name'=>'Équipe'];
    saveEmailSettings(1);
    check(setting('mail_from')==='owner@example.test' && str_starts_with(mailFromHeader(siteSender()),'=?UTF-8?B?'),'override keeps saved address and encoded display name');
    putenv('CX_MAIL_FROM=invalid');
    check(!importedActivationEnabled() && !siteMailReady(),'invalid override fails closed');
    putenv('CX_MAIL_FROM');
    $_SESSION['version']=2;
    rejects('testAdminEmail','administrator address');
    $_SESSION['version']=1;
    $_POST=['to'=>'other@example.test','subject'=>'ignored','message'=>'ignored'];
    for ($i=0;$i<3;$i++) check(testAdminEmail()==='?p=email','test accepted');
    rejects('testAdminEmail','Too many attempts');
    check(count($mailbox)===5,'only three test messages accepted');
    foreach (array_slice($mailbox,2) as $message)
        check($message[0]==='admin@example.test' && $message[1]==='CommunityEx delivery test' && !str_contains($message[2],'ignored'),'test bound to signed-in admin');
    rejects(fn()=>deliverCommunityEmail('test@example.test',"Two\nlines",'Text'),'subject');
    rejects(fn()=>deliverCommunityEmail('two@example.test,a@example.test','Test','Text'),'one valid');
    $me=one('SELECT * FROM users WHERE id=1');
    $page=static function():string {
        ob_start();
        try {emailSettingsPage();return ob_get_contents();}
        finally {ob_end_clean();}
    };
    $save=static function($transport) {
        $_POST=['mail_name'=>'Team','mail_from'=>'owner@example.test','mail_transport'=>$transport];
        saveEmailSettings(1);
    };
    putenv('CX_MAIL_TRANSPORT');
    check(mailTransport()==='php' && str_contains($page(),'name="mail_transport"'),'transport selector defaults to PHP');
    rejects(fn()=>$save('ftp'),'supported mail');
    rejects(fn()=>$save(['php']),'Invalid or oversized');
    rejects(fn()=>$save('starttls'),mailTransportIssue('starttls'));
    check(setting('mail_transport')==='' && setting('mail_name')==='Équipe','invalid transport leaves sender unchanged');
    putenv('CX_SECURITY_PROFILE=restricted');
    check(!str_contains($page(),'name="mail_transport"') && !str_contains($page(),'value="test-email"'),'restricted mode locks method and test');
    rejects(fn()=>$save('php'),'server controls');
    putenv('CX_SECURITY_PROFILE=standard');
    $save('php');
    check(setting('mail_transport')==='php' && mailTransport()==='php','PHP selection saved');
    putenv('CX_MAIL_TRANSPORT=starttls');
    putenv('CX_SMTP_HOST=private-relay.example.test');
    if (mailTransportIssue()==='') {
        $secret=bin2hex(random_bytes(20));
        putenv('CX_SMTP_USERNAME=fixture');
        check(!siteMailReady(),'incomplete relay credentials refused');
        putenv('CX_SMTP_PASSWORD='.$secret);
        putenv('CX_MAIL_TRANSPORT');
        $save('smtps');
        $html=$page();
        check(mailTransport()==='smtps' && mailRelayPort()===465 && str_contains($html,'value="smtps" selected'),'SMTP selection works without an override');
        check(!str_contains($html,$secret) && !str_contains($html,'private-relay.example.test') && !str_contains($html,'fixture'),'private relay details excluded from page');
        check($smtpCalls===0 && count($mailbox)===5,'rendering and changing methods do not send');
        putenv('CX_MAIL_TRANSPORT=starttls');
        check(mailTransport()==='starttls' && mailRelayPort()===587,'operator method takes priority');
        rejects(fn()=>$save('php'),'server controls');
        check(setting('mail_transport')==='smtps','override protects saved selection');
        foreach (['starttls'=>['smtp',587],'smtps'=>['smtps',465]] as $transport=>[$protocol,$port]) {
            putenv('CX_MAIL_TRANSPORT='.$transport);
            check(siteMailReady(),'local TLS checks');
            $options=smtpMailOptions('recipient@example.test','Test','Original text',siteSender());
            check($options[CURLOPT_URL]===$protocol.'://private-relay.example.test:'.$port && $options[CURLOPT_PROTOCOLS_STR]===$protocol,'fixed relay protocol and port');
            check($options[CURLOPT_USE_SSL]===CURLUSESSL_ALL && $options[CURLOPT_SSL_VERIFYPEER] && $options[CURLOPT_SSL_VERIFYHOST]===2 && !$options[CURLOPT_FOLLOWLOCATION],'TLS and hostname verification');
            $wire='';
            $read=$options[CURLOPT_READFUNCTION];
            while (($part=$read(null,null,16))!=='') $wire.=$part;
            check(strlen($wire)===$options[CURLOPT_INFILESIZE] && str_contains($wire,base64_encode('Original text')) && !str_contains($wire,$secret),'SMTP body and credential isolation');
            check(sendSignupCode('receiver@example.test','12345678'),'simulated SMTP acceptance');
        }
        check($smtpCalls===2 && count($mailbox)===5,'two stubbed relay calls and no PHP fallback');
        emailDesignFixture();
        putenv('CX_SMTP_PORT=99999');
        check(!siteMailReady() && str_contains(mailTransportIssue(),'CX_SMTP_PORT'),'port validation');
        putenv('CX_SMTP_PORT=465');
        putenv('CX_SMTP_HOST=https://example.test');
        check(!siteMailReady() && str_contains(mailTransportIssue(),'CX_SMTP_HOST'),'relay hostname required');
        check(!str_contains(json_encode(rows('SELECT * FROM settings')),$secret),'credentials absent from private settings');
    } else emailDesignFixture();
    check(!str_contains(json_encode(rows('SELECT * FROM audit')),'@'),'addresses absent from audit events');
    verifyDatabase();
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    if (($argv[1]??'')==='--fixture') {
        ensure(!function_exists('mail') && !function_exists('curl_exec') && !function_exists('curl_getinfo'),'Use isolated mail test process only.');
        ensure(getenv('CX_MAIL_TRANSPORT')==='disabled-test' && getenv('CX_LOCAL_ONLY')==='1','Use the isolated mail fixture.');
        if (!function_exists('mail')) {
            function mail(...$args): bool {$GLOBALS['mailbox'][]=$args;return true;}
            function curl_exec($curl): bool {$GLOBALS['smtpCalls']++;return true;}
            function curl_getinfo($curl,$field): int {return 250;}
        }
        require_once __DIR__.'/Actions.php';
        require_once __DIR__.'/Accounts.php';
        require_once __DIR__.'/Views.php';
        $db=connect();
        emailSettingsFixture();
        echo "PASS $checks mail checks.\n";
        exit;
    }
    $folder=__DIR__.'/.email-tests-'.bin2hex(random_bytes(10));
    ensure(mkdir($folder,0700),'Cannot create test directory.');
    try {
        emailSettingsTests($folder);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($folder);}
}
