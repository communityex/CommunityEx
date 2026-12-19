<?php
declare(strict_types=1);
require_once __DIR__.'/StripeCheckout.php';

/**
 * Hosted subscription checkout and the billing portal. The browser never
 * supplies a Stripe identifier, price, recurrence, tax setting or return URL.
 * Only the verified billing events handler grants membership.
 */
final class StripeBilling {
    private const API='https://api.stripe.com/v1/';
    private const VERSION='2026-12-16.endive';
    private const UNAVAILABLE='Subscription billing is unavailable. Please try again later.';
    private const CHANGED='Account, plan or checkout changed. Reload your subscriptions.';
    private const REVIEW='Check the latest status in My subscriptions or contact staff.';
    private const OBJECTS=[
        'customer'=>['customers','cus_','customer'],
        'checkout'=>['checkout/sessions','cs_','checkout.session'],
        'subscription'=>['subscriptions','sub_','subscription'],
        'invoice'=>['invoices','in_','invoice'],
        'payment_intent'=>['payment_intents','pi_','payment_intent'],
        'charge'=>['charges','ch_','charge'],
        'portal'=>['billing_portal/sessions','bps_','billing_portal.session'],
    ];

    private static function request(string $url,array $data,string $key): array {
        $ch=curl_init($url);
        $body='';
        $headers=['Authorization: Bearer '.getenv('CX_STRIPE_SECRET'),'Stripe-Version: '.self::VERSION];
        $options=[CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_WRITEFUNCTION=>static function($ch,string $part) use(&$body): int {
                if (strlen($body)+strlen($part)>1048576) return 0;
                $body.=$part;
                return strlen($part);
            }];
        if (defined('CURLOPT_PROTOCOLS_STR')) $options[CURLOPT_PROTOCOLS_STR]='https';
        else $options[CURLOPT_PROTOCOLS]=CURLPROTO_HTTPS;
        if ($data) {
            $headers[]='Idempotency-Key: cx-billing-'.$key;
            $headers[]='Content-Type: application/x-www-form-urlencoded';
            $options[CURLOPT_POST]=true;
            $options[CURLOPT_POSTFIELDS]=http_build_query($data,'','&',PHP_QUERY_RFC3986);
        }
        $options[CURLOPT_HTTPHEADER]=$headers;
        ensure(curl_setopt_array($ch,$options) && curl_exec($ch) && curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===200,
            self::UNAVAILABLE,502);
        $response=json_decode($body,true,48);
        ensure(is_array($response),self::UNAVAILABLE,502);
        return $response;
    }

    private static function transportAllowed(?callable $transport): void {
        global $db;
        ensure(!$db->inTransaction() && ($transport===null || PHP_SAPI==='cli'),self::UNAVAILABLE,409);
    }
    private static function mode(): string {
        $mode=StripeCheckout::mode();
        ensure($mode!=='',self::UNAVAILABLE,503);
        return $mode;
    }
    private static function checkId(string $kind,mixed $id,string $mode): void {
        $prefix=self::OBJECTS[$kind][1].($kind==='checkout'?$mode.'_':'');
        ensure(is_string($id) && preg_match('~^'.$prefix.'[A-Za-z0-9]{6,224}$~D',$id),self::REVIEW,409);
    }

    // Only locally defined endpoint paths can receive the bearer token. The
    // callback is a CLI-only test seam, with the same signature as StripeCheckout.
    private static function api(string $kind,string $mode,?callable $transport,?string $id,array $data=[],string $key=''): array {
        self::transportAllowed($transport);
        ensure(self::mode()===$mode && isset(self::OBJECTS[$kind]),self::UNAVAILABLE,409);
        [$path,,$object]=self::OBJECTS[$kind];
        if ($id!==null) {
            self::checkId($kind,$id,$mode);
            $path.='/'.$id.($kind==='invoice'?'?expand%5B%5D=payments':'');
        } else ensure($data && preg_match('/^(?:checkout|customer|portal)-[a-f0-9]{48}$/D',$key),self::UNAVAILABLE,409);
        $call=$transport??self::request(...);
        try {$reply=$call(self::API.$path,$data,$key);}
        catch (Throwable) {
            // Neither provider payloads nor short-lived links belong in diagnostics.
            throw new Problem(self::UNAVAILABLE,502);
        }
        ensure(is_array($reply) && ($reply['object']??null)===$object && empty($reply['deleted']) &&
            ($reply['livemode']??null)===($mode==='live') && ($id===null || ($reply['id']??null)===$id),
            self::REVIEW,409);
        self::checkId($kind,$reply['id']??null,$mode);
        return $reply;
    }

    // Reconciliation must remain available after new purchases are switched off.
    public static function retrieve(string $kind,string $id,?callable $transport=null): array {
        ensure($kind!=='portal',self::UNAVAILABLE,409);
        return self::api($kind,self::mode(),$transport,$id);
    }

    private static function authorize(int $member,int $version,string $mode): void {
        global $me;
        ensure(getenv('CX_STRIPE_BILLING')==='1' && self::mode()===$mode,self::UNAVAILABLE,503);
        ensure($member>0 && $version>0 && ($me['id']??null)===$member && ($me['version']??null)===$version &&
            value('SELECT 1 FROM users WHERE id=? AND version=? AND blocked=0',[$member,$version]),self::CHANGED,403);
    }
    private static function plan(int $plan,int $revision): array {
        ensure(commerceOpen() && setting('billing_enabled','0')==='1',self::UNAVAILABLE,409);
        $row=one('SELECT * FROM billing_plans WHERE id=? AND revision=? AND active=1',[$plan,$revision]);
        ensure($row && $plan>0 && $revision>0 && trim($row['name'])!=='' &&
            StripeCheckout::eligible(['currency'=>$row['currency'],'total'=>$row['price']]) &&
            in_array($row['cadence'],['day','week','month','year'],true) &&
            $row['interval_count']>=1 && $row['interval_count']<=($row['cadence']==='year'?3:36),self::CHANGED,409);
        return $row;
    }
    private static function binding(int $member,string $mode): ?array {
        return one('SELECT * FROM billing_customers WHERE member=? AND mode=?',[$member,$mode]);
    }

    private static function customer(int $member,int $version,string $mode,?array $offer,?callable $transport): array {
        $row=atomic(static function() use($member,$version,$mode,$offer) {
            self::authorize($member,$version,$mode);
            if ($offer) self::plan(...$offer);
            throttle('stripe-billing:'.$mode.':'.$member,12,600);
            $binding=self::binding($member,$mode);
            if (!$binding && $offer) {
                query('INSERT INTO billing_customers(member,mode,reference,created) VALUES (?,?,?,?)',
                    [$member,$mode,bin2hex(random_bytes(24)),time()]);
                $binding=self::binding($member,$mode);
            }
            ensure($binding && preg_match('/^[0-9a-f]{48}$/D',$binding['reference']),self::REVIEW,409);
            return $binding;
        });

        $ref=$row['reference'];
        if ($row['customer']===null) {
            // Stripe can prune idempotency keys after 24 hours. A lost response
            // outside the retry window needs operator reconciliation.
            ensure($offer && $row['created']>time()-23*3600,self::REVIEW,409);
            $remote=self::api('customer',$mode,$transport,null,['metadata'=>['cx_customer'=>$ref]],'customer-'.$ref);
        } else $remote=self::api('customer',$mode,$transport,$row['customer']);
        ensure(($remote['metadata']['cx_customer']??null)===$ref,self::REVIEW,409);
        $customer=$remote['id'];
        return atomic(static function() use($member,$version,$mode,$ref,$customer,$row) {
            self::authorize($member,$version,$mode);
            $binding=self::binding($member,$mode);
            ensure($binding && $binding['reference']===$ref,self::CHANGED,409);
            if ($binding['customer']===null) {
                ensure($row['customer']===null && !value('SELECT 1 FROM billing_customers WHERE mode=? AND customer=?',
                    [$mode,$customer]),self::REVIEW,409);
                query('UPDATE billing_customers SET customer=? WHERE member=? AND mode=? AND reference=?',
                    [$customer,$member,$mode,$ref]);
                $binding['customer']=$customer;
            }
            ensure($binding['customer']===$customer,self::REVIEW,409);
            return $binding;
        });
    }

    private static function reserve(array $binding,int $version,int $plan,int $revision): array {
        return atomic(static function() use($binding,$version,$plan,$revision) {
            $member=$binding['member'];
            $mode=$binding['mode'];
            self::authorize($member,$version,$mode);
            ensure(self::binding($member,$mode)===$binding,self::CHANGED,409);
            $offer=self::plan($plan,$revision);
            $terms=['name'=>$offer['name'],'price'=>$offer['price'],'currency'=>$offer['currency'],
                'cadence'=>$offer['cadence'],'interval_count'=>$offer['interval_count'],'revision'=>$revision,
                'tax_enabled'=>StripeCheckout::tax(),'customer'=>$binding['customer']];
            $entry=one("SELECT * FROM billing_subscriptions WHERE member=? AND plan=? AND mode=?
                AND state NOT IN ('expired','canceled','incomplete_expired')",[$member,$plan,$mode]);
            $now=time();
            // Never advance an issued session by local clock alone. It may have
            // been paid while a webhook was delayed. Only retire unissued starts.
            if ($entry && $entry['state']==='starting' && $entry['checkout']===null &&
                $entry['subscription']===null && $entry['expires']+300<$now) {
                query("UPDATE billing_subscriptions SET state='expired',updated=? WHERE id=?",[$now,$entry['id']]);
                $entry=null;
            }
            if ($entry) {
                ensure(in_array($entry['state'],['starting','open'],true) && $entry['subscription']===null &&
                    ($entry['state']==='starting')===($entry['checkout']===null) && $entry['expires']>$now,
                    self::REVIEW,409);
                foreach ($terms as $key=>$v) ensure($entry[$key]===$v,self::CHANGED,409);
                return $entry;
            }
            $id=add('billing_subscriptions',$terms+['member'=>$member,'plan'=>$plan,'mode'=>$mode,
                'reference'=>bin2hex(random_bytes(24)),'state'=>'starting','expires'=>$now+3600,
                'created'=>$now,'updated'=>$now]);
            return one('SELECT * FROM billing_subscriptions WHERE id=?',[$id]);
        });
    }

    private static function returnUrl(): string {
        return rtrim((string)getenv('CX_STRIPE_BASE'),'/').'/?p=subscriptions';
    }
    private static function payload(array $entry): array {
        $metadata=['cx_subscription'=>$entry['reference']];
        $price=['currency'=>strtolower($entry['currency']),'unit_amount'=>$entry['price'],
            'product_data'=>['name'=>$entry['name']],
            'recurring'=>['interval'=>$entry['cadence'],'interval_count'=>$entry['interval_count']]];
        $data=['mode'=>'subscription','customer'=>$entry['customer'],'client_reference_id'=>$entry['reference'],
            'expires_at'=>$entry['expires'],'payment_method_types'=>['card'],'metadata'=>$metadata,
            'subscription_data'=>['metadata'=>$metadata],'success_url'=>self::returnUrl(),'cancel_url'=>self::returnUrl(),
            'adaptive_pricing'=>['enabled'=>'false'],'automatic_tax'=>['enabled'=>$entry['tax_enabled']?'true':'false']];
        if ($entry['tax_enabled']) {
            $data['billing_address_collection']='required';
            $data['customer_update']=['address'=>'auto'];
            $price['tax_behavior']='exclusive';
        }
        $data['line_items']=[['quantity'=>1,'price_data'=>$price]];
        return $data;
    }
    private static function checkoutUrl(array $session,array $entry): string {
        $auto=(bool)$entry['tax_enabled'];
        $tax=$session['total_details']['amount_tax']??null;
        $url=$session['url']??null;
        ensure(($session['mode']??null)==='subscription' && ($session['status']??null)==='open' &&
            ($session['payment_status']??null)==='unpaid' && ($session['customer']??null)===$entry['customer'] &&
            ($session['client_reference_id']??null)===$entry['reference'] &&
            ($session['metadata']['cx_subscription']??null)===$entry['reference'] &&
            ($session['expires_at']??null)===$entry['expires'] &&
            ($session['currency']??null)===strtolower($entry['currency']) &&
            ($session['amount_subtotal']??null)===$entry['price'] && is_int($tax) && $tax>=0 &&
            $tax<=99999999-$entry['price'] && ($auto || $tax===0) &&
            ($session['amount_total']??null)===$entry['price']+$tax &&
            ($session['automatic_tax']['enabled']??null)===$auto &&
            (!$auto || ($session['billing_address_collection']??null)==='required') &&
            ($session['total_details']['amount_discount']??null)===0 &&
            ($session['total_details']['amount_shipping']??0)===0 && empty($session['discounts']) &&
            empty($session['shipping_cost']) && is_string($url) && strlen($url)<=8192 &&
            preg_match('~^https://checkout\.stripe\.com/c/pay/'.preg_quote($session['id'],'~').
                '(?:[?#][A-Za-z0-9%_.,=&#/?+:-]+)?$~D',$url),self::REVIEW,409);
        return $url;
    }

    public static function start(int $plan,int $revision,int $member,int $version,?callable $transport=null): string {
        self::transportAllowed($transport);
        $mode=self::mode();
        $binding=self::customer($member,$version,$mode,[$plan,$revision],$transport);
        $entry=self::reserve($binding,$version,$plan,$revision);
        $session=$entry['checkout']===null
            ?self::api('checkout',$mode,$transport,null,self::payload($entry),'checkout-'.$entry['reference'])
            :self::api('checkout',$mode,$transport,$entry['checkout']);
        $url=self::checkoutUrl($session,$entry);
        atomic(static function() use($member,$version,$mode,$binding,$entry,$session,$plan,$revision) {
            self::authorize($member,$version,$mode);
            $offer=self::plan($plan,$revision);
            foreach (['price','name','currency','cadence','interval_count'] as $key)
                ensure($entry[$key]===$offer[$key],self::CHANGED,409);
            $current=one('SELECT * FROM billing_subscriptions WHERE id=?',[$entry['id']]);
            ensure(self::binding($member,$mode)===$binding && $entry['expires']>time() &&
                $entry['tax_enabled']===StripeCheckout::tax(),self::CHANGED,409);
            // A simultaneous retry may already have recorded exactly this
            // idempotent response. Accept only that transition, never a payment.
            if ($entry['state']==='starting' && ($current['state']??null)==='open') {
                ensure($current===array_replace($entry,['state'=>'open','checkout'=>$session['id'],'updated'=>$current['updated']]),
                    self::CHANGED,409);
                return;
            }
            ensure($current===$entry,self::CHANGED,409);
            if ($entry['state']==='starting') {
                ensure(!value('SELECT 1 FROM billing_subscriptions WHERE checkout=?',[$session['id']]),self::REVIEW,409);
                query("UPDATE billing_subscriptions SET state='open',checkout=?,updated=? WHERE id=?",
                    [$session['id'],time(),$entry['id']]);
                audit($member,'Opened Stripe '.$mode.' subscription checkout #'.$entry['id']);
            }
        });
        return $url;
    }

    public static function portal(int $member,int $version,?callable $transport=null): string {
        self::transportAllowed($transport);
        $mode=self::mode();
        // Existing customers retain cancellation and invoice access if sales close.
        $binding=self::customer($member,$version,$mode,null,$transport);
        $return=self::returnUrl();
        $portal=self::api('portal',$mode,$transport,null,['customer'=>$binding['customer'],'return_url'=>$return],
            'portal-'.bin2hex(random_bytes(24)));
        $url=$portal['url']??null;
        ensure(($portal['customer']??null)===$binding['customer'] && ($portal['return_url']??null)===$return &&
            is_string($url) && strlen($url)<=4096 &&
            preg_match('~^https://billing\.stripe\.com/p/session(?:\?secret=|/)[A-Za-z0-9_-]{12,2048}$~D',$url),
            self::REVIEW,409);
        atomic(static function() use($binding,$member,$version,$mode) {
            self::authorize($member,$version,$mode);
            ensure(self::binding($member,$mode)===$binding,self::CHANGED,409);
            audit($member,'Opened Stripe '.$mode.' billing portal');
        });
        return $url;
    }
}
