<?php
declare(strict_types=1);

// The relay destination, credentials and explicit transport override stay server-owned.
const MAIL_METHODS=['php'=>'PHP mail','starttls'=>'SMTP with STARTTLS','smtps'=>'SMTP over TLS'];

function mailControlsAllowed(): bool {
    return Assurance::validProfile() && !Assurance::restricted()
        && !defined('HOSTED_PATH') && !defined('HOSTED_GAME');
}
function mailSenderAddress(): string {
    $override=getenv('CX_MAIL_FROM');
    return $override===false?setting('mail_from'):$override;
}
function mailTransport(): string {
    $transport=getenv('CX_MAIL_TRANSPORT');
    return $transport===false?setting('mail_transport','php'):strtolower($transport);
}
function mailRelayPort(?string $transport=null): int {
    $port=getenv('CX_SMTP_PORT');
    if ($port===false) return ($transport??mailTransport())==='smtps'?465:587;
    return (int)filter_var($port,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
}
function validMailName(string $name): bool {
    return $name==='' || preg_match('/^[\pL\pN\pM .&\x27’_-]{1,60}$/uD',$name)===1;
}

// Diagnostics are local checks only. Never connect to a relay when displaying a page.
function mailTransportIssue(?string $transport=null): string {
    $transport??=mailTransport();
    if ($transport==='php') return function_exists('mail')?'':'PHP mail is disabled on this server.';
    if (!in_array($transport,['starttls','smtps'],true)) return 'Choose php, starttls or smtps for CX_MAIL_TRANSPORT.';
    $protocol=$transport==='starttls'?'smtp':'smtps';
    if (!function_exists('curl_exec') || !function_exists('curl_version') || !defined('CURLOPT_PROTOCOLS_STR') ||
        !in_array($protocol,curl_version()['protocols'],true) || !(curl_version()['features']&CURL_VERSION_SSL))
        return 'Enable PHP cURL with SMTP, TLS and protocol selection.';
    $host=(string)getenv('CX_SMTP_HOST');
    if (!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME))
        return 'Set CX_SMTP_HOST to the relay hostname without a scheme, port or path.';
    if (!mailRelayPort($transport)) return 'Set CX_SMTP_PORT to an integer from 1 to 65535 or remove it for the default.';
    $user=(string)getenv('CX_SMTP_USERNAME');
    $password=(string)getenv('CX_SMTP_PASSWORD');
    if (($user==='')!==($password===''))
        return 'Set both CX_SMTP_USERNAME and CX_SMTP_PASSWORD, or remove both for a relay without authentication.';
    if (preg_match('/[\x00-\x1f\x7f]/',$user.$password))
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

/** One template for web requests and workers. The text body remains authoritative.
 * Only fixed digest destinations can become links. Never use the request host,
 * interpolate raw markup or load a remote logo, tracking pixel or font. */
final class CommunityMailDesign {
    private const ACCENT='#4844c7';
    private const LINKS=[
        'Unread forum activity '=>['?p=alerts','View forum activity'],
        'Updated downloads '=>['?p=following-downloads&filter=updated','See updated downloads'],
        'Administration updates '=>['?p=admin#admin-notices','Open administration'],
        ''=>['?p=settings#email-updates','Manage email preferences']
    ];

    private static function escape(#[SensitiveParameter] string $text): string {
        return htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }

    private static function accent(): string {
        $value=setting('mail_accent');
        return preg_match('/^#[0-9a-f]{6}$/iD',$value)?$value:self::ACCENT;
    }

    // Choose the more legible of black and white against the selected color.
    private static function ink(string $color): string {
        $light=0;
        foreach ([.2126,.7152,.0722] as $i=>$weight) {
            $part=hexdec(substr($color,1+2*$i,2))/255;
            $light+=$weight*($part<=.04045?$part/12.92:(($part+.055)/1.055)**2.4);
        }
        return $light>.179?'#000000':'#ffffff';
    }

    private static function title(): string {
        return trim(mb_substr(setting('title','CommunityEx'),0,60))?:'CommunityEx';
    }

    public static function save(int $uid): string {
        global $admin;
        ensure($admin && mailControlsAllowed(),'Email design changes are unavailable.',403);
        $format=field('mail_design',10);
        $accent=field('mail_accent',7);
        $footer=field('mail_footer',120,false);
        ensure(in_array($format,['plain','branded'],true),'Select a supported email design.');
        ensure(preg_match('/^#[a-f0-9]{6}$/iD',$accent),'Choose a six-digit email accent color.');
        ensure(!preg_match('/[\p{C}<>]/u',$footer),'Use one line of plain text for the footer.');
        configure('mail_design',$format);
        configure('mail_accent',strtolower($accent));
        configure('mail_footer',$footer);
        audit($uid,'Updated email design');
        $_SESSION['notice']='Email design saved. No message was sent.';
        return '?p=email#mail-design';
    }

    /** Preview uses a fictional message and SVG presentation attributes. The
     * admin page keeps its existing CSP and never evaluates email HTML. */
    public static function controls(): void {
        if (!mailControlsAllowed()) return;
        $color=self::accent();
        $ink=self::ink($color);
        $title=self::title();
        $footer=setting('mail_footer');
        $short=static fn(string $s,int $limit): string=>self::escape(mb_strimwidth($s,0,$limit,'…','UTF-8'));
        ?>
        <section class="card pad stack" id="mail-design">
            <h2><?=cxHtml('Email design')?></h2>
            <?=form('email-settings')?>
            <label><?=cxHtml('Message format')?><select name="mail_design" required>
                <?=options(['plain'=>cxText('Plain text'),'branded'=>cxText('Branded HTML with a plain text alternative')],setting('mail_design','plain'))?>
            </select></label>
            <label><?=cxHtml('Header and button color')?><input type="color" name="mail_accent" value="<?=$color?>" required></label>
            <?=input('mail_footer','Optional footer', $footer,'text',120,false)?>
            <small><?=cxHtml('Your site name and footer will be visible to recipients. Leave private details out. No remote images or tracking are added.')?></small>
            <button class="primary"><?=cxHtml('Save email design')?></button></form>
            <details open>
                <summary><?=cxHtml('Branded example with saved settings')?></summary>
                <svg xmlns="http://www.w3.org/2000/svg" width="100%" viewBox="0 0 400 245" role="img"
                    aria-label="<?=esc($title.' · '.cxText('Sample activity email'))?>" font-family="Arial,sans-serif">
                    <rect x="1" y="9" width="398" height="232" rx="12" fill="#ffffff" stroke="#dce2ee"/>
                    <path d="M1 21Q1 9 13 9H387Q399 9 399 21V63H1Z" fill="<?=$color?>"/>
                    <g fill="<?=$ink?>" font-weight="bold"><text x="21" y="42" font-size="17">•••</text>
                        <text x="60" y="42" font-size="16"><?=$short($title,31)?></text></g>
                    <text x="21" y="96" fill="#14203a" font-size="20" font-weight="bold">Your community updates</text>
                    <text x="21" y="120" fill="#445270" font-size="14">Here’s what’s new since your last update.</text>
                    <rect x="21" y="136" width="175" height="37" rx="7" fill="<?=$color?>"/>
                    <text x="108" y="159" text-anchor="middle" fill="<?=$ink?>" font-size="14" font-weight="bold">View forum activity</text>
                    <path d="M1 190H399" stroke="#dce2ee"/>
                    <text x="21" y="211" fill="#445270" font-size="12">Manage email preferences</text>
                    <text x="21" y="229" fill="#445270" font-size="12"><?=$short($footer?:$title,44)?></text>
                </svg>
                <small><?=cxHtml('Save your changes to refresh the example. Email apps may render the design differently.')?></small>
            </details>
        </section>
        <?php
    }

    private static function html(string $subject,#[SensitiveParameter] string $body,string $brand,string $footer): string {
        $color=self::accent();
        $ink=self::ink($color);
        $heading=self::escape(match ($subject) {
            'Confirm your community registration'=>'Confirm your registration',
            'Activate your community account'=>'Activate your account',
            'Confirm CommunityEx email updates'=>'Confirm email updates',
            'CommunityEx updates'=>'Your community updates',
            'CommunityEx delivery test'=>'Email delivery test',
            default=>$subject
        });
        $title=self::escape($brand);
        $details='';
        $base='';
        if ($subject==='CommunityEx updates') {
            require_once __DIR__.'/Seo.php';
            $base=seoSiteUrl();
            $details='<p style="margin:0 0 20px">Here’s what’s new since your last update.</p>';
        }
        foreach (preg_split('/\r\n?|\n/',$body) as $line) {
            if ($line==='') continue;
            if ($base!=='') foreach (self::LINKS as $prefix=>[$path,$label]) {
                if ($line!==$prefix.$base.$path) continue;
                $url=self::escape($base.$path);
                $style=$prefix===''?'color:#374569;text-decoration:underline;font-size:14px':
                    "display:inline-block;padding:12px 18px;background-color:$color;color:$ink;font-size:15px;font-weight:bold;text-decoration:none;border-radius:8px";
                $details.='<p style="margin:0 0 14px"><a style="'.$style.'" href="'.$url.'">'.$label.'</a></p>';
                continue 2;
            }
            if (preg_match('/^Your (registration|confirmation|account activation) code is ([0-9]{8}|[0-9]{10})\.( It expires in 15 minutes\.)?$/D',$line,$m)) {
                $details.='<p style="margin:0 0 10px">Your '.$m[1].' code</p>'.
                    '<p dir="ltr" style="margin:0 0 16px;padding:15px 8px;background-color:#edf1f9;border-radius:9px;font:bold 24px/32px monospace;text-align:center;letter-spacing:2px;color:#14203a">'.$m[2].'</p>';
                if (isset($m[3])) $details.='<p style="margin:0 0 12px">It expires in 15 minutes.</p>';
                continue;
            }
            $details.='<p style="margin:0 0 12px">'.self::escape($line).'</p>';
        }
        $note=self::escape($footer!==''?$footer:$brand);
        return <<<HTML
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>$heading</title></head>
<body style="margin:0;background-color:#f0f3f9;color:#14203a">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#f0f3f9"><tr>
<td align="center" style="padding:28px 10px;font-family:Arial,Helvetica,sans-serif">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#ffffff" style="max-width:580px;border:1px solid #dce2ee;border-radius:16px;border-collapse:separate;overflow-wrap:anywhere;word-break:break-word">
<tr><td align="left" bgcolor="$color" style="background-color:$color;padding:20px 22px;border-radius:15px 15px 0 0;font-size:19px;line-height:26px;font-weight:bold;color:$ink"><span aria-hidden="true" style="letter-spacing:2px">•••</span> &nbsp;$title</td></tr>
<tr><td align="left" style="padding:26px 22px 14px;font-size:16px;line-height:25px;color:#354360">
<h1 style="font-size:24px;line-height:31px;color:#14203a;margin:0 0 16px">$heading</h1>
$details
</td></tr>
<tr><td align="left" style="border-top:1px solid #dce2ee;padding:17px 22px;font-size:13px;line-height:20px;color:#52607a">$note</td></tr>
</table></td></tr></table></body></html>
HTML;
    }

    /** Return the same multipart entity for mail() and both SMTP transports.
     * The hyphen in the boundary cannot occur in the base64 parts. */
    public static function message(string $subject,#[SensitiveParameter] string $body): ?array {
        if (setting('mail_design','plain')!=='branded') return null;
        $brand=self::title();
        $footer=setting('mail_footer');
        $text=$brand."\r\n\r\n".$body.($footer!==''?"\r\n\r\n".$footer:'');
        $html=self::html($subject,$body,$brand,$footer);
        $boundary='cx-'.bin2hex(random_bytes(18));
        $headers=['MIME-Version'=>'1.0','Content-Type'=>'multipart/alternative; boundary="'.$boundary.'"'];
        $message='';
        foreach (['plain'=>$text,'html'=>$html] as $kind=>$part) {
            $message.="--$boundary\r\nContent-Type: text/$kind; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".
                chunk_split(base64_encode(preg_replace('/\r\n?|\n/',"\r\n",$part)));
        }
        return [$headers,$message."--$boundary--\r\n"];
    }
}

// The relay is selected only by the operator. STARTTLS is mandatory on smtp,
// and smtps negotiates TLS before any SMTP commands. No plaintext fallback.
function smtpMailOptions(#[SensitiveParameter] string $to,string $subject,#[SensitiveParameter] string $body,string $sender,?string $transport=null): array {
    $transport??=mailTransport();
    $protocol=$transport==='starttls'?'smtp':'smtps';
    $message='Date: '.gmdate(DATE_RFC2822)."\r\n"
        .'Message-ID: <'.bin2hex(random_bytes(16)).'@'.substr(strrchr($sender,'@'),1).">\r\n"
        .'From: '.mailFromHeader($sender)."\r\nTo: ".$to."\r\nSubject: ".$subject."\r\n";
    [$headers,$payload]=CommunityMailDesign::message($subject,$body)??[
        ['MIME-Version'=>'1.0','Content-Type'=>'text/plain; charset=UTF-8','Content-Transfer-Encoding'=>'base64'],
        chunk_split(base64_encode($body))];
    foreach ($headers as $name=>$value) $message.=$name.': '.$value."\r\n";
    $message.="\r\n".$payload;
    $offset=0;
    $options=[
        CURLOPT_URL=>$protocol.'://'.getenv('CX_SMTP_HOST').':'.mailRelayPort($transport),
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
    // Keep the protocol and its default port together if settings change mid-send.
    $transport=mailTransport();
    $sender=mailSenderAddress();
    ensure(activationMailbox($sender) && validMailName(setting('mail_name')) && mailTransportIssue($transport)==='',
        'Email delivery is unavailable. Contact the administrator.',503);
    try {
        if ($transport==='php') {
            [$headers,$payload]=CommunityMailDesign::message($subject,$body)??[[],$body];
            return @mail($to,$subject,$payload,['From'=>mailFromHeader($sender)]+$headers);
        }
        $handle=curl_init();
        return $handle && @curl_setopt_array($handle,smtpMailOptions($to,$subject,$body,$sender,$transport))
            && @curl_exec($handle)===true && curl_getinfo($handle,CURLINFO_RESPONSE_CODE)===250;
    } catch (Throwable) {
        // Transport errors may include private routing information.
        return false;
    }
}

function saveEmailSettings(int $uid): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    if (isset($_POST['mail_design'])) return CommunityMailDesign::save($uid);
    if (isset($_POST['mail_updates'])) {
        require_once __DIR__.'/NotificationMail.php';
        ensure(mailControlsAllowed() && getenv('CX_NOTIFICATION_MAIL')==='1','The server controls email updates.',409);
        $action=field('mail_updates',6);
        ensure(in_array($action,['pause','resume'],true),'Choose pause or resume.');
        if ($action==='resume') {
            ensure(siteMailReady() && seoSiteUrl()!=='' && setting('maintenance')!=='1',
                'Check the sender, delivery method, public HTTPS address and maintenance mode before resuming.');
        }
        configure('notification_mail_paused',$action==='pause'?'1':'0');
        audit($uid,$action==='pause'?'Paused email updates':'Resumed email updates');
        $_SESSION['notice']=$action==='pause'?'Email updates paused.':'Email updates resumed.';
        return '?p=email#mail-updates';
    }
    $name=field('mail_name',60,false);
    ensure(validMailName($name),'Use a short sender name with letters, numbers, spaces or simple punctuation.');
    if (isset($_POST['mail_transport'])) {
        ensure(mailControlsAllowed() && getenv('CX_MAIL_TRANSPORT')===false,
            'The server controls the delivery method. Reload email settings.',409);
        $method=field('mail_transport',8);
        ensure(isset(MAIL_METHODS[$method]),'Select a supported mail delivery method.');
        if ($method!==mailTransport()) {
            $issue=mailTransportIssue($method);
            ensure($issue==='',$issue);
        }
    }
    if (getenv('CX_MAIL_FROM')===false) {
        $address=field('mail_from',254,false);
        ensure($address==='' || activationMailbox($address),'Use one valid sender email address.');
        ensure($address!=='' || setting('activation')!=='email','Change registration to administrator approval before removing the sender.');
        configure('mail_from',$address);
    } else ensure(!isset($_POST['mail_from']),'The server controls the sender address. Reload email settings.',409);
    if (isset($method)) configure('mail_transport',$method);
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
    ensure($admin && $uid && mailControlsAllowed(),'Administrator access required.',403);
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

function mailDeliveryControls(string $transport): void {
    $manual=mailControlsAllowed() && getenv('CX_MAIL_TRANSPORT')===false;
    ?>
    <h2 id="mail-transport"><?=cxHtml('Delivery method')?></h2>
    <?php if ($manual):?>
        <label><?=cxHtml('Send email through')?><select name="mail_transport" required>
        <?php if (!isset(MAIL_METHODS[$transport])):?><option value="" selected disabled><?=cxHtml('Choose a method')?></option><?php endif;?>
        <?php foreach (MAIL_METHODS as $method=>$label):
            $blocked=mailTransportIssue($method)!=='' && $method!==$transport;?>
            <option value="<?=$method?>"<?=$method===$transport?' selected':''?><?=$blocked?' disabled':''?>>
                <?=cxHtml($label)?><?=$blocked?' · '.cxHtml('Setup needed'):''?>
            </option>
        <?php endforeach;?>
        </select></label>
        <small><?=cxHtml('To unlock a method, complete its server setup below and reload this page.')?></small>
    <?php elseif (!mailControlsAllowed()):?>
        <p><?=cxHtml('This installation restricts delivery changes and test messages.')?></p>
    <?php else:?>
        <p><?=cxHtml('The server selects the delivery method with')?> <code>CX_MAIL_TRANSPORT</code>.
        <?=cxHtml('Remove that override in both the web and scheduled worker environments to allow selection here.')?></p>
    <?php endif;?>
    <details>
        <summary><?=cxHtml('How to set up PHP mail or an SMTP relay')?></summary>
        <p><?=cxHtml('Use your hosting control panel or service manager to set environment variables. Supply the same configuration to PHP and scheduled jobs. Keep credentials out of web files and command history.')?></p>
        <ul>
        <?php foreach (MAIL_METHODS as $method=>$label):?>
            <li><strong><?=cxHtml($label)?></strong> <code><?=$method?></code> ·
                <?=cxHtml(mailTransportIssue($method)?:'Local checks passed')?></li>
        <?php endforeach;?>
        </ul>
        <p><?=cxHtml('PHP mail uses the mail service configured by your host. For SMTP, enable PHP cURL with TLS and your relay protocol, then use your provider’s settings.')?></p>
        <ul>
            <li><code>CX_SMTP_HOST</code> · <?=cxHtml('Hostname only, for example relay.example.test.')?></li>
            <li><code>CX_SMTP_PORT</code> · <?=cxHtml('Optional. The defaults are 587 for STARTTLS and 465 for SMTP over TLS.')?></li>
            <li><code>CX_SMTP_USERNAME</code> <?=cxHtml('and')?> <code>CX_SMTP_PASSWORD</code> · <?=cxHtml('Set both privately if the relay requires a login.')?></li>
        </ul>
        <p><?=cxHtml('Restart the affected processes, reload this page, save your selection and send a test message. If the test fails, check the sender authorization and the server’s trusted certificates.')?></p>
    </details>
    <?php
}

function mailUpdateControls(): void {
    require_once __DIR__.'/NotificationMail.php';
    $allowed=mailControlsAllowed();
    $provisioned=getenv('CX_NOTIFICATION_MAIL')==='1';
    $paused=setting('notification_mail_paused','0')!=='0';
    $ready=notificationMailProvisioned() && siteMailReady();
    ?>
    <section id="mail-updates" class="card pad stack"><h2><?=cxHtml('Email updates')?></h2>
    <p><?=cxHtml('Members choose updates for topics, forums and downloads they follow. Administrators can also choose alerts for review queues.')?></p>
    <?php if (!$allowed):?>
        <p class="notice"><?=cxHtml('The deployment policy pauses email updates on this installation.')?></p>
    <?php else:?>
        <?php if (!$provisioned):?><p><?=cxHtml('The server has not enabled email updates.')?></p><?php endif;?>
        <?php if (!siteMailReady()):?><p><?=cxHtml('Complete the sender and delivery checks before sending updates.')?></p><?php endif;?>
        <?php if (seoSiteUrl()===''):?>
            <p><?=cxHtml('Set a public HTTPS address with the installation folder in')?> <a href="?p=general"><?=cxHtml('General settings')?></a>.</p>
        <?php endif;?>
        <?php if (setting('maintenance')==='1'):?><p><?=cxHtml('Maintenance mode pauses email updates.')?></p><?php endif;?>
        <?php if ($provisioned):?>
            <?php if ($paused):?><p><?=cxHtml('Paused by an administrator. Existing choices are saved.')?></p>
            <?php elseif ($ready):?><p><?=cxHtml('Ready for the notification worker.')?> <a href="?p=settings#email-updates"><?=cxHtml('Choose my email updates')?></a></p><?php endif;?>
            <?php if (!$paused || $ready):?>
                <?=form('email-settings')?>
                <button class="soft" name="mail_updates" value="<?=$paused?'resume':'pause'?>"><?=cxHtml($paused?'Resume email updates':'Pause email updates')?></button>
                <small><?=cxHtml('This affects pending verification codes and digests. Registration and imported account activation run separately. Messages already being sent may still arrive.')?></small></form>
            <?php endif;?>
        <?php endif;?>
        <details>
            <summary><?=cxHtml('Set up the notification worker')?></summary>
            <ol>
                <li><?=cxHtml('Set')?> <code>CX_NOTIFICATION_MAIL=1</code> <?=cxHtml('for both web and scheduled PHP processes. Use the same private data directory and mail configuration for both.')?></li>
                <li><?=cxHtml('Enable notification email under')?> <a href="?p=tasks"><?=cxHtml('Scheduled tasks')?></a>. <?=cxHtml('This can send real mail. If you run a separate worker instead, schedule')?> <code>php console.php notification-mail</code> <?=cxHtml('every five minutes under the site account. Avoid scheduling both workers.')?></li>
                <li><?=cxHtml('Check the job output for failures. In Account settings, choose your updates and request a code. Enter the code within 15 minutes of dispatch.')?></li>
            </ol>
        </details>
    <?php endif;?>
    </section>
    <?php
}

function emailSettingsPage(): void {
    global $admin,$me;
    ensure($admin,'Administrator access required.',403);
    $override=getenv('CX_MAIL_FROM')!==false;
    $address=mailSenderAddress();
    $valid=activationMailbox($address);
    $name=setting('mail_name');
    $transport=mailTransport();
    $issue=mailTransportIssue($transport);
    $validAdmin=activationMailbox((string)($me['email']??''));
    $ready=mailControlsAllowed() && siteMailReady() && $validAdmin;
    titleBar(cxText('Email settings'),'<a class="btn soft" href="?p=admin">'.cxHtml('Administration').'</a>');
    ?>
    <div class="columns admin"><div class="stack">
    <section class="card pad"><h2><?=cxHtml('Sender identity')?></h2>
    <p><?=cxHtml('Use a sender address authorized by your mail service. It appears on confirmation codes, email updates and test messages.')?></p>
    <?=form('email-settings')?>
    <?php if ($override):?>
    <label><?=cxHtml('Sender email')?><input type="email" disabled value="<?=esc($valid?$address:'')?>"></label>
    <small><?=cxHtml('The server uses')?> <code>CX_MAIL_FROM</code> <?=cxHtml('in place of the saved address. Contact the server operator to change it.')?></small>
    <?php else:?>
    <?=input('mail_from','Sender email',$valid?$address:'','email',254,false)?>
    <?php endif;?>
    <?=input('mail_name','Sender display name',$name,'text',60,false)?>
    <small><?=cxHtml('Leave the name empty to use only the email address.')?></small>
    <?php mailDeliveryControls($transport);?>
    <button class="primary"><?=cxHtml('Save email settings')?></button></form></section>
    <?php CommunityMailDesign::controls();?>
    <section class="card pad"><h2><?=cxHtml('Test delivery')?></h2>
    <p><?=cxHtml('Send a short message to the email address on your administrator account. Save any changes first.')?></p>
    <?php if ($ready):?>
    <?=form('test-email')?><button class="soft"><?=cxHtml('Send test to my administrator email')?></button></form>
    <p class="muted"><?=cxHtml('Up to three tests per hour. Transport acceptance does not guarantee inbox delivery.')?></p>
    <?php elseif (!$validAdmin):?><p class="notice"><?=cxHtml('Your administrator account needs a valid email address to receive the test.')?></p>
    <?php elseif (mailControlsAllowed()):?><p class="notice"><?=cxHtml('Resolve the issues under Mail readiness and save your changes first.')?></p><?php endif;?>
    </section>
    <?php mailUpdateControls();?>
    </div><aside class="stack">
    <section class="card pad"><h2><?=cxHtml('Mail readiness')?></h2>
    <p><?=cxHtml($valid && validMailName($name)?'Sender configured':'Sender missing or invalid')?></p>
    <?php if (!$valid):?><p><?=cxHtml($override?'Correct CX_MAIL_FROM on the server.':'Save a valid sender email address.')?></p><?php endif;?>
    <?php if (!validMailName($name)):?><p><?=cxHtml('Correct the sender display name.')?></p><?php endif;?>
    <p><?=cxHtml(MAIL_METHODS[$transport]??'Unavailable')?></p>
    <p><?=cxHtml($issue?:'Local configuration checks passed. Delivery has not been verified.')?></p>
    <a href="#mail-transport"><?=cxHtml('Delivery method and setup')?></a></section>
    <section id="mail-activation" class="card pad"><h2><?=cxHtml('Account messages')?></h2>
    <p><?=cxHtml(setting('activation')==='email'?'Registration confirmation is selected.':'Registration confirmation is off.')?></p>
    <a href="?p=guard"><?=cxHtml('Registration and approval settings')?></a>
    <p><?=cxHtml(importedActivationEnabled()?'Imported account activation is enabled.':'Imported account activation is off or unavailable.')?></p>
    <?php if (!mailControlsAllowed()):?><small><?=cxHtml('Check the deployment policy before setting up account activation.')?></small>
    <?php else:?>
        <?php if (getenv('CX_IMPORT_ACTIVATION')==='1' && activationReviewGroups()===null):?>
            <p><?=cxHtml('Check the group IDs in CX_ACTIVATION_REVIEW_GROUPS. Each must identify an existing group.')?></p>
        <?php endif;?>
        <details><summary><?=cxHtml('Set up imported account activation')?></summary>
            <p><?=cxHtml('Verify the sender and review staff groups in MIGRATION.md first. Set')?> <code>CX_IMPORT_ACTIVATION=1</code> <?=cxHtml('for both the web server and the scheduled worker.')?></p>
            <p><?=cxHtml('Schedule')?> <code>php console.php activation-mail</code> <?=cxHtml('from the installation folder with the same private database and mail settings. Run it every minute so requested codes arrive before the 15-minute deadline. It can send real mail.')?></p>
        </details>
    <?php endif;?></section>
    </aside></div>
    <?php
}
