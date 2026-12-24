<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/tests.php';
require_once __DIR__.'/AdminImports.php';
require_once __DIR__.'/Actions.php';
require_once __DIR__.'/Views.php';
require_once __DIR__.'/Appearance.php';
require_once __DIR__.'/Commerce.php';
require_once __DIR__.'/Editor.php';
require_once __DIR__.'/Privacy.php';
if (!function_exists('param')) {
    function param(string $key,string $fallback=''): string {return $_GET[$key]??$fallback;}
}

function completeMigrationTests(string $root):void {
    global $db,$me,$admin;
    $before=[$db??null,$me??null,$admin??null,$_SESSION??null,$_POST,$_SERVER['REQUEST_METHOD']??null];
    $environment=['CX_DATA'=>getenv('CX_DATA'),'CX_DB_DRIVER'=>getenv('CX_DB_DRIVER')];
    try {
        foreach ([4,5] as $v) completeMigrationFixture($root,$v);
    } finally {
        [$db,$me,$admin,$_SESSION,$_POST,$_SERVER['REQUEST_METHOD']]=$before;
        foreach ($environment as $key=>$value) putenv($value===false?$key:"$key=$value");
    }
}

function completeMigrationFixture(string $root,int $v):void {
    global $db,$me,$admin;
    $base="$root/full$v";
    mkdir($base.'/import-inbox',0700,true);
    putenv('CX_DATA='.$base);putenv('CX_DB_DRIVER=sqlite');
    $db=connect(true);
    add('users',['name'=>'Installer','email'=>'owner@example.test','joined'=>1,'role'=>'admin','password'=>passwordFor(bin2hex(random_bytes(16)))]);
    configure('registration','closed');
    $secret=bin2hex(random_bytes(15));$hash=password_hash($secret,PASSWORD_BCRYPT,['cost'=>10]);
    $classic='$2a$'.substr($hash,4);
    $alphabet='./ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    $salt=substr($classic,7,22);
    $legacy=substr($salt,0,21).$alphabet[strpos($alphabet,$salt[21])+1];
    $different=($salt[0]==='.'?'/':'.').substr($salt,1);
    $logo=base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="40" height="25"><path d="M2 3h10"/></svg>');
    $sql=sqlFixture($v,'demo_').<<<SQL
INSERT INTO demo_core_applications(app_directory,app_version,app_enabled,app_disabled_groups) VALUES('nexus','$v.0',1,NULL);
INSERT INTO demo_core_sys_conf_settings(conf_key,conf_default,conf_value) VALUES ('nexus_store_online','1',''),('nexus_store_access','',''),('nexus_currency','USD','{"GBP":[],"USD":[1]}');
INSERT INTO demo_nexus_paymethods(m_id,m_active,m_gateway,m_countries,m_settings) VALUES(7,1,'Stripe','*','secret-placeholder');
INSERT INTO demo_nexus_package_groups(pg_id,pg_name,pg_parent) VALUES(4,'Ways to help',0),(5,'nexus_pgroup_5',0);
INSERT INTO demo_core_sys_lang_words(lang_id,word_key,word_custom) VALUES (1,'nexus_pgroup_5','Patrons & sponsors');
INSERT INTO demo_nexus_packages(p_id,p_type,p_store,p_member_groups,p_group,p_name,p_desc,p_base_price,p_methods,p_stock,p_tax,p_renew_options) VALUES
(2,'product',1,'*',4,'Annual gift','<p>For twelve months</p>','{"GBP":20,"USD":21}','7',-1,0,'[{"cost":{"GBP":20,"USD":21},"term":1,"unit":"y","add":false}]'),
(18,'product',1,'*',4,'Lifetime gift','<p>First benefit</p><p>Second benefit</p>','{"GBP":40,"USD":41}','7',-1,0,''),
(21,'product',0,'*',4,'Invisible','x','{"GBP":80}','7',-1,0,''),
(22,'product',1,'3',4,'Members only','x','{"GBP":80}','7',-1,0,''),
(23,'product',1,'*',4,'Unknown billing','x','{"GBP":80}','7',-1,0,'1'),
(24,'product',1,'*',4,'Different price','x','{"GBP":80}','7',-1,0,'[{"cost":{"GBP":20},"term":1,"unit":"y"}]'),
(25,'product',1,'*',4,'Restricted method','x','{"GBP":80}','8',-1,0,''),
(26,'product',1,'*',5,'Monthly pledge','Monthly support','{"GBP":5}','7',-1,0,'[{"cost":{"GBP":5},"term":1,"unit":"m","add":false}]');
INSERT INTO demo_core_menu(id,app,extension,permissions,config,parent,position) VALUES (71,'core','CustomItem','*','{"menu_custom_item_url":"app=nexus&module=store&controller=store&cat=4"}',0,1);
INSERT INTO demo_core_sys_lang_words(lang_id,word_key,word_default) VALUES (1,'menu_item_71','Donate');
INSERT INTO demo_core_sys_conf_settings(conf_key,conf_default,conf_value) VALUES ('privacy_type','internal','');
INSERT INTO demo_core_sys_lang_words(lang_id,word_key,word_custom) VALUES(1,'privacy_text_value','<h2>Our policy</h2><p>Details <a href="https://example.test/privacy">here</a></p><script>unsafe()</script>');
INSERT INTO demo_core_groups (g_id,g_name,g_view_board,g_use_search,g_hide_from_list) VALUES (2,'Public',1,1,0),(8,'Readers+',1,1,0),(9,'Moderators',1,1,1),(10,'Administrators',1,1,0);
INSERT INTO demo_core_members (member_id,name,email,member_group_id,joined,members_pass_hash,temp_ban,restrict_post,mfa_details) VALUES
(21,'Eligible','member@example.test',8,1251000000,'$hash',0,0,'{}'),
(22,'Unverified','unconfirmed@example.test',8,1251000000,'$hash',0,0,'{}'),
(23,'MFA','mfa@example.test',8,1251000000,'$hash',0,0,'{"test":1}'),
(24,'Staff','staff@example.test',9,1251000000,'$hash',0,0,'{}'),
(25,'Banned','banned@example.test',8,1251000000,'$hash',-1,0,'{}');
INSERT INTO demo_core_members (member_id,name,email,member_group_id,joined,members_pass_hash,members_pass_salt,temp_ban,restrict_post,mfa_details) VALUES
(26,'Original','past@example.test',8,1251000000,'$classic','$legacy',0,0,'{}'),
(27,'Mismatch','other@example.test',8,1251000000,'$classic','$different',0,0,'{}'),
(28,'Restricted','locked@example.test',8,1251000000,'$classic','$salt',-1,0,'{}');
INSERT INTO demo_core_admin_permission_rows (row_id,row_id_type,row_perm_cache) VALUES(10,'group','*');
INSERT INTO demo_core_members (member_id,name,email,member_group_id,joined,members_pass_hash,temp_ban,restrict_post,mfa_details)
VALUES (29,'Owner','owner@example.test',10,1251000000,'$hash',0,0,'{}');
INSERT INTO demo_core_moderators (id,type,perms) VALUES(9,'g','*');
INSERT INTO demo_core_validating (member_id,new_reg) VALUES (22,1);
INSERT INTO demo_core_members_logins(member_id,member_timestamp) VALUES (21,1641000000),(21,1650000000),(21,99999999999),(29,1640000000);
INSERT INTO demo_core_themes(set_id,set_name,set_is_default,set_custom_css,set_custom_header,set_css_variables)
VALUES (44,'',1,'body{--test-logo:url("data:image/svg+xml;base64,$logo");--test-banner:url("data:image/svg+xml;base64,$logo");--test-title:#eee;--test-ink:#081020;--test-surface:#101928;--test-copy:#ffffff;--test-blue:#aaccee;--test-orange:#ffcc55;}',
'<style>.ipsLogo .ipsLogo__text:has(.ipsLogo__name)::after { content: "Founded 1998"; display: block; }</style><a href="javascript:alert(1)">Help fund unsafe</a><a href="https://example.test/forums/store/category/4-projects/">♥ Help fund Tools &amp; Updates</a><a href="https://example.test/forums/store/product/18-gift/">Donate once</a><a href="https://example.test/forums/store/product/2-yearly/">Donate yearly</a><a href="https://example.test/">Project</a>
<a href="https://EXAMPLE.test">Duplicate</a><a href="https://tools.example.test/" aria-label="Tools">↗</a>
<a href="https://studio.example.test/"><img src="local-logo.svg" alt="Studio &amp; Co"></a><a href="https://extra.example.test/">Fourth site</a>',
'{"set__i-default-scheme":"dark"}');
INSERT INTO demo_core_sys_lang_words(lang_id,word_key,word_default) VALUES(1,'core_theme_set_title_44','Night Sky');
INSERT INTO demo_downloads_downloads(dfid,dtime,dmid) VALUES(1,1641000000,21),(1,1641000010,0),(1,1641000020,987654);
INSERT INTO demo_downloads_files(file_id,file_cat,file_name,file_open,file_purchasable,file_cost,file_nexus,file_renewal_term,file_renewal_price,file_published) VALUES
(2,1,'Free file',1,1,NULL,NULL,0,'{"GBP":{"amount":"0","currency":"GBP"}}',1450000000);
INSERT INTO demo_downloads_categories(cid,cname,copen,cclub_id,cparent) VALUES(2,'Public',1,NULL,0);
INSERT INTO demo_core_permission_index(perm_type,app,perm_type_id,perm_view,perm_2,perm_3,perm_4,perm_5,perm_6,perm_7,owner_only,friend_only,authorized_users)
VALUES('category','downloads',2,'*','*','*',',8,','*','*',NULL,0,0,NULL);
INSERT INTO demo_downloads_files(file_id,file_cat,file_name,file_open,file_submitted) VALUES(3,2,'Package',1,1450000000);
INSERT INTO demo_downloads_comments(comment_id,comment_fid,comment_mid,comment_date,comment_text,comment_open,comment_is_anon) VALUES
(40,3,21,1641000000,'<p>Is this available?</p>',1,0),
(41,3,29,1641000100,'<p>Still in development.</p>',1,0),
(42,3,29,1641000200,'<p>Private byline</p>',1,1),
(43,3,1,1641000300,'<p>No corresponding member</p>',1,0);
INSERT INTO demo_downloads_reviews(review_id,review_fid,review_mid,review_author_name,review_date,review_rating,review_text,review_approved) VALUES
(31,3,21,'Eligible',1641000010,5,'<p>Top</p><p>&nbsp;</p><p>Bottom<br>End</p>',1),
(32,3,21,'Other name',1641000011,4,'Private',1);
INSERT INTO demo_downloads_reviews(review_id,review_fid,review_mid,review_author_name,review_date,review_rating,review_text,review_approved,review_is_anon) VALUES
(33,3,21,'Eligible',1641000012,5,'Private',1,1);
SQL;
    $name='full.sql'.($v===4?'.gz':'');
    file_put_contents($base.'/import-inbox/'.$name,$v===4?gzencode($sql):$sql);
    // Use the same choices and state checks as an administrator in the wizard.
    $admin=true;
    $_SERVER['REQUEST_METHOD']='POST';
    $_SESSION=['uid'=>1,'version'=>1,'csrf'=>bin2hex(random_bytes(32))];
    $csrf=['csrf'=>$_SESSION['csrf']];
    $_POST=$csrf+['backup'=>$name,'platform'=>'auto','file_source'=>'later','invision_full'=>'on',
        'invision_packages'=>'on','invision_accounts'=>'on','invision_staff'=>'on','invision_readers'=>'on'];
    $request=AdminImport::request('import-preview');
    $first=AdminImport::execute($request);
    check($first['platform']==='invision'.$v && $first['prefix']==='demo_','detect product and prefix');
    check($first['ownerConflict']['id']===29 && empty($first['extras']['owner']),'owner choice required');
    $_POST=$csrf+['ticket'=>$first['ticket'],'digest'=>$first['digest'],'confirm'=>'on'];
    $_SESSION['forum_import']=$first;
    rejects(fn()=>AdminImport::request('import-apply'),'Choose what to do');
    $_POST+=['owner_review'=>'1','owner_choice'=>'source'];
    $_SESSION['forum_import']=$first;
    $_SESSION['forum_import']['options']['staff']=false;
    rejects(fn()=>AdminImport::request('import-preview'),'requires a full migration');
    $_SESSION['forum_import']=$first;
    $_POST['owner_choice']=$v===5?'source':'link';
    $state=AdminImport::execute(AdminImport::request('import-preview'));
    check(AdminImport::ready() && value('SELECT COUNT(*) FROM users')===1,'rollback all modules');
    check(!str_contains(json_encode($state),$hash),'no credentials in preview');
    $_SESSION['forum_import']=$state;
    $_POST=$csrf+['ticket'=>$state['ticket'],'digest'=>$state['digest'],'confirm'=>'on'];
    $q=AdminImport::request('import-apply');
    $tampered=$q;
    $tampered['options']['packages']=false;
    rejects(fn()=>AdminImport::execute($tampered),'changed');
    check(AdminImport::ready(),'changed choices leave a blank installation');
    AdminImport::execute($q);
    require_once __DIR__.'/LoginIdentity.php';
    check(hasDirectImportedSignIns(),'Completed Invision import uses the regular sign-in form');
    check(setting('layout')==='midnight' && setting('art_banner') && setting('art_logo'),'default custom theme');
    check(setting('strapline')==='Founded 1998','logo caption imported beside custom image');
    $rule='.ipsLogo__text::after{content:"Founded 1998"}';
    check(ThemeBackup::logoCaption($rule,'')==='Founded 1998','caption in stylesheet');
    foreach (['<style>.other::after{content:"Unrelated"}</style>','<style>.ipsLogo__text::after{content:url(https://example.test/);}</style>',
        '<style>.ipsLogo__text::after{content:"<img>"} </style>','<script><style>'.$rule.'</style></script>',
        '<style>'.$rule.'.ipsLogo__text::after{content:"Other"}</style>'] as $bad)
        check(ThemeBackup::logoCaption('',$bad)==='','ignore untrusted or conflicting caption');
    check(setting('support')==='Help fund Tools & Updates' &&
        setting('support_page_url')==='https://example.test/forums/store/category/4-projects/','separate heading link');
    check(setting('support_url')==='https://example.test/forums/store/product/18-gift/' &&
        setting('annual_url')==='https://example.test/forums/store/product/2-yearly/','header links');
    check(setting('product')==='Project' && setting('product_url')==='https://example.test/' &&
        setting('second')==='Tools' && setting('second_url')==='https://tools.example.test/' &&
        setting('third')==='Studio & Co' && setting('third_url')==='https://studio.example.test/',
        'three distinct header links preserve order, accessible names and original destinations');
    $product='<a href="https://docs.example.test/" title="Docs"></a>';
    foreach (['<nav aria-label="Products">','<div class="theme product-links">'] as $open) {
        $strip='<a href="https://other.example.test/">Unrelated</a>'.$open.$product;
        check(ThemeBackup::headerLinks($strip)===['product'=>'Docs','product_url'=>'https://docs.example.test/'],
            'a clearly marked product strip can stand alone');
    }
    check(ThemeBackup::headerLinks('<nav>'.$product.'</nav>')===[],'ordinary navigation is not a product strip');
    foreach (['http://example.test/','https://example.test/account','https://example.test/?x=1',
        'https://example.test/#fragment','https://user@example.test/','javascript:alert(1)'] as $bad)
        check(!ThemeBackup::headerLinks('<div class="product-bar"><a href="'.$bad.'" aria-label="Invalid"></a></div>'),
            'untrusted or non-root product destinations stay out of the header');
    foreach (['<script>'.$product.'</script>','<template>'.$product.'</template>','<!--'.$product.'-->',
        '<div hidden>'.$product.'</div>','<div aria-hidden="true">'.$product.'</div>',
        '<a href="https://example.test/" title="&lt;img&gt;"></a>'] as $bad)
        check(!ThemeBackup::headerLinks('<div class="brand-links">'.$bad.'</div>'),'only plain visible product links are eligible');
    check(value('SELECT name FROM themes WHERE enabled=1')==='Night Sky','localized theme');
    check(!value("SELECT 1 FROM theme_fields WHERE value LIKE '%javascript:%'"),'unsafe header omitted');
    check(value("SELECT COUNT(*) FROM downloads WHERE paid=0 AND hidden=0")===3,'free listings');
    check(setting('download_history_import')!=='','daily totals');
    $notice=privacyNoticeBody();
    check(str_contains($notice,'Our policy') && str_contains($notice,'href="https://example.test/privacy"') &&
        !str_contains($notice,'unsafe') && !str_contains($notice,'Information collected'),'only the imported notice with safe links');
    check((int)value("SELECT last_login FROM users WHERE name='Eligible'")===1650000000 &&
        (int)value('SELECT last_login FROM users WHERE id=1')===1640000000,'latest valid login for members and owner');
    check((int)value("SELECT COUNT(*) FROM feedback WHERE kind='review' AND anonymous=0")===1 &&
        value("SELECT u.name FROM feedback f JOIN users u ON u.id=f.author WHERE f.source_id=31 AND f.anonymous=0")==='Eligible','review byline matches source name and ID');
    $reviewText=value("SELECT body FROM feedback WHERE source_id=31");
    check(value("SELECT author FROM feedback WHERE source_id=41 AND anonymous=0")===1
        && value("SELECT COUNT(*) FROM feedback WHERE source_id IN (42,43) AND author IS NULL")===2,
        'linked owner comments use the verified mapping, never an anonymous or numerically matching member');
    check(!value('SELECT COUNT(*) FROM feedback_replies'),'flat source comments stay unlinked');
    atomic(static function() {
        query("UPDATE feedback SET author=NULL WHERE source_id=41");
        check(restoreLinkedCommentAuthors()===1 && value('SELECT author FROM feedback WHERE source_id=41')===1
            && restoreLinkedCommentAuthors()===0,'repair an older import once, using the original installer mapping');
    },true);
    check(bodyHtml($reviewText,paragraphs:true)==='<p>Top</p><p>Bottom<br>End</p>','paragraph rhythm and explicit line break');
    check(importedReviewByline(null,'Eligible',true) && !importedReviewByline(null,'Eligible') &&
        !importedReviewByline('Anonymous','Eligible',true),'empty byline only when the source uses member references');
    check(setting('download_reader_history')==='all' && (int)value('SELECT COUNT(*) FROM download_receipts')===1
        && value('SELECT name FROM users JOIN download_receipts ON users.id=reader_id')==='Eligible','exact source member only');
    ob_start();fileReaders((int)value('SELECT listing FROM download_receipts'));$history=ob_get_clean();
    check(str_contains($history,'Eligible') && str_contains($history,'2 guest or unlinked'),'member and anonymous counts');
    check(setting('commerce_access')==='public' && setting('billing_enabled')==='1','public store and new enrollment restored');
    $info=importedDonationInfo();
    check(($info['category']??0)===4,'store category reference');
    check(supportHeadingLink(setting('support_page_url'),null,false)==='' &&
        supportHeadingLink(setting('support_page_url'),['category'=>40],true)==='','disabled and mismatched category links stay closed');
    check(supportHeadingLink('',null,false)==='' && supportHeadingLink('javascript:alert(1)',$info,true)==='' &&
        supportHeadingLink('https://example.test/help',$info,true)==='https://example.test/help','plain and external labels');
    if (!is_file(__DIR__.'/public/index.php')) child(['build']);
    withServer($base,static function(string $origin) {
        $guest=new TestClient($origin);
        $header=$guest->request();
        $label='<a href="?p=donate"><span aria-hidden="true">♥</span> Help fund Tools &amp; Updates</a>';
        check(str_contains($header,$label) && str_contains($header,'href="?p=donate&amp;id=18"') &&
            str_contains($header,'href="?p=donate&amp;id=2"'),'category heading and independent offer links');
        check(preg_match('~<span class="ribbon-products">(.*?)</span>~s',$header,$strip)
            && preg_match_all('~<a class="product" href="([^"]+)"[^>]*>([^<]+)</a>~',$strip[1],$links)===3
            && $links[1]===['https://example.test/','https://tools.example.test/','https://studio.example.test/']
            && $links[2][2]==='Studio &amp; Co ↗' && !str_contains($header,'extra.example.test'),
            'the live header shows a third escaped product link while respecting the limit');
        $landing=$guest->request('?p=donate');
        check(str_contains($landing,'One-time contribution') && str_contains($landing,'Recurring support'),'both options on the landing page');
        $theme=(int)setting('default_theme');
        query("DELETE FROM theme_fields WHERE theme=? AND name='support_page_url'",[$theme]);
        check(str_contains($guest->request(),$label),'prior import uses a verified mapped button to find the category');
        add('theme_fields',['theme'=>$theme,'name'=>'support_page_url','value'=>setting('support_page_url')]);
    });
    $items=importedStoreListings(4);
    check(count($items)===2 && isset($items[2]['plan'],$items[18]['product']),'only verified offers in category');
    $prior=[$_GET,$GLOBALS['page']??1,$GLOBALS['offset']??0,$GLOBALS['route']??''];
    try {
        $GLOBALS['route']='commerce-products';
        $GLOBALS['page']=1;
        foreach (['all','imports','recurring'] as $filter) {
            $_GET=['filter'=>$filter,'category'=>'Ways to help','q'=>'gift'];
            ob_start();commercePage('commerce-products',0);$catalog=ob_get_clean();
            check(substr_count($catalog,'Annual gift')===1 && str_contains($catalog,'?p=commerce-plans&amp;id='.$items[2]['plan'].'"')
                && str_contains($catalog,'GBP 20.00 every year') && !str_contains($catalog,'commerce-add'),
                'annual gift opens its local plan without a gateway in '.$filter);
            check(str_contains($catalog,'Lifetime gift')===($filter!=='recurring'),'one-time gift filtered separately');
        }
        $_GET=['filter'=>'imports','category'=>'Different group'];
        ob_start();commercePage('commerce-products',0);$catalog=ob_get_clean();
        check(!str_contains($catalog,'Annual gift'),'only the original category matches the imported plan');
        $_GET=['filter'=>'imports','category'=>'Patrons & sponsors'];
        ob_start();commercePage('commerce-products',0);$catalog=ob_get_clean();
        check(str_contains($catalog,'<option value="Patrons &amp; sponsors" selected>') &&
            str_contains($catalog,'Patrons &amp; sponsors · Recurring plan') && str_contains($catalog,'GBP 5.00 every month') &&
            substr_count($catalog,'Monthly pledge')===1 && !str_contains($catalog,'Annual gift'),
            'a plan-only category retains its localized label and remains filterable');
        check(!value('SELECT 1 FROM shop_products WHERE source_id IN (2,26)'),'no one-time product copies of recurring offers');
        atomic(static function() use ($items) {
            $links=json_decode(setting('invision_store'),true,flags:JSON_THROW_ON_ERROR);
            unset($links[2]['category_label'],$links[26]['category_label']);
            configure('invision_store',json_encode($links,JSON_THROW_ON_ERROR));
            $labels=shopImportedPlanCategories();
            check($labels[$items[2]['plan']]==='Ways to help' && $labels[$links[26]['plan']]==='',
                'previous imports can recover a known group but never guess an unknown one');
        },true);
    } finally {
        [$_GET,$GLOBALS['page'],$GLOBALS['offset'],$GLOBALS['route']]=$prior;
    }
    check($items[2]['cadence']==='year' && $items[2]['price']===2000 && $items[18]['stock']===null,'rates and unlimited stock');
    check(importedSupportLink('support_url','https://example.test/forums/store/product/18-gift/',$info)==='?p=donate&id=18'
        && importedSupportLink('annual_url','https://example.test/forums/store/product/2-yearly/',$info)==='?p=donate&id=2'
        && importedSupportLink('annual_url','https://example.test/other/2/',$info)===null,'header routes');
    atomic(static function() use ($info,$items) {
        $urls=['support_url'=>setting('support_url'),'annual_url'=>setting('annual_url')];
        $visible=['support_url'=>'?p=donate&id=18','annual_url'=>'?p=donate&id=2'];
        $closed=['support_url'=>'','annual_url'=>''];
        check(importedSupportLinks($urls,$info)===$visible && !importedSupportLinks($urls,['category'=>40]),
            'buttons stay within their original category');
        configure('billing_enabled','0');
        check(importedSupportLinks($urls,$info)===['support_url'=>$visible['support_url'],'annual_url'=>''],
            'disabled recurring offer does not affect the one-time button');
        configure('billing_enabled','1');
        query("UPDATE shop_products SET access='members' WHERE id=?",[$items[18]['product']]);
        check(importedSupportLinks($urls,$info)===['support_url'=>'','annual_url'=>$visible['annual_url']],
            'a members-only product cannot appear in the public header');
        query("UPDATE shop_products SET access='public',source_id=NULL WHERE id=?",[$items[18]['product']]);
        query('UPDATE billing_plans SET active=0 WHERE id=?',[$items[2]['plan']]);
        check(importedSupportLinks($urls,$info)===$closed,'unlinked products and inactive plans suppress external fallback');
    },true);
    check(!shopGatewayReady($items[18]) && !shopAvailable($items[18],1),'no gateway means no order');
    check(!value('SELECT 1 FROM billing_subscriptions') && !str_contains(setting('invision_store'),'secret-placeholder'),'no mandates or secrets');
    ob_start();donatePage();donatePage(18);donatePage(2);$html=ob_get_clean();
    check(str_contains($html,'First benefit') && str_contains($html,'Second benefit') && str_contains($html,'GBP 20.00 every year')
        && str_contains($html,'USD 41.00') && !str_contains($html,'commerce-add') && !str_contains($html,'Invisible'),'product pages without payment credentials');
    rejects(fn()=>donatePage(22),'unavailable');
    $previousSecure=$GLOBALS['secure']??null;
    $testEnv=['CX_STRIPE_MODE'=>'test','CX_STRIPE_BILLING'=>'1','CX_STRIPE_BASE'=>'https://store.example.test/',
        'CX_STRIPE_TAX'=>'off','CX_STRIPE_SECRET'=>'sk_test_'.bin2hex(random_bytes(16)),'CX_STRIPE_WEBHOOK'=>'whsec_'.bin2hex(random_bytes(16))];
    $saved=[];
    try {
        $GLOBALS['secure']=true;
        foreach ($testEnv as $k=>$vTest) {$saved[$k]=getenv($k);putenv($k.'='.$vTest);}
        $me=one("SELECT * FROM users WHERE name='Eligible'");
        if (extension_loaded('curl')) {
            ob_start();donatePage(18);donatePage(2);$offers=ob_get_clean();
            check(str_contains($offers,'commerce-add') && str_contains($offers,'subscriptions&amp;plan='),'configured checkout and plan review');
        }
    } finally {
        $GLOBALS['secure']=$previousSecure;
        foreach ($saved as $k=>$value) putenv($value===false?$k:$k.'='.$value);
    }
    configure('commerce_access','hidden');
    check(!importedStoreListings(4),'closing the store hides offers');
    configure('commerce_access','public');
    check(value("SELECT COUNT(*) FROM users WHERE password IS NOT NULL")===4,'only eligible accounts');
    check(password_verify($secret,value("SELECT password FROM users WHERE name='Eligible'")),'existing credentials');
    $previous=value("SELECT password FROM users WHERE name='Original'");
    check($previous===$classic && password_verify($secret,$previous),'older bcrypt with duplicated salt');
    check(!password_verify('wrong-'.$secret,$previous),'incorrect password rejected');
    check(!value("SELECT COUNT(*) FROM users WHERE name IN ('Mismatch','Restricted') AND password IS NOT NULL"),'inconsistent metadata and holds');
    check(!str_contains(json_encode($state),$legacy) && !value("SELECT 1 FROM legacy WHERE instr(original,?)",[$legacy]),'no salt copied to portable records');
    check(value("SELECT role FROM users WHERE name='Staff'")==='moderator','verified role');
    check(!value("SELECT 1 FROM legacy WHERE instr(original,?)",[$hash]),'no credentials in portable records');
    check((bool)value("SELECT listed FROM users WHERE name='Eligible'"),'verified directory member');
    check(!value("SELECT listed FROM users WHERE name='Staff'"),'concealed staff group');
    check((bool)password_verify($secret,value('SELECT password FROM users WHERE id=1'))===($v===5),'reviewed owner login choice');
    check(value("SELECT name FROM users WHERE id=1 AND role='admin'")==='Owner','linked owner history');
    $file=(int)value("SELECT id FROM downloads WHERE title='Package'");

    $me=null;check(listingOnly($file),'guest sees listings only');
    $me=one("SELECT id FROM users WHERE name='Eligible'");check(!listingOnly($file),'allowed member can transfer');
    $me=one("SELECT id FROM users WHERE name='Staff'");check(listingOnly($file),'unlisted group cannot transfer');
    $db=$me=null;
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    $root=sys_get_temp_dir().'/cx-full-'.bin2hex(random_bytes(12));
    mkdir($root,0700);
    try {completeMigrationTests($root);echo "PASS $checks complete migration checks\n";}
    finally {$db=null;clearTestDir($root);}
}
