<?php
declare(strict_types=1);

// Match complete client addresses, independent of the coarser traffic budgets.
// Resolve proxies at the web server. Never use a forwarded header directly.
function blockAddress(string $raw): string {
    $bin=@inet_pton($raw);
    ensure(is_string($bin),'Use a valid IPv4 or IPv6 address.');
    if(strlen($bin)===16 && substr($bin,0,12)===str_repeat("\0",10)."\xff\xff")return substr($bin,12);
    return $bin;
}

function blockNetwork(string $input): array {
    $parts=explode('/',$input);
    $bytes=blockAddress($parts[0]);
    $max=strlen($bytes)*8;
    ensure(count($parts)===1 || (count($parts)===2 && preg_match('/^[1-9][0-9]{0,2}$/D',$parts[1])),'Enter a network with a valid nonzero prefix.');
    $bits=isset($parts[1])?(int)$parts[1]:$max;
    ensure($bits<=$max,'Invalid address prefix length.');
    $mask=str_repeat("\xff",intdiv($bits,8));
    if($bits%8)$mask.=chr((255<<(8-($bits%8)))&255);
    $mask=str_pad($mask,strlen($bytes),"\0");
    $net=$bytes&$mask;
    return [inet_ntop($net).($bits===$max?'':'/'.$bits),$net,$mask];
}

function inBlockedRange(string $raw,string $network): bool {
    $bytes=blockAddress($raw);
    [,$base,$mask]=blockNetwork($network);
    return strlen($base)===strlen($bytes) && ($bytes&$mask)===$base;
}

function checkClientNetwork(): void {
    $client=$_SERVER['REMOTE_ADDR']??'';
    foreach (rows('SELECT network FROM ip_blocks WHERE expires=0 OR expires>?',[time()]) as $record) {
        ensure(!inBlockedRange($client,$record['network']),'Access is unavailable from this network.',403);
    }
}

function controlAction(string $action,int $id): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $uid=member();
    if ($action==='ip-add') {
        $raw=field('network',64);
        [$network]=blockNetwork($raw);
        ensure(!str_contains($raw,'/') || inet_ntop(blockAddress(explode('/',$raw)[0]))===explode('/',$network)[0],
            'Use the base address of the network. Check the host bits before blocking a range.');
        ensure(!inBlockedRange($_SERVER['REMOTE_ADDR']??'',$network),'The network includes your current address.');
        $duration=field('duration',8);
        ensure(in_array($duration,['1','24','168','720','0'],true),'Choose a duration.');
        ensure(isset($_POST['confirm_block']),'Confirm the network block.');
        $now=time();
        query('DELETE FROM ip_blocks WHERE expires>0 AND expires<=?',[$now]);
        ensure((int)value('SELECT COUNT(*) FROM ip_blocks')<256,'Use the web server for larger network lists.');
        ensure(!value('SELECT 1 FROM ip_blocks WHERE network=?',[$network]),'This network is already blocked.',409);
        $id=add('ip_blocks',['network'=>$network,'actor'=>$uid,'created'=>$now,'reason'=>field('reason',160,false),
            'expires'=>$duration==='0'?0:$now+3600*(int)$duration]);
        audit($uid,"Added IP block #$id");
    } elseif ($action==='ip-remove') {
        ensure(query('DELETE FROM ip_blocks WHERE id=?',[$id])->rowCount()===1,'Block is no longer present.',409);
        audit($uid,"Removed IP block #$id");
    } elseif ($action==='embed-settings') {
        foreach(['embed_forum','embed_youtube'] as $key)configure($key,isset($_POST[$key])?'1':'0');
        audit($uid,'Updated embedded content settings');
    } elseif ($action==='ads-settings') {
        ensure(adSenseAvailable(),'Network advertising is unavailable on this installation.',403);
        ensure(getenv('CX_ADSENSE_PUBLISHER')===false,'The server controls the AdSense publisher ID.',403);
        $publisher=$_POST['adsense_publisher']??null;
        ensure(is_string($publisher) && ($publisher==='' || adSensePublisherValid($publisher)),
            'Enter ca-pub- followed by exactly 16 digits or clear the publisher ID.');
        if ($publisher!==setting('adsense_publisher')) {
            configure('adsense_publisher',$publisher);
            audit($uid,$publisher===''?'Cleared AdSense publisher ID':'Updated AdSense publisher ID');
        }
    } else throw new Problem('Unknown setting.',400);
    $_SESSION['notice']='Settings saved.';
    return $action==='ads-settings'?'?p=site-controls#advertising':'?p=site-controls';
}

function advertisingSettings(): void {
    echo '<section class="card pad stack" id="advertising"><h2>Advertising</h2>'.
        '<p>For a direct promotion, <a href="?p=blocks&amp;add=sponsor">create a sponsor block</a>. Google AdSense is optional.</p>';
    if (!adSenseAvailable()) {
        echo '<p>Network advertising is unavailable on restricted installations and hosted demos.</p></section>';
        return;
    }
    $publisher=adSensePublisher();
    $valid=adSensePublisherValid($publisher);
    if (getenv('CX_ADSENSE_PUBLISHER')!==false) {
        echo '<p>The server sets the publisher ID through <code>CX_ADSENSE_PUBLISHER</code>. '.
            ($valid?'Its format is valid.':'It is empty or invalid, so AdSense is off. Update it in the PHP web service environment.').'</p>';
    } else {
        echo form('ads-settings',0,'stack').
            '<label>Google AdSense publisher ID<input name="adsense_publisher" maxlength="23" autocomplete="off" spellcheck="false" pattern="ca-pub-[0-9]{16}" value="'.esc($valid?$publisher:'').'"></label>'.
            '<small>Enter <code>ca-pub-</code> followed by exactly 16 digits. This public ID appears in eligible ads. Clear it to turn off AdSense without deleting your slots.</small>'.
            '<button class="primary">Save advertising settings</button></form>';
    }
    echo '<p><a href="?p=blocks&amp;add=adsense">Add an AdSense slot</a> with its separate 10-digit slot ID. Choose a placement and enable it after testing consent.</p>'.
        '<details><summary>Set up consent and check where ads appear</summary>'.
        '<p>Ask your host to connect a trusted consent manager. The server must set <code>CX_ADS_CONSENT=granted</code> only for each request with verified permission. Remove it on withdrawal. Never set it globally, copy a browser header or share cached pages between visitors.</p>'.
        '<p>Test while signed out on the HTTPS home page or a public forum listing. Ads require a GET request and an active slot. Signed-in visits, Global Privacy Control and Do Not Track suppress ads. See BLOCKS.md for details.</p></details></section>';
}

function siteControlsPage(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    titleBar('IP blocks & embeds');
    echo '<div class="stack"><section class="card pad stack"><h2>Block an address or network</h2>';
    echo '<p>Blocks apply to the forum, including sign-in and member pages. Static assets remain accessible. Confirm trusted proxy settings first. Your current address is <strong>'.esc($_SERVER['REMOTE_ADDR']??'').'</strong>.</p>';
    echo form('ip-add',0,'stack').input('network','IP address or CIDR network','','text',64);
    echo '<small>Examples include 192.0.2.12, 192.0.2.0/24 and 2001:db8::/48. A shared network may affect multiple people.</small>';
    echo '<label>Duration<select name="duration">'.options(['1'=>'1 hour','24'=>'1 day','168'=>'7 days','720'=>'30 days','0'=>'Until removed'],'24').'</select></label>';
    echo input('reason','Staff note (optional)','','text',160,false).box('confirm_block','I checked the network and its effect on other visitors.',false).'<button class="primary">Add block</button></form></section>';
    echo '<section class="card pad stack"><h2>Network rules</h2>';
    $list=rows('SELECT * FROM ip_blocks ORDER BY id DESC');
    if (!$list) echo '<p>No IP addresses are blocked.</p>';
    foreach ($list as $r) {
        $expiry=$r['expires']===0?'Until removed':(($r['expires']<=time()?'Expired · ':'Until ').gmdate('Y-m-d H:i',$r['expires']).' UTC');
        echo '<div class="row stat"><span class="grow"><b>'.esc($r['network']).'</b><br>'.esc($expiry).'<br>'.esc($r['reason']).'</span>'.actionBtn('ip-remove',$r['id'],'Remove').'</div>';
    }
    echo '</section><section class="card pad"><h2>Embedded content</h2>'.form('embed-settings',0,'stack');
    echo box('embed_forum','Show accessible forum topic links as cards',setting('embed_forum','1')==='1');
    echo box('embed_youtube','Offer click-to-load YouTube videos',setting('embed_youtube','0')==='1');
    echo '<p class="muted">Applies to links on their own line in forum posts. External players stay disabled in restricted mode. Use the public site address in General settings to match full forum links.</p><button class="primary">Save embed settings</button></form></section>';
    advertisingSettings();
    echo '</div>';
}
