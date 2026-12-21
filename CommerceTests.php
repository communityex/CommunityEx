<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function commerceFixture(string $site,string $version): void {
    $p=$version==='5'?'demo_':'';
    $sql=<<<SQL
        INSERT INTO {$p}core_applications (app_directory,app_version) VALUES ('nexus','$version.0');
        INSERT INTO {$p}nexus_packages (p_id,p_name,p_desc,p_group,p_stock,p_base_price,p_member_groups,p_store)
            VALUES (12,'nexus_package_12','<p>Handbook</p><script>discard this</script>',3,8,7,'restricted',1),
                (15,'Workshop','Program details',2,-1,NULL,'restricted',0),
                (16,'Excluded subscription','Hidden plan',2,-1,NULL,'restricted',0);
        INSERT INTO {$p}nexus_packages_products (p_id,p_subscription,p_show) VALUES (12,0,1),(15,0,1),(16,1,1);
        INSERT INTO {$p}nexus_package_base_prices (id,GBP,USD,EUR) VALUES (7,'12.3400','13.29','8.123');
        INSERT INTO {$p}nexus_package_groups (pg_id,pg_name,pg_parent) VALUES(3,'nexus_pgroup_3',2),(2,'Reading',0);
        INSERT INTO {$p}core_sys_lang_words (lang_id,word_key,word_default,word_custom)
            VALUES (2,'nexus_package_12','Other label',NULL),(1,'nexus_package_12','Original','Community handbook'),
                (1,'nexus_pgroup_3','Print',NULL),(1,'unrelated','Discard this label',NULL);
        INSERT INTO {$p}unrelated_table (id,details) VALUES (1,'discard unrelated');
        SQL;
    $file=$site.'/catalog'.$version.($p?'.sql.gz':'.sql');
    file_put_contents($file,$p?gzencode($sql):$sql);
    $args=[$version,$file,$p];
    $preview=commerceImportCommand($args);
    check($preview['status']==='preview only' && $preview['products']===2 && $preview['excludedSubscriptionProducts']===1 &&
        $preview['withPriceReferences']===1,'preview projects the selected catalog tables');
    check(!value('SELECT count(*) FROM shop_products') && !setting('commerce_import_digest'),'preview leaves no drafts');
    rejects(fn()=>commerceImportCommand([$version==='4'?'5':'4',$file,$p]),'version mismatch');
    rejects(fn()=>commerceImportCommand([$version,$file,'absent_']),'No catalog products');
    rejects(fn()=>commerceImportCommand([$version,$file,'!']),'table prefix');
    $bad=$site.'/truncated.sql.gz';
    file_put_contents($bad,substr(gzencode($sql),0,-3));
    rejects(fn()=>commerceImportCommand([$version,$bad,$p,'--apply']),'Incomplete gzip');
    $bad=$site.'/duplicate.sql';
    file_put_contents($bad,$sql.$sql);
    rejects(fn()=>commerceImportCommand([$version,$bad,$p,'--apply']),'Duplicate catalog');
    check(!value('SELECT count(*) FROM shop_products'),'invalid apply rolls back');
    $report=commerceImportCommand([...$args,'--apply']);
    check($report['status']==='imported privately' && !str_contains(json_encode($report),'Community handbook'),'report contains totals only');
    rejects(fn()=>commerceImportCommand([...$args,'--apply']),'already imported');
    $products=rows('SELECT * FROM shop_products ORDER BY id');
    check(count($products)===2 && $products[0]['name']==='Community handbook' && $products[0]['category']==='Reading / Print'
        && $products[0]['description']==='Handbook','category, language and text conversion');
    $prices=json_decode($products[0]['source_prices'],true);
    check($prices===['USD'=>1329,'GBP'=>1234] && $products[0]['price']===null && $products[1]['source_plan']===0 &&
        !value('SELECT 1 FROM shop_products WHERE source_id=16'),'only non-recurring products and price hints transfer');
    check(!str_contains(strtolower(json_encode($products)),'discard') && !value("SELECT 1 FROM shop_products WHERE access<>'hidden'")
        && !value('SELECT count(*) FROM shop_orders') && !value('SELECT count(*) FROM shop_memberships'),
        'catalog transfer cannot create history, roles or grants');
}

function commerceTests(string $dir): void {
    global $db;
    require_once __DIR__.'/CommerceImport.php';
    $previous=$db??null;
    $site=$dir.'/store-qa';
    $old=[];
    foreach (['CX_DATA','CX_HTTPS','CX_LOCAL_ONLY','CX_CAPTCHA_MODE','CX_CHALLENGE_LOGIN','CX_COMMERCE_GEOIP',
        'CX_STRIPE_MODE','CX_STRIPE_SECRET','CX_STRIPE_BASE','CX_STRIPE_WEBHOOK','CX_STRIPE_TAX','CX_STRIPE_BILLING',
        'CX_PAYPAL_MODE','CX_PAYPAL_SECRET','CX_PAYPAL_BASE','CX_PAYPAL_CLIENT','CX_PAYPAL_MERCHANT','CX_PAYPAL_WEBHOOK'] as $key) {
        $old[$key]=getenv($key);
        putenv($key);
    }
    try {
        ensure(mkdir($site.'/private',0700,true),'Cannot create store fixture.');
        putenv('CX_DATA='.$site.'/private');
        putenv('CX_LOCAL_ONLY=1');
        putenv('CX_CAPTCHA_MODE=off');
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['4','5'] as $version) {
            $db=connect(true,$version==='4'?$site.'/v4.sqlite':null);
            commerceFixture($site,$version);
            verifyDatabase();
        }
        foreach (['Owner'=>'admin','Buyer'=>'member','Other'=>'member','Helper'=>'moderator'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'joined'=>1,'email'=>strtolower($name).'@example.test','password'=>$hash]);
        $collection=add('collections',['name'=>'Original files','access'=>'public']);
        $paid=add('downloads',['collection'=>$collection,'title'=>'Paid item','description'=>'Test','created'=>1,'updated'=>1,'paid'=>1]);
        $file=add('files',['download'=>$paid,'name'=>'private.txt','bytes'=>15]);
        // Incomplete configuration must provide guidance without exposing even malformed secrets.
        putenv('CX_STRIPE_MODE=test');
        putenv('CX_STRIPE_SECRET=invalid-secret-marker');
        putenv('CX_PAYPAL_CLIENT=private-client-marker');
        putenv('CX_PAYPAL_BASE=https://private-install.example.test');
        putenv('CX_STRIPE_TAX=exclusive');
        withServer($site,static function(string $base) use ($password) {
            $owner=new TestClient($base);
            $owner->request('?p=login');
            $owner->action('login',['email'=>'owner@example.test','password'=>$password]);
            $html=$owner->request('?p=commerce-admin');
            foreach (['CX_STRIPE_WEBHOOK','CX_PAYPAL_MERCHANT','CX_COMMERCE_GEOIP','CX_STRIPE_BILLING',
                'Exclusive Stripe Tax prevents new PayPal checkouts','/?p=paypal-webhook','/?p=stripe-webhook'] as $text)
                check(str_contains($html,$text),'admin setup explains '.$text);
            foreach (['invalid-secret-marker','private-client-marker','private-install.example.test','name="country_hint"'] as $marker)
                check(!str_contains($html,$marker),'no credential, private URL or locked control');
            $owner->action('commerce-settings',['access'=>'public','country_hint'=>'show'],409);
            check(setting('commerce_access','hidden')==='hidden' && setting('commerce_country_hint')==='','server gate blocks stale changes');
            $plans=$owner->request('?p=commerce-plans');
            check(str_contains($plans,'#subscription-setup') && !str_contains($plans,'name="enabled"'),'closed billing gives a setup link');
            configure('billing_enabled','1');
            check(str_contains($owner->request('?p=commerce-plans'),'name="enabled"'),'can close enrollment during an outage');
            configure('billing_enabled','0');
        });
        foreach (['CX_STRIPE_MODE','CX_STRIPE_SECRET','CX_PAYPAL_CLIENT','CX_PAYPAL_BASE','CX_STRIPE_TAX'] as $key) putenv($key);
        putenv('CX_COMMERCE_GEOIP=1');
        withServer($site,static function(string $base) use ($password,$paid,$file) {
            $login=static function(string $name) use ($base,$password): TestClient {
                $user=new TestClient($base);
                $user->request('?p=login');
                $user->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $user->request('?p=settings');
                return $user;
            };
            $admin=$login('owner');
            $buyer=$login('buyer');
            $other=$login('other');
            $mod=$login('helper');
            $guest=new TestClient($base);
            $guest->request('?p=login');
            $token=static function(TestClient $client,string $route='?p=cart'): string {
                $html=$client->request($route);
                check((bool)preg_match('/name="revision" value="([a-f0-9]{64})"/',$html,$match),'revision token');
                return $match[1];
            };
            $buy=static function(TestClient $client,int $id,int $quantity=1,int $revision=1,int $status=303) {
                $client->action('commerce-add',compact('id','quantity','revision'),$status);
            };
            $checkout=static function(TestClient $client,int $status=303) use ($token) {
                $client->action('commerce-checkout',['revision'=>$token($client),'manual'=>'on','member'=>1,'total'=>1,'price'=>1],$status);
            };
            $state=static function(TestClient $client,int $id,string $previous,string $state,int $status=303) {
                $client->action('commerce-order',compact('id','previous','state')+['fulfilled'=>'on'],$status);
            };
            $draft=['name'=>'Notebook <bound>','category'=>'Books','description'=>'An original <em>book</em>.','days'=>0,
                'currency'=>'USD','price'=>'12.34','access'=>'public','stock'=>3,'reviewed'=>'on'];
            $public=['access'=>'public'];
            $guest->request('?p=shop',null,404);
            $buyer->request('?p=shop',null,404);
            check(str_contains($admin->request('?p=commerce-admin'),'name="country_hint"'),'server allows the country display control');
            $admin->action('commerce-settings',['access'=>'hidden','country_hint'=>'unknown'],422);
            $admin->action('commerce-settings',['access'=>'hidden','country_hint'=>'hide']);
            check(setting('commerce_country_hint')==='hide','cart country preference saved');
            $admin->request('?p=commerce-products&edit=new');
            check(str_contains($admin->request('?p=commerce-products&id=1'),'GBP 12.34'),'draft shows reference prices');
            foreach ([$guest,$buyer,$mod] as $unauthorized) {
                $unauthorized->request('?p=commerce-admin',null,403);
                $unauthorized->request('?p=commerce-orders',null,403);
                $unauthorized->action('commerce-save',$draft,403);
                $unauthorized->action('commerce-settings',$public,403);
            }
            $admin->request('',['action'=>'commerce-settings','csrf'=>$buyer->csrf]+$public,403);
            $admin->action('commerce-settings',['access'=>'members']);
            check(setting('commerce_country_hint')==='hide','older store form retains country preference');
            $admin->action('commerce-settings',['access'=>'members','country_hint'=>'show']);
            check(setting('commerce_country_hint')==='show','administrator can restore cart estimates');
            $guest->request('?p=shop',null,404);
            $buyer->request('?p=shop');
            $admin->action('commerce-settings',$public);
            $guest->request('?p=product&id=1',null,404);
            check(!str_contains($guest->request('?p=shop'),'Community handbook'),'import stays private after opening store');
            $notReviewed=$draft;
            unset($notReviewed['reviewed']);
            $admin->action('commerce-save',$notReviewed,422);
            foreach (['1.234','-1','1e3','999999999.99',''] as $bad)
                $admin->action('commerce-save',['price'=>$bad]+$draft,422);
            $admin->action('commerce-save',$draft);
            $admin->action('commerce-save',['name'=>'Reader circle','stock'=>'','price'=>'4.67','days'=>31]+$draft);
            $admin->action('commerce-save',['name'=>'Other currency','access'=>'members','currency'=>'GBP']+$draft);
            check(str_contains($guest->request('?p=product&id=3'),'An original &lt;em&gt;book&lt;/em&gt;.'),'safe product descriptions');
            $guest->request('?p=product&id=5',null,404);
            $guest->request('?p=cart',null,403);
            $buy($guest,3,1,1,403);
            $buy($buyer,3,4,1,422);
            $buy($buyer,4,2,1,422);
            $buy($buyer,3,2);
            $buy($buyer,5,1,1,422);
            $buy($buyer,4);
            $buy($other,3,2);
            $otherToken=$token($other);
            $before=$token($buyer);
            $buyer->action('commerce-checkout',['revision'=>$before],422);
            $checkout($buyer);
            check($buyer->location==='?p=orders&id=1' && value('SELECT total FROM shop_orders WHERE id=1')===2935
                && value('SELECT member FROM shop_orders WHERE id=1')===2 && value('SELECT stock FROM shop_products WHERE id=3')===1,
                'server computes exact totals and reserves only available units for the signed-in buyer');
            $buyer->action('commerce-checkout',['revision'=>$before,'manual'=>'on'],422);
            $other->action('commerce-checkout',['revision'=>$otherToken,'manual'=>'on'],409);
            $other->request('?p=orders&id=1',null,404);
            $mod->request('?p=orders&id=1',null,404);
            $state($buyer,1,'submitted','confirmed',403);
            $state($admin,1,'submitted','completed',422);
            $cancel=['id'=>1,'state'=>'cancelled','previous'=>'submitted'];
            $other->action('commerce-cancel',$cancel,404);
            $buyer->action('commerce-cancel',$cancel);
            $buyer->action('commerce-cancel',$cancel,409);
            check(value('SELECT stock FROM shop_products WHERE id=3')===3,'cancellation returns stock exactly once');
            $edit='?p=commerce-products&id=3';
            $update=['revision'=>$token($admin,$edit),'id'=>3,'price'=>'18.99','name'=>'Notebook second edition']+$draft;
            $admin->action('commerce-save',$update);
            $admin->action('commerce-save',$update,409);
            check(str_contains($buyer->request('?p=orders&id=1'),'Notebook &lt;bound&gt;') &&
                str_contains($other->request('?p=cart'),'Review changed terms'),'order terms remain unchanged after catalog edit');
            $other->action('commerce-checkout',['revision'=>$otherToken,'manual'=>'on'],409);
            $other->action('commerce-update',['id'=>3,'quantity'=>1,'revision'=>2]);
            $checkout($other);
            $state($admin,2,'submitted','declined');
            check(value('SELECT stock FROM shop_products WHERE id=3')===3,'declining an order restores stock');
            $buy($buyer,4);
            $checkout($buyer);
            $buyer->request('?p=orders&id=3');
            $admin->request('?p=commerce-orders&id=3');
            $state($admin,3,'submitted','confirmed');
            $buyer->action('commerce-cancel',['id'=>3,'previous'=>'confirmed','state'=>'cancelled'],422);
            $admin->action('commerce-order',['id'=>3,'previous'=>'confirmed','state'=>'completed'],422);
            check(!value('SELECT count(*) FROM shop_memberships'),'confirmation alone creates no automatic access');
            $state($admin,3,'confirmed','completed');
            $state($admin,3,'confirmed','completed',409);
            $term=one('SELECT * FROM shop_memberships');
            check($term['expires']-$term['starts']===31*86400 && $term['member']===2
                && str_contains($buyer->request('?p=memberships'),'Active') && !str_contains($other->request('?p=memberships'),'Reader circle'),
                'membership duration and history scoped to actual buyer');
            check(!value('SELECT count(*) FROM membership') && !value('SELECT count(*) FROM grants')
                && value('SELECT role FROM users WHERE id=2')==='member','order never assigns roles, groups or grants');
            $buyer->request('?p=downloads&id='.$paid,null,404);
            $buyer->request('?p=file&id='.$file,null,404);
            $buy($buyer,4);
            $checkout($buyer,422);
            $buyer->action('commerce-remove',['id'=>4]);
            $admin->request('?p=commerce-orders&filter=memberships');
            $end=['id'=>$term['item'],'confirmed'=>'on'];
            $mod->action('commerce-end',$end,403);
            $admin->action('commerce-end',['id'=>$term['item']],422);
            $admin->action('commerce-end',$end);
            $admin->action('commerce-end',$end,404);
            check(str_contains($buyer->request('?p=memberships'),'Ended'),'manual early expiry');
            $buy($buyer,4);
            $checkout($buyer);
            $state($admin,4,'submitted','confirmed');
            $state($admin,4,'confirmed','completed');
            query('UPDATE shop_memberships SET starts=1,expires=2 WHERE ended IS NULL');
            check(str_contains($buyer->request('?p=memberships'),'Expired'),'expiry evaluated without a scheduler');
            for ($i=0;$i<=PAGE;$i++) add('shop_products',['name'=>'Edition '.str_pad((string)$i,2,'0',STR_PAD_LEFT),
                'access'=>'public','category'=>'Books','currency'=>'EUR','price'=>1,'created'=>1,'updated'=>1]);
            $search='?p=shop&q=Edition&category=Books';
            check(str_contains($guest->request($search),'rel="next"') && str_contains($guest->request($search.'&page=2'),'Edition 20'),
                'filtered products paginate');
            $buy($other,3,1,2);
            $active=$token($other);
            $admin->action('commerce-settings',['access'=>'hidden']);
            $other->action('commerce-checkout',['manual'=>'on','revision'=>$active],403);
            check(!str_contains($other->request('?p=cart'),'Notebook second edition') &&
                str_contains($buyer->request('?p=orders&filter=completed'),'Order #4'),'closing store stops checkout and preserves member history');
        });
        verifyDatabase();
        echo "Manual orders, cart, stock, membership terms and private catalog transfer passed.\n";
    } finally {
        $db=$previous;
        foreach ($old as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-commerce-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create isolated test folder.');
    try {
        commerceTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
