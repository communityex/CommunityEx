<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/StripeBilling.php';
require_once __DIR__.'/StripeBillingEvents.php';

/** Model a card subscription and current Stripe objects entirely in memory.
 * The transport has no fallback to a remote endpoint. */
function stripeBillingEventTests(string $dir): void {
    global $db,$secure;
    $saved=[$db??null,$secure??null];
    $site=$dir.'/stripe-events-'.bin2hex(random_bytes(10));
    ensure(mkdir($site,0700),'Cannot create subscription fixture.');
    $env=[];
    foreach (['CX_DATA'=>$site,'CX_SECURITY_PROFILE'=>'standard','CX_AUDIT_KEY'=>null,
        'CX_STRIPE_MODE'=>'test','CX_STRIPE_BILLING'=>null,'CX_STRIPE_TAX'=>null,
        'CX_STRIPE_SECRET'=>'sk_test_'.bin2hex(random_bytes(20)),
        'CX_STRIPE_WEBHOOK'=>'whsec_'.bin2hex(random_bytes(20)),
        'CX_STRIPE_BASE'=>'https://billing.example.test/'] as $key=>$val) {
        $env[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        $db=connect(true);
        $secure=true;
        $now=time();
        $member=add('users',['name'=>'Subscriber','email'=>'subscriber@example.test','joined'=>1,'role'=>'member']);
        $customer='cus_Abc1234';
        $cref=bin2hex(random_bytes(24));
        add('billing_customers',['member'=>$member,'mode'=>'test','customer'=>$customer,'reference'=>$cref,'created'=>$now]);
        $objects=[];
        $calls=0;
        $hook=null;
        $transport=static function(string $url,array $data,string $key) use(&$objects,&$calls,&$hook): array {
            global $db;
            check(!$db->inTransaction() && !$data && $key==='' && str_starts_with($url,'https://api.stripe.com/v1/'),
                'provider verification uses GET outside the write lock');
            $calls++;
            $id=basename(parse_url($url,PHP_URL_PATH));
            check(isset($objects[$id]) && (!str_starts_with($id,'in_') || str_ends_with($url,'?expand%5B%5D=payments')),
                'only expected resources and explicit invoice payments expansion');
            $result=$objects[$id];
            if ($hook) $hook($id);
            return $result;
        };
        $event=static function(string $type,array $object,int $created=0): array {
            return ['object'=>'event','id'=>'evt_'.bin2hex(random_bytes(8)),'type'=>$type,'created'=>$created?:time(),
                'livemode'=>false,'data'=>['object'=>$object]];
        };
        $send=static function(array $event) use($transport): void {
            $raw=json_encode($event,JSON_THROW_ON_ERROR);
            $t=time();
            $sig=hash_hmac('sha256',$t.'.'.$raw,(string)getenv('CX_STRIPE_WEBHOOK'));
            StripeCheckout::receive($raw,"t=$t,v1=$sig",$transport);
        };
        $new=static function(string $n,int $tax=0) use(&$objects,$member,$customer,$cref,$now): array {
            $ref=bin2hex(random_bytes(24));
            $offer=['name'=>'Pass '.$n,'price'=>1200,'currency'=>'GBP','cadence'=>'month','interval_count'=>1,
                'created'=>$now-20,'updated'=>$now-20,'revision'=>1];
            $plan=add('billing_plans',$offer);
            $checkout='cs_test_Abc123'.$n;
            $id=add('billing_subscriptions',$offer+['member'=>$member,'plan'=>$plan,'mode'=>'test','customer'=>$customer,
                'state'=>'open','reference'=>$ref,'expires'=>$now+3600,'checkout'=>$checkout,'tax_enabled'=>(int)(bool)$tax]);
            $objects[$customer]=['id'=>$customer,'object'=>'customer','livemode'=>false,
                'metadata'=>['cx_customer'=>$cref],'email'=>'discard@example.test'];
            $common=['livemode'=>false,'customer'=>$customer,'currency'=>'gbp'];
            $meta=['cx_subscription'=>$ref];
            $auto=['enabled'=>(bool)$tax,'status'=>$tax?'complete':null];
            $sub='sub_Abc123'.$n;
            $price='price_Abc123'.$n;
            $objects[$checkout]=$common+['id'=>$checkout,'object'=>'checkout.session','mode'=>'subscription',
                'status'=>'complete','payment_status'=>'paid','subscription'=>$sub,'metadata'=>$meta,'client_reference_id'=>$ref,
                'billing_address_collection'=>$tax?'required':null,'automatic_tax'=>$auto,'amount_subtotal'=>1200,
                'amount_total'=>1200+$tax,'expires_at'=>$now+3600,'total_details'=>['amount_tax'=>$tax,'amount_discount'=>0]];
            $objects[$sub]=$common+['id'=>$sub,'object'=>'subscription','status'=>'active','metadata'=>$meta,
                'collection_method'=>'charge_automatically','cancel_at_period_end'=>false,'automatic_tax'=>['enabled'=>(bool)$tax],
                'items'=>['has_more'=>false,'data'=>[['subscription'=>$sub,'id'=>'si_Abc123'.$n,'quantity'=>1,
                    'price'=>['id'=>$price,'livemode'=>false,'unit_amount'=>1200,'type'=>'recurring','billing_scheme'=>'per_unit',
                        'currency'=>'gbp','tax_behavior'=>$tax?'exclusive':'unspecified',
                        'recurring'=>['interval'=>'month','interval_count'=>1,'usage_type'=>'licensed']]]]]];
            $cycle=static function(string $cycle,int $start,int $end,string $status='paid')
                use(&$objects,$n,$sub,$meta,$price,$auto,$common,$tax): array {
                $suffix='Abc123'.$n.$cycle;
                $invoice='in_'.$suffix;
                $pi='pi_'.$suffix;
                $ch='ch_'.$suffix;
                $total=1200+$tax;
                $objects[$sub]['items']['data'][0]['current_period_start']=$start;
                $objects[$sub]['items']['data'][0]['current_period_end']=$end;
                $objects[$sub]['latest_invoice']=$invoice;
                $objects[$invoice]=$common+['id'=>$invoice,'object'=>'invoice','created'=>$start,'status'=>$status,
                    'billing_reason'=>$cycle==='1'?'subscription_create':'subscription_cycle','collection_method'=>'charge_automatically',
                    'automatic_tax'=>$auto,'total_taxes'=>$tax?[['amount'=>$tax,'tax_behavior'=>'exclusive']]:[],
                    'subtotal'=>1200,'total'=>$total,'amount_due'=>$total,'amount_paid'=>$status==='paid'?$total:0,
                    'amount_remaining'=>$status==='paid'?0:$total,
                    'parent'=>['type'=>'subscription_details','subscription_details'=>['metadata'=>$meta,'subscription'=>$sub]],
                    'lines'=>['has_more'=>false,'data'=>[['parent'=>['type'=>'subscription_item_details',
                        'subscription_item_details'=>['subscription'=>$sub,'subscription_item'=>'si_Abc123'.$n,'proration'=>false]],
                        'pricing'=>['type'=>'price_details','price_details'=>['price'=>$price]],'currency'=>'gbp',
                        'amount'=>1200,'quantity'=>1,'quantity_decimal'=>'1','period'=>['start'=>$start,'end'=>$end]]]],
                    'payments'=>['has_more'=>false,'data'=>[['payment'=>['type'=>'payment_intent','payment_intent'=>$pi],
                        'amount_paid'=>$total,'amount_requested'=>$total,'is_default'=>true,
                        'invoice'=>$invoice,'livemode'=>false,'status'=>'paid','currency'=>'gbp']]]];
                $objects[$pi]=$common+['object'=>'payment_intent','id'=>$pi,'status'=>'succeeded','latest_charge'=>$ch,
                    'amount_received'=>$total,'amount'=>$total,'client_secret'=>'discard_secret'];
                $objects[$ch]=$common+['object'=>'charge','id'=>$ch,'payment_intent'=>$pi,'status'=>'succeeded','paid'=>true,
                    'payment_method_details'=>['type'=>'card'],'amount'=>$total,'amount_captured'=>$total,
                    'captured'=>true,'refunded'=>false,'amount_refunded'=>0,'disputed'=>false];
                return [$invoice,$pi,$ch];
            };
            return [$id,$checkout,$sub,$cycle];
        };
        $row=static fn(int $id):array=>one('SELECT * FROM billing_subscriptions WHERE id=?',[$id]);
        $receipt=static fn(string $id):?array=>one('SELECT * FROM billing_invoices WHERE invoice=?',[$id]);
        [$id,$checkout,$sub,$cycle]=$new('A',240);
        [$inv,$pi,$ch]=$cycle('1',$now-86400,$now+86400);
        $first=$event('invoice.paid',$objects[$inv],$now-10);
        $send($event('invoice.paid',['parent'=>null]+$objects[$inv]));
        $send($event('invoice.created',$objects[$inv]));
        $send($event('customer.subscription.created',['metadata'=>[]]+$objects[$sub]));
        $send($event('checkout.session.completed',['metadata'=>[]]+$objects[$checkout]));
        $send($event('charge.refunded',['customer'=>'cus_Other123']+$objects[$ch]));
        check(!$calls,'unrelated and unsubscribed events ignored before any reads from Stripe');
        $objects['ch_Other123']=['id'=>'ch_Other123','customer'=>'cus_Other123']+$objects[$ch];
        $send($event('charge.dispute.created',['object'=>'dispute','id'=>'dp_Other123','charge'=>'ch_Other123','livemode'=>false]));
        check(!value('SELECT COUNT(*) FROM billing_events'),'unrelated customer dispute cannot change local history');
        $disputed=$event('charge.dispute.created',['object'=>'dispute','id'=>'dp_Early123','charge'=>$ch,'livemode'=>false]);
        rejects(fn()=>$send($disputed),'mismatch');
        foreach ([['livemode'=>true],['account'=>'acct_Abc1234']] as $bad) rejects(fn()=>$send($bad+$first),'Unexpected Stripe event');
        rejects(fn()=>atomic(fn()=>$send($first)),'mismatch');
        foreach ([
            [$customer,['metadata'=>['cx_customer'=>'wrong']]],
            [$checkout,['customer'=>'cus_Other123']],[$checkout,['amount_total'=>1200]],[$checkout,['payment_status'=>'unpaid']],
            [$checkout,['subscription'=>'sub_Other123']],[$sub,['metadata'=>['cx_subscription'=>'wrong']]],
            [$sub,['items'=>['has_more'=>true]]],[$sub,['items'=>['data'=>[['price'=>['recurring'=>['interval'=>'day']]]]]]],
            [$sub,['items'=>['data'=>[['quantity'=>2]]]]],[$sub,['items'=>['data'=>[['price'=>['unit_amount'=>1199]]]]]],
            [$inv,['amount_paid'=>0]],[$inv,['amount_remaining'=>1]],[$inv,['amount_due'=>1200]],[$inv,['currency'=>'usd']],
            [$inv,['billing_reason'=>'manual']],[$inv,['automatic_tax'=>['status'=>'failed']]],
            [$inv,['total_taxes'=>[['tax_behavior'=>'inclusive']]]],
            [$inv,['parent'=>['subscription_details'=>['subscription'=>'sub_Other123']]]],
            [$inv,['lines'=>['data'=>[['quantity_decimal'=>'1.25']]]]],[$inv,['lines'=>['data'=>[['period'=>['end'=>$now+999999]]]]]],
            [$inv,['lines'=>['data'=>[['pricing'=>['price_details'=>['price'=>'price_Other123']]]]]]],
            [$inv,['payments'=>null]],[$inv,['payments'=>['data'=>[['payment'=>['type'=>'payment_record']]]]]],
            [$inv,['payments'=>['data'=>[['is_default'=>false]]]]],[$ch,['payment_method_details'=>['type'=>'sepa_debit']]],
            [$pi,['amount_received'=>1200]],[$pi,['status'=>'processing']],[$ch,['amount_captured'=>1439]],[$ch,['captured'=>false]]
        ] as [$resource,$bad]) {
            $before=$objects[$resource];
            $objects[$resource]=array_replace_recursive($before,$bad);
            rejects(fn()=>$send($first),'mismatch');
            $objects[$resource]=$before;
        }
        $hook=static function(string $key) use($id,$ch) {
            if ($key===$ch) query('UPDATE billing_subscriptions SET updated=updated+1 WHERE id=?',[$id]);
        };
        rejects(fn()=>$send($first),'mismatch');
        $hook=null;
        putenv('CX_AUDIT_KEY=invalid');
        rejects(fn()=>$send($first),'Audit key unavailable');
        putenv('CX_AUDIT_KEY');
        check($row($id)['state']==='open' && !$receipt($inv) && !value('SELECT COUNT(*) FROM billing_events'),
            'failed verification, concurrent changes and audit errors grant nothing and keep the delivery retryable');
        $send($first);
        check($row($id)['state']==='active' && $row($id)['paid_until']===$now+86400 &&
            $row($id)['subscription']===$sub && $receipt($inv)['tax']===240 && $receipt($inv)['charge']===$ch,
            'paid invoice before checkout completion binds correct member and exact paid period despite closed enrollment');
        $count=$calls;
        $send($first);
        check($calls===$count && value('SELECT COUNT(*) FROM billing_events')===1,'exact replay is read-free and idempotent');
        $send($event('checkout.session.completed',$objects[$checkout]));
        $send($event('customer.subscription.created',$objects[$sub]));
        check(value('SELECT COUNT(*) FROM billing_invoices')===1,'separate confirmations never duplicate an invoice');
        $objects[$sub]['cancel_at_period_end']=true;
        $send($event('customer.subscription.updated',$objects[$sub]));
        check($row($id)['cancel_at_period_end']===1 && $row($id)['paid_until']===$now+86400,
            'scheduled cancellation retains only the existing paid term');
        $objects[$sub]['cancel_at_period_end']=false;
        $objects[$sub]['status']='paused';
        $send($event('customer.subscription.paused',$objects[$sub]));
        check($row($id)['state']==='paused' && !$row($id)['paid_until'],'paused subscription grants no access');
        $objects[$sub]['status']='active';
        $send($event('customer.subscription.resumed',$objects[$sub]));
        check($row($id)['state']==='active','resumption rechecks the charge');
        $objects[$ch]['amount_refunded']=50;
        $send($event('charge.refunded',$objects[$ch]));
        $send($event('invoice.paid',$objects[$inv]));
        check($row($id)['state']==='review' && !$row($id)['paid_until'] && $receipt($inv)['state']==='refunded',
            'partial refund blocks current term and stale paid events cannot restore access');
        $objects[$sub]['status']='canceled';
        $send($event('customer.subscription.deleted',$objects[$sub]));
        $objects[$sub]['status']='active';
        $send($event('invoice.paid',$objects[$inv]));
        check($row($id)['state']==='canceled' && !$row($id)['paid_until'],'cancellation terminal, including stale events');

        [$id,$checkout,$sub,$cycle]=$new('B');
        [$oldInv,,$oldCharge]=$cycle('1',$now-86400,$now-30);
        $send($event('checkout.session.completed',$objects[$checkout]));
        check($row($id)['paid_until']<time(),'late delivery cannot extend an expired period');
        [$inv]=$cycle('2',$now-30,$now+86400,'open');
        $objects[$sub]['status']='past_due';
        $failed=$event('invoice.payment_failed',$objects[$inv],$now-10);
        $send($failed);
        check($row($id)['state']==='past_due' && !$row($id)['paid_until'] && $receipt($inv)['state']==='failed',
            'failed renewal suspends entitlement');
        $send($event('invoice.payment_action_required',$objects[$inv]));
        $send($event('customer.subscription.updated',$objects[$sub]));
        check($row($id)['state']==='action_required','open invoice retains action-required notice');
        $objects[$sub]['status']='active';
        [$inv,,$charge]=$cycle('2',$now-30,$now+86400);
        $send($event('invoice.paid',$objects[$inv],$now-5));
        $send($event('invoice.payment_failed',$failed['data']['object'],$now-15));
        $send($event('invoice.paid',$objects[$oldInv],$now-60));
        check($row($id)['state']==='active' && $row($id)['paid_until']===$now+86400 && $receipt($inv)['state']==='paid' &&
            value('SELECT COUNT(*) FROM billing_invoices WHERE entry=?',[$id])===2,
            'renewal reconciles latest paid invoice despite reordered old snapshots');
        $objects[$oldCharge]['amount_refunded']=1200;
        $send($event('charge.refunded',$objects[$oldCharge]));
        check($receipt($oldInv)['state']==='refunded' && $row($id)['state']==='active',
            'historic refund cannot revoke a later verified charge');
        $objects[$charge]['disputed']=true;
        $dispute=['object'=>'dispute','id'=>'dp_Abc123','charge'=>$charge,'livemode'=>false];
        $send($event('charge.dispute.created',$dispute));
        $send($event('charge.dispute.closed',$dispute));
        $objects[$charge]['disputed']=false;
        $send($event('invoice.paid',$objects[$inv]));
        check($row($id)['state']==='review' && $receipt($inv)['state']==='disputed' && !$row($id)['paid_until'],
            'closed dispute alone does not restore access');

        [$id,$checkout,$sub,$cycle]=$new('C');
        $objects[$checkout]['payment_status']='unpaid';
        $objects[$checkout]['subscription']=null;
        $objects[$checkout]['status']='expired';
        $send($event('checkout.session.expired',$objects[$checkout]));
        check($row($id)['state']==='expired' && !$row($id)['subscription'],'provider-confirmed expiry closes unused reservation');

        [$id,$checkout,$sub,$cycle]=$new('D');
        [$inv,,$charge]=$cycle('1',$now-10,$now+86400);
        $objects[$charge]['amount_refunded']=1200;
        $send($event('invoice.paid',$objects[$inv]));
        check($row($id)['state']==='review' && !$row($id)['paid_until'],'refund before invoice delivery cannot cause a grant');
        [$id,$checkout,$sub,$cycle]=$new('E');
        [$inv,,$charge]=$cycle('1',$now-10,$now+86400);
        $late=$event('invoice.paid',$objects[$inv],$now);
        $hook=static function(string $key) use(&$hook,$charge,&$objects,$send,$event,$now,$sub) {
            if ($key!==$charge) return;
            $hook=null;
            $objects[$sub]['status']='canceled';
            $send($event('customer.subscription.deleted',$objects[$sub],$now));
        };
        rejects(fn()=>$send($late),'mismatch');
        $send($late);
        check($row($id)['state']==='canceled' && !$receipt($inv),'concurrent cancellation wins over in-flight older charge read');
        $stored=json_encode([rows('SELECT * FROM billing_events'),rows('SELECT * FROM audit'),rows('SELECT * FROM billing_invoices')]);
        check(!str_contains($stored,'discard') && !str_contains($stored,'whsec_') && !str_contains($stored,'sk_test_'),
            'audit and receipt history exclude payment payloads and credentials');
        echo "Stripe recurring invoices, captured charges, tax, replay, renewal and cancellation tests passed.\n";
    } finally {
        [$db,$secure]=$saved;
        foreach ($env as $key=>$val) putenv($val===false?$key:$key.'='.$val);
        clearTestDir($site);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    stripeBillingEventTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
