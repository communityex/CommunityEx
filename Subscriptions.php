<?php
declare(strict_types=1);

const BILLING_INTERVALS=['day'=>'Day','week'=>'Week','month'=>'Month','year'=>'Year'];

function billingMode(): string {
    return getenv('CX_STRIPE_BILLING')==='1'?StripeCheckout::mode():'';
}
function billingTerms(array $plan): string {
    $n=$plan['interval_count'];
    return shopMoney($plan['price'],$plan['currency']).' every '.($n===1?$plan['cadence']:$n.' '.$plan['cadence'].'s');
}
function billingCurrent(array $entry): bool {
    return $entry['state']==='active' && $entry['paid_until']>time();
}
function billingPlan(int $id): array {
    if (!$id) return ['id'=>0,'name'=>'','description'=>'','price'=>0,'currency'=>'USD','cadence'=>'month','interval_count'=>1,'active'=>0];
    $row=one('SELECT * FROM billing_plans WHERE id=?',[$id]);
    ensure($row,'Plan not found.',404);
    return $row;
}

// Called inside the normal audited administrator transaction.
function billingChange(string $action,int $id,int $uid): string {
    global $admin,$db;
    ensure($admin && $db->inTransaction(),'Administrator access required.',403);
    if ($action==='commerce-billing') {
        shopVerify(['enrollment',setting('billing_enabled','0'),billingMode()]);
        $enabled=isset($_POST['enabled']);
        ensure(!$enabled || billingMode()!=='','Configure subscription billing on the server first.',409);
        configure('billing_enabled',$enabled?'1':'0');
        audit($uid,($enabled?'Opened':'Closed').' subscription enrollment');
    } else {
        ensure($action==='commerce-plan','Unknown billing action.',400);
        shopVerify(billingPlan($id));
        $name=field('name',100);
        $desc=field('description',1200,false);
        ensure(!preg_match('/[\p{C}\p{Zl}\p{Zp}]/u',$name),'Use a single line for the plan name.');
        $amount=shopPrice(field('price',12));
        $currency=shopChoice('currency',SHOP_CURRENCIES);
        ensure(StripeCheckout::eligible(['currency'=>$currency,'total'=>$amount]),'Choose a supported Stripe amount.');
        $interval=shopChoice('cadence',BILLING_INTERVALS);
        $count=shopInteger('interval_count',1,$interval==='year'?3:36);
        $active=(int)isset($_POST['active']);
        $now=time();
        if ($id) {
            query('UPDATE billing_plans SET name=?,description=?,price=?,currency=?,cadence=?,interval_count=?,
                active=?,updated=?,revision=revision+1 WHERE id=?',[$name,$desc,$amount,$currency,$interval,$count,$active,$now,$id]);
        } else {
            $id=add('billing_plans',['name'=>$name,'description'=>$desc,'price'=>$amount,'currency'=>$currency,
                'cadence'=>$interval,'interval_count'=>$count,'active'=>$active,'created'=>$now,'updated'=>$now]);
        }
        audit($uid,'Saved subscription plan #'.$id);
    }
    $_SESSION['notice']='Subscription settings saved.';
    return '?p=commerce-plans';
}

function billingOffer(array $plan): array {
    return ['subscription',$plan,billingMode(),StripeCheckout::tax()];
}

// Use a separate confirmation page. No checkout URL enters the forum's
// query string, session file or order history. A GET never makes a payment.
function hostedPaymentLink(string $url,string $label,string $back): never {
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    echo '<!doctype html><html lang="'.cxLocale().'"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>'.esc($label).'</title><link rel="stylesheet" href="theme.css"><main class="wrap narrow"><section class="card pad stack">';
    echo '<h1>'.esc($label).'</h1><p>Review the details on the provider’s secure page. Keep this link private.</p>';
    echo '<a class="btn primary" rel="noreferrer nofollow" href="'.esc($url).'">'.esc($label).'</a>';
    echo '<a href="'.esc($back).'">Return to the store</a></section></main></html>';
    exit;
}
function billingLaunch(string $action,int $id): never {
    global $me;
    $uid=member();
    $version=$me['version'];
    if ($action==='commerce-portal') {
        shopVerify(['portal',$uid,$version,billingMode()]);
        $link=StripeBilling::portal($uid,$version);
        $label='Manage billing at Stripe';
    } else {
        ensure($action==='commerce-subscribe' && $id>0 && field('consent',4,false)==='on','Confirm the recurring payment terms first.');
        $offer=billingPlan($id);
        shopVerify(billingOffer($offer));
        $link=StripeBilling::start($id,$offer['revision'],$uid,$version);
        $label=billingMode()==='test'?'Open Stripe test checkout':'Continue to Stripe';
    }
    hostedPaymentLink($link,$label,'?p=subscriptions');
}

function billingPlansPage(int $id): void {
    global $offset;
    $plan=billingPlan($id);
    titleBar('Manage plans',shopNavigation(true));
    $mode=billingMode();
    $open=setting('billing_enabled','0');
    echo '<div class="columns admin"><section class="card pad stack"><h2>'.($id?'Edit plan':'New plan').'</h2>';
    echo form('commerce-plan',$id).shopRevision($plan).input('name','Plan name',$plan['name'],'text',100);
    echo '<label>Description<textarea name="description" rows="3" maxlength="1200">'.esc($plan['description']).'</textarea></label>';
    echo input('price','Price per interval',shopDecimal($plan['price']),'text',12);
    echo '<label>Currency<select name="currency">'.options(SHOP_CURRENCIES,$plan['currency']).'</select></label>';
    echo '<label>Renew every<input type="number" min="1" max="36" required name="interval_count" value="'.$plan['interval_count'].'"></label>';
    echo '<label>Interval<select name="cadence">'.options(BILLING_INTERVALS,$plan['cadence']).'</select></label>';
    echo '<small>Up to 36 days, weeks or months, or 3 years. Changes apply to new checkouts. Existing subscriptions retain their terms.</small>';
    echo box('active','Offer this plan',$plan['active']===1).'<button class="primary">Save plan</button></form></section>';
    echo '<aside class="card pad stack"><h2>Stripe subscription billing</h2><p>'.match($mode){
        'live'=>'Live payments enabled','test'=>'Test mode · No real payments',default=>'Stripe Billing is unavailable.'}.'</p>';
    echo '<a href="?p=commerce-admin#subscription-setup">Review Stripe setup and server checks</a>';
    if (setting('commerce_access','hidden')==='hidden') echo '<small>The store is closed. Open it in Store settings before offering subscriptions.</small>';
    echo form('commerce-billing').shopRevision(['enrollment',$open,$mode]);
    // An administrator must still be able to close enrollment if the server loses its credentials.
    if ($mode!=='' || $open==='1') echo box('enabled','Accept new subscriptions',$open==='1');
    else echo '<small>Finish setting up Stripe Billing before opening enrollment.</small>';
    echo '<small>Requires an open store and Stripe Billing. Configure invoice history, payment method updates and cancellation in the Stripe portal before opening enrollment. Closing enrollment leaves current renewals and portal access intact.</small>';
    if ($mode!=='' || $open==='1') echo '<button class="soft">Save enrollment setting</button>';
    echo '</form><a href="?p=commerce-subscriptions">Customer subscriptions</a></aside></div>';
    $pages=pageCount(value('SELECT COUNT(*) FROM billing_plans'));
    echo '<section class="card pad stack"><div class="row"><h2>All plans</h2><a href="?p=commerce-plans">New plan</a></div>';
    foreach (rows('SELECT * FROM billing_plans ORDER BY id DESC LIMIT '.PAGE.' OFFSET '.$offset) as $p)
        echo '<a class="row stat" href="?p=commerce-plans&amp;id='.$p['id'].'"><b>'.esc($p['name']).'</b><span>'.billingTerms($p).' · '.($p['active']?'Offered':'Hidden').'</span></a>';
    echo '</section>';
    pagination($pages);
}

function billingDetails(int $uid,bool $manage,int $id): void {
    global $offset;
    $entry=one('SELECT s.*,u.name username FROM billing_subscriptions s JOIN users u ON u.id=s.member WHERE s.id=?'.($manage?'':' AND member=?'),$manage?[$id]:[$id,$uid]);
    ensure($entry,'Subscription not found.',404);
    echo '<section class="card pad stack"><h2>'.esc($entry['name']).'</h2><p>'.billingTerms($entry).' · '.esc($entry['mode']).' · '.esc($entry['state']).'</p>';
    if ($manage) echo '<p>'.profileName((int)$entry['member'],$entry['username']).' · Customer '.esc($entry['customer']).' · '.esc($entry['subscription']??'Awaiting confirmation').'</p>';
    if ($entry['paid_until']) echo '<p>Paid through '.esc(siteDate('M j, Y H:i e',$entry['paid_until'])).'</p>';
    if ($entry['cancel_at_period_end']) echo '<p>Cancellation scheduled at the end of this period.</p>';
    if ($entry['state']==='review') echo '<p class="notice">This subscription needs staff review. Contact the store before making another payment.</p>';
    echo '<h2>Invoice history</h2>';
    $n=value('SELECT COUNT(*) FROM billing_invoices WHERE entry=?',[$id]);
    $pages=pageCount($n);
    if (!$n) echo '<p class="muted">No invoices confirmed yet.</p>';
    foreach (rows('SELECT * FROM billing_invoices WHERE entry=? ORDER BY created DESC,invoice DESC LIMIT '.PAGE.' OFFSET '.$offset,[$id]) as $bill) {
        echo '<div class="row stat"><div class="grow"><b>'.esc(siteDate('M j, Y',$bill['created'])).' · '.esc($bill['state']).'</b><br>';
        echo '<small>'.esc($bill['invoice']).' · Tax '.shopMoney($bill['tax'],$bill['currency']).'</small></div>';
        echo '<b>'.shopMoney($bill['total'],$bill['currency']).'</b></div>';
    }
    echo '</section>';
    pagination($pages);
}

function billingPage(int $uid,bool $manage,int $id): void {
    global $me,$offset,$admin;
    ensure(!$manage || $admin,'Administrator access required.',403);
    $mode=billingMode();
    $route=$manage?'commerce-subscriptions':'subscriptions';
    titleBar($manage?'Customer subscriptions':'Subscriptions',shopNavigation($manage));
    if ($manage) echo '<a class="btn soft" href="?p=commerce-plans">Manage plans</a>';
    else {
        if ($admin) echo '<a class="btn soft" href="?p=commerce-plans">Manage plans</a>';
        if ($mode && value('SELECT customer FROM billing_customers WHERE member=? AND mode=?',[$uid,$mode])) {
            echo '<section class="card pad stack"><h2>Billing and cancellation</h2><p>Visit Stripe to manage payment methods, invoices or cancellation. Contact staff if you need help.</p>';
            echo form('commerce-portal').shopRevision(['portal',$uid,$me['version'],$mode]).'<button class="soft">Manage billing at Stripe</button></form></section>';
        }
    }
    if ($id) {billingDetails($uid,$manage,$id);return;}
    $offers=!$manage && $mode && commerceOpen() && setting('billing_enabled','0')==='1';
    if ($offers && param('filter')!=='history') {
        $selected=param('plan');
        $filter=$selected===''?'':' AND id=?';
        $params=$selected===''?[]:[(int)$selected];
        ensure(!$filter || (ctype_digit($selected) && (string)(int)$selected===$selected),'Unknown subscription plan.',404);
        $count=value('SELECT COUNT(*) FROM billing_plans WHERE active=1'.$filter,$params);
        ensure(!$filter || $count===1,'Plan unavailable.',404);
        $pages=pageCount($count);
        echo '<section class="card pad stack"><div class="row"><h2>Available plans</h2><a class="btn soft" href="?p=subscriptions&amp;filter=history">My subscriptions</a></div>';
        if ($mode==='test') echo '<b class="notice">Test mode · No real payments or membership benefits.</b>';
        foreach (rows('SELECT * FROM billing_plans WHERE active=1'.$filter.' ORDER BY id LIMIT '.PAGE.' OFFSET '.$offset,$params) as $p) {
            $existing=one("SELECT * FROM billing_subscriptions WHERE member=? AND plan=? AND mode=? AND state NOT IN ('expired','incomplete_expired','canceled')",[$uid,$p['id'],$mode]);
            echo '<article class="pad stack"><h3>'.esc($p['name']).'</h3><p>'.nl2br(esc($p['description'])).'</p><b>'.billingTerms($p).(StripeCheckout::tax()?' plus applicable tax':'').'</b>';
            if ($existing && (!in_array($existing['state'],['starting','open'],true) || $existing['revision']!==$p['revision'])) {
                echo '<a href="?p=subscriptions&amp;id='.$existing['id'].'">View existing subscription</a>';
            } else {
                echo form('commerce-subscribe',$p['id']).shopRevision(billingOffer($p));
                echo box('consent','I agree to automatic renewal at the stated price until I cancel through Stripe.',false);
                echo '<button class="primary">'.($existing?'Resume checkout':'Review subscription').'</button></form>';
            }
            echo '</article>';
        }
        echo '</section>';
        pagination($pages);
        return;
    }
    if ($offers) echo '<a class="btn soft" href="?p=subscriptions">Available plans</a>';
    $where=' FROM billing_subscriptions s JOIN users u ON u.id=s.member'.($manage?'':' WHERE s.member=?');
    $args=$manage?[]:[$uid];
    $count=value('SELECT COUNT(*)'.$where,$args);
    $pages=pageCount($count);
    echo '<section class="card pad stack"><h2>'.($manage?'Subscriptions':'My subscriptions').'</h2>';
    if (!$count) echo '<p class="muted">No subscription history yet.</p>';
    foreach (rows('SELECT s.*,u.name username'.$where.' ORDER BY s.id DESC LIMIT '.PAGE.' OFFSET '.$offset,$args) as $row) {
        $state=billingCurrent($row)?'Active':($row['state']==='active'?'Awaiting renewal':str_replace('_',' ',$row['state']));
        echo '<div class="row stat"><div class="grow"><b><a href="?p='.$route.'&amp;id='.$row['id'].'">'.esc($row['name']).'</a></b><br>';
        echo '<small>'.($manage?profileName((int)$row['member'],$row['username']).' · ':'').billingTerms($row).'</small></div><span class="badge">'.esc($row['mode'].' · '.$state).'</span></div>';
    }
    echo '</section>';
    pagination($pages);
}
