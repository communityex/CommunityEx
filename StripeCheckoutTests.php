<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Actions.php';
require_once __DIR__.'/Views.php';
require_once __DIR__.'/Commerce.php';

/** Model Stripe responses in process. All keys and identifiers are synthetic.
 * Only the local forum receives HTTP requests when the web root is built. */
function stripeCheckoutTests(string $dir): void {
    global $db,$secure,$admin,$me;
    $saved=[$db??null,$secure??null,$admin??null,$me??null,$_POST,$_SESSION??[]];
    $site=$dir.'/stripe-'.bin2hex(random_bytes(10));
    ensure(mkdir($site,0700),'Cannot create payment fixture.');
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_HTTPS'=>'1','CX_SECURITY_PROFILE'=>'standard','CX_LOCAL_ONLY'=>'1',
        'CX_STRIPE_MODE'=>null,'CX_STRIPE_TAX'=>null,'CX_STRIPE_SECRET'=>'sk_test_'.bin2hex(random_bytes(20)),
        'CX_STRIPE_WEBHOOK'=>'whsec_'.bin2hex(random_bytes(20)),'CX_STRIPE_BASE'=>'https://shop.example.test/community/',
        'CX_CAPTCHA_MODE'=>'off','CX_AUDIT_KEY'=>null,'CX_CHALLENGE_LOGIN'=>null] as $key=>$v) {
        $env[$key]=getenv($key);
        putenv($v===null?$key:$key.'='.$v);
    }
    try {
        $db=connect(true);
        $_SESSION=['csrf'=>bin2hex(random_bytes(32))];
        $secure=true;
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Buyer'=>'member','Visitor'=>'member'] as $name=>$role) {
            add('users',['name'=>$name,'email'=>strtolower($name).'@example.test','joined'=>1,'role'=>$role,'password'=>$hash]);
        }
        $user=static function(int $uid):void {
            global $me,$admin;
            $me=one('SELECT * FROM users WHERE id=?',[$uid]);
            $admin=$me['role']==='admin';
        };
        $user(1);
        configure('commerce_access','members');
        add('shop_products',['name'=>'Test item','price'=>1200,'currency'=>'USD','access'=>'members','created'=>1,'updated'=>1,'stock'=>2]);
        $order=static function():int {
            $id=add('shop_orders',['member'=>2,'state'=>'submitted','total'=>1200,'currency'=>'USD','created'=>1,'updated'=>1]);
            add('shop_items',['order_id'=>$id,'product'=>1,'price'=>1200,'name'=>'Test item','quantity'=>1,'days'=>15]);
            return $id;
        };
        $confirm=static function(int $id,string $mode) use($user):void {
            $user(1);
            $_POST=['state'=>'confirmed','previous'=>'submitted','stripe'=>$mode,
                'revision'=>shopToken([shopOrder($id,1,true),$mode,StripeCheckout::tax()])];
            atomic(fn()=>shopOrderChange($id,1,true));
            $user(2);
        };
        $reserve=static function(int $id):void {
            $_POST=['revision'=>shopToken([shopOrder($id,2,false),StripeCheckout::payment($id)]),
                'amount'=>1,'currency'=>'GBP','member'=>3,'success_url'=>'https://other.example.test'];
            atomic(fn()=>StripeCheckout::reserve($id,2));
        };
        $finish=static function(int $id,string $state) use($user):void {
            $user(1);
            try {
                $_POST=['revision'=>shopToken([shopOrder($id,1,true),StripeCheckout::payment($id)]),'fulfilled'=>'on',
                    'previous'=>'confirmed','state'=>$state];
                atomic(fn()=>shopOrderChange($id,1,true));
            } finally {$user(2);}
        };
        $render=static function(int $id,bool $manage) use($user):string {
            $user($manage?1:2);
            ob_start();
            try {shopPaymentPanel(shopOrder($id,$manage?1:2,$manage),StripeCheckout::payment($id),$manage);return ob_get_contents();}
            finally {ob_end_clean();$user(2);}
        };
        $start=static function(int $id):array {
            $p=StripeCheckout::payment($id);
            $session='cs_'.$p['mode'].'_'.bin2hex(random_bytes(12));
            return ['object'=>'checkout.session','id'=>$session,'livemode'=>$p['mode']==='live',
                'url'=>'https://checkout.stripe.com/c/pay/'.$session.'#sample%20fragment',
                'mode'=>'payment','status'=>'open','payment_status'=>'unpaid','currency'=>'usd',
                'client_reference_id'=>$p['reference'],'expires_at'=>$p['expires'],'amount_subtotal'=>1200,
                'amount_total'=>1200,'total_details'=>['amount_tax'=>0,'amount_discount'=>0,'amount_shipping'=>0],
                'automatic_tax'=>['enabled'=>(bool)$p['tax_enabled'],'status'=>null],
                'billing_address_collection'=>$p['tax_enabled']?'required':null];
        };
        $event=static function(array $session,bool $paid=true,int $tax=0):array {
            $session['status']=$paid?'complete':'expired';
            $session['payment_status']=$paid?'paid':'unpaid';
            $session['url']=null;
            $session['payment_intent']=$paid?'pi_'.bin2hex(random_bytes(10)):null;
            $session['amount_total']+=$tax;
            $session['total_details']['amount_tax']=$tax;
            $session['customer_details']=['email'=>'discard@example.test','address'=>['city'=>'discard this city']];
            if ($session['automatic_tax']['enabled'] && $paid) $session['automatic_tax']['status']='complete';
            return ['object'=>'event','id'=>'evt_'.bin2hex(random_bytes(10)),'livemode'=>$session['livemode'],
                'type'=>'checkout.session.'.($paid?'completed':'expired'),'data'=>['object'=>$session]];
        };
        $signature=static function(string $raw,int $age=0):string {
            $time=time()-$age;
            return "t=$time,v1=".str_repeat('0',64).',v1='.hash_hmac('sha256',$time.'.'.$raw,getenv('CX_STRIPE_WEBHOOK'));
        };
        $send=static function(array $e) use($signature):void {
            $raw=json_encode($e,JSON_THROW_ON_ERROR);
            StripeCheckout::receive($raw,$signature($raw));
        };
        $id=$order();
        check(StripeCheckout::mode()==='','checkout defaults off even if credentials are present');
        rejects(fn()=>$confirm($id,'test'),'unavailable');
        putenv('CX_STRIPE_MODE=live');
        check(StripeCheckout::mode()==='','live mode cannot use a test key');
        putenv('CX_STRIPE_MODE=test');
        $secure=false;
        check(StripeCheckout::mode()==='','insecure requests cannot offer checkout');
        $secure=true;
        foreach (['http://shop.example.test','https://shop.example.test/../','https://shop.example.test/?value=1',
            'https://user@shop.example.test/','https://shop.example.test/#section'] as $base) {
            putenv('CX_STRIPE_BASE='.$base);
            check(StripeCheckout::mode()==='','reject unsafe or ambiguous return address');
        }
        putenv('CX_STRIPE_BASE=https://shop.example.test/community/');
        putenv('CX_STRIPE_TAX=unknown');
        check(StripeCheckout::mode()==='','invalid tax settings cannot silently remove tax');
        putenv('CX_STRIPE_TAX');
        check(StripeCheckout::mode()==='test' && !StripeCheckout::eligible(['currency'=>'USD','total'=>0]) &&
            !StripeCheckout::eligible(['currency'=>'EUR','total'=>100000000]),'test mode and amount bounds');
        $confirm($id,'test');
        $user(3);
        rejects(fn()=>atomic(fn()=>StripeCheckout::reserve($id,3)),'Order not found');
        $user(2);
        rejects(fn()=>atomic(fn()=>StripeCheckout::reserve($id,2)),'Details have changed');
        configure('commerce_access','hidden');
        rejects(fn()=>$reserve($id),'unavailable');
        configure('commerce_access','members');
        $reserve($id);
        $p=StripeCheckout::payment($id);
        check($p['state']==='starting' && $p['member']===2 && $p['amount']===1200,'server owns order member and amount');
        $request=[];
        $lost=static function($url,$data,$key) use(&$request) {
            global $db;
            check(!$db->inTransaction(),'provider call does not hold the SQLite lock');
            $request=[$url,$data,$key];
            throw new Problem('Lost mock response',502);
        };
        try {StripeCheckout::launch($id,2,$lost);} catch (Problem $e) {check($e->getCode()===502,'lost response');}
        check((bool)$request && StripeCheckout::payment($id)===$p,'failed request remains safely retryable');
        $reserve($id);
        $session=$start($id);
        rejects(fn()=>StripeCheckout::launch($id,2,fn()=>['url'=>'https://other.example.test/']+$session),'latest payment');
        rejects(fn()=>StripeCheckout::launch($id,2,fn()=>['amount_total'=>1]+$session),'latest payment');
        StripeCheckout::launch($id,2,static function($url,$data,$key) use($request,$session) {
            check($request===[$url,$data,$key] && $url==='https://api.stripe.com/v1/checkout/sessions' &&
                $data['success_url']==='https://shop.example.test/community/?p=orders&id=1' && $data['success_url']===$data['cancel_url']
                && $data['line_items'][0]['price_data']['unit_amount']===1200 && $data['line_items'][0]['price_data']['currency']==='usd'
                && $data['payment_method_types']===['card'] && $data['automatic_tax']['enabled']==='false' &&
                $data['client_reference_id']===$key && strlen($key)===48,'fixed Stripe endpoint, exact retry, amount and subfolder');
            return $session;
        });
        check(str_contains($render($id,false),$session['url']) && !str_contains($render($id,true),$session['url']),
            'only buyer sees issued link');
        StripeCheckout::launch($id,2,static function($url,$data,$key) use($session) {
            check(str_ends_with($url,'/'.$session['id']) && !$data && !$key,'resume retrieves the issued session');
            return $session;
        });
        foreach (['cancelled','completed'] as $state) rejects(fn()=>$finish($id,$state),'payment status');
        $paid=$event($session);
        $raw=json_encode($paid,JSON_THROW_ON_ERROR);
        foreach ([$signature($raw,320),$signature($raw,-320),$signature($raw.' '),str_replace('v1=','v0=',$signature($raw))] as $sig)
            rejects(fn()=>StripeCheckout::receive($raw,$sig),'signature rejected');
        $send(array_replace_recursive($paid,['data'=>['object'=>['client_reference_id'=>'other']]]));
        foreach (['amount_total'=>1,'currency'=>'gbp','status'=>'open','payment_status'=>'unpaid','livemode'=>true,
            'id'=>'cs_test_wrong0000','expires_at'=>1,'mode'=>'subscription'] as $key=>$value) {
            $bad=array_replace_recursive($paid,['data'=>['object'=>[$key=>$value]]]);
            rejects(fn()=>$send($bad),'mismatch');
        }
        rejects(fn()=>$send($event($session,true,1)),'mismatch');
        check(StripeCheckout::payment($id)['state']==='open','invalid payments do not change the order');
        $expired=$event($session,false);
        $send($expired);$send($expired);
        check(StripeCheckout::payment($id)['state']==='expired' && !StripeCheckout::link(StripeCheckout::payment($id)),
            'verified expiry removes the old link exactly once');
        $reserve($id);
        check(StripeCheckout::payment($id)['reference']!==$p['reference'],'new checkout only after expiry');
        rejects(fn()=>$send($paid),'requires payment review');
        $session=$start($id);
        StripeCheckout::launch($id,2,fn()=>$session);
        $paid=$event($session);
        $send($paid);$send($paid);
        check(StripeCheckout::payment($id)['state']==='paid' && str_contains($render($id,false),'Simulated payment'),
            'test payment is visibly separate');
        rejects(fn()=>$finish($id,'completed'),'payment status');
        $finish($id,'cancelled');
        check(!value('SELECT count(*) FROM shop_memberships'),'test payment cannot create membership terms');

        // Use the same cart reservation path as a buyer. Exercise staff
        // cancellation on each releasable state without double-restocking.
        query('DELETE FROM limits');
        $stock=static fn()=>value('SELECT stock FROM shop_products WHERE id=1');
        $initial=$stock();
        $cartOrder=static function() use($stock,$initial,$confirm): int {
            $_POST=['revision'=>'1','quantity'=>'1'];
            atomic(fn()=>shopCartChange('commerce-add',1,2));
            $_POST=['manual'=>'1','revision'=>shopToken(shopCartRows(2))];
            atomic(fn()=>shopCheckout(2));
            $id=value('SELECT max(id) FROM shop_orders');
            $confirm($id,'test');
            check($stock()===$initial-1 && !shopCartRows(2),'confirmed order holds exactly one unit');
            return $id;
        };
        $cancelOnce=static function(int $id) use($finish,$stock,$initial,$reserve): void {
            $finish($id,'cancelled');
            rejects(fn()=>$finish($id,'cancelled'),'already changed');
            rejects(fn()=>$reserve($id),'unavailable');
            check($stock()===$initial && value('SELECT state FROM shop_orders WHERE id=?',[$id])==='cancelled',
                'cancellation restores inventory only once');
        };
        $id=$cartOrder();
        $cancelOnce($id);
        $id=$cartOrder();
        $reserve($id);
        $first=StripeCheckout::payment($id);
        query('UPDATE shop_payments SET expires=? WHERE id=?',[time()-10,$first['id']]);
        rejects(fn()=>$finish($id,'cancelled'),'payment status');
        rejects(fn()=>$reserve($id),'Waiting for');
        check(value('SELECT count(*) FROM shop_payments WHERE order_id=?',[$id])===1,'unissued attempts retain the grace window');
        query('UPDATE shop_payments SET expires=? WHERE id=?',[time()-310,$first['id']]);
        $reserve($id);
        check(StripeCheckout::payment($id)['reference']!==$first['reference'] &&
            value("SELECT count(*) FROM shop_payments WHERE order_id=? AND state='expired'",[$id])===1,
            'unissued attempt gets one new reference only after grace');
        query('UPDATE shop_payments SET expires=? WHERE id=?',[time()-310,StripeCheckout::payment($id)['id']]);
        $cancelOnce($id);

        // The buyer can lose access while the provider is preparing a link.
        // The previous reservation stays retryable but the URL stays private.
        $id=$cartOrder();
        $reserve($id);
        $session=$start($id);
        unset($_SESSION['stripe_link']);
        rejects(fn()=>StripeCheckout::launch($id,2,static function() use($session) {
            query('UPDATE users SET version=version+1 WHERE id=2');
            return $session;
        }),'account changed');
        check(!isset($_SESSION['stripe_link']) && StripeCheckout::payment($id)['state']==='starting',
            'revoked session receives no checkout URL');
        $user(2);
        $reserve($id);
        // Two overlapping preparations can share only one durable session.
        rejects(fn()=>StripeCheckout::launch($id,2,static function() use($id,$session) {
            StripeCheckout::launch($id,2,fn()=>$session);
            return $session;
        }),'Order or account changed');
        check(StripeCheckout::payment($id)['state']==='open' && value('SELECT count(*) FROM shop_payments WHERE order_id=?',[$id])===1,
            'competing retry opens just one checkout');
        configure('commerce_access','hidden');
        check(!str_contains($render($id,false),$session['url']),'closed store hides existing checkout URL');
        $late=$event($session,false);
        $send($late);
        $cancelOnce($id);
        $send($late);
        check($stock()===$initial,'late duplicate expiry after checkout closure does not release stock twice');
        configure('commerce_access','members');
        query('DELETE FROM limits');

        // Exercise the live-only logic entirely through the mock transport.
        putenv('CX_STRIPE_MODE=live');putenv('CX_STRIPE_SECRET=rk_live_'.bin2hex(random_bytes(24)));
        putenv('CX_STRIPE_TAX=exclusive');
        $id=$order();$confirm($id,'live');$reserve($id);
        $session=$start($id);
        StripeCheckout::launch($id,2,static function($url,$data) use($session) {
            check($data['billing_address_collection']==='required' && $data['automatic_tax']['enabled']==='true' &&
                $data['line_items'][0]['price_data']['tax_behavior']==='exclusive','tax is explicitly exclusive and address required');
            return $session;
        });
        $paid=$event($session,true,96);
        foreach ([['amount_total'=>1200],['amount_subtotal'=>1199],['automatic_tax'=>['enabled'=>false]],
            ['automatic_tax'=>['status'=>'failed']],['billing_address_collection'=>'auto'],['total_details'=>['amount_tax'=>-1]],
            ['total_details'=>['amount_shipping'=>10]],['total_details'=>['amount_discount'=>10]]] as $bad) {
            rejects(fn()=>$send(array_replace_recursive($paid,['data'=>['object'=>$bad]])),'mismatch');
        }
        putenv('CX_AUDIT_KEY=invalid');
        rejects(fn()=>$send($paid),'Audit key unavailable');
        putenv('CX_AUDIT_KEY');
        check(StripeCheckout::payment($id)['state']==='open','audit failure rolls back the receipt');
        $send($paid);
        $count=value('SELECT count(*) FROM audit');
        $send($paid);
        $send(['id'=>'evt_'.bin2hex(random_bytes(8))]+$paid);
        check(value('SELECT count(*) FROM audit')===$count && !value('SELECT count(*) FROM shop_memberships') &&
            value('SELECT state FROM shop_orders WHERE id=?',[$id])==='confirmed','duplicate receipts have no effect and never fulfill');
        foreach ([true,false] as $manage) {
            $html=$render($id,$manage);
            check(str_contains($html,'USD 12.96') && str_contains($html,'USD 0.96') && str_contains($html,'USD 12.00')
                && str_contains($html,'pi_')===$manage,'admin and member view verified subtotal, tax and payment');
        }
        rejects(fn()=>$finish($id,'cancelled'),'payment status');
        rejects(fn()=>$reserve($id),'unavailable');
        $finish($id,'completed');
        $send($paid);
        check(value('SELECT count(*) FROM shop_memberships')===1 && value("SELECT count(*) FROM shop_orders WHERE state='completed'")===1,
            'staff fulfillment starts terms exactly once');
        $stored=json_encode([rows('SELECT * FROM shop_payments'),rows('SELECT * FROM audit'),rows('SELECT * FROM settings')]);
        check(!str_contains($stored,'discard') && !str_contains($stored,'checkout.stripe.com') && !str_contains($stored,'whsec_') &&
            !str_contains($stored,'rk_live_'),'no personal payloads, checkout URLs or secrets written to application tables');
        if (is_file(__DIR__.'/public/index.php')) {
            withServer($site,static function(string $base) use($id,$paid,$signature,$password) {
                $raw=json_encode($paid,JSON_THROW_ON_ERROR);
                foreach ([400=>$signature($raw.' '),204=>$signature($raw)] as $status=>$header) {
                    $ch=curl_init($base.'/?p=stripe-webhook');
                    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_PROXY=>'',CURLOPT_TIMEOUT=>10,
                        CURLOPT_HTTPHEADER=>['Content-Type: application/json','Stripe-Signature: '.$header],CURLOPT_POSTFIELDS=>$raw]);
                    check(curl_exec($ch)==='' && curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===$status,'loopback raw webhook response');
                }
                foreach (['owner'=>'commerce-orders','buyer'=>'orders','visitor'=>'orders'] as $who=>$route) {
                    $client=new TestClient($base);
                    $client->request('?p=login');
                    $client->action('login',['email'=>$who.'@example.test','password'=>$password]);
                    $history=$client->request('?p='.$route);
                    check(str_contains($history,'USD 12.96')===($who!=='visitor') &&
                        str_contains($history,'Tax USD 0.96')===($who!=='visitor'),'history and tax scoped to buyer and administrator');
                    $client->request('?p='.$route.'&id='.$id,null,$who==='visitor'?404:200);
                }
            });
        }
        verifyDatabase();
        echo "Hosted checkout mock payments, webhook validation, expiry, tax and manual fulfillment passed.\n";
    } finally {
        [$db,$secure,$admin,$me,$_POST,$_SESSION]=$saved;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    stripeCheckoutTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
