<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Commerce.php';
require_once __DIR__.'/Flood.php';
require_once __DIR__.'/StripeBilling.php';

/** Synthetic provider. No real API keys, network requests or card details. */
final class BillingTestService {
    public array $calls=[], $customers=[], $sessions=[], $receipts=[];
    public bool $locked=false, $changedRequest=false;
    public ?Closure $intercept=null;

    public function __invoke(string $url,array $data,string $key): array {
        global $db;
        $this->locked=$this->locked || $db->inTransaction();
        $base='https://api.stripe.com/v1/';
        $path=substr($url,strlen($base));
        $mode=getenv('CX_STRIPE_MODE');
        $live=$mode==='live';
        $this->calls[]=[$url,$data,$key];
        if (!str_starts_with($url,$base)) throw new RuntimeException('Unexpected provider');
        if ($key!=='' && isset($this->receipts[$key])) {
            [$priorPath,$priorData,$reply]=$this->receipts[$key];
            if ($path!==$priorPath || $data!==$priorData) $this->changedRequest=true;
        } elseif ($path==='customers') {
            $id='cus_'.bin2hex(random_bytes(10));
            $reply=$this->customers[$id]=['object'=>'customer','id'=>$id,'livemode'=>$live,'metadata'=>$data['metadata']];
        } elseif ($path==='checkout/sessions') {
            $id='cs_'.$mode.'_'.bin2hex(random_bytes(12));
            $price=$data['line_items'][0]['price_data'];
            $tax=$data['automatic_tax']['enabled']==='true';
            $reply=$this->sessions[$id]=[
                'object'=>'checkout.session','id'=>$id,'livemode'=>$live,'mode'=>$data['mode'],
                'status'=>'open','payment_status'=>'unpaid','customer'=>$data['customer'],
                'client_reference_id'=>$data['client_reference_id'],'metadata'=>$data['metadata'],
                'expires_at'=>$data['expires_at'],'currency'=>$price['currency'],
                'amount_subtotal'=>$price['unit_amount'],'amount_total'=>$price['unit_amount']+($tax?75:0),
                'automatic_tax'=>['enabled'=>$tax],'billing_address_collection'=>$data['billing_address_collection']??'auto',
                'total_details'=>['amount_tax'=>$tax?75:0,'amount_discount'=>0,'amount_shipping'=>0],
                'url'=>'https://checkout.stripe.com/c/pay/'.$id.'#synthetic',
            ];
        } elseif ($path==='billing_portal/sessions') {
            $reply=['object'=>'billing_portal.session','id'=>'bps_'.bin2hex(random_bytes(12)),
                'customer'=>$data['customer'],'livemode'=>$live,'return_url'=>$data['return_url'],
                'url'=>'https://billing.stripe.com/p/session?secret=test_'.bin2hex(random_bytes(18))];
        } elseif (str_starts_with($path,'customers/')) $reply=$this->customers[basename($path)];
        elseif (str_starts_with($path,'checkout/sessions/')) $reply=$this->sessions[basename($path)];
        elseif ($path==='invoices/in_example01?expand%5B%5D=payments')
            $reply=['id'=>'in_example01','object'=>'invoice','livemode'=>$live,'payments'=>['data'=>[]]];
        else throw new RuntimeException('Unexpected mock route');
        if ($key!=='') $this->receipts[$key]=[$path,$data,$reply];
        return $this->intercept?($this->intercept)($path,$reply):$reply;
    }
}

function stripeBillingTests(string $dir): void {
    global $db,$secure,$me,$admin;
    $saved=[$db??null,$secure??null,$me??null,$admin??false,$_POST];
    $settings=['CX_STRIPE_MODE'=>'test','CX_STRIPE_SECRET'=>'sk_test_'.bin2hex(random_bytes(18)),
        'CX_STRIPE_WEBHOOK'=>'whsec_'.bin2hex(random_bytes(18)),'CX_STRIPE_BASE'=>'https://shop.example.test/community/',
        'CX_STRIPE_BILLING'=>'1','CX_STRIPE_TAX'=>'off','CX_SECURITY_PROFILE'=>'standard','CX_AUDIT_KEY'=>null];
    $prior=[];
    foreach ($settings as $key=>$value) {
        $prior[$key]=getenv($key);
        putenv($value===null?$key:$key.'='.$value);
    }
    try {
        $db=connect(true,':memory:');
        $secure=true;
        $admin=false;
        foreach (['Owner','Buyer','Visitor'] as $name)
            add('users',['name'=>$name,'role'=>$name==='Owner'?'admin':'member','joined'=>1]);
        $me=one('SELECT * FROM users WHERE id=2');
        $addPlan=static fn(string $cadence='month',int $count=1)=>add('billing_plans',[
            'name'=>'Museum & Garden','active'=>1,'price'=>1500,'currency'=>'USD',
            'cadence'=>$cadence,'interval_count'=>$count,'created'=>1,'updated'=>1,
        ]);
        $monthly=$addPlan();
        $provider=new BillingTestService();
        $start=static fn(int $plan,int $revision=1)=>StripeBilling::start($plan,$revision,2,1,$provider);
        $portal=static fn()=>StripeBilling::portal(2,1,$provider);
        $reset=static function() {query('DELETE FROM limits');};
        $entry=static fn(int $plan)=>one('SELECT * FROM billing_subscriptions WHERE plan=? ORDER BY id DESC LIMIT 1',[$plan]);
        $home='https://shop.example.test/community/?p=subscriptions';
        $_POST=['member'=>3,'customer'=>'cus_otherAccount','amount'=>1,'currency'=>'GBP','return_url'=>'https://other.example.test/'];

        rejects(fn()=>$start($monthly),'unavailable');
        configure('commerce_access','members');
        rejects(fn()=>$start($monthly),'unavailable');
        configure('billing_enabled','1');
        rejects(fn()=>$start($monthly,2),'changed');
        rejects(fn()=>StripeBilling::start($monthly,1,3,1,$provider),'changed');
        rejects(fn()=>StripeBilling::start($monthly,1,2,2,$provider),'changed');
        rejects(fn()=>$start($addPlan('year',4)),'changed');
        rejects(fn()=>atomic(fn()=>$start($monthly)),'unavailable');
        rejects($portal,'latest status');
        query('UPDATE users SET blocked=1 WHERE id=2');
        rejects(fn()=>$start($monthly),'changed');
        query('UPDATE users SET blocked=0 WHERE id=2');
        putenv('CX_STRIPE_BILLING=0');
        rejects(fn()=>$start($monthly),'unavailable');
        rejects($portal,'unavailable');
        putenv('CX_STRIPE_BILLING=1');
        check(!$provider->calls,'foreign, inactive, stale or disabled attempts have no network activity');

        // Provider succeeded but the client did not receive the response.
        $provider->intercept=static function() {throw new RuntimeException('synthetic lost response');};
        rejects(fn()=>$start($monthly),'unavailable');
        $first=$provider->calls[0];
        check(count($provider->customers)===1 && !$entry($monthly),'lost customer response leaves no checkout');
        $provider->intercept=static function($path,$reply) {
            if ($path==='checkout/sessions') throw new RuntimeException('synthetic lost response');
            return $reply;
        };
        rejects(fn()=>$start($monthly),'unavailable');
        check($first===$provider->calls[1] && $first[2]!=='' && count($provider->customers)===1,'same customer creation key');
        $reserved=$entry($monthly);
        check($reserved['state']==='starting' && $reserved['checkout']===null,'unissued checkout reserved for retry');
        $provider->intercept=null;
        $url=$start($monthly);
        $open=$entry($monthly);
        check($open['state']==='open' && $reserved['reference']===$open['reference'] &&
            $provider->calls[2]===end($provider->calls) && !$provider->changedRequest,'stable checkout key and terms on retry');
        $sent=$provider->calls[2][1];
        check($sent['metadata']===['cx_subscription'=>$open['reference']] &&
            $sent['subscription_data']['metadata']===$sent['metadata'] && $sent['client_reference_id']===$open['reference'] &&
            $sent['customer']===$open['customer'] && $sent['mode']==='subscription','server-owned references');
        check($sent['cancel_url']===$home && $sent['success_url']===$home && $sent['payment_method_types']===['card'] &&
            $sent['automatic_tax']===['enabled'=>'false'] && $sent['line_items']===[['quantity'=>1,'price_data'=>[
                'currency'=>'usd','unit_amount'=>1500,'product_data'=>['name'=>'Museum & Garden'],
                'recurring'=>['interval'=>'month','interval_count'=>1]]]],'approved recurring terms only');
        check($start($monthly)===$url && count($provider->sessions)===1 && value('SELECT count(*) FROM billing_subscriptions')===1,
            'resume by retrieval without creating another subscription');
        check(end($provider->calls)===['https://api.stripe.com/v1/checkout/sessions/'.$open['checkout'],[],''],'GET has no idempotency key');
        $reset();
        foreach ([
            ['customer'=>'cus_unrelated000'],['metadata'=>[]],['client_reference_id'=>'other'],['livemode'=>true],
            ['amount_total'=>1200],['amount_subtotal'=>100],['currency'=>'gbp'],['status'=>'complete'],
            ['payment_status'=>'paid'],['mode'=>'payment'],['expires_at'=>0],['automatic_tax'=>['enabled'=>true]],
            ['url'=>'https://checkout.stripe.com.example.test/c/pay/'.$open['checkout']],
            ['url'=>'https://checkout.stripe.com/c/pay/cs_test_otherAccount'],
        ] as $replace) {
            $provider->intercept=static fn($path,$reply)=>$reply['object']==='checkout.session'?$replace+$reply:$reply;
            rejects(fn()=>$start($monthly),'latest status');
            $reset();
        }
        $provider->intercept=null;
        query("UPDATE billing_subscriptions SET state='active' WHERE plan=?",[$monthly]);
        rejects(fn()=>$start($monthly),'latest status');
        check(count($provider->sessions)===1,'active plan cannot be purchased twice');

        putenv('CX_STRIPE_TAX=exclusive');
        $quarter=$addPlan('month',3);
        $start($quarter);
        $taxed=end($provider->calls)[1];
        check(count($provider->customers)===1 && $taxed['customer']===$open['customer'] &&
            $taxed['automatic_tax']===['enabled'=>'true'] && $taxed['billing_address_collection']==='required' &&
            $taxed['customer_update']===['address'=>'auto'] && $taxed['line_items'][0]['price_data']['tax_behavior']==='exclusive' &&
            $taxed['line_items'][0]['price_data']['recurring']['interval_count']===3,'exclusive tax, quarterly price, customer reuse');
        putenv('CX_STRIPE_TAX=off');
        rejects(fn()=>$start($quarter),'changed');

        // The provider callback can model a simultaneous administrative action
        // only if the SQLite writer was released before the request.
        $weekly=$addPlan('week');
        $provider->intercept=static function($path,$reply) use($weekly) {
            if ($path==='checkout/sessions') query('UPDATE billing_plans SET revision=revision+1 WHERE id=?',[$weekly]);
            return $reply;
        };
        rejects(fn()=>$start($weekly),'changed');
        check($entry($weekly)['state']==='starting','stale revision cannot issue a link');
        $provider->intercept=null;
        query('UPDATE billing_subscriptions SET expires=? WHERE plan=?',[time()-301,$weekly]);
        $start($weekly,2);
        check($entry($weekly)['state']==='open' && value("SELECT count(*) FROM billing_subscriptions WHERE state='expired'")===1,
            'only an unissued checkout can expire by local grace');
        query('UPDATE billing_subscriptions SET expires=? WHERE plan=?',[time()-301,$weekly]);
        rejects(fn()=>$start($weekly,2),'latest status');

        $reset();
        $parallel=$addPlan('day');
        $nested=null;
        $provider->intercept=static function($path,$reply) use($provider,$start,$parallel,&$nested) {
            if ($path==='checkout/sessions') {
                $provider->intercept=null;
                $nested=$start($parallel);
            }
            return $reply;
        };
        $outer=$start($parallel);
        check($outer===$nested && value('SELECT count(*) FROM billing_subscriptions WHERE plan=?',[$parallel])===1 &&
            value('SELECT count(*) FROM audit WHERE event=?',['Opened Stripe test subscription checkout #'.$entry($parallel)['id']])===1,
            'simultaneous responses share one checkout and one audit entry');

        $reset();
        configure('commerce_access','hidden');
        configure('billing_enabled','0');
        $portalUrl=$portal();
        check(str_starts_with($portalUrl,'https://billing.stripe.com/p/session?secret=') &&
            end($provider->calls)[1]===['customer'=>$open['customer'],'return_url'=>$home],'own portal available when sales close');
        rejects(fn()=>StripeBilling::portal(3,1,$provider),'changed');
        foreach ([
            ['customer'=>'cus_unrelated000'],['livemode'=>true],['return_url'=>'https://other.example.test/'],
            ['url'=>'https://billing.stripe.com.example.test/p/session?secret=other'],
            ['url'=>'http://billing.stripe.com/p/session?secret=wrong'],['url'=>$portalUrl."\n"],
        ] as $replace) {
            $provider->intercept=static fn($path,$reply)=>$reply['object']==='billing_portal.session'?$replace+$reply:$reply;
            rejects($portal,'latest status');
        }
        $provider->intercept=static fn($path,$reply)=>['metadata'=>['cx_customer'=>'other']]+$reply;
        rejects($portal,'latest status');
        check(str_contains(end($provider->calls)[0],'/v1/customers/'),'refuse mismatched customer before portal POST');
        $provider->intercept=static function($path,$reply) {
            if ($path==='billing_portal/sessions') query('UPDATE users SET version=2 WHERE id=2');
            return $reply;
        };
        rejects($portal,'changed');
        $provider->intercept=null;
        query('UPDATE users SET version=1 WHERE id=2');
        check(!value("SELECT 1 FROM audit WHERE event LIKE '%secret=%' OR event LIKE 'https://%'"),'no portal URLs in history');

        $reset();
        configure('commerce_access','members');
        configure('billing_enabled','1');
        putenv('CX_STRIPE_MODE=live');
        putenv('CX_STRIPE_SECRET=sk_live_'.bin2hex(random_bytes(18)));
        rejects($portal,'latest status');
        $start($monthly);
        check($entry($monthly)['mode']==='live' && $entry($monthly)['customer']!==$open['customer'] &&
            count($provider->customers)===2,'test customer never reused for live-mode fixtures');
        putenv('CX_STRIPE_BILLING=0');
        check(StripeBilling::retrieve('invoice','in_example01',$provider)['payments']['data']===[],
            'invoice reconciliation requests expanded payments even while new sales are off');
        rejects(fn()=>StripeBilling::retrieve('invoice','in_example01?expand=other',$provider),'latest status');
        rejects(fn()=>StripeBilling::retrieve('checkout',$open['checkout'],$provider),'latest status');
        putenv('CX_STRIPE_BILLING=1');
        $me=one('SELECT * FROM users WHERE id=3');
        query("INSERT INTO billing_customers(member,mode,reference,created) VALUES(3,'live',?,?)",
            [bin2hex(random_bytes(24)),time()-86400]);
        rejects(fn()=>StripeBilling::start($monthly,1,3,1,$provider),'latest status');
        check(!$provider->locked && !$provider->changedRequest,'no transport under a write lock or divergent idempotency reuse');
        verifyDatabase();
    } finally {
        [$db,$secure,$me,$admin,$_POST]=$saved;
        foreach ($prior as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    stripeBillingTests(sys_get_temp_dir());
    echo "PASS $checks mock billing assertions.\n";
}
