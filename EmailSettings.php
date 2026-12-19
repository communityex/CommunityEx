<?php
declare(strict_types=1);

// Relay credentials belong to the server environment, never to the database,
// URLs or request fields. Only sender identity is editable in Administration.
function mailSenderAddress(): string {
    $override=getenv('CX_MAIL_FROM');
    return $override===false?setting('mail_from'):$override;
}
function mailTransport(): string {
    $transport=getenv('CX_MAIL_TRANSPORT');
    return $transport===false?'php':strtolower($transport);
}
function mailRelayPort(): int {
    $port=getenv('CX_SMTP_PORT');
    if ($port===false) return mailTransport()==='smtps'?465:587;
    return (int)filter_var($port,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
}
function validMailName(string $name): bool {
    return $name==='' || preg_match('/^[\pL\pN\pM .&\x27’_-]{1,60}$/uD',$name)===1;
}

// Diagnostics are local checks only. Never connect to a relay when displaying a page.
function mailTransportIssue(): string {
    $transport=mailTransport();
    if ($transport==='php') return function_exists('mail')?'':'PHP mail is disabled on this server.';
    if (!in_array($transport,['starttls','smtps'],true)) return 'Choose php, starttls or smtps for CX_MAIL_TRANSPORT.';
    $protocol=$transport==='starttls'?'smtp':'smtps';
    if (!function_exists('curl_exec') || !defined('CURLOPT_PROTOCOLS_STR') ||
        !in_array($protocol,curl_version()['protocols'],true) || !(curl_version()['features']&CURL_VERSION_SSL))
        return 'Enable PHP cURL with SMTP, TLS and protocol selection.';
    $host=(string)getenv('CX_SMTP_HOST');
    if (!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) || !mailRelayPort())
        return 'Set a valid CX_SMTP_HOST and CX_SMTP_PORT on the server.';
    $user=(string)getenv('CX_SMTP_USERNAME');
    $password=(string)getenv('CX_SMTP_PASSWORD');
    if (($user==='')!==($password==='') || preg_match('/[\x00-\x1f\x7f]/',$user.$password))
        return 'Check the SMTP username and password on the server.';
    return '';
}
function siteMailReady(): bool {
    return activationMailbox(mailSenderAddress()) && validMailName(setting('mail_name')) && mailTransportIssue()==='';
}
function siteSender(): string {
    ensure(siteMailReady(),'Email delivery is unavailable. Contact the administrator.',503);
    return mailSenderAddress();
}

function mailFromHeader(string $address): string {
    $name=setting('mail_name');
    ensure(activationMailbox($address) && validMailName($name),'Invalid email sender.');
    if ($name==='') return $address;
    if (preg_match('/^[\x20-\x7e]+$/D',$name)) return '"'.$name.'" <'.$address.'>';
    // Each UTF-8 encoded word stays below 75 bytes without embedded line breaks.
    $words=[];
    while ($name!=='') {
        $part=mb_strcut($name,0,42,'UTF-8');
        $words[]='=?UTF-8?B?'.base64_encode($part).'?=';
        $name=substr($name,strlen($part));
    }
    return implode(' ',$words).' <'.$address.'>';
}

// The relay is selected only by the operator. STARTTLS is mandatory on smtp,
// and smtps negotiates TLS before any SMTP commands. No plaintext fallback.
function smtpMailOptions(#[SensitiveParameter] string $to,string $subject,#[SensitiveParameter] string $body,string $sender): array {
    $protocol=mailTransport()==='starttls'?'smtp':'smtps';
    $message='Date: '.gmdate(DATE_RFC2822)."\r\n"
        .'Message-ID: <'.bin2hex(random_bytes(16)).'@'.substr(strrchr($sender,'@'),1).">\r\n"
        .'From: '.mailFromHeader($sender)."\r\nTo: ".$to."\r\nSubject: ".$subject."\r\n"
        ."MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        .chunk_split(base64_encode($body));
    $offset=0;
    $options=[
        CURLOPT_URL=>$protocol.'://'.getenv('CX_SMTP_HOST').':'.mailRelayPort(),
        CURLOPT_PROTOCOLS_STR=>$protocol,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',
        CURLOPT_USE_SSL=>CURLUSESSL_ALL,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_VERBOSE=>false,
        CURLOPT_MAIL_FROM=>'<'.$sender.'>',CURLOPT_MAIL_RCPT=>['<'.$to.'>'],
        CURLOPT_UPLOAD=>true,CURLOPT_INFILESIZE=>strlen($message),
        CURLOPT_READFUNCTION=>static function($handle,$stream,int $length) use ($message,&$offset): string {
            $part=substr($message,$offset,$length);
            $offset+=strlen($part);
            return $part;
        },
        CURLOPT_WRITEFUNCTION=>static fn($handle,string $bytes): int=>strlen($bytes)
    ];
    if ((string)getenv('CX_SMTP_USERNAME')!=='') {
        $options[CURLOPT_USERNAME]=getenv('CX_SMTP_USERNAME');
        $options[CURLOPT_PASSWORD]=getenv('CX_SMTP_PASSWORD');
    }
    return $options;
}

function deliverCommunityEmail(#[SensitiveParameter] string $to,string $subject,#[SensitiveParameter] string $body): bool {
    ensure(activationMailbox($to),'Enter one valid email address.');
    ensure(preg_match('/^[\x20-\x7e]{1,120}$/D',$subject),'Invalid email subject.');
    $sender=siteSender();
    try {
        if (mailTransport()==='php') return @mail($to,$subject,$body,['From'=>mailFromHeader($sender)]);
        $handle=curl_init();
        return $handle && @curl_setopt_array($handle,smtpMailOptions($to,$subject,$body,$sender))
            && @curl_exec($handle)===true && curl_getinfo($handle,CURLINFO_RESPONSE_CODE)===250;
    } catch (Throwable) {
        // Transport errors may include private routing information.
        return false;
    }
}

function saveEmailSettings(int $uid): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $name=field('mail_name',60,false);
    ensure(validMailName($name),'Use a short sender name with letters, numbers, spaces or simple punctuation.');
    if (getenv('CX_MAIL_FROM')===false) {
        $address=field('mail_from',254,false);
        ensure($address==='' || activationMailbox($address),'Use one valid sender email address.');
        ensure($address!=='' || setting('activation')!=='email','Change registration to administrator approval before removing the sender.');
        configure('mail_from',$address);
    } else ensure(!isset($_POST['mail_from']),'The server controls the sender address. Reload email settings.',409);
    configure('mail_name',$name);
    audit($uid,'Updated outgoing email settings');
    $_SESSION['notice']='Email settings saved. Send yourself a test before enabling email confirmation.';
    return '?p=email';
}

// Called after session and CSRF checks, outside the normal write transaction.
// The only recipient is the current administrator's saved account address.
function testAdminEmail(): string {
    global $admin;
    $uid=(int)($_SESSION['uid']??0);
    ensure($admin && $uid,'Administrator access required.',403);
    $address=value("SELECT email FROM users WHERE id=? AND version=? AND blocked=0 AND role='admin'",[$uid,$_SESSION['version']??0]);
    ensure(is_string($address) && activationMailbox($address),'A valid administrator address is required.',403);
    siteSender();
    throttle('test-email:'.$uid,3,3600);
    $sent=deliverCommunityEmail($address,'CommunityEx delivery test',
        "This is the test email you requested in CommunityEx Administration.\r\nNo account changes were made.");
    audit($uid,$sent?'Test email accepted by transport':'Test email submission failed');
    ensure($sent,'The mail service did not confirm acceptance. Check the server configuration before retrying.',503);
    $_SESSION['notice']='The mail service accepted your test. Check your inbox and spam folder.';
    return '?p=email';
}

function emailSettingsPage(): void {
    global $admin,$me;
    ensure($admin,'Administrator access required.',403);
    $override=getenv('CX_MAIL_FROM')!==false;
    $address=mailSenderAddress();
    $valid=activationMailbox($address);
    $name=setting('mail_name');
    $transport=match(mailTransport()) {'php'=>'PHP mail','starttls'=>'SMTP with STARTTLS','smtps'=>'SMTP over TLS',default=>'Unavailable'};
    $issue=mailTransportIssue();
    $ready=siteMailReady() && activationMailbox((string)($me['email']??''));
    titleBar(cxText('Email settings'),'<a class="btn soft" href="?p=admin">'.cxHtml('Administration').'</a>');
    ?>
    <div class="columns admin"><div class="stack">
    <section class="card pad"><h2><?=cxHtml('Sender identity')?></h2>
    <p><?=cxHtml('This identity appears on registration confirmation and imported account activation emails. Use an address your mail service allows.')?></p>
    <?=form('email-settings')?>
    <?php if ($override):?>
    <label><?=cxHtml('Sender email')?><input type="email" disabled value="<?=esc($valid?$address:'')?>"></label>
    <small><?=cxHtml('The server uses')?> <code>CX_MAIL_FROM</code> <?=cxHtml('in place of the saved address. Contact the server operator to change it.')?></small>
    <?php else:?>
    <?=input('mail_from','Sender email',$valid?$address:'','email',254,false)?>
    <?php endif;?>
    <?=input('mail_name','Sender display name',$name,'text',60,false)?>
    <small><?=cxHtml('Leave the name empty to use only the email address.')?></small>
    <button class="primary"><?=cxHtml('Save email settings')?></button></form></section>
    <section class="card pad"><h2><?=cxHtml('Test delivery')?></h2>
    <p><?=cxHtml('Send a short message to the email address on your administrator account. Save any changes first.')?></p>
    <?php if ($ready):?>
    <?=form('test-email')?><button class="soft"><?=cxHtml('Send test to my administrator email')?></button></form>
    <p class="muted"><?=cxHtml('Up to three tests per hour. Transport acceptance does not guarantee inbox delivery.')?></p>
    <?php else:?><p class="notice"><?=cxHtml('Check the sender, administrator address and transport before testing.')?></p><?php endif;?>
    </section></div><aside class="stack">
    <section class="card pad"><h2><?=cxHtml('Mail readiness')?></h2>
    <p><?=cxHtml($valid && validMailName($name)?'Sender configured':'Sender missing or invalid')?></p>
    <p><?=cxHtml($transport)?></p>
    <p><?=cxHtml($issue?:'Local configuration checks passed. Delivery has not been verified.')?></p>
    <small><?=cxHtml('For PHP mail, configure the host’s mail service. For SMTP, set relay credentials and TLS options on the server. See MAIL.md.')?></small></section>
    <section class="card pad"><h2><?=cxHtml('Account messages')?></h2>
    <p><?=cxHtml(setting('activation')==='email'?'Registration confirmation is selected.':'Registration confirmation is off.')?></p>
    <a href="?p=guard"><?=cxHtml('Registration and approval settings')?></a>
    <p><?=cxHtml(importedActivationEnabled()?'Imported account activation is enabled.':'Imported account activation is off or unavailable.')?></p>
    <small><?=cxHtml('Imported activation also requires server opt-in and a scheduled mail worker.')?></small></section>
    </aside></div>
    <?php
}
