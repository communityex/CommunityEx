<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Actions.php';
require_once __DIR__.'/Commerce.php';
require_once __DIR__.'/Flood.php';
require_once __DIR__.'/PayPalCheckout.php';

/** In-memory Orders v2 service. All payments and identifiers are synthetic. */
final class PayPalTestService {
    public array $orders=[], $keys=[], $calls=[];
    public ?Closure $intercept=null;
    public bool $locked=false, $badKey=false, $verified=true;
    public int $captures=0;
    public string $status='COMPLETED';
    public function __invoke(string $url,?string $body,string $key): array {
        global $db;
        $this->locked=$this->locked || $db->inTransaction();
        $sandbox=getenv('CX_PAYPAL_MODE')==='sandbox';
        $host=$sandbox?'sandbox.paypal.com':'paypal.com';
        $api='https://api-m.'.$host;
        if (!str_starts_with($url,$api.'/')) throw new RuntimeException('Unknown API');
        $path=substr($url,strlen($api));
        $this->calls[]=[$path,$body,$key];
        if ($key!=='' && isset($this->keys[$key])) {
            [$route,$prior,$reply]=$this->keys[$key];
            if ($route!==$path || $prior!==$body) $this->badKey=true;
        } elseif ($path==='/v1/oauth2/token' && $body==='grant_type=client_credentials') {
            $reply=['token_type'=>'Bearer','access_token'=>bin2hex(random_bytes(18))];
        } elseif ($path==='/v2/checkout/orders') {
            $id=strtoupper(bin2hex(random_bytes(9)));
            $data=json_decode($body,true,20,JSON_THROW_ON_ERROR);
            $this->orders[$id]=['id'=>$id,'status'=>'PAYER_ACTION_REQUIRED','intent'=>$data['intent'],
                'purchase_units'=>$data['purchase_units'],'links'=>[['method'=>'GET','rel'=>'payer-action',
                    'href'=>'https://www.'.$host.'/checkoutnow?token='.$id]]];
            $reply=['id'=>$id];
        } elseif ($path==='/v1/notifications/verify-webhook-signature') {
            $data=json_decode($body,true,32,JSON_THROW_ON_ERROR);
            if (($data['webhook_id']??null)!==getenv('CX_PAYPAL_WEBHOOK') || empty($data['webhook_event']['id']))
                throw new RuntimeException('Missing proof');
            $reply=['verification_status'=>$this->verified?'SUCCESS':'FAILURE'];
        } elseif (preg_match('~^/v2/checkout/orders/([A-Z0-9]+)(/capture)?$~D',$path,$m) && isset($this->orders[$m[1]])) {
            $order=&$this->orders[$m[1]];
            if (isset($m[2])) {
                if ($body!=='{}' || $order['status']!=='APPROVED' || $key==='') throw new RuntimeException('Unexpected capture');
                $this->captures++;
                $order['status']='COMPLETED';
                $order['purchase_units'][0]['payments']['captures']=[['id'=>strtoupper(bin2hex(random_bytes(9))),
                    'amount'=>$order['purchase_units'][0]['amount'],'status'=>$this->status,'final_capture'=>true]];
            } elseif ($body!==null || $key!=='') throw new RuntimeException('Expected a read');
            $reply=$order;
        } else throw new RuntimeException('Unknown route');
        if ($key!=='') $this->keys[$key]=[$path,$body,$reply];
        return $this->intercept?($this->intercept)($path,$reply):$reply;
    }
}

function payPalTests(string $dir): void {
    global $db,$secure,$admin,$me;
    $saved=[$db??null,$secure??null,$admin??null,$me??null,$_POST,$_SESSION??[]];
    $env=['CX_PAYPAL_MODE'=>'sandbox','CX_PAYPAL_CLIENT'=>bin2hex(random_bytes(18)),
        'CX_PAYPAL_SECRET'=>bin2hex(random_bytes(18)),'CX_PAYPAL_MERCHANT'=>'ABCDEFGHJKLMN',
        'CX_PAYPAL_BASE'=>'https://shop.example.test/community/','CX_PAYPAL_WEBHOOK'=>'TEST456789ABC',
        'CX_SECURITY_PROFILE'=>'standard','CX_AUDIT_KEY'=>null,'CX_STRIPE_TAX'=>'off'];
    $old=[];
    foreach ($env as $key=>$v) {
        $old[$key]=getenv($key);
        putenv($v===null?$key:$key.'='.$v);
    }
    try {
        $db=connect(true,':memory:');
        $secure=true;
        $_SESSION=['csrf'=>bin2hex(random_bytes(24))];
        configure('commerce_access','members');
        foreach (['Owner','Buyer','Visitor'] as $name)
            add('users',['name'=>$name,'role'=>$name==='Owner'?'admin':'member','joined'=>1]);
        $actor=static function(int $id) {
            global $me,$admin;
            $me=one('SELECT * FROM users WHERE id=?',[$id]);
            $admin=$me['role']==='admin';
        };
        $mock=new PayPalTestService();
        $new=static function() use($actor) {
            query('DELETE FROM limits');
            $actor(1);
            $id=add('shop_orders',['member'=>2,'state'=>'submitted','currency'=>'GBP','total'=>1234,'created'=>1,'updated'=>1]);
            $order=shopOrder($id,1,true);
            $mode=PayPalCheckout::mode();
            $_POST=['revision'=>shopToken([$order,'paypal',$mode]),'previous'=>'submitted','state'=>'confirmed','paypal'=>$mode];
            atomic(fn()=>shopOrderChange($id,1,true));
            check(PayPalCheckout::payment($id)['mode']===$mode && !StripeCheckout::payment($id),
                'administrator confirms exactly one payment channel');
            $actor(2);
            return $id;
        };
        $p=static fn($id)=>PayPalCheckout::payment($id);
        $finish=static function(int $id) use($p,$actor) {
            $actor(1);
            $_POST=['revision'=>shopToken([shopOrder($id,1,true),$p($id)]),'previous'=>'confirmed',
                'state'=>'completed','fulfilled'=>'on'];
            try {atomic(fn()=>shopOrderChange($id,1,true));}
            finally {$actor(2);}
        };
        $form=static function($id) use($p) {
            $_POST=['revision'=>shopToken([shopOrder($id,2,false),$p($id)]),'amount'=>1,'currency'=>'EUR',
                'token'=>'UNRELATEDORDER','merchant'=>'OTHER','member'=>3,'return_url'=>'https://other.example.test/'];
        };
        $start=static function($id) use($form,$mock) {
            $form($id);
            return PayPalCheckout::start($id,2,$mock);
        };
        $pay=static function($id) use($form,$mock) {
            $form($id);
            return PayPalCheckout::capture($id,2,$mock);
        };
        $approve=static function($id) use($p,$mock) {
            $mock->orders[$p($id)['checkout']]['status']='APPROVED';
        };
        $headers=['HTTP_PAYPAL_AUTH_ALGO'=>'SHA256withRSA',
            'HTTP_PAYPAL_CERT_URL'=>'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-ABCD',
            'HTTP_PAYPAL_TRANSMISSION_TIME'=>gmdate('c'),'HTTP_PAYPAL_TRANSMISSION_ID'=>'synthetic-123456',
            'HTTP_PAYPAL_TRANSMISSION_SIG'=>base64_encode(random_bytes(48))];
        $event=static fn($kind,$r)=>json_encode(['id'=>'WH-'.bin2hex(random_bytes(10)),
            'event_type'=>$kind,'resource'=>$r],JSON_THROW_ON_ERROR);
        $notify=static fn($body)=>PayPalCheckout::receive($body,$headers,$mock);
        $allowed=static fn($id)=>array_keys(PayPalCheckout::transitions($p($id),shopTransitions('confirmed',true)));
        foreach (['CX_PAYPAL_MODE'=>'test','CX_PAYPAL_BASE'=>'http://shop.example.test',
            'CX_PAYPAL_MERCHANT'=>'','CX_PAYPAL_SECRET'=>'','CX_PAYPAL_CLIENT'=>'','CX_PAYPAL_WEBHOOK'=>''] as $key=>$value) {
            putenv($key.'='.$value);
            check(PayPalCheckout::mode()==='','reject missing or invalid '.$key);
            putenv($key.'='.$env[$key]);
        }
        $secure=false;
        check(PayPalCheckout::mode()==='','HTTPS required');
        $secure=true;
        check(PayPalCheckout::mode()==='sandbox' && !PayPalCheckout::eligible(['currency'=>'USD','total'=>0]),
            'sandbox ready and free orders excluded');
        $id=$new();
        check($allowed($id)===['cancelled'],'only cancel before checkout');
        $form($id);
        $actor(3);
        rejects(fn()=>PayPalCheckout::start($id,3,$mock),'not found');
        rejects(fn()=>PayPalCheckout::start($id,2,$mock),'unavailable');
        $actor(2);
        $_POST['revision']='';
        rejects(fn()=>PayPalCheckout::start($id,2,$mock),'changed');
        rejects(fn()=>atomic(fn()=>$start($id)),'unavailable');
        configure('commerce_access','hidden');
        rejects(fn()=>$start($id),'unavailable');
        configure('commerce_access','members');
        rejects(fn()=>$pay($id),'status');
        putenv('CX_STRIPE_TAX=exclusive');
        check(!PayPalCheckout::eligible(shopOrder($id,2,false)),'automatic tax cannot be bypassed via PayPal');
        rejects(fn()=>$start($id),'unavailable');
        putenv('CX_STRIPE_TAX=off');
        check(!$mock->calls,'early failures stay local');

        $mock->intercept=static function($path,$reply) {
            if ($path==='/v2/checkout/orders') throw new RuntimeException('Synthetic network interruption');
            return $reply;
        };
        rejects(fn()=>$start($id),'did not confirm');
        check($p($id)['state']==='starting' && count($mock->orders)===1,'unissued approval reserved');
        $mock->intercept=null;
        $url=$start($id);
        $order=$p($id);
        $request=json_decode($mock->calls[1][1],true);
        $context=$request['payment_source']['paypal']['experience_context'];
        check($url==='https://www.sandbox.paypal.com/checkoutnow?token='.$order['checkout'] &&
            $mock->calls[1]===$mock->calls[3] && count($mock->orders)===1 && !$allowed($id),'retry creates one order');
        check($request['intent']==='CAPTURE' && $request['purchase_units'][0]['amount']===['currency_code'=>'GBP','value'=>'12.34'] &&
            $request['purchase_units'][0]['payee']['merchant_id']===$env['CX_PAYPAL_MERCHANT'] &&
            $context['return_url']==='https://shop.example.test/community/?p=orders&id='.$id.'&paypal=return' &&
            $context['user_action']==='CONTINUE','buyer input cannot override billing details');
        check($start($id)===$url,'resume the same approval');
        rejects(fn()=>$pay($id),'status');
        check($mock->captures===0,'return without approval cannot capture');
        foreach (['link','amount','merchant','custom_id','invoice_id','currency','order','unit'] as $bad) {
            query('DELETE FROM limits');
            $mock->intercept=static function($path,$reply) use($bad) {
                if (!isset($reply['purchase_units'])) return $reply;
                $u=&$reply['purchase_units'][0];
                match($bad) {
                    'link'=>$reply['links'][0]['href']='https://other.example.test/',
                    'amount'=>$u['amount']['value']='0.01','merchant'=>$u['payee']['merchant_id']='OTHER',
                    'custom_id'=>$u['custom_id']='OTHER','invoice_id'=>$u['invoice_id']='OTHER',
                    'currency'=>$u['amount']['currency_code']='USD','order'=>$reply['id']='OTHER',
                    'unit'=>$reply['purchase_units'][]=$u
                };
                return $reply;
            };
            rejects(fn()=>$start($id),'status');
        }
        $approve($id);
        $mock->intercept=static function($path,$reply) {
            if (str_ends_with($path,'/capture')) throw new RuntimeException('Synthetic lost response');
            return $reply;
        };
        rejects(fn()=>$pay($id),'did not confirm');
        check($p($id)['state']==='capturing' && !$allowed($id),'ambiguous capture keeps inventory reserved');
        $mock->intercept=null;
        foreach (['currency','amount','partial','duplicate'] as $bad) {
            $mock->intercept=static function($path,$reply) use($bad) {
                if (($reply['status']??null)!=='COMPLETED') return $reply;
                $c=&$reply['purchase_units'][0]['payments']['captures'];
                match($bad) {
                    'currency'=>$c[0]['amount']['currency_code']='EUR',
                    'amount'=>$c[0]['amount']['value']='0.10',
                    'partial'=>$c[0]['final_capture']=false,
                    'duplicate'=>$c[]=$c[0]
                };
                return $reply;
            };
            rejects(fn()=>$pay($id),'status');
        }
        $mock->intercept=null;
        check($pay($id)==='?p=orders&id='.$id && $p($id)['state']==='paid' && $p($id)['paid_total']===1234 &&
            $mock->captures===1 && $allowed($id)===['cancelled'],'lost capture reconciled once, sandbox cannot fulfill');
        rejects(fn()=>$finish($id),'status');
        rejects(fn()=>$pay($id),'status');
        rejects(fn()=>$start($id),'status');
        $refund=$event('PAYMENT.CAPTURE.REFUNDED',['id'=>'REFUND1234','links'=>[['rel'=>'up',
            'href'=>'https://api.sandbox.paypal.com/v2/payments/captures/'.$p($id)['intent']]]]);
        $mock->verified=false;
        rejects(fn()=>$notify($refund),'Invalid');
        check($p($id)['state']==='paid','failed verification changes nothing');
        $mock->verified=true;
        $notify($refund);
        $notify($refund);
        check($p($id)['state']==='review' && !$allowed($id) && value('SELECT count(*) FROM shop_paypal_events')===1,
            'refund requires review once');

        $id=$new();
        $mock->status='PENDING';
        $start($id);
        $approve($id);
        $pay($id);
        $pending=$p($id);
        check($pending['state']==='pending' && $pending['paid_total']===null && !$allowed($id),'pending cannot fulfill');
        $mock->orders[$pending['checkout']]['purchase_units'][0]['payments']['captures'][0]['status']='COMPLETED';
        $message=$event('PAYMENT.CAPTURE.COMPLETED',['id'=>$pending['intent']]);
        $notify($message);
        $notify($message);
        check($p($id)['state']==='paid' && $mock->captures===2,'verified webhook reconciles pending funds');
        $notify($event('CUSTOMER.DISPUTE.CREATED',['disputed_transactions'=>[['seller_transaction_id'=>$pending['intent']]]]));
        $notify($message);
        check($p($id)['state']==='review','late payment event cannot clear dispute');

        $id=$new();
        $start($id);
        $approve($id);
        query('UPDATE shop_paypal SET expires=? WHERE order_id=?',[time()-301,$id]);
        rejects(fn()=>$pay($id),'status');
        check($allowed($id)===['cancelled'],'unused approval expires without capturing');
        $start($id);
        check(value('SELECT count(*) FROM shop_paypal WHERE order_id=?',[$id])===2,'retry uses a new attempt');
        $approve($id);
        $mock->intercept=static function($path,$reply) {
            if (($reply['status']??null)==='APPROVED') query('UPDATE users SET blocked=1 WHERE id=2');
            return $reply;
        };
        rejects(fn()=>$pay($id),'unavailable');
        check($mock->captures===2,'user state rechecked after remote approval');
        query('UPDATE users SET blocked=0 WHERE id=2');
        $mock->intercept=null;
        putenv('CX_PAYPAL_MODE=live');
        rejects(fn()=>$pay($id),'unavailable');
        $id=$new();
        $mock->status='COMPLETED';
        check(str_starts_with($start($id),'https://www.paypal.com/checkoutnow?token='),'isolated live-mode mock');
        $approve($id);
        $pay($id);
        check($allowed($id)===['completed'] && $mock->captures===3,'fully paid live-mode fixture can be fulfilled');
        $finish($id);
        check(shopOrder($id,2,false)['state']==='completed','administrator fulfillment accepted for live-mode mock');
        check(!$mock->badKey && !$mock->locked,'idempotent requests outside write transactions');
        verifyDatabase();
    } finally {
        [$db,$secure,$admin,$me,$_POST,$_SESSION]=$saved;
        foreach ($old as $key=>$v) putenv($v===false?$key:$key.'='.$v);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    payPalTests(sys_get_temp_dir());
    echo "PASS $checks PayPal assertions.\n";
}
