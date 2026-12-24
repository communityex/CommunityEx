<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Commerce.php';
require_once __DIR__.'/Actions.php';
require_once __DIR__.'/Donations.php';

function donationTests(string $dir): void {
    global $db,$admin,$me;
    $old=[$db??null,$admin??null,$me??null,$_POST,$_SESSION??[]];
    $site=$dir.'/donate-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true),'Cannot create a temporary store.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>'1','CX_CAPTCHA_MODE'=>'off',
        'CX_SECURITY_PROFILE'=>'standard','CX_CHALLENGE_LOGIN'=>null,'CX_AUDIT_KEY'=>null,
        'CX_STRIPE_MODE'=>'test','CX_STRIPE_TAX'=>'off','CX_PAYPAL_MODE'=>null,'CX_STRIPE_BILLING'=>'1',
        'CX_STRIPE_SECRET'=>'sk_test_'.bin2hex(random_bytes(20)),'CX_STRIPE_WEBHOOK'=>'whsec_'.bin2hex(random_bytes(20)),
        'CX_STRIPE_BASE'=>'https://shop.example.test/'] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner','Buyer'] as $name) add('users',['name'=>$name,'role'=>$name==='Owner'?'admin':'member',
            'email'=>strtolower($name).'@example.test','password'=>$hash,'joined'=>1]);
        $admin=true;
        $me=one('SELECT * FROM users WHERE id=1');
        $_SESSION=['csrf'=>bin2hex(random_bytes(32))];
        add('boards',['name'=>'Open','access'=>'public']);
        foreach ([
            ['name'=>'Public support','price'=>250],['name'=>'Members gift','price'=>500,'access'=>'members'],
            ['name'=>'Regular shop item','price'=>900],['name'=>'Hidden gift','price'=>40,'access'=>'hidden'],
            ['name'=>'Plan','days'=>7,'price'=>200],['name'=>'Free','price'=>0],
            ['name'=>'Other currency','currency'=>'EUR','price'=>150],['name'=>'Sold out','price'=>350,'stock'=>0]
        ] as $p) add('shop_products',$p+['created'=>1,'updated'=>1,'description'=>'Thank you <friends>',
            'currency'=>'USD','access'=>'public']);
        foreach (['Annual support','Unrelated subscription','Disabled annual plan'] as $index=>$name)
            add('billing_plans',['name'=>$name,'active'=>(int)($index!==2),'price'=>2000,'currency'=>'USD',
                'cadence'=>'year','interval_count'=>1,'created'=>1,'updated'=>1]);
        $params=['title'=>'Give & help','message'=>'<strong>Welcome</strong>','currency'=>'USD',
            'goal'=>'20.00','enabled'=>'on','products'=>['1:1','2:1','8:1']];
        $save=static function(array $extra=[]) use($params) {
            $_POST=$extra+$params+['revision'=>shopToken(['donate',donationSettings()])];
            atomic(fn()=>donationSave(1));
        };
        check(!donationVisible() && donationSettings()['enabled']===0,'disabled by default');
        configure('imported_navigation','1');
        $link=add('menu_items',['kind'=>'donate','label'=>'Donate','enabled'=>1,'access'=>'public','position'=>1,'revision'=>2]);
        add('legacy',['kind'=>'menuItems','local_id'=>$link,'source_id'=>'31','original'=>json_encode([
            'kind'=>'donate','parent'=>0,'audience'=>'*','contributions'=>['One-time gift']])]);
        check(importedDonationInfo()===['options'=>['One-time gift']] && !donationVisible(),'an informational donation page never enables payments');
        query("UPDATE menu_items SET access='admin' WHERE id=?",[$link]);
        check(importedDonationInfo()===null,'restricted imported menu cannot open a public landing page');
        query("UPDATE menu_items SET access='public',enabled=0 WHERE id=?",[$link]);
        check(importedDonationInfo()===null,'disabling the imported link also removes direct access');
        query("DELETE FROM legacy WHERE kind='menuItems' AND local_id=?",[$link]);
        query("DELETE FROM menu_items WHERE id=?",[$link]);
        configure('imported_navigation','0');
        rejects(fn()=>$save(['revision'=>'old']),'changed');
        rejects(fn()=>$save(['products'=>[]]),'Choose');
        rejects(fn()=>$save(['products'=>['1:1','1:1']]),'once');
        rejects(fn()=>$save(['goal'=>'-1']),'price');
        rejects(fn()=>$save(['products'=>array_fill(0,25,'1:1')]),'24');
        rejects(fn()=>$save(['products'=>[],'plans'=>['1:1']]),'clear the goal');
        rejects(fn()=>$save(['plans'=>['1:1','1:1']]),'once');
        foreach (['1:2','3:1','99:1'] as $choice) rejects(fn()=>$save(['plans'=>[$choice]]),'active plans');
        foreach (['1:2','4:1','5:1','6:1','7:1','99:1'] as $choice)
            rejects(fn()=>$save(['products'=>[$choice]]),'listed');
        $admin=false;
        rejects(fn()=>$save(),'Administrator');
        $admin=true;
        $save();
        check(!donationVisible(),'closed store does not expose a campaign to administrators');
        configure('commerce_access','public');
        check(donationVisible() && count(donationProducts())===3,'administrator sees listed member and public items');
        $me=null;
        $admin=false;
        check(count(donationProducts())===2,'guest sees only public choices');
        configure('commerce_access','members');
        check(!donationVisible(),'guest cannot view members-only store');
        configure('commerce_access','public');

        withServer($site,static function(string $origin) use($password) {
            $login=static function(string $email) use($origin,$password) {
                $client=new TestClient($origin);
                $client->request('?p=login');
                $client->action('login',compact('email','password'));
                $client->request();
                return $client;
            };
            $token=static function(string $html): string {
                check((bool)preg_match('/name="revision" value="([a-f0-9]{64})"/',$html,$m),'signed revision available');
                return $m[1];
            };
            $owner=$login('owner@example.test');
            $buyer=$login('buyer@example.test');
            $guest=new TestClient($origin);
            $page=$guest->request('?p=donate');
            check(str_contains($page,'Public support') && str_contains($page,'Sold out') &&
                str_contains($page,'&lt;strong&gt;Welcome&lt;/strong&gt;') && !str_contains($page,'Members gift') &&
                !str_contains($page,'commerce-add') && !str_contains($page,'owner@example.test'),'private guest-safe campaign');
            $buyer->request('?p=commerce-donations',null,403);
            $buyer->action('commerce-donations-save',[],403);
            $buyer->request('?p=commerce-products&filter=recurring',null,403);
            $guest->request('?p=commerce-products',null,403);
            $catalog=$owner->request('?p=commerce-products');
            check(str_contains($catalog,'?p=commerce-products&amp;id=1"') && str_contains($catalog,'?p=commerce-plans&amp;id=1"')
                && str_contains($catalog,'USD 20.00 every year'),'overlapping product and plan IDs link to separate editors with enrollment closed');
            $annual=$owner->request('?p=commerce-products&filter=recurring&q=ANNUAL');
            check(str_contains($annual,'Annual support') && str_contains($annual,'Disabled annual plan')
                && !str_contains($annual,'Unrelated subscription') && !str_contains($annual,'Public support'),'search recurring offers including hidden plans');
            check(str_contains($owner->request('?p=commerce-plans&id=1'),'Edit plan'),'recurring row opens plan editor');
            $hidden=$owner->request('?p=commerce-products&filter=hidden');
            check(str_contains($hidden,'Disabled annual plan') && str_contains($hidden,'Hidden gift') &&
                !str_contains($hidden,'Annual support'),'hidden products and inactive plans');
            foreach (['single','plans','imports','empty'] as $filter)
                check(!str_contains($owner->request('?p=commerce-products&filter='.$filter),'Annual support'),'native plans excluded from '.$filter);
            check(!str_contains($buyer->request('?p=shop'),'Annual support') &&
                !str_contains($guest->request('?p=shop'),'Disabled annual plan'),'admin list leaves the storefront unchanged');
            $adminPage=$owner->request('?p=commerce-donations');
            check(str_contains($adminPage,'name="products[]"') && str_contains($adminPage,'Public support') &&
                !str_contains($adminPage,'Hidden gift'),'admin sees only eligible choices');
            $settings=['title'=>'Together','currency'=>'USD','goal'=>'20.00','enabled'=>'on',
                'products[0]'=>'1:1','products[1]'=>'2:1','products[2]'=>'8:1','plans[0]'=>'1:1','revision'=>$token(strstr($adminPage,'value="commerce-donations-save"'))];
            $owner->action('commerce-donations-save',$settings);
            $owner->action('commerce-donations-save',$settings,409);
            $page=$buyer->request('?p=donate');
            check(str_contains($page,'Members gift') && substr_count($page,'value="commerce-add"')===2 &&
                str_contains($page,'Together') && !str_contains($page,'Annual support'),
                'members see available products and closed enrollment hides all plans');
            configure('billing_enabled','1');
            $page=$buyer->request('?p=donate');
            check(str_contains($page,'USD 20.00 every year') && str_contains($page,'Annual support') &&
                str_contains($page,'?p=subscriptions&amp;plan=1') && !str_contains($page,'Unrelated subscription') &&
                !str_contains($page,'commerce-subscribe'),'designated plan links to a separate review');
            $review=$buyer->request('?p=subscriptions&plan=1');
            check(str_contains($review,'Annual support') && !str_contains($review,'Unrelated subscription') &&
                str_contains($review,'name="consent"') && !str_contains($review,'name="consent" checked') &&
                value('SELECT count(*) FROM billing_subscriptions')===0 && value('SELECT count(*) FROM billing_customers')===0,
                'review never selects consent or creates a Stripe customer');
            query('UPDATE billing_plans SET revision=revision+1 WHERE id=1');
            check(!str_contains($buyer->request('?p=donate'),'Annual support'),'plan revision requires renewed selection');
            configure('billing_enabled','0');
            $buyer->action('commerce-add',['id'=>8,'quantity'=>1,'revision'=>1],422);
            $buyer->action('commerce-add',['id'=>1,'quantity'=>2,'revision'=>1,'price'=>1]);
            $buyer->action('commerce-add',['id'=>3,'quantity'=>1,'revision'=>1,'donation'=>'1']);
            $buyer->action('commerce-checkout',['manual'=>'on','revision'=>$token($buyer->request('?p=cart'))]);
            check(value('SELECT count(*) FROM donation_items')===1 && donationTotal(donationSettings())===0 &&
                value('SELECT total FROM shop_orders')===1400,'only suggested lines tagged, submission never counts');
            $owner->action('commerce-order',['id'=>1,'previous'=>'submitted','state'=>'confirmed']);
            check(donationTotal(donationSettings())===0,'confirmation does not imply settlement');
            $owner->action('commerce-order',['id'=>1,'previous'=>'confirmed','state'=>'completed','fulfilled'=>'on']);
            check(donationTotal(donationSettings())===500,'completed contribution counts quantity and excludes regular product');
            $page=$guest->request('?p=donate');
            check(str_contains($page,'USD 5.00 raised toward USD 20.00') && !str_contains($page,'Buyer'),
                'public progress has no donor identity');
            $create=['title'=>'Community garden','currency'=>'GBP','target'=>'500.00','message'=>'<trees>',
                'enabled'=>'on','revision'=>$token(strstr($adminPage,'value="commerce-goal-save"'))];
            $buyer->action('commerce-goal-save',$create,403);
            $owner->action('commerce-goal-save',$create);
            $goal=donationGoal(1,true);
            check($goal['title']==='Community garden' && $goal['target']===50000 && donationSettings()['title']==='Together',
                'create a standalone goal without affecting existing shop contributions');
            $url='?p=donate&goal=1';
            $public=$guest->request($url);
            check(str_contains($public,'&lt;trees&gt;') && str_contains($public,'?p=login') &&
                !str_contains($public,'commerce-give'),'anonymous goal details escape copy and require login');
            $give=$buyer->request($url);
            check((bool)preg_match('/name="request_key" value="([a-f0-9]{64})"/',$give,$m),'unique form key');
            $fields=['id'=>1,'amount'=>'15.75','confirm'=>'on','request_key'=>$m[1],'revision'=>$token($give),
                'currency'=>'USD','member'=>1,'total'=>1];
            $buyer->action('commerce-give',['id'=>2]+$fields,404);
            $buyer->action('commerce-give',['confirm'=>'']+$fields,422);
            $buyer->action('commerce-give',['revision'=>'invalid']+$fields,409);
            foreach (['0','-1','0.001','1e6','1000000','2,00'] as $amount)
                $buyer->action('commerce-give',['amount'=>$amount]+$fields,422);
            $buyer->action('commerce-give',$fields);
            $buyer->action('commerce-give',$fields);
            $buyer->action('commerce-give',['amount'=>'1']+$fields,409);
            $order=one('SELECT * FROM shop_orders WHERE id=2');
            check($order['total']===1575 && $order['currency']==='GBP' && $order['member']===2 &&
                value('SELECT count(*) FROM donation_gifts')===1 && value('SELECT count(*) FROM shop_orders')===2 &&
                !value('SELECT count(*) FROM shop_items WHERE order_id=2') && donationGoalTotal($goal)===0,
                'signed amount request is single use with authoritative goal, owner and currency');
            $detail=$buyer->request('?p=orders&id=2');
            check(str_contains($detail,'Community garden') && str_contains($detail,'GBP 15.75'),'order records purpose');
            $owner->action('commerce-order',['id'=>2,'previous'=>'submitted','state'=>'confirmed']);
            check(donationGoalTotal($goal)===0,'pending payment excluded');
            $owner->action('commerce-order',['id'=>2,'previous'=>'confirmed','state'=>'completed','fulfilled'=>'on']);
            check(donationGoalTotal($goal)===1575 && donationTotal(donationSettings())===500,'separate settled totals');
            $edit=$owner->request('?p=commerce-donations&goal=1');
            $changes=['id'=>1,'revision'=>$token(strstr($edit,'value="commerce-goal-save"'))]+$create;
            $owner->action('commerce-goal-save',['currency'=>'EUR']+$changes,422);
            $owner->action('commerce-goal-save',['enabled'=>'']+$changes);
            $guest->request($url,null,404);
            $buyer->action('commerce-give',$fields,404);
            check(donationGoalCard(1)==='','closed goal does not render');
            $owner->action('commerce-goal-save',$changes,409);
        });

        // Mimic stored provider settlement states without creating external orders.
        $insert=static function() {
            $id=add('shop_orders',['member'=>2,'state'=>'submitted','total'=>250,'currency'=>'USD','created'=>2,'updated'=>2]);
            add('shop_items',['order_id'=>$id,'product'=>1,'price'=>250,'quantity'=>1,'name'=>'Support','days'=>0]);
            query("UPDATE shop_orders SET state='completed' WHERE id=?",[$id]);
            return $id;
        };
        $stripe=$insert();
        add('shop_payments',['order_id'=>$stripe,'member'=>2,'amount'=>250,'currency'=>'USD','mode'=>'test',
            'tax_enabled'=>1,'state'=>'paid','reference'=>'mock','intent'=>'mock','checkout'=>'mock','event'=>'mock',
            'tax'=>50,'paid_total'=>300,'created'=>1,'updated'=>1]);
        $paypal=$insert();
        add('shop_paypal',['order_id'=>$paypal,'member'=>2,'amount'=>250,'currency'=>'USD','mode'=>'sandbox',
            'merchant'=>'mock','reference'=>'mock','state'=>'paid','paid_total'=>250,'created'=>1,'updated'=>1]);
        check(donationTotal(donationSettings())===500,'sandbox and test payments excluded');
        query("UPDATE shop_payments SET mode='live'");
        query("UPDATE shop_paypal SET mode='live'");
        check(donationTotal(donationSettings())===1000,'live settlement fixtures exclude tax');
        query("UPDATE shop_paypal SET state='review'");
        check(donationTotal(donationSettings())===750,'review removes disputed amount');
        query("UPDATE shop_products SET revision=2 WHERE id=1");
        $insert();
        check(count(donationProducts())===1 && donationTotal(donationSettings())===750,
            'editing product pauses new attribution and retains history');
        $admin=true;
        $me=one('SELECT * FROM users WHERE id=1');
        rejects(fn()=>$save(['currency'=>'EUR','products'=>['7:1']]),'new campaign');
        $save(['currency'=>'EUR','products'=>['7:1'],'new_campaign'=>'on','goal'=>'']);
        check(donationTotal(donationSettings())===0 && donationSettings()['goal']===0 &&
            value('SELECT count(*) FROM donation_items')===3,'new campaign keeps historical records');
        $save(['enabled'=>'','products'=>[],'currency'=>'EUR']);
        check(!donationVisible(),'administrator can close page');
        $closed=donationGoal(1,true);
        add('shop_payments',['order_id'=>2,'member'=>2,'amount'=>1575,'currency'=>'GBP','mode'=>'test',
            'tax_enabled'=>0,'state'=>'paid','reference'=>'goal','intent'=>'goal','checkout'=>'goal','event'=>'goal',
            'tax'=>0,'paid_total'=>1575,'created'=>1,'updated'=>1]);
        check(donationGoalTotal($closed)===0,'test gifts excluded');
        query("UPDATE shop_payments SET mode='live' WHERE order_id=2");
        check(donationGoalTotal($closed)===1575,'matched live gift settlement');
        query("UPDATE shop_payments SET state='expired',intent=NULL,event=NULL,tax=NULL,paid_total=NULL WHERE order_id=2");
        check(donationGoalTotal($closed)===0,'expired gifts excluded');
        add('commerce_history',['source_id'=>55,'kind'=>'goal','currency'=>'GBP','amount'=>'200.0000']);
        foreach (['1.23','4.567','2','0.5'] as $i=>$amount)
            add('commerce_history',['source_id'=>8+$i,'goal_id'=>55,'kind'=>'donation','status'=>'anonymous',
                'currency'=>$i===2?'USD':'GBP','amount'=>$amount]);
        check(restoreDonationGoals($GLOBALS['db'])===1 && restoreDonationGoals($GLOBALS['db'])===0,
            'upgrade restores closed campaigns exactly once');
        $backfill=one('SELECT * FROM donation_goals WHERE source_id=55');
        check(!$backfill['enabled'] && $backfill['opening']===173 && $backfill['target']===20000,
            'exact historical gifts only in the goal currency');
        verifyDatabase();
    } finally {
        [$db,$admin,$me,$_POST,$_SESSION]=$old;
        foreach ($restore as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-donate-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create temporary fixture.');
    try {
        donationTests($dir);
        echo "PASS $checks donation assertions.\n";
    } finally {clearTestDir($dir);}
}
