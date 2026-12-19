<?php
declare(strict_types=1);

/** Called only by StripeCheckout after signature, account and mode checks.
 * A delivery identifies what to reconcile. It never proves entitlement by
 * itself, and an old delivery can only apply the latest verified state. */
final class StripeBillingEvents {
    private const TYPES=[
        'checkout.session.completed'=>'checkout.session','checkout.session.expired'=>'checkout.session',
        'customer.subscription.created'=>'subscription','customer.subscription.updated'=>'subscription',
        'customer.subscription.deleted'=>'subscription','customer.subscription.paused'=>'subscription',
        'customer.subscription.resumed'=>'subscription','invoice.paid'=>'invoice',
        'invoice.payment_failed'=>'invoice','invoice.payment_action_required'=>'invoice',
        'invoice.voided'=>'invoice','invoice.marked_uncollectible'=>'invoice',
        'charge.refunded'=>'charge','charge.dispute.created'=>'dispute','charge.dispute.closed'=>'dispute'
    ];
    private const ENDED=['expired','canceled','incomplete_expired'];

    private static function verify(bool $ok): void {
        ensure($ok,'Stripe subscription mismatch.',409);
    }
    private static function id(mixed $id,string $prefix): bool {
        return is_string($id) && preg_match('/^'.$prefix.'_[A-Za-z0-9]{6,224}$/D',$id)===1;
    }
    private static function single(mixed $list): array {
        self::verify(($list['has_more']??null)===false && is_array($list['data']??null) &&
            count($list['data'])===1 && is_array($list['data'][0]??null));
        return $list['data'][0];
    }

    // Read the reservation and the exact customer/member pairing, including
    // a generation that changes even for two events within the same second.
    private static function entry(int $id): array {
        $row=one('SELECT s.*,c.reference customer_reference,
            (SELECT MAX(rowid) FROM billing_events WHERE entry=s.id) generation
            FROM billing_subscriptions s JOIN billing_customers c
            ON c.member=s.member AND c.customer=s.customer AND c.mode=s.mode WHERE s.id=?',[$id]);
        self::verify($row!==null && $row['mode']===StripeCheckout::mode());
        return $row;
    }
    private static function seen(string $event): bool {
        return (bool)value('SELECT 1 FROM billing_events WHERE event=?',[$event]);
    }
    private static function record(array $event,array $entry,string $state): void {
        $now=time();
        add('billing_events',['event'=>$event['id'],'entry'=>$entry['id'],'kind'=>$event['type'],
            'created'=>$event['created'],'processed'=>$now]);
        $audit=add('audit',['actor'=>null,'event'=>'Stripe '.$entry['mode'].' subscription #'.$entry['id'].' '.$state,
            'created'=>$now]);
        Assurance::event('admin-record',0,$audit,'ok',Assurance::recordDigest('audit',$audit));
    }

    public static function receive(#[SensitiveParameter] array $event,?callable $transport=null): void {
        global $db;
        $kind=is_string($event['type']??null)?(self::TYPES[$event['type']]??null):null;
        if (!$kind) return;
        $mode=StripeCheckout::mode();
        $object=$event['data']['object']??null;
        self::verify(!$db->inTransaction() && ($transport===null || PHP_SAPI==='cli') && $mode!=='' &&
            self::id($event['id']??null,'evt') && ($event['object']??null)==='event' &&
            !isset($event['account']) && ($event['livemode']??null)===($mode==='live') &&
            is_int($event['created']??null) && $event['created']>0 && ($object['object']??null)===$kind &&
            is_string($object['id']??null) && ($object['livemode']??null)===$event['livemode']);
        if (self::seen($event['id'])) return;
        if ($kind==='charge' || $kind==='dispute') {
            self::reversal($event,$object,$transport);
            return;
        }
        $session=$kind==='checkout.session';
        if ($session && ($object['mode']??null)!=='subscription') return;
        $parent=$object['parent']['subscription_details']??null;
        $ref=($kind==='invoice'?$parent:$object)['metadata']['cx_subscription']??null;
        $sub=match($kind) {
            'invoice'=>$parent['subscription']??null,
            'subscription'=>$object['id']??null,
            default=>$object['subscription']??null
        };
        $id=self::id($sub,'sub')?value('SELECT id FROM billing_subscriptions WHERE subscription=?',[$sub]):false;
        if (!$id && is_string($ref) && preg_match('/^[a-f0-9]{48}$/D',$ref)) {
            $id=value('SELECT id FROM billing_subscriptions WHERE reference=?',[$ref]);
        }
        if (!$id) return; // A different application can share the Stripe account.
        $entry=self::entry((int)$id);
        self::verify(($object['customer']??null)===$entry['customer'] &&
            ($entry['subscription']===null || $entry['subscription']===$sub) &&
            (!$session || (($object['id']??null)===$entry['checkout'] &&
                ($object['client_reference_id']??null)===$entry['reference'] && $ref===$entry['reference'])));
        if (in_array($entry['state'],self::ENDED,true)) return;
        if ($entry['subscription']===null || $session) {
            // First binding must come from our persisted Checkout Session, even
            // if invoice.paid beat checkout.session.completed to the endpoint.
            self::verify($entry['checkout']!==null);
            $checkout=StripeBilling::retrieve('checkout',$entry['checkout'],$transport);
            self::verify(($checkout['mode']??null)==='subscription' && ($checkout['customer']??null)===$entry['customer'] &&
                ($checkout['metadata']['cx_subscription']??null)===$entry['reference'] &&
                ($checkout['client_reference_id']??null)===$entry['reference'] &&
                ($checkout['expires_at']??null)===$entry['expires']);
            if ($event['type']==='checkout.session.expired') {
                self::verify(($checkout['status']??null)==='expired' && ($checkout['payment_status']??null)==='unpaid' &&
                    $entry['subscription']===null && $sub===null && !isset($checkout['subscription']));
                self::commit($event,$entry,'expired',null,null,0,false,null);
                return;
            }
            $tax=$checkout['total_details']['amount_tax']??null;
            self::verify(($checkout['status']??null)==='complete' && ($checkout['subscription']??null)===$sub &&
                ($checkout['currency']??null)===strtolower($entry['currency']) &&
                ($checkout['amount_subtotal']??null)===$entry['price'] &&
                is_int($tax) && $tax>=0 && $tax<=99999999-$entry['price'] &&
                ($checkout['amount_total']??null)===$entry['price']+$tax &&
                ($checkout['automatic_tax']['enabled']??null)===(bool)$entry['tax_enabled'] &&
                ($entry['tax_enabled']?(($checkout['billing_address_collection']??null)==='required' &&
                    ($checkout['automatic_tax']['status']??null)==='complete'):$tax===0) &&
                ($checkout['total_details']['amount_discount']??null)===0 &&
                ($checkout['total_details']['amount_shipping']??0)===0 && empty($checkout['discounts']) &&
                empty($checkout['shipping_cost']));
        }
        self::verify(self::id($sub,'sub'));
        $subscription=StripeBilling::retrieve('subscription',$sub,$transport);
        $status=$subscription['status']??'';
        self::verify(($subscription['customer']??null)===$entry['customer'] &&
            in_array($status,['active','trialing','incomplete','incomplete_expired','canceled','unpaid','past_due','paused'],true));
        if (in_array($status,self::ENDED,true)) {
            // A cancellation must still end access if the customer was deleted
            // or the plan was archived after checkout.
            self::commit($event,$entry,$status,$sub,$entry['price_id'],$entry['period_end'],false,null);
            return;
        }
        $customer=StripeBilling::retrieve('customer',$entry['customer'],$transport);
        self::verify(empty($customer['deleted']) && ($customer['metadata']['cx_customer']??null)===$entry['customer_reference'] &&
            ($subscription['metadata']['cx_subscription']??null)===$entry['reference']);
        $item=self::item($entry,$subscription);
        $end=$item['current_period_end'];
        $cancel=$subscription['cancel_at']??null;
        self::verify($cancel===null || (is_int($cancel) && $cancel>0));
        if (!empty($subscription['pause_collection'])) $status='paused';
        if ($status==='trialing') $status='review'; // Trials are not a paid membership.
        $invoice=null;
        if ($status!=='review' && $status!=='paused') {
            self::verify(self::id($subscription['latest_invoice']??null,'in'));
            $latest=StripeBilling::retrieve('invoice',$subscription['latest_invoice'],$transport);
            $invoice=self::invoice($entry,$item,$latest,$event,$transport);
            if (isset($checkout) && ($invoice['state']??null)==='paid' && $latest['billing_reason']==='subscription_create') {
                self::verify(($checkout['payment_status']??null)==='paid' && $checkout['amount_total']===$invoice['total']);
            }
        }
        self::commit($event,$entry,$status,$sub,$item['price']['id'],$end,
            $subscription['cancel_at_period_end'] || $cancel!==null,$invoice,$cancel);
    }

    private static function item(array $entry,array $s): array {
        $item=self::single($s['items']??null);
        $p=$item['price']??null;
        $days=['day'=>1,'week'=>7,'month'=>31,'year'=>366][$entry['cadence']];
        $start=$item['current_period_start']??null;
        $end=$item['current_period_end']??null;
        self::verify(is_bool($s['cancel_at_period_end']??null) &&
            ($s['collection_method']??null)==='charge_automatically' && empty($s['discounts']) &&
            ($s['currency']??null)===strtolower($entry['currency']) &&
            ($s['automatic_tax']['enabled']??null)===(bool)$entry['tax_enabled'] &&
            ($item['subscription']??null)===$s['id'] && self::id($item['id']??null,'si') &&
            ($item['quantity']??null)===1 && empty($item['discounts']) &&
            self::id($p['id']??null,'price') && (!$entry['price_id'] || $entry['price_id']===$p['id']) &&
            ($p['type']??null)==='recurring' && ($p['billing_scheme']??null)==='per_unit' &&
            ($p['livemode']??null)===$s['livemode'] && ($p['unit_amount']??null)===$entry['price'] &&
            ($p['currency']??null)===$s['currency'] && ($p['recurring']['interval']??null)===$entry['cadence'] &&
            ($p['recurring']['interval_count']??null)===$entry['interval_count'] &&
            ($p['recurring']['usage_type']??null)==='licensed' && empty($p['transform_quantity']) &&
            (!$entry['tax_enabled'] || ($p['tax_behavior']??null)==='exclusive') &&
            is_int($start) && is_int($end) && $start>0 && $start<$end &&
            $end-$start<=$days*86400*$entry['interval_count']+3600);
        return $item;
    }

    private static function invoice(array $entry,array $item,array $i,array $event,?callable $transport): ?array {
        $details=$i['parent']['subscription_details']??null;
        $currency=strtolower($entry['currency']);
        self::verify(($i['customer']??null)===$entry['customer'] &&
            ($i['parent']['type']??null)==='subscription_details' &&
            ($details['subscription']??null)===$item['subscription'] &&
            ($i['currency']??null)===$currency && ($i['collection_method']??null)==='charge_automatically');
        if (($i['status']??null)==='draft') return null; // Never extend during invoice preparation.
        $line=self::single($i['lines']??null);
        $parent=$line['parent']['subscription_item_details']??null;
        $price=$entry['price'];
        $tax=0;
        self::verify(is_array($i['total_taxes']??[]));
        foreach ($i['total_taxes']??[] as $t) {
            self::verify(($t['tax_behavior']??null)==='exclusive' && is_int($t['amount']??null) &&
                $t['amount']>=0 && $t['amount']<=99999999-$price-$tax);
            $tax+=$t['amount'];
        }
        $total=$price+$tax;
        $state=$i['status']??null;
        self::verify(in_array($state,['open','paid','void','uncollectible'],true) &&
            ($details['metadata']['cx_subscription']??null)===$entry['reference'] &&
            in_array($i['billing_reason']??null,['subscription_create','subscription_cycle'],true) &&
            ($i['automatic_tax']['enabled']??null)===(bool)$entry['tax_enabled'] &&
            ($entry['tax_enabled']?($i['automatic_tax']['status']??null)==='complete':$tax===0) &&
            empty($i['discounts']) && empty($i['shipping_cost']) && empty($i['pre_payment_credit_notes_amount']) &&
            ($i['subtotal']??null)===$price && ($i['total']??null)===$total && ($i['amount_due']??null)===$total &&
            ($line['parent']['type']??null)==='subscription_item_details' &&
            ($parent['proration']??null)===false && ($parent['subscription_item']??null)===$item['id'] &&
            ($parent['subscription']??null)===$item['subscription'] &&
            ($line['pricing']['type']??null)==='price_details' &&
            ($line['pricing']['price_details']['price']??null)===$item['price']['id'] &&
            ($line['currency']??null)===$currency && ($line['amount']??null)===$price &&
            ($line['quantity']??null)===1 && preg_match('/^1(?:\.0+)?$/D',(string)($line['quantity_decimal']??'1')) &&
            empty($line['discounts']) && empty($line['discount_amounts']) &&
            ($line['period']['start']??null)===$item['current_period_start'] &&
            ($line['period']['end']??null)===$item['current_period_end'] && is_int($i['created']??null));
        $intent=$charge=null;
        if ($state==='paid') {
            // A manually marked paid, underpaid or credited invoice cannot
            // substitute for a captured payment on the expected customer.
            self::verify(($i['amount_paid']??null)===$total && ($i['amount_remaining']??null)===0 &&
                empty($i['amount_overpaid']) && empty($i['amount_paid_off_stripe']));
            $payment=self::single($i['payments']??null);
            $intent=$payment['payment']['payment_intent']??null;
            self::verify(($payment['status']??null)==='paid' && ($payment['amount_paid']??null)===$total &&
                ($payment['amount_requested']??null)===$total && ($payment['is_default']??null)===true &&
                ($payment['currency']??null)===$currency && ($payment['invoice']??null)===$i['id'] &&
                ($payment['livemode']??null)===$i['livemode'] &&
                ($payment['payment']['type']??null)==='payment_intent' && self::id($intent,'pi'));
            $pi=StripeBilling::retrieve('payment_intent',$intent,$transport);
            $charge=$pi['latest_charge']??null;
            self::verify(($pi['status']??null)==='succeeded' && ($pi['amount_received']??null)===$total &&
                ($pi['amount']??null)===$total && ($pi['customer']??null)===$entry['customer'] &&
                ($pi['currency']??null)===$currency && self::id($charge,'ch'));
            $ch=StripeBilling::retrieve('charge',$charge,$transport);
            self::verify(($ch['payment_intent']??null)===$intent && ($ch['customer']??null)===$entry['customer'] &&
                ($ch['currency']??null)===$currency && ($ch['amount']??null)===$total &&
                ($ch['amount_captured']??null)===$total && ($ch['status']??null)==='succeeded' &&
                ($ch['paid']??null)===true && ($ch['captured']??null)===true &&
                ($ch['payment_method_details']['type']??null)==='card' &&
                is_bool($ch['disputed']??null) && is_bool($ch['refunded']??null) &&
                is_int($ch['amount_refunded']??null) && $ch['amount_refunded']>=0);
            if ($ch['disputed']) $state='disputed';
            elseif ($ch['refunded'] || $ch['amount_refunded'] || !empty($i['post_payment_credit_notes_amount'])) $state='refunded';
        } elseif ($state==='open' && $event['data']['object']['id']===$i['id']) {
            $state=match($event['type']) {
                'invoice.payment_failed'=>'failed','invoice.payment_action_required'=>'action_required',default=>'open'
            };
        }
        return ['invoice'=>$i['id'],'entry'=>$entry['id'],'charge'=>$charge,'intent'=>$intent,
            'state'=>$state,'total'=>$total,'tax'=>$tax,'currency'=>$entry['currency'],
            'starts'=>$item['current_period_start'],'ends'=>$item['current_period_end'],'created'=>$i['created']];
    }

    private static function saveInvoice(array $invoice,array $entry,array $event): string {
        $old=one('SELECT * FROM billing_invoices WHERE invoice=?',[$invoice['invoice']]);
        $invoice['updated']=time();
        if (!$old) {
            self::verify(!value('SELECT 1 FROM billing_invoices WHERE intent=? OR charge=?',
                [$invoice['intent'],$invoice['charge']]));
            add('billing_invoices',$invoice);
            return $invoice['state'];
        }
        foreach (['entry','total','tax','currency','starts','ends','created'] as $field) {
            self::verify($old[$field]===$invoice[$field]);
        }
        if (in_array($old['state'],['refunded','disputed'],true)) return $old['state'];
        if ($old['charge']!==null) self::verify($invoice['intent']===$old['intent'] && $invoice['charge']===$old['charge']);
        if (in_array($old['state'],['action_required','failed'],true) && ($invoice['state']==='open' ||
            ($invoice['state']!=='paid' && $event['created']<$entry['last_event']))) return $old['state'];
        query('UPDATE billing_invoices SET state=?,charge=?,intent=?,updated=? WHERE invoice=?',
            [$invoice['state'],$invoice['charge'],$invoice['intent'],$invoice['updated'],$invoice['invoice']]);
        return $invoice['state'];
    }

    private static function commit(array $event,array $entry,string $state,?string $sub,?string $price,
        int $end,bool $canceling,?array $invoice,?int $cancel=null): void {
        atomic(static function() use($event,$entry,$state,$sub,$price,$end,$canceling,$invoice,$cancel) {
            if (self::seen($event['id'])) return;
            // Never commit a stale network result over a concurrent delivery.
            self::verify(self::entry($entry['id'])===$entry);
            $now=time();
            $paid=0;
            if (!in_array($state,self::ENDED,true)) {
                $receipt=$invoice?self::saveInvoice($invoice,$entry,$event):null;
                if ($entry['state']==='review' || in_array($receipt,['refunded','disputed'],true)) $state='review';
                elseif ($receipt==='action_required') $state='action_required';
                elseif (in_array($receipt,['failed','void','uncollectible'],true)) $state='past_due';
                elseif ($state==='active') {
                    if ($receipt==='paid') {
                        self::verify($invoice['starts']<=$now);
                        $paid=$end;
                    } else {
                        // A draft renewal never buys another period.
                        $paid=min($entry['paid_until'],$end);
                        if ($paid<=$now) $state='incomplete';
                    }
                    if ($cancel!==null) $paid=min($paid,$cancel);
                }
            }
            query('UPDATE billing_subscriptions SET state=?,subscription=?,price_id=?,period_end=?,paid_until=?,
                cancel_at_period_end=?,last_event=MAX(last_event,CAST(? AS INTEGER)),updated=? WHERE id=?',
                [$state,$sub,$price,$end,$paid,(int)$canceling,$event['created'],$now,$entry['id']]);
            self::record($event,$entry,$state);
        });
    }

    // A refund can race an initial invoice delivery. Recheck the charge there
    // too. An older refunded period must not reverse an unrelated renewal.
    private static function reversal(array $event,array $object,?callable $transport): void {
        $refund=$event['type']==='charge.refunded';
        $charge=$refund?($object['id']??null):($object['charge']??null);
        if (!self::id($charge,'ch')) return;
        $invoice=one('SELECT * FROM billing_invoices WHERE charge=?',[$charge]);
        if (!$invoice) {
            // Only a delivery racing the last charge read and receipt commit
            // needs a retry. Other applications can use this Stripe account.
            if ($event['created']<time()-300 || !value('SELECT 1 FROM billing_subscriptions WHERE mode=?
                AND state NOT IN (?,?,?) LIMIT 1',[StripeCheckout::mode(),...self::ENDED])) return;
            if ($refund && !value('SELECT 1 FROM billing_customers WHERE customer=? AND mode=?',
                [$object['customer']??null,StripeCheckout::mode()])) return;
        }
        $ch=StripeBilling::retrieve('charge',$charge,$transport);
        if (!$invoice) {
            // Ask Stripe to retry an early reversal for one of our customers.
            self::verify(!value('SELECT 1 FROM billing_subscriptions WHERE customer=? AND mode=? AND
                state NOT IN (?,?,?)',[$ch['customer']??null,StripeCheckout::mode(),...self::ENDED]));
            return;
        }
        $entry=self::entry($invoice['entry']);
        self::verify(($ch['customer']??null)===$entry['customer'] && ($ch['payment_intent']??null)===$invoice['intent'] &&
            ($ch['amount']??null)===$invoice['total'] && ($ch['currency']??null)===strtolower($invoice['currency']) &&
            (!$refund || ($ch['amount_refunded']??0)>0));
        $state=$refund?'refunded':'disputed';
        atomic(static function() use($event,$entry,$invoice,$state) {
            if (self::seen($event['id'])) return;
            self::verify(self::entry($entry['id'])===$entry);
            query('UPDATE billing_invoices SET state=?,updated=? WHERE invoice=?',[$state,time(),$invoice['invoice']]);
            if (!in_array($entry['state'],self::ENDED,true) && $invoice['ends']===$entry['period_end']) {
                query("UPDATE billing_subscriptions SET state='review',paid_until=0,last_event=MAX(last_event,CAST(? AS INTEGER)),updated=? WHERE id=?",
                    [$event['created'],time(),$entry['id']]);
            }
            self::record($event,$entry,$state);
        });
    }
}
