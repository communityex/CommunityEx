<?php
declare(strict_types=1);

/** PayPal Orders v2. Approval is separate from the member's final payment POST.
 * Never take an order ID, payee, amount or payment status from a return URL. */
final class PayPalCheckout {
    private const LIMIT=524288;
    private const UNAVAILABLE='PayPal checkout is unavailable for this order.';
    private const CHANGED='Order or account changed. Review your order again.';
    private const REVIEW='Check the PayPal payment status in My orders or contact staff.';
    private const RETRY='PayPal did not confirm this request. Check My orders before retrying.';
    private const ROUTE='/v2/checkout/orders';
    private const VERIFY='/v1/notifications/verify-webhook-signature';
    private const ID='/^[A-Z0-9]{8,32}$/D';
    private const SALES=['PAYMENT.CAPTURE.COMPLETED','PAYMENT.CAPTURE.PENDING','PAYMENT.CAPTURE.DECLINED'];
    private const REVERSALS=['PAYMENT.CAPTURE.REFUNDED','PAYMENT.CAPTURE.REVERSED',
        'CUSTOMER.DISPUTE.CREATED','CUSTOMER.DISPUTE.UPDATED','CUSTOMER.DISPUTE.RESOLVED'];

    public static function mode(): string {
        global $secure;
        $mode=(string)getenv('CX_PAYPAL_MODE');
        $base=(string)getenv('CX_PAYPAL_BASE');
        if (!($secure??false) || !extension_loaded('curl') || !in_array($mode,['sandbox','live'],true) ||
            !preg_match('/^[A-Za-z0-9_-]{16,256}$/D',(string)getenv('CX_PAYPAL_CLIENT')) ||
            !preg_match('/^[A-Za-z0-9_-]{16,256}$/D',(string)getenv('CX_PAYPAL_SECRET')) ||
            !preg_match('/^[2-9A-HJ-NP-Z]{13}$/D',(string)getenv('CX_PAYPAL_MERCHANT')) ||
            !preg_match(self::ID,(string)getenv('CX_PAYPAL_WEBHOOK')) ||
            strlen($base)>500 || !filter_var($base,FILTER_VALIDATE_URL) ||
            !preg_match('~^https://[A-Za-z0-9.-]+(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)*/?$~D',$base)) return '';
        return $mode;
    }
    public static function eligible(array $order): bool {
        return !StripeCheckout::tax() && isset(SHOP_CURRENCIES[$order['currency']]) && is_int($order['total']) &&
            $order['total']>0 && $order['total']<=99999999;
    }
    public static function payment(int $id): ?array {
        return one('SELECT * FROM shop_paypal WHERE order_id=? ORDER BY id DESC LIMIT 1',[$id]);
    }
    private static function attempt(array $order,string $mode): array {
        $now=time();
        add('shop_paypal',['order_id'=>$order['id'],'member'=>$order['member'],'amount'=>$order['total'],
            'currency'=>$order['currency'],'mode'=>$mode,'merchant'=>getenv('CX_PAYPAL_MERCHANT'),
            'reference'=>bin2hex(random_bytes(16)),'state'=>'ready','created'=>$now,'updated'=>$now]);
        return self::payment($order['id']);
    }
    public static function confirm(array $order,string $mode): void {
        global $db,$admin;
        ensure($db->inTransaction() && $admin && $order['state']==='submitted' && $mode!=='' &&
            $mode===self::mode() && commerceOpen() && self::eligible($order) &&
            !self::payment($order['id']) && !StripeCheckout::payment($order['id']),self::UNAVAILABLE,409);
        shopVerify([$order,'paypal',$mode]);
        self::attempt($order,$mode);
    }
    private static function matches(array $p,array $order): bool {
        return $order['id']===$p['order_id'] && $order['member']===$p['member'] &&
            $order['currency']===$p['currency'] && $order['total']===$p['amount'];
    }
    public static function transitions(?array $p,array $choices): array {
        if (!$p) return $choices;
        // Approvals alone cannot move funds. A reserved capture never times
        // out locally, since a missing response might represent a real sale.
        $allowed=match($p['state']) {
            'ready','expired'=>['cancelled'],
            'starting','open'=>$p['expires']+300<time()?['cancelled']:[],
            'paid'=>[$p['mode']==='live'?'completed':'cancelled'],
            default=>[]
        };
        return array_intersect_key($choices,array_flip($allowed));
    }
    public static function checkTransition(?array $p,array $order,string $state): void {
        if (!$p) return;
        ensure(self::matches($p,$order) && isset(self::transitions($p,[$state=>true])[$state]),self::REVIEW,409);
        shopVerify([$order,$p]);
    }

    private static function guard(?callable $transport): void {
        global $db;
        ensure(!$db->inTransaction() && ($transport===null || PHP_SAPI==='cli'),self::UNAVAILABLE,409);
    }
    private static function host(string $mode): string {
        return $mode==='sandbox'?'https://api-m.sandbox.paypal.com':'https://api-m.paypal.com';
    }
    private static function request(string $url,#[SensitiveParameter] ?string $body,
        #[SensitiveParameter] string $bearer,string $key): array {
        $ch=curl_init($url);
        $response='';
        $headers=['Accept: application/json'];
        $options=[CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_WRITEFUNCTION=>static function($ch,string $part) use(&$response): int {
                if (strlen($response)+strlen($part)>self::LIMIT) return 0;
                $response.=$part;
                return strlen($part);
            }];
        if (defined('CURLOPT_PROTOCOLS_STR')) $options[CURLOPT_PROTOCOLS_STR]='https';
        else $options[CURLOPT_PROTOCOLS]=CURLPROTO_HTTPS;
        if ($bearer==='') {
            $options[CURLOPT_HTTPAUTH]=CURLAUTH_BASIC;
            $options[CURLOPT_USERPWD]=getenv('CX_PAYPAL_CLIENT').':'.getenv('CX_PAYPAL_SECRET');
            $headers[]='Content-Type: application/x-www-form-urlencoded';
        } else {
            $headers[]='Authorization: Bearer '.$bearer;
            $headers[]='Content-Type: application/json';
            if ($key!=='') {
                $headers[]='PayPal-Request-Id: '.$key;
                $headers[]='Prefer: return=representation';
            }
        }
        if ($body!==null) {
            $options[CURLOPT_POST]=true;
            $options[CURLOPT_POSTFIELDS]=$body;
        }
        $options[CURLOPT_HTTPHEADER]=$headers;
        ensure(curl_setopt_array($ch,$options) && curl_exec($ch) &&
            in_array(curl_getinfo($ch,CURLINFO_RESPONSE_CODE),[200,201],true),self::RETRY,502);
        return json_decode($response,true,40,JSON_THROW_ON_ERROR);
    }

    // Every outbound destination is built locally. Provider links are never
    // followed on the server. Access tokens live only for the current action.
    private static function send(string $mode,string $path,?string $body,string $key,
        #[SensitiveParameter] string $bearer,?callable $transport): array {
        self::guard($transport);
        ensure($mode!=='' && $mode===self::mode() && ($key==='' || preg_match('/^(?:new|pay)-[a-f0-9]{32}$/D',$key)),
            self::UNAVAILABLE,409);
        $url=self::host($mode).$path;
        try {
            $result=$transport?$transport($url,$body,$key):self::request($url,$body,$bearer,$key);
            ensure(is_array($result),self::RETRY,502);
            return $result;
        } catch (Throwable) {
            throw new Problem(self::RETRY,502);
        }
    }
    private static function token(string $mode,?callable $transport): string {
        $res=self::send($mode,'/v1/oauth2/token','grant_type=client_credentials','','',$transport);
        ensure(($res['token_type']??null)==='Bearer' && is_string($res['access_token']??null) &&
            preg_match('~^[A-Za-z0-9._+/=-]{12,4096}$~D',$res['access_token']),self::RETRY,502);
        return $res['access_token'];
    }
    private static function payload(array $p): string {
        $return=rtrim(getenv('CX_PAYPAL_BASE'),'/').'/?p=orders&id='.$p['order_id'].'&paypal=';
        return json_encode(['intent'=>'CAPTURE','purchase_units'=>[[
            'custom_id'=>$p['reference'],'invoice_id'=>'cx-'.$p['reference'],
            'payee'=>['merchant_id'=>$p['merchant']],
            'amount'=>['currency_code'=>$p['currency'],'value'=>shopDecimal($p['amount'])]]],
            'payment_source'=>['paypal'=>['experience_context'=>[
                'user_action'=>'CONTINUE','shipping_preference'=>'NO_SHIPPING',
                'return_url'=>$return.'return','cancel_url'=>$return.'cancel']]]],JSON_THROW_ON_ERROR);
    }
    private static function amount(array $p,mixed $money): bool {
        return ($money['currency_code']??null)===$p['currency'] && ($money['value']??null)===shopDecimal($p['amount']);
    }
    private static function remote(array $p,#[SensitiveParameter] string $token,?callable $transport): array {
        ensure(is_string($p['checkout']) && preg_match(self::ID,$p['checkout']),self::REVIEW,409);
        $s=self::send($p['mode'],self::ROUTE.'/'.$p['checkout'],null,'',$token,$transport);
        $units=$s['purchase_units']??[];
        ensure(($s['id']??null)===$p['checkout'] && ($s['intent']??null)==='CAPTURE' && is_array($units) &&
            count($units)===1 && ($units[0]['payee']['merchant_id']??null)===$p['merchant'] &&
            ($units[0]['custom_id']??null)===$p['reference'] && ($units[0]['invoice_id']??null)==='cx-'.$p['reference'] &&
            self::amount($p,$units[0]['amount']??null),self::REVIEW,409);
        return $s;
    }
    private static function approval(array $s,string $mode): string {
        $host=$mode==='sandbox'?'www.sandbox.paypal.com':'www.paypal.com';
        $url='https://'.$host.'/checkoutnow?token='.$s['id'];
        if (in_array($s['status']??null,['CREATED','PAYER_ACTION_REQUIRED'],true) && is_array($s['links']??null)) {
            foreach ($s['links'] as $link) {
                if (in_array($link['rel']??null,['payer-action','approve'],true) &&
                    ($link['method']??null)==='GET' && ($link['href']??null)===$url) return $url;
            }
        }
        throw new Problem(self::REVIEW,409);
    }

    private static function buyer(int $id,int $uid,bool $capture,?array $expected=null): array {
        global $me;
        $order=shopOrder($id,$uid,false);
        $p=self::payment($id);
        ensure($uid>0 && ($me['id']??null)===$uid && $order['state']==='confirmed' && $p &&
            $p['mode']===self::mode() && $p['merchant']===getenv('CX_PAYPAL_MERCHANT') &&
            self::matches($p,$order) && !StripeCheckout::payment($id) &&
            ((commerceOpen() && self::eligible($order)) || ($capture && in_array($p['state'],['capturing','pending'],true))) &&
            value('SELECT 1 FROM users WHERE id=? AND blocked=0 AND version=?',[$uid,$me['version']]),self::UNAVAILABLE,409);
        if ($expected!==null) ensure($expected===$p,self::CHANGED,409);
        else {
            shopVerify([$order,$p]);
            throttle('paypal:'.$uid,12,600);
        }
        return [$order,$p];
    }
    public static function start(int $id,int $uid,?callable $transport=null): string {
        self::guard($transport);
        $p=atomic(static function() use($id,$uid) {
            [$order,$p]=self::buyer($id,$uid,false);
            $now=time();
            if (in_array($p['state'],['starting','open'],true) && $p['expires']+300<$now) {
                query("UPDATE shop_paypal SET state='expired',updated=? WHERE id=?",[$now,$p['id']]);
                $p['state']='expired';
            }
            if ($p['state']==='expired') $p=self::attempt($order,$p['mode']);
            if ($p['state']==='ready') {
                query("UPDATE shop_paypal SET state='starting',expires=?,updated=? WHERE id=?",[$now+3600,$now,$p['id']]);
                $p=self::payment($id);
            }
            ensure(in_array($p['state'],['starting','open'],true) && $p['expires']>$now,self::REVIEW,409);
            return $p;
        });
        $token=self::token($p['mode'],$transport);
        $target=$p;
        if ($p['state']==='starting') {
            $created=self::send($p['mode'],self::ROUTE,self::payload($p),'new-'.$p['reference'],$token,$transport);
            $target['checkout']=$created['id']??null;
        }
        $url=self::approval(self::remote($target,$token,$transport),$p['mode']);
        atomic(static function() use($p,$target,$id,$uid) {
            self::buyer($id,$uid,false,$p);
            ensure($p['expires']>time(),self::CHANGED,409);
            if ($p['state']==='starting') {
                ensure(!value('SELECT 1 FROM shop_paypal WHERE mode=? AND checkout=?',[$p['mode'],$target['checkout']]),self::REVIEW,409);
                query("UPDATE shop_paypal SET state='open',checkout=?,updated=? WHERE id=?",[$target['checkout'],time(),$p['id']]);
                audit($uid,'Opened PayPal '.$p['mode'].' approval for order #'.$id);
            }
        });
        return $url;
    }

    public static function capture(int $id,int $uid,?callable $transport=null): string {
        self::guard($transport);
        $p=atomic(static fn()=>self::buyer($id,$uid,true)[1]);
        ensure(in_array($p['state'],['open','capturing','pending'],true),self::REVIEW,409);
        $token=self::token($p['mode'],$transport);
        $s=self::remote($p,$token,$transport);
        if (($s['status']??null)==='APPROVED') {
            // Reserve under the writer, then release the lock before capture.
            // A retry must reuse this exact order and request identifier.
            $p=atomic(static function() use($id,$uid,$p) {
                self::buyer($id,$uid,true,$p);
                ensure(commerceOpen() && !StripeCheckout::tax() && in_array($p['state'],['open','capturing'],true) &&
                    $p['intent']===null && $p['expires']>time(),self::REVIEW,409);
                if ($p['state']==='open') {
                    query("UPDATE shop_paypal SET state='capturing',updated=? WHERE id=?",[time(),$p['id']]);
                    audit($uid,'Requested PayPal '.$p['mode'].' capture for order #'.$id);
                }
                return self::payment($id);
            });
            self::send($p['mode'],self::ROUTE.'/'.$p['checkout'].'/capture','{}','pay-'.$p['reference'],$token,$transport);
            $s=self::remote($p,$token,$transport);
        }
        ensure(in_array($p['state'],['capturing','pending'],true),self::REVIEW,409);
        self::reconcile($p,$s);
        return '?p=orders&id='.$id;
    }

    // Re-read the complete order, including the final capture. A successful
    // HTTP status, approval or webhook alone can never authorize fulfillment.
    private static function reconcile(array $p,array $s,?array $event=null): void {
        $captures=$s['purchase_units'][0]['payments']['captures']??[];
        $c=$captures[0]??[];
        $intent=$c['id']??null;
        ensure(($s['status']??null)==='COMPLETED' && is_array($captures) && count($captures)===1 &&
            is_string($intent) && preg_match(self::ID,$intent) && ($c['final_capture']??null)===true &&
            self::amount($p,$c['amount']??null) && (!$event || $event['resource']['id']===$intent),self::REVIEW,409);
        $state=match($c['status']??null) {
            'COMPLETED'=>'paid','PENDING'=>'pending',
            'DECLINED','FAILED','DENIED','PARTIALLY_REFUNDED','REFUNDED','REVERSED'=>'review',
            default=>throw new Problem(self::REVIEW,409)
        };
        self::record($p,$state,$intent,$event);
    }
    private static function record(array $p,string $state,string $intent,?array $event): void {
        atomic(static function() use($p,$state,$intent,$event) {
            $current=self::payment($p['order_id']);
            $order=one('SELECT * FROM shop_orders WHERE id=?',[$p['order_id']]);
            ensure($order && $current && $current['id']===$p['id'] && self::matches($current,$order) &&
                $current['reference']===$p['reference'] && $current['checkout']===$p['checkout'] &&
                $current['merchant']===$p['merchant'] && $current['mode']===$p['mode'] &&
                in_array($current['state'],['capturing','pending','paid','review'],true) &&
                ($current['intent']===null || $current['intent']===$intent) &&
                !value('SELECT 1 FROM shop_paypal WHERE mode=? AND intent=? AND id<>?',[$p['mode'],$intent,$p['id']]),
                self::REVIEW,409);
            if ($event && !query('INSERT OR IGNORE INTO shop_paypal_events(mode,event,payment,kind,processed) VALUES(?,?,?,?,?)',
                [$p['mode'],$event['id'],$p['id'],$event['event_type'],time()])->rowCount()) return;
            if ($state===$current['state'] || $current['state']==='review' ||
                ($current['state']==='paid' && $state!=='review')) return;
            ensure($state==='review' || $order['state']==='confirmed',self::REVIEW,409);
            query('UPDATE shop_paypal SET state=?,intent=?,paid_total=?,updated=? WHERE id=?',
                [$state,$intent,$state==='paid'?$p['amount']:$current['paid_total'],time(),$p['id']]);
            $message='PayPal '.$p['mode'].' checkout '.$state.' for order #'.$p['order_id'];
            $audit=add('audit',['actor'=>null,'event'=>$message,'created'=>time()]);
            Assurance::event('admin-record',0,$audit,'ok',Assurance::recordDigest('audit',$audit));
        });
    }

    // Return only references. No outbound request ever uses an incoming URL.
    private static function candidates(string $mode,string $kind,array $r): array {
        $orders=[];
        $related=$r['supplementary_data']['related_ids']??[];
        if (str_starts_with($kind,'CUSTOMER.DISPUTE.')) {
            $ids=[];
            foreach (is_array($r['disputed_transactions']??null)?$r['disputed_transactions']:[] as $entry)
                $ids[]=$entry['seller_transaction_id']??null;
        } elseif ($kind==='PAYMENT.CAPTURE.REFUNDED') {
            // A refund's resource ID identifies the refund, not its capture.
            $ids=[$related['capture_id']??null];
            foreach (is_array($r['links']??null)?$r['links']:[] as $link) {
                if (($link['rel']??null)==='up' && is_string($link['href']??null) &&
                    preg_match('~^https://api(?:-m)?\.(?:sandbox\.)?paypal\.com/v2/payments/captures/([A-Z0-9]{8,32})$~D',
                        $link['href'],$m)) $ids[]=$m[1];
            }
        } else $ids=[$r['id']??null];
        ensure(count($ids)<=100,'Invalid PayPal event.',400);
        foreach (array_unique(array_filter($ids,'is_string')) as $id) {
            if (!preg_match(self::ID,$id)) continue;
            $p=one('SELECT * FROM shop_paypal WHERE mode=? AND intent=?',[$mode,$id]);
            if (!$p && !str_starts_with($kind,'CUSTOMER.DISPUTE.') && is_string($related['order_id']??null)) {
                $p=one("SELECT * FROM shop_paypal WHERE mode=? AND checkout=? AND state='capturing' AND intent IS NULL",
                    [$mode,$related['order_id']]);
            }
            if ($p && $p['merchant']===getenv('CX_PAYPAL_MERCHANT')) $orders[$p['id']]=[$p,$id];
        }
        return $orders;
    }
    public static function receive(#[SensitiveParameter] string $raw,#[SensitiveParameter] array $headers,
        ?callable $transport=null): void {
        self::guard($transport);
        $mode=self::mode();
        $error='Invalid PayPal event.';
        ensure($mode!=='' && strlen($raw)<=self::LIMIT,$error,400);
        $event=json_decode($raw,true,32);
        $kind=$event['event_type']??null;
        ensure(is_array($event['resource']??null) && is_string($event['id']??null) &&
            preg_match('/^[A-Za-z0-9_-]{6,128}$/D',$event['id']) && is_string($kind),$error,400);
        if (!in_array($kind,self::SALES,true) && !in_array($kind,self::REVERSALS,true)) return;
        $candidates=self::candidates($mode,$kind,$event['resource']);
        if (!$candidates) return;
        $proof=['webhook_id'=>getenv('CX_PAYPAL_WEBHOOK')];
        foreach (['auth_algo','cert_url','transmission_id','transmission_sig','transmission_time'] as $key) {
            $v=$headers['HTTP_PAYPAL_'.strtoupper($key)]??null;
            ensure(is_string($v) && preg_match('/^[\x21-\x7e]{1,2048}$/D',$v),$error,400);
            $proof[$key]=$v;
        }
        $sandbox=$mode==='sandbox'?'sandbox\.':'';
        ensure($proof['auth_algo']==='SHA256withRSA' &&
            preg_match('~^https://api(?:-m)?\.'.$sandbox.'paypal\.com/v1/notifications/certs/[A-Za-z0-9_-]+$~D',$proof['cert_url']),
            $error,400);
        // Preserve the original event bytes when asking PayPal to verify it.
        $body=substr(json_encode($proof,JSON_THROW_ON_ERROR),0,-1).',"webhook_event":'.$raw.'}';
        $token=self::token($mode,$transport);
        $verified=self::send($mode,self::VERIFY,$body,'',$token,$transport);
        ensure(($verified['verification_status']??null)==='SUCCESS',$error,400);
        foreach ($candidates as [$p,$intent]) {
            if (in_array($kind,self::REVERSALS,true)) self::record($p,'review',$intent,$event);
            else self::reconcile($p,self::remote($p,$token,$transport),$event);
        }
    }
    public static function webhook(bool $secure): never {
        if (!$secure || self::mode()==='') {http_response_code(404);exit;}
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') {http_response_code(405);exit;}
        try {
            $raw=file_get_contents('php://input',false,null,0,self::LIMIT+1);
            ensure(is_string($raw),'Invalid PayPal event.',400);
            self::receive($raw,$_SERVER);
            http_response_code(204);
        } catch (Problem $e) {
            http_response_code(in_array($e->getCode(),[400,409],true)?$e->getCode():503);
        } catch (Throwable) {
            http_response_code(503);
        }
        exit;
    }
}
