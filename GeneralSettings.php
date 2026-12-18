<?php
declare(strict_types=1);

const TOPIC_SIZES=[10,20,30,50];
const ONLINE_WINDOWS=[5,15,30,60];

// Each request gets one consistent display zone. Keep stored times in UTC,
// including the absolute timestamps used for expiry and access decisions.
function siteZone(): DateTimeZone {
    static $zone;
    if (!$zone) {
        $name=setting('zone','UTC');
        $zone=new DateTimeZone(isset(eventZones()[$name])?$name:'UTC');
    }
    return $zone;
}
function siteDate(string $format,?int $stamp=null): string {
    return (new DateTimeImmutable('@'.($stamp??time())))->setTimezone(siteZone())->format($format);
}
function postsPerPage(): int {
    $size=(int)setting('posts_per_page',(string)PAGE);
    return in_array($size,TOPIC_SIZES,true)?$size:PAGE;
}
function onlineMinutes(): int {
    $minutes=(int)setting('online_minutes','15');
    return in_array($minutes,ONLINE_WINDOWS,true)?$minutes:15;
}
function maintenanceActive(): bool {
    return setting('maintenance')==='1';
}
function maintenanceGate(string $name,bool $write=false): void {
    global $admin;
    if ($admin || !maintenanceActive()) return;
    // A query string cannot turn a protected write into a login request.
    if (in_array($name,$write?['login','second','logout']:['login','second','privacy'],true)) return;
    header('Retry-After: 600');
    throw new Problem(setting('maintenance_text')?:'The community is temporarily closed for maintenance. Please try again later.',503);
}

function saveGeneralSettings(int $actor): string {
    $zone=field('zone',80);
    $size=field('posts_per_page',2);
    $minutes=field('online_minutes',2);
    ensure(isset(eventZones()[$zone]),'Select a time zone from the list.');
    ensure(in_array($size,array_map('strval',TOPIC_SIZES),true),'Choose a supported number of posts.');
    ensure(in_array($minutes,array_map('strval',ONLINE_WINDOWS),true),'Choose a supported activity window.');
    $values=[
        'zone'=>$zone,'posts_per_page'=>$size,'online_minutes'=>$minutes,
        'maintenance_text'=>field('maintenance_text',240,false),
        'announcement'=>field('announcement',240,false),
        'maintenance'=>isset($_POST['maintenance'])?'1':'0',
        'friendly_urls'=>isset($_POST['friendly_urls'])?'1':'0'
    ];
    $changed=[];
    foreach ($values as $key=>$value) {
        if (setting($key)===$value) continue;
        configure($key,$value);
        $changed[]=str_replace('_',' ',$key);
    }
    if ($changed) audit($actor,'Updated community settings · '.implode(', ',$changed));
    $_SESSION['notice']='General settings saved.';
    return '?p=general';
}

function generalSettingsPage(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    titleBar('General settings','<a class="btn soft" href="?p=admin">Administration</a>');
    $sizes=array_combine(TOPIC_SIZES,TOPIC_SIZES);
    $windows=array_combine(ONLINE_WINDOWS,array_map(fn($n)=>"$n minutes",ONLINE_WINDOWS));
    ?><div class="columns admin"><div>
    <?=form('general-settings',0,'stack')?>
    <section class="card pad stack">
        <h2>Forum display</h2>
        <label>Community time zone<select name="zone"><?=options(eventZones(),siteZone()->getName())?></select></label>
        <small>Local time here is <?=esc(siteDate('M j, Y · H:i'))?>. Existing events keep their original time zones.</small>
        <label>Posts per topic page<select name="posts_per_page"><?=options($sizes,postsPerPage())?></select></label>
        <small>Changing this moves replies between pages. Permanent post links still find the right reply.</small>
        <label>Count a member as online for<select name="online_minutes"><?=options($windows,onlineMinutes())?></select></label>
        <?=input('announcement','Community announcement',setting('announcement'),'text',240,false)?>
        <small>Shown to everyone. Clear the text to remove the announcement.</small>
    </section>
    <section class="card pad stack">
        <h2>Friendly URLs</h2>
        <?=box('friendly_urls','Use readable links for forums and topics',setting('friendly_urls')==='1')?>
        <p>Check that your server routes <a href="./forums/" target="_blank" rel="noopener">the forums test page</a> to this site before enabling. See URLS.md for setup.</p>
        <small>Existing query links still work. To switch back, open <a href="?p=general">?p=general</a> at your forum root and clear this option.</small>
    </section>
    <section class="card pad stack">
        <h2>Maintenance</h2>
        <?=box('maintenance','Close the forum to visitors and members',maintenanceActive())?>
        <small>Only administrators will have access. The sign-in page remains available. Registration settings are preserved.</small>
        <?=input('maintenance_text','Public maintenance message',setting('maintenance_text'),'text',240,false)?>
    </section>
    <div><button class="primary">Save general settings</button></div></form></div>
    <aside class="stack">
    <section class="card pad stack">
        <h2>Member access</h2>
        <p>Registration is <?=esc(setting('registration','closed'))?>. <?=esc(ACTIVATION[activationMode()]??'Review registration settings')?>.</p>
        <a href="?p=guard">Registration and spam filters</a>
        <a href="?p=email">Email settings</a>
        <a href="?p=storage">Storage and upload types</a>
    </section>
    <section class="card pad stack">
        <h2>Site management</h2>
        <a href="?p=admin">Site name, welcome text and boards</a>
        <a href="?p=appearance">Themes and artwork</a>
        <a href="?p=menus">Navigation menus</a>
        <a href="?p=imports">Import forums</a>
    </section></aside></div><?php
}
