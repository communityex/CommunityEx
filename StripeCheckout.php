<?php
declare(strict_types=1);
require_once __DIR__.'/StripeBilling.php';
require_once __DIR__.'/StripeBillingEvents.php';

/** One-time hosted card payments for a staff-confirmed order. The application
 * never receives card details. Only a signed event can move an attempt to paid. */
final class StripeCheckout {
    private const API='https://api.stripe.com/v1/checkout/sessions';
    private const VERSION='2026-12-16.endive';
    private const LIMIT=524288;

    public static function mode(): string {
        global $secure;
        $mode=(string)getenv('CX_STRIPE_MODE');
        if (!in_array($mode,['test','live'],true) || !($secure??false) || !extension_loaded('curl') ||
            !in_array((string)getenv('CX_STRIPE_TAX'),['','off','exclusive'],true) ||
            !preg_match('/^(?:sk|rk)_'.$mode.'_[A-Za-z0-9_]{16,240}$/D',(string)getenv('CX_STRIPE_SECRET')) ||
            !preg_match('/^whsec_[A-Za-z0-9_]{16,240}$/D',(string)getenv('CX_STRIPE_WEBHOOK'))) return '';
        $base=(string)getenv('CX_STRIPE_BASE');
        if (strlen($base)>500 || !filter_var($base,FILTER_VALIDATE_URL) ||
            !preg_match('~^https://[a-zA-Z0-9.-]+(?:/[a-zA-Z0-9_-][a-zA-Z0-9._-]*)*/?$~D',$base)) return '';
        return $mode;
    }

    public static function payment(int $order): ?array {
        return one('SELECT * FROM shop_payments WHERE order_id=? ORDER BY id DESC LIMIT 1',[$order]);
    }
    public static function tax(): int {
        return (int)(getenv('CX_STRIPE_TAX')==='exclusive');
    }
    public static function eligible(array $order): bool {
        return isset(SHOP_CURRENCIES[$order['currency']]) && is_int($order['total'])
            && $order['total']>=($order['currency']==='GBP'?30:50) && $order['total']<=99999999;
    }
    private static function attempt(array $order,string $mode): void {
        $now=time();
        add('shop_payments',['order_id'=>$order['id'],'member'=>$order['member'],'amount'=>$order['total'],
            'currency'=>$order['currency'],'tax_enabled'=>self::tax(),'mode'=>$mode,'state'=>'ready','reference'=>bin2hex(random_bytes(24)),
            'created'=>$now,'updated'=>$now]);
    }
    public static function confirm(array $order,string $mode): void {
        global $db;
        ensure($db->inTransaction() && $order['state']==='submitted' && $mode!=='' && $mode===self::mode()
            && commerceOpen() && self::eligible($order) && !self::payment($order['id']),
            'Stripe confirmation is unavailable for this order.',409);
        shopVerify([$order,$mode,self::tax()]);
        self::attempt($order,$mode);
    }

    // A staff member cannot release inventory underneath a live Checkout
    // link. A test payment is never treated as a real sale.
    public static function transitions(?array $p,array $choices): array {
        if (!$p) return $choices;
        $allowed=match($p['state']) {
            'ready','expired'=>['cancelled'],
            'starting'=>$p['expires']+300<time()?['cancelled']:[],
            'paid'=>[$p['mode']==='live'?'completed':'cancelled'],
            default=>[]
        };
        return array_intersect_key($choices,array_flip($allowed));
    }
    private static function matches(array $p,array $order): bool {
        return $order['id']===$p['order_id'] && $order['member']===$p['member']
            && $order['currency']===$p['currency'] && $order['total']===$p['amount'];
    }
    public static function checkTransition(?array $p,array $order,string $state): void {
        if (!$p) return;
        ensure(self::matches($p,$order) && isset(self::transitions($p,[$state=>true])[$state]),
            'Check the Stripe payment status before changing this order.',409);
        shopVerify([$order,$p]);
    }
    public static function reserve(int $id,int $uid): string {
        global $db,$me;
        $order=shopOrder($id,$uid,false);
        $p=self::payment($id);
        ensure($db->inTransaction() && $uid===($me['id']??null) && commerceOpen() && $order['state']==='confirmed' && $p &&
            $p['mode']===self::mode() && $p['tax_enabled']===self::tax() && self::matches($p,$order) && $p['state']!=='paid',
            'Hosted checkout is unavailable for this order.',409);
        shopVerify([$order,$p]);
        throttle('checkout:'.$uid,10,600);
        $now=time();
        // A lost API response may be retried with the same exact parameters.
        // Only unissued links can time out locally, with an extra grace period.
        if ($p['state']==='starting' && $p['expires']+300<$now) {
            query("UPDATE shop_payments SET state='expired',updated=? WHERE id=?",[$now,$p['id']]);
            $p['state']='expired';
        }
        if ($p['state']==='expired') {
            self::attempt($order,$p['mode']);
            $p=self::payment($id);
        }
        if ($p['state']==='ready') {
            query("UPDATE shop_payments SET state='starting',expires=?,updated=? WHERE id=?",[$now+3600,$now,$p['id']]);
        } else ensure($p['expires']>$now,'Waiting for the checkout status from Stripe.',409);
        return '?p=orders&id='.$id;
    }

    private static function payload(array $p): array {
        // Never derive public URLs from Host, forwarded headers or user input.
        $return=rtrim(getenv('CX_STRIPE_BASE'),'/').'/?p=orders&id='.$p['order_id'];
        $data=['mode'=>'payment','payment_method_types'=>['card'],'client_reference_id'=>$p['reference'],
            'expires_at'=>$p['expires'],'success_url'=>$return,'cancel_url'=>$return,
            'automatic_tax'=>['enabled'=>$p['tax_enabled']?'true':'false'],
            'adaptive_pricing'=>['enabled'=>'false'],'line_items'=>[['quantity'=>1,'price_data'=>[
                'unit_amount'=>$p['amount'],'currency'=>strtolower($p['currency']),
                'product_data'=>['name'=>'Order #'.$p['order_id']]]]]];
        if ($p['tax_enabled']) {
            $data['billing_address_collection']='required';
            $data['line_items'][0]['price_data']['tax_behavior']='exclusive';
        }
        return $data;
    }
    private static function request(string $url,array $data,string $key): array {
        $ch=curl_init($url);
        $headers=['Authorization: Bearer '.getenv('CX_STRIPE_SECRET'),'Stripe-Version: '.self::VERSION];
        $body='';
        $options=[CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_WRITEFUNCTION=>static function($ch,string $part) use(&$body):int {
                if (strlen($body)+strlen($part)>self::LIMIT) return 0;
                $body.=$part;
                return strlen($part);
            }];
        if (defined('CURLOPT_PROTOCOLS_STR')) $options[CURLOPT_PROTOCOLS_STR]='https';
        else $options[CURLOPT_PROTOCOLS]=CURLPROTO_HTTPS;
        if ($data) {
            $headers[]='Idempotency-Key: cx-'.$key;
            $headers[]='Content-Type: application/x-www-form-urlencoded';
            $options[CURLOPT_POST]=true;
            $options[CURLOPT_POSTFIELDS]=http_build_query($data,'','&',PHP_QUERY_RFC3986);
        }
        $options[CURLOPT_HTTPHEADER]=$headers;
        ensure(curl_setopt_array($ch,$options) && curl_exec($ch) && curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===200,
            'Stripe did not confirm checkout. Retry from My orders or contact staff.',502);
        $response=json_decode($body,true,32);
        ensure(is_array($response),'Checkout response unavailable.',502);
        return $response;
    }
    private static function validSession(array $s,array $p,bool $paid=false): bool {
        $tax=$s['total_details']['amount_tax']??null;
        $auto=(bool)$p['tax_enabled'];
        // The cart's fixed subtotal is never a customer-supplied total. Only
        // an exclusive, completed Stripe Tax calculation may increase it.
        if (($s['automatic_tax']['enabled']??null)!==$auto ||
            ($auto && (($s['billing_address_collection']??null)!=='required' ||
                ($paid && ($s['automatic_tax']['status']??null)!=='complete'))) ||
            !is_int($tax) || $tax<0 || $tax>99999999-$p['amount'] || (!$auto && $tax!==0) ||
            ($s['amount_subtotal']??null)!==$p['amount'] || ($s['amount_total']??null)!==$p['amount']+$tax ||
            ($s['total_details']['amount_shipping']??0)!==0 || ($s['total_details']['amount_discount']??null)!==0 ||
            !empty($s['discounts']) || !empty($s['shipping_cost'])) return false;
        return ($s['object']??null)==='checkout.session' && ($s['mode']??null)==='payment' &&
            is_string($s['id']??null) && preg_match('/^cs_'.$p['mode'].'_[a-zA-Z0-9]{6,224}$/D',$s['id']) &&
            ($p['checkout']===null || $p['checkout']===$s['id']) &&
            ($s['livemode']??null)===($p['mode']==='live') && ($s['client_reference_id']??null)===$p['reference'] &&
            ($s['expires_at']??null)===$p['expires'] &&
            ($s['currency']??null)===strtolower($p['currency']);
    }
    private static function validLink(string $url,string $id): bool {
        return strlen($url)<=8192 && preg_match('~^https://checkout\.stripe\.com/c/pay/'.preg_quote($id,'~').
            '(?:[?#][A-Za-z0-9%_.,=&#/?+:-]+)?$~D',$url)===1;
    }

    // Called after the reservation commits. Never hold SQLite's write lock
    // across an outbound HTTPS call. Recheck the reservation on return.
    public static function launch(int $id,int $uid,?callable $transport=null): void {
        global $db,$me;
        $p=self::payment($id);
        ensure(!$db->inTransaction() && ($transport===null || PHP_SAPI==='cli') &&
            $p && $p['member']===$uid && ($me['id']??null)===$uid &&
            $p['mode']===self::mode() && $p['tax_enabled']===self::tax() &&
            in_array($p['state'],['starting','open'],true) && $p['expires']>time() && commerceOpen(),
            'Checkout is no longer available.',409);
        $get=$p['state']==='open';
        $call=$transport??self::request(...);
        $s=$call(self::API.($get?'/'.$p['checkout']:''),$get?[]:self::payload($p),$get?'':$p['reference']);
        ensure(self::validSession($s,$p) && ($s['status']??null)==='open' && ($s['payment_status']??null)==='unpaid'
            && is_string($s['url']??null) && self::validLink($s['url'],$s['id']),
            'Check the latest payment status in My orders before continuing.',409);
        atomic(static function() use($p,$s,$id,$uid) {
            global $me;
            $order=shopOrder($id,$uid,false);
            ensure(self::payment($id)===$p && self::matches($p,$order) && $order['state']==='confirmed' &&
                $p['expires']>time() && commerceOpen() && value('SELECT 1 FROM users WHERE id=? AND blocked=0 AND version=?',
                    [$uid,$me['version']]),'Order or account changed. Review the order again.',409);
            if ($p['state']==='starting') {
                query("UPDATE shop_payments SET state='open',checkout=?,updated=? WHERE id=?",[$s['id'],time(),$p['id']]);
                audit($uid,'Opened Stripe '.$p['mode'].' checkout for order #'.$id);
            }
        });
        $_SESSION['stripe_link']=['id'=>$s['id'],'url'=>$s['url']];
    }

    public static function link(array $p): string {
        $link=$_SESSION['stripe_link']??[];
        return $p['state']==='open' && $p['expires']>time() && $p['mode']===self::mode() && $p['tax_enabled']===self::tax() &&
            ($link['id']??null)===$p['checkout'] && self::validLink($link['url']??'',$p['checkout']) ? $link['url'] : '';
    }

    private static function signed(#[SensitiveParameter] string $raw,#[SensitiveParameter] string $header): bool {
        if (strlen($header)>4096 || strlen($raw)>self::LIMIT) return false;
        $timestamp=null;$signatures=[];
        foreach (explode(',',$header) as $entry) {
            [$key,$value]=array_pad(explode('=',trim($entry),2),2,'');
            if ($key==='t') {
                if ($timestamp!==null || !preg_match('/^[0-9]{1,11}$/D',$value)) return false;
                $timestamp=$value;
            } elseif ($key==='v1') $signatures[]=$value;
        }
        if ($timestamp===null || abs(time()-(int)$timestamp)>300) return false;
        $expected=hash_hmac('sha256',$timestamp.'.'.$raw,getenv('CX_STRIPE_WEBHOOK'));
        $valid=false;
        foreach ($signatures as $sig) $valid=hash_equals($expected,$sig) || $valid;
        return $valid;
    }
    public static function receive(#[SensitiveParameter] string $raw,#[SensitiveParameter] string $header,?callable $transport=null): void {
        $mode=self::mode();
        ensure($mode!=='' && self::signed($raw,$header),'Webhook signature rejected.',400);
        $e=json_decode($raw,true,40);
        ensure(($e['object']??null)==='event' && is_string($e['id']??null) &&
            preg_match('/^evt_[A-Za-z0-9]{6,224}$/D',$e['id']) && !isset($e['account']) &&
            ($e['livemode']??null)===($mode==='live'),'Unexpected Stripe event.',400);
        ensure(is_string($e['type']??null),'Unexpected Stripe event.',400);
        if (!in_array($e['type'],['checkout.session.completed','checkout.session.expired'],true)
            || ($e['data']['object']['mode']??null)==='subscription') {
            // Keep reconciling existing obligations even with new sales closed.
            StripeBillingEvents::receive($e,$transport);
            return;
        }
        $s=$e['data']['object']??null;
        $ref=$s['client_reference_id']??null;
        if (!is_string($ref) || !preg_match('/^[0-9a-f]{48}$/D',$ref)) return;
        $paid=$e['type']==='checkout.session.completed';
        atomic(static function() use($mode,$ref,$paid,$s,$e) {
            $p=one('SELECT * FROM shop_payments WHERE reference=?',[$ref]);
            if (!$p) return; // Another application using the same Stripe account.
            ensure($p['mode']===$mode && $p['checkout']!==null && self::validSession($s,$p,$paid) &&
                ($s['status']??null)===($paid?'complete':'expired') && ($s['payment_status']??null)===($paid?'paid':'unpaid'),
                'Stripe checkout mismatch.',409);
            $intent=$paid?($s['payment_intent']??null):null;
            ensure(!$paid || (is_string($intent) && preg_match('/^pi_[A-Za-z0-9]{6,224}$/D',$intent)),
                'Missing payment reference.',409);
            $state=$paid?'paid':'expired';
            $tax=$paid?$s['total_details']['amount_tax']:null;
            $total=$paid?$s['amount_total']:null;
            if ($p['state']===$state && $p['intent']===$intent && $p['paid_total']===$total && $p['tax']===$tax) return;
            $order=one('SELECT * FROM shop_orders WHERE id=?',[$p['order_id']]);
            ensure($p['state']==='open' && $order && $order['state']==='confirmed' && self::matches($p,$order) &&
                !value('SELECT 1 FROM shop_payments WHERE event=? OR intent=?',[$e['id'],$intent]),
                'Order requires payment review.',409);
            query('UPDATE shop_payments SET state=?,intent=?,event=?,tax=?,paid_total=?,updated=? WHERE id=?',
                [$state,$intent,$e['id'],$tax,$total,time(),$p['id']]);
            $audit=add('audit',['actor'=>null,'event'=>"Stripe $mode checkout $state for order #".$p['order_id'],'created'=>time()]);
            Assurance::event('admin-record',0,$audit,'ok',Assurance::recordDigest('audit',$audit));
        });
    }
    public static function webhook(bool $secure): never {
        if (!$secure || self::mode()==='') {http_response_code(404);exit;}
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') {http_response_code(405);exit;}
        $body=file_get_contents('php://input',false,null,0,self::LIMIT+1);
        try {
            ensure(is_string($body),'Webhook unavailable.',400);
            self::receive($body,$_SERVER['HTTP_STRIPE_SIGNATURE']??'');
            http_response_code(204);
        } catch (Problem $error) {
            http_response_code(in_array($error->getCode(),[400,409],true)?$error->getCode():503);
        } catch (Throwable) {
            http_response_code(503);
        }
        exit;
    }
}
