<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Commerce.php';

// Synthetic settlement records, no provider calls. Exercise the actual add-on
// lifecycle and render each card through normal, separate HTTP sessions.
function campaignProgressTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/campaign-'.bin2hex(random_bytes(6));
    ensure(mkdir($site,0700),'Cannot create isolated campaign test site.');
    $restore=[];
    foreach (['CX_DATA'=>$site,'CX_LOCAL_ONLY'=>'1','CX_DB_DRIVER'=>'sqlite','CX_CAPTCHA_MODE'=>'off',
        'CX_SECURITY_PROFILE'=>'standard','CX_HTTPS'=>'1','CX_ADDONS_OFF'=>null,'CX_CHALLENGE_LOGIN'=>null,
        'CX_AUDIT_KEY'=>null,'CX_PAYPAL_MODE'=>null,'CX_UPDATE_OFFLINE'=>'1','CX_STRIPE_MODE'=>'test',
        'CX_STRIPE_BILLING'=>'1','CX_STRIPE_TAX'=>'off','CX_STRIPE_BASE'=>'https://payments.example.test/',
        'CX_STRIPE_SECRET'=>'sk_test_'.bin2hex(random_bytes(20)),'CX_STRIPE_WEBHOOK'=>'whsec_'.bin2hex(random_bytes(20))] as $k=>$v) {
        $restore[$k]=getenv($k);
        putenv($v===null?$k:$k.'='.$v);
    }
    try {
        $db=connect(true);
        $secret=bin2hex(random_bytes(20));
        $hash=passwordFor($secret);
        foreach (['owner'=>'admin','private-donor'=>'member','reader'=>'member'] as $name=>$role)
            add('users',['name'=>$name,'email'=>$name.'@example.test','role'=>$role,'password'=>$hash,'joined'=>time()-120]);
        add('boards',['name'=>'Welcome','access'=>'public']);
        configure('commerce_access','public');
        foreach ([1=>250,2=>400,3=>1000] as $id=>$price) {
            add('shop_products',['name'=>'Option '.$id,'currency'=>'USD','access'=>$id===2?'members':'public',
                'price'=>$price,'created'=>1,'updated'=>1]);
            if ($id<3) query('INSERT INTO donation_products(product,revision) VALUES(?,1)',[$id]);
        }
        query('UPDATE donation_settings SET title=?,message=?,enabled=1,goal=2000 WHERE id=1',
            ['Keep <our> forum running','Join us & help <script>']);
        $order=static function(array $items,string $state='completed'):int {
            $total=0;
            foreach ($items as $id=>$qty) $total+=$qty*value('SELECT price FROM shop_products WHERE id=?',[$id]);
            $order=add('shop_orders',['member'=>2,'state'=>'submitted','currency'=>'USD','total'=>$total,'created'=>1,'updated'=>1]);
            foreach ($items as $id=>$qty) add('shop_items',['order_id'=>$order,'product'=>$id,'quantity'=>$qty,
                'price'=>value('SELECT price FROM shop_products WHERE id=?',[$id]),'days'=>0,'name'=>'Snapshot '.$id]);
            query('UPDATE shop_orders SET state=? WHERE id=?',[$state,$order]);
            return $order;
        };
        $paypal=static function(int $id,string $mode='live',string $state='paid',int $member=2):void {
            add('shop_paypal',['order_id'=>$id,'member'=>$member,'mode'=>$mode,'merchant'=>'private-merchant','currency'=>'USD',
                'state'=>$state,'amount'=>250,'paid_total'=>$state==='paid'?250:null,'reference'=>'private-ref-'.$id,'created'=>1,'updated'=>1]);
        };
        $stripe=static function(int $id,string $mode):void {
            add('shop_payments',['order_id'=>$id,'member'=>2,'mode'=>$mode,'currency'=>'USD','amount'=>400,
                'tax_enabled'=>1,'tax'=>40,'paid_total'=>440,'state'=>'paid','reference'=>'private-ref-'.$id,
                'intent'=>'private-intent-'.$id,'event'=>'event-'.$id,'checkout'=>'checkout-'.$id,'created'=>1,'updated'=>1]);
        };
        $order([1=>1,2=>2,3=>1]); // One order, two designated lines. Shop merchandise is excluded.
        $live=$order([1=>1]); $paypal($live);
        $stripe($order([2=>1]),'live');
        $stripe($order([2=>1]),'test');
        $paypal($order([1=>1]),'sandbox');
        $paypal($order([1=>1]),'live','expired');
        $paypal($order([1=>1]),'live','paid',3);
        foreach (['cancelled','declined','confirmed','submitted'] as $state) $order([1=>2],$state);
        check(donationTotal(donationSettings())===1700,'core campaign recognizes only the three settled orders');
        withServer($site,static function(string $origin) use($secret,$live,$site):void {
            $login=static function(string $name,bool $unlock=false) use($origin,$secret):TestClient {
                $client=new TestClient($origin,$unlock);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$secret]);
                $client->request();
                return $client;
            };
            $admin=$login('owner',true);
            $locked=$login('owner');
            $reader=$login('reader');
            $guest=new TestClient($origin);
            $form=static function(string $op) use($admin):array {
                $html=$admin->request('?p=addons');
                preg_match_all('~<form\b[^>]*>.*?</form>~s',$html,$forms);
                foreach ($forms[0] as $form) {
                    if (str_contains($form,'name="action" value="addon-'.$op.'"') &&
                        str_contains($form,'name="addon" value="campaign-progress"') &&
                        preg_match('/name="revision" value="([a-f0-9]+)"/',$form,$m))
                        return ['addon'=>'campaign-progress','revision'=>$m[1]];
                }
                throw new RuntimeException('Missing campaign management form.');
            };
            $card=static function(TestClient $client,bool $dashboard=false):string {
                $html=$client->request($dashboard?'?p=admin':'');
                $marker=$dashboard?'class="card pad ax-campaign-admin"':'id="addon-campaign-progress"';
                preg_match('~<section [^>]*'.preg_quote($marker,'~').'[^>]*>.*?</section>~s',$html,$m);
                return $m[0]??'';
            };
            check($card($guest)==='','campaign opt-in only');
            $install=$form('install');
            $locked->action('addon-install',$install,403);
            $reader->action('addon-install',$install,403);
            $admin->action('addon-install',$install);
            check($card($guest)==='','installation alone does not publish a card');
            $admin->action('addon-enable',$form('enable'));
            $public=$card($guest);
            check(str_contains($public,'Keep &lt;our&gt; forum running') && str_contains($public,'Join us &amp; help &lt;script&gt;')
                && str_contains($public,'USD 17.00') && str_contains($public,'85%') && str_contains($public,'max="2000" value="1700"')
                && str_contains($public,'href="?p=donate"'),'escaped title and short message, exact total and native Donate link');
            check(str_contains($public,'One-time options</dt><dd>1') && str_contains($card($reader),'One-time options</dt><dd>2'),
                'available options reflect the viewer');
            check($card($locked,true)==='','locked administration has no payment breakdown');
            $staff=$card($admin,true);
            check(str_contains($staff,'Completed orders</dt><dd>3') && str_contains($staff,'Manual</dt><dd>1')
                && str_contains($staff,'PayPal</dt><dd>1') && str_contains($staff,'Stripe</dt><dd>1')
                && str_contains($staff,'USD 17.00') && str_contains($staff,'?p=commerce-donations'),'admin tallies reflect settled orders, excluding tax and unrelated items');
            foreach ([$public,$card($reader),$card($admin)] as $html)
                check(!str_contains($html,'Completed orders') && !str_contains($html,'PayPal') && !str_contains($html,'commerce-donations'),
                    'method breakdown stays off the forum');
            foreach ([$public,$staff,$card($reader)] as $html)
                check(!str_contains($html,'private-') && !str_contains($html,'@example.test') && !str_contains($html,'<form'),
                    'no disclosure or payment submission');
            query("UPDATE shop_paypal SET state='review' WHERE order_id=?",[$live]);
            check(str_contains($card($guest),'USD 14.50') && str_contains($card($admin,true),'PayPal</dt><dd>0'),
                'reversed payments leave both summaries');
            query('UPDATE donation_settings SET goal=1200');
            check(str_contains($card($guest),'Goal reached') && str_contains($card($guest),'max="1200" value="1200"'),'overfunded goal clamps progress');
            query('UPDATE donation_settings SET campaign=2');
            check(str_contains($card($guest),'USD 0.00') && str_contains($card($admin,true),'Completed orders</dt><dd>0'),'no previous campaign totals');
            query('UPDATE donation_settings SET goal=0');
            check(!str_contains($card($guest),'USD ') && !str_contains($card($guest),'<progress'),'zero goal suppresses amounts');
            configure('commerce_access','members');
            check($card($guest)==='' && $card($reader)!=='','store audience enforced');
            configure('commerce_access','public');
            query('UPDATE shop_products SET stock=0');
            check(str_contains($card($guest),'View campaign') && !str_contains($card($guest),'One-time options'),'no sold-out choices offered');
            query('UPDATE shop_products SET revision=2');
            check($card($guest)==='' && $card($reader)==='','stale product selections stay closed');
            add('billing_plans',['name'=>'Annual support','active'=>1,'price'=>2000,'currency'=>'USD',
                'cadence'=>'year','interval_count'=>1,'created'=>1,'updated'=>1]);
            query('INSERT INTO donation_plans(plan,revision) VALUES(1,1)');
            configure('billing_enabled','1');
            check(str_contains($card($guest),'href="?p=donate"') && str_contains($card($reader),'href="?p=subscriptions&amp;plan=1"'),
                'single-plan review link for members only');
            $admin->action('addon-save',$form('save')+['priority'=>'10','audience'=>'members','opt-intro'=>'hide',
                'opt-choices'=>'hide','opt-summary'=>'hide']);
            check($card($guest)==='' && $card($admin,true)==='' && str_contains($card($reader),'Review subscription')
                && !str_contains($card($reader),'Join us') && !str_contains($card($reader),'<dl>'),'add-on audience and options applied');
            query('UPDATE donation_settings SET enabled=0');
            check($card($reader)==='','disabled donation page stays hidden');
            $admin->action('addon-disable',$form('disable'));
            $admin->action('addon-uninstall',$form('uninstall')+['confirm'=>'campaign-progress']);
            check(value('SELECT count(*) FROM shop_orders')===11 && !str_contains(file_get_contents($site.'/server.log'),'CommunityEx add-on '),
                'package removed without touching orders or callback errors');
        });
        verifyDatabase();
        echo "Campaign sidebar, visibility and payment summary checks passed.\n";
    } finally {
        $db=$old;
        foreach ($restore as $k=>$v) putenv($v===false?$k:$k.'='.$v);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-campaign-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create campaign test folder.');
    try {
        campaignProgressTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
