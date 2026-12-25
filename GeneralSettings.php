<?php
declare(strict_types=1);
require_once __DIR__.'/Seo.php';
require_once __DIR__.'/LoginIdentity.php';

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
    $date=(new DateTimeImmutable('@'.($stamp??time())))->setTimezone(siteZone());
    return class_exists(UiLanguage::class,false)?UiLanguage::date($date,$format):$date->format($format);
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
    throw new Problem(setting('maintenance_text')?:cxText('The community is temporarily closed for maintenance. Please try again later.'),503);
}

function saveGeneralSettings(int $actor): string {
    require_once __DIR__.'/StructuredSeo.php';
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
    // Older forms omit this field. Only a change needs the administrator access check.
    if (array_key_exists('login_identity',$_POST)) {
        $mode=$_POST['login_identity'];
        if ($mode!==loginIdentityMode()) $values['login_identity']=validateLoginIdentityMode(is_string($mode)?$mode:'');
    }
    if (array_key_exists('topic_lock_days',$_POST))
        $values['topic_lock_days']=TopicLocks::validateDays(field('topic_lock_days',10));
    if (isset($_POST['seo_url'])) $values['seo_url']=seoBase(field('seo_url',512,false));
    if (isset($_POST['seo_description'])) $values['seo_description']=field('seo_description',160,false);
    foreach (['seo_structured'=>StructuredSeo::MODES,'seo_snippets'=>StructuredSeo::SNIPPETS] as $field=>$choices) {
        if (!array_key_exists($field,$_POST)) continue;
        ensure(is_string($_POST[$field]) && isset($choices[$_POST[$field]]),'Choose a search visibility option.');
        $values[$field]=$_POST[$field];
    }
    if (isset($_POST['rss_title'])) $values['rss_title']=field('rss_title',100,false);
    if (isset($_POST['rss_count'])) {
        $count=field('rss_count',3);
        ensure(preg_match('/^(?:[1-9][0-9]?|100)$/D',$count),'Choose between 1 and 100 topics per RSS feed.');
        $values['rss_count']=$count;
    }
    if (isset($_POST['oauth_form'])) $values+=SocialLogin::settings($values['seo_url']??seoSiteUrl());
    if (isset($_POST['social_form'])) $values['social_links']=SocialLinks::fromForm();
    $changed=[];
    foreach ($values as $key=>$value) {
        if (setting($key)===$value) continue;
        configure($key,$value);
        $changed[]=str_replace('_',' ',$key);
    }
    saveOnlinePolicy();
    if ($changed) audit($actor,'Updated community settings · '.implode(', ',$changed));
    $_SESSION['notice']='General settings saved.';
    return '?p=general';
}

function generalSettingsPage(): void {
    require_once __DIR__.'/StructuredSeo.php';
    global $admin;
    ensure($admin,'Administrator access required.',403);
    titleBar(cxText('General settings'),'<a class="btn soft" href="?p=admin">'.cxHtml('Administration').'</a>');
    $sizes=array_combine(TOPIC_SIZES,TOPIC_SIZES);
    $windows=array_combine(ONLINE_WINDOWS,array_map(fn($n)=>cxText('{count} minutes',['count'=>$n]),ONLINE_WINDOWS));
    ?><div class="columns admin"><div>
    <?=form('general-settings',0,'stack')?>
    <section class="card pad stack">
        <h2><?=cxHtml('Forum display')?></h2>
        <label><?=cxHtml('Community time zone')?><select name="zone"><?=options(eventZones(),siteZone()->getName())?></select></label>
        <small><?=cxHtml('Local time here is {time}. Existing events keep their original time zones.',['time'=>siteDate('M j, Y · H:i')])?></small>
        <label><?=cxHtml('Posts per topic page')?><select name="posts_per_page"><?=options($sizes,postsPerPage())?></select></label>
        <small><?=cxHtml('Changing this moves replies between pages. Permanent post links still find the right reply.')?></small>
        <label><?=cxHtml('Count a member as online for')?><select name="online_minutes"><?=options($windows,onlineMinutes())?></select></label>
        <?php onlineAdminField();?>
        <?=input('announcement','Community announcement',setting('announcement'),'text',240,false)?>
        <small><?=cxHtml('Shown to everyone. Clear the text to remove the announcement.')?></small>
    </section>
    <section class="card pad stack" id="topic-locks">
        <h2><?=cxHtml('Auto-lock topics')?></h2>
        <label><?=cxHtml('Days without a new post')?><input type="number" name="topic_lock_days" min="0" max="3650" value="<?=TopicLocks::days()?>" required></label>
        <small><?=cxHtml('Use 0 to turn this off. Existing topics are included. A new visible reply restarts the timer.')?></small>
    </section>
    <section class="card pad stack">
        <h2><?=cxHtml('Sign in')?></h2>
        <label><?=cxHtml('Sign in with')?><select name="login_identity" required><?=options(array_map('cxText',loginIdentityChoices()),loginIdentityMode())?></select></label>
        <small><?=cxHtml('Members use their display name as their username. Registration and password resets still use email.')?></small>
    </section>
    <section class="card pad stack">
        <h2><?=cxHtml('Friendly URLs')?></h2>
        <p><?=cxHtml('Installation path')?> <code><?=esc(FriendlyUrls::installationPath($_SERVER))?></code></p>
        <p><?=cxHtml('Download the rules for your web server. CommunityEx leaves installation to the server operator. Keep readable links off until the routing test passes.')?></p>
        <div class="tools">
            <a class="btn soft" href="?p=general&amp;routing=apache" download><?=cxHtml('Download Apache .htaccess')?></a>
            <a class="btn soft" href="?p=general&amp;routing=nginx" download><?=cxHtml('Download Nginx configuration')?></a>
        </div>
        <details class="stack">
            <summary><?=cxHtml('How to install the rules')?></summary>
            <p><?=cxHtml('Back up the current configuration. Serve only the public directory, keep access restrictions and verify that index.php already runs through PHP.')?></p>
            <p><strong>Apache 2.4</strong> · <?=cxHtml('Enable mod_rewrite and allow rewrite rules for this directory. Merge the download into public/.htaccess. If the file is new, rename the download to .htaccess.')?></p>
            <p><strong>Nginx</strong> · <?=cxHtml('Merge try_files into the matching location in the HTTPS server configuration. Keep a single location for this path. Validate with nginx -t before reloading.')?></p>
            <small><?=cxHtml('The built-in PHP development server uses router.php instead. See URLS.md for server examples and recovery steps.')?></small>
        </details>
        <p><?=cxHtml('Open')?> <a href="./forums/" target="_blank" rel="noopener"><?=cxHtml('the forums test page')?></a> <?=cxHtml('before enabling. Look for the message')?> <strong><?=cxHtml('Friendly URL check passed.')?></strong></p>
        <?=box('friendly_urls','Use readable links for forums and topics',setting('friendly_urls')==='1')?>
        <small><?=cxHtml('Existing query links still work. To switch back, open')?> <a href="?p=general">?p=general</a> <?=cxHtml('at your forum root and clear this option.')?></small>
    </section>
    <section class="card pad stack">
        <h2><?=cxHtml('Search engines')?></h2>
        <?=input('seo_url','Public site address',setting('seo_url'),'url',512,false)?>
        <small><?=cxHtml('Use the full HTTPS address including any installation folder, such as')?> <code>https://community.example.org/forum/</code>. <?=cxHtml('Leave blank to disable canonical links, the XML sitemap and RSS.')?></small>
        <label><?=cxHtml('Home page description')?><textarea rows="3" name="seo_description" maxlength="160"><?=esc(setting('seo_description'))?></textarea></label>
        <small><?=cxHtml('Up to 160 characters. Leave blank to use the welcome text.')?></small>
        <label><?=cxHtml('Structured data for search')?>
            <select name="seo_structured"><?=options(array_map('cxText',StructuredSeo::MODES),setting('seo_structured','off'))?></select>
        </label>
        <small><?=cxHtml('Discussion markup can include public post text and listed authors on the first page. It requires a public HTTPS site address. Private forums remain excluded.')?></small>
        <label><?=cxHtml('Search previews')?>
            <select name="seo_snippets"><?=options(array_map('cxText',StructuredSeo::SNIPPETS),setting('seo_snippets','default'))?></select>
        </label>
        <small><?=cxHtml('Short and disabled previews omit discussion text from structured data. Search providers decide how to display results.')?></small>
        <p><a href="?p=crawlers"><?=cxHtml('Search and AI crawler preferences')?></a> · <?=cxHtml('Prepare rules for ChatGPT search, GPTBot and Google-Extended.')?></p>
        <p><?=cxHtml('The sitemap lists the home page, public forums, topics with visible posts and published public pages. Sitemaps and RSS feeds close during maintenance and in restricted mode.')?></p>
        <?php if (($base=seoSiteUrl())!=='' && !Assurance::restricted() && !maintenanceActive()):?>
            <a href="?p=sitemap" target="_blank" rel="noopener"><?=cxHtml('View XML sitemap')?></a>
            <small><?=cxHtml('Submit this address to your search engine after checking the links.')?></small>
            <code><?=esc($base.'?p=sitemap')?></code>
        <?php endif;?>
    </section>
    <?php SocialLogin::admin();SocialLinks::settings();?>
    <section class="card pad stack">
        <h2><?=cxHtml('RSS feeds')?></h2>
        <?=input('rss_title','Feed title',setting('rss_title'),'text',100,false)?>
        <small><?=cxHtml('Leave blank to use the community name. Each public forum has its own RSS link with the forum name added to this title.')?></small>
        <label><?=cxHtml('Latest topics per feed')?><input name="rss_count" type="number" min="1" max="100" value="<?=seoFeedLimit()?>" required></label>
        <small><?=cxHtml('Feeds include public topic titles, links and dates. Category feeds include the public forums beneath that category.')?></small>
        <?php if ($base!=='' && !Assurance::restricted() && !maintenanceActive()):?>
            <a href="?p=rss" target="_blank" rel="noopener"><?=cxHtml('View RSS feed')?></a>
            <code><?=esc($base.'?p=rss')?></code>
        <?php elseif ($base===''):?>
            <small><?=cxHtml('Set the public site address above to enable RSS feeds.')?></small>
        <?php endif;?>
    </section>
    <section class="card pad stack">
        <h2><?=cxHtml('Maintenance')?></h2>
        <?=box('maintenance','Close the forum to visitors and members',maintenanceActive())?>
        <small><?=cxHtml('Only administrators will have access. The sign-in page remains available. Registration settings are preserved.')?></small>
        <?=input('maintenance_text','Public maintenance message',setting('maintenance_text'),'text',240,false)?>
    </section>
    <div><button class="primary"><?=cxHtml('Save general settings')?></button></div></form></div>
    <aside class="stack">
    <section class="card pad stack">
        <h2><?=cxHtml('Member access')?></h2>
        <p><?=cxHtml(setting('registration','closed')==='open'?'Registration is open.':'Registration is closed.')?> <?=cxHtml(ACTIVATION[activationMode()]??'Review registration settings')?>.</p>
        <a href="?p=guard"><?=cxHtml('Registration and spam filters')?></a>
        <a href="?p=email"><?=cxHtml('Email settings')?></a>
        <a href="?p=storage"><?=cxHtml('Storage and upload types')?></a>
    </section>
    <section class="card pad stack">
        <h2><?=cxHtml('Site management')?></h2>
        <a href="?p=admin"><?=cxHtml('Site name, welcome text and boards')?></a>
        <a href="?p=appearance"><?=cxHtml('Themes and artwork')?></a>
        <a href="?p=menus"><?=cxHtml('Navigation menus')?></a>
        <a href="?p=imports"><?=cxHtml('Import forums')?></a>
    </section></aside></div><?php
}
