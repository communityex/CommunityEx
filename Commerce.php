<?php
declare(strict_types=1);
require_once __DIR__.'/StripeCheckout.php';
require_once __DIR__.'/CommerceLocation.php';
require_once __DIR__.'/PayPalCheckout.php';
require_once __DIR__.'/Subscriptions.php';
require_once __DIR__.'/CommerceHistory.php';
require_once __DIR__.'/Donations.php';

const SHOP_ACCESS=['hidden'=>'Hidden','members'=>'Members','public'=>'Everyone'];
const SHOP_COUNTRY_HINT=['show'=>'Show the estimated country in the cart','hide'=>'Hide the estimate'];
const SHOP_CURRENCIES=['USD'=>'USD','GBP'=>'GBP','EUR'=>'EUR'];
const SHOP_STATES=['submitted'=>'Submitted','confirmed'=>'Confirmed','completed'=>'Completed',
    'cancelled'=>'Cancelled','declined'=>'Declined'];

function commerceDirectoryVisible(): bool {
    global $admin,$me;
    $access=setting('commerce_access','hidden');
    return $admin || $access==='public' || ($me && $access==='members');
}
function commerceOpen(): bool {
    global $me;
    return $me && in_array(setting('commerce_access','hidden'),['members','public'],true);
}
function shopPrice(string $raw): int {
    ensure(preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,2}))?$/D',$raw,$matches),
        'Enter a price with up to two decimal places, such as 12.50.');
    return (int)$matches[1]*100+(int)str_pad($matches[2]??'',2,'0');
}
function shopDecimal(int $minor): string {
    return intdiv($minor,100).'.'.str_pad((string)($minor%100),2,'0',STR_PAD_LEFT);
}
function shopMoney(int $minor,string $currency): string {
    return esc($currency).' '.shopDecimal($minor);
}
function shopInteger(string $key,int $min,int $max): int {
    $raw=field($key,10);
    ensure(ctype_digit($raw) && (int)$raw>=$min && (int)$raw<=$max,"Enter a valid $key between $min and $max.");
    return (int)$raw;
}
function shopChoice(string $name,array $choices): string {
    $v=field($name,20);
    ensure(isset($choices[$v]),'Choose an available option.');
    return $v;
}
function shopProduct(int $id,bool $manage=false): array {
    global $admin,$me;
    $product=one('SELECT * FROM shop_products WHERE id=?',[$id]);
    ensure($product && (($manage && $admin) || (commerceDirectoryVisible() &&
        ($product['access']==='public' || ($me && $product['access']==='members')))),'Product unavailable.',404);
    return $product;
}
function shopToken(array $row): string {
    return hash_hmac('sha256',json_encode($row,JSON_THROW_ON_ERROR),$_SESSION['csrf']);
}
function shopVerify(array $row): void {
    ensure(hash_equals(shopToken($row),field('revision',64,false)),'Details have changed. Reload and review before continuing.',409);
}
function shopRevision(array $row): string {
    return '<input type="hidden" name="revision" value="'.shopToken($row).'">';
}
function shopProductSave(int $id,int $uid): string {
    $old=$id?shopProduct($id,true):null;
    if ($old) shopVerify($old);
    $name=field('name',160);
    $description=field('description',20000,false);
    $category=field('category',120,false);
    $access=shopChoice('access',SHOP_ACCESS);
    $currency=shopChoice('currency',SHOP_CURRENCIES);
    $raw=field('price',16,false);
    $price=$raw===''?null:shopPrice($raw);
    $stock=field('stock',10,false)===''?null:shopInteger('stock',0,999999999);
    $days=shopInteger('days',0,3650);
    if ($access!=='hidden') {
        ensure($price!==null,'Set the price before listing this product.');
        if (!$old || $old['access']==='hidden' || ($old['access']==='members' && $access==='public') ||
            ($price===0 && $old['price']!==0))
            ensure(isset($_POST['reviewed']),'Review the product, audience, price and fulfillment terms before publication.');
    }
    $now=time();
    if ($old) {
        if (($stock===null)!==($old['stock']===null))
            ensure(!value("SELECT 1 FROM shop_items i JOIN shop_orders o ON i.order_id=o.id
                WHERE i.product=? AND o.state IN ('submitted','confirmed') LIMIT 1",[$id]),
                'Finish open orders before switching inventory tracking.');
        query('UPDATE shop_products SET name=?,description=?,category=?,access=?,currency=?,price=?,stock=?,days=?,updated=?,revision=revision+1 WHERE id=?',
            [$name,$description,$category,$access,$currency,$price,$stock,$days,$now,$id]);
    } else {
        $id=add('shop_products',compact('name','description','category','access','currency','price','stock','days')
            +['created'=>$now,'updated'=>$now]);
    }
    audit($uid,"Saved product #$id ($access)");
    $_SESSION['notice']='Product saved.';
    return '?p=commerce-products&id='.$id;
}

function shopGatewayReady(array $product): bool {
    if (empty($product['source_id'])) return true;
    $listing=json_decode(setting('invision_store','{}'),true)[$product['source_id']]??null;
    if (!$listing || ($listing['product']??null)!==(int)$product['id']) return true;
    $order=['currency'=>$product['currency'],'total'=>$product['price']];
    return (in_array('Stripe',$listing['gateways'],true) && StripeCheckout::mode()!=='' && StripeCheckout::eligible($order))
        || (in_array('PayPal',$listing['gateways'],true) && PayPalCheckout::mode()!=='' && PayPalCheckout::eligible($order));
}
// The order can outlive the cart. Keep the intersection of the imported
// methods at confirmation, even if the site's gateway configuration changes.
function shopOrderMethods(int $order): array {
    $map=json_decode(setting('invision_store','{}'),true);
    $allowed=['Stripe','PayPal','manual'];
    if (!$map) return $allowed;
    foreach (query('SELECT p.source_id,p.id FROM shop_items i JOIN shop_products p ON p.id=i.product WHERE i.order_id=?',[$order]) as $row) {
        $source=$map[$row['source_id']]??null;
        if ($source && ($source['product']??null)===(int)$row['id']) $allowed=array_intersect($allowed,$source['gateways']);
    }
    return $allowed;
}
function shopAvailable(array $product,int $quantity): bool {
    return $product['price']!==null && $product['access']!=='hidden' && shopGatewayReady($product) && (!$product['days'] || $quantity===1)
        && ($product['stock']===null || $quantity<=$product['stock']);
}
function shopCartRows(int $uid): array {
    // Only these products and quantities participate in the review token.
    return rows('SELECT p.id,p.name,p.price,p.currency,p.access,p.stock,p.days,p.revision,p.source_id,
        c.quantity,c.token,c.revision AS accepted FROM shop_cart c JOIN shop_products p ON p.id=c.product
        WHERE c.member=? ORDER BY p.id',[$uid]);
}
function shopCartChange(string $action,int $id,int $uid): string {
    if ($action==='commerce-remove') {
        query('DELETE FROM shop_cart WHERE member=? AND product=?',[$uid,$id]);
        return '?p=cart';
    }
    ensure(commerceOpen(),'The store is closed.',403);
    $product=shopProduct($id);
    ensure(field('revision',16,false)===(string)$product['revision'],'Product changed. Review the new details.',409);
    $quantity=shopInteger('quantity',1,99);
    $current=(int)value('SELECT quantity FROM shop_cart WHERE member=? AND product=?',[$uid,$id]);
    if ($action==='commerce-add') $quantity+=$current;
    ensure($quantity<=99 && shopAvailable($product,$quantity),'Check availability and quantity. Memberships are limited to one.');
    ensure(!value('SELECT 1 FROM shop_cart c JOIN shop_products p ON c.product=p.id
        WHERE c.member=? AND c.product<>? AND p.access<>? AND p.currency<>? LIMIT 1',[$uid,$id,'hidden',$product['currency']]),
        'Place a separate order for items priced in another currency.');
    ensure($current || value('SELECT count(*) FROM shop_cart WHERE member=?',[$uid])<50,'Use up to 50 products per order.');
    query('INSERT INTO shop_cart(member,product,quantity,revision,token) VALUES(?,?,?,?,?)
        ON CONFLICT(member,product) DO UPDATE SET quantity=excluded.quantity,revision=excluded.revision,token=excluded.token',
        [$uid,$id,$quantity,$product['revision'],bin2hex(random_bytes(16))]);
    return '?p=cart';
}
function shopActiveTerm(int $member,int $product,int $time): bool {
    return (bool)value('SELECT 1 FROM shop_memberships WHERE member=? AND product=? AND ended IS NULL AND expires>? LIMIT 1',
        [$member,$product,$time]);
}
function shopPendingTerm(int $member,int $product): bool {
    return (bool)value("SELECT 1 FROM shop_items i JOIN shop_orders o ON o.id=i.order_id
        WHERE i.product=? AND o.member=? AND i.days>0 AND o.state IN ('submitted','confirmed') LIMIT 1",[$product,$member]);
}
function shopCheckout(int $uid): string {
    ensure(commerceOpen(),'The store is closed.',403);
    ensure(isset($_POST['manual']),'Confirm that this is a manual order request.');
    $rows=shopCartRows($uid);
    ensure($rows,'Your cart is empty.');
    shopVerify($rows);
    throttle('shop:'.$uid,5,600);
    $total=0;
    $currency=$rows[0]['currency'];
    $now=time();
    foreach ($rows as $row) {
        ensure($row['revision']===$row['accepted'] && $row['currency']===$currency && shopAvailable($row,$row['quantity']),
            'Review the changed items and update the cart before ordering.',409);
        if ($row['days']) ensure(!shopActiveTerm($uid,$row['id'],$now) && !shopPendingTerm($uid,$row['id']),
            'This membership is already active or awaiting fulfillment.');
        $total+=$row['price']*$row['quantity'];
    }
    // The SQLite write reservation serializes this check and the reservation. Neither
    // totals, units, member IDs nor item terms are accepted from the browser.
    $order=add('shop_orders',['member'=>$uid,'state'=>'submitted','currency'=>$currency,'total'=>$total,'created'=>$now,'updated'=>$now]);
    foreach ($rows as $row) {
        if ($row['stock']!==null)
            ensure(query('UPDATE shop_products SET stock=stock-? WHERE id=? AND stock>=?',[$row['quantity'],$row['id'],$row['quantity']])->rowCount()===1,
                'Availability changed. Review the cart.',409);
        add('shop_items',['order_id'=>$order,'product'=>$row['id'],'name'=>$row['name'],'price'=>$row['price'],
            'quantity'=>$row['quantity'],'days'=>$row['days']]);
    }
    query('DELETE FROM shop_cart WHERE member=?',[$uid]);
    audit($uid,"Submitted manual order #$order");
    $_SESSION['notice']='Order request sent for review. No payment was taken.';
    return '?p=orders&id='.$order;
}

function shopOrder(int $id,int $uid,bool $manage): array {
    global $admin;
    $order=one('SELECT o.*,u.name username FROM shop_orders o JOIN users u ON u.id=o.member WHERE o.id=?',[$id]);
    ensure($order && (($manage && $admin) || $order['member']===$uid),'Order not found.',404);
    return $order;
}
function shopTransitions(string $state,bool $manage): array {
    if (!$manage) return $state==='submitted'?['cancelled'=>'Cancel request']:[];
    return match($state) {
        'submitted'=>['confirmed'=>'Confirm order','declined'=>'Decline'],
        'confirmed'=>['completed'=>'Complete and activate terms','cancelled'=>'Cancel order'],
        default=>[]
    };
}
function shopOrderChange(int $id,int $uid,bool $manage): string {
    $order=shopOrder($id,$uid,$manage);
    ensure(field('previous',16,false)===$order['state'],'Order already changed. Reload before continuing.',409);
    $state=shopChoice('state',shopTransitions($order['state'],$manage));
    $payment=StripeCheckout::payment($id);
    $paypal=PayPalCheckout::payment($id);
    ensure(!$payment || !$paypal,'Payment history needs review.',409);
    StripeCheckout::checkTransition($payment,$order,$state);
    PayPalCheckout::checkTransition($paypal,$order,$state);
    $wallet=field('paypal',7,false);
    $gateway=field('stripe',5,false);
    if ($state==='confirmed') ensure(in_array($wallet!==''?'PayPal':($gateway!==''?'Stripe':'manual'),shopOrderMethods($id),true),
        'This order requires an eligible payment gateway.',409);
    if ($wallet!=='') {
        ensure($gateway==='' && $manage && $state==='confirmed','Check the selected payment method.',403);
        PayPalCheckout::confirm($order,$wallet);
    }
    if ($gateway!=='') {
        ensure(!$paypal,'PayPal is already selected.',409);
        ensure($manage && $state==='confirmed','Only an administrator can confirm hosted checkout.',403);
        StripeCheckout::confirm($order,$gateway);
    }
    $now=time();
    if ($state==='completed') ensure(isset($_POST['fulfilled']),'Confirm manual fulfillment of this order.');
    foreach (rows('SELECT * FROM shop_items WHERE order_id=?',[$id]) as $item) {
        if ($state==='cancelled' || $state==='declined') {
            query('UPDATE shop_products SET stock=stock+? WHERE id=? AND stock IS NOT NULL',[$item['quantity'],$item['product']]);
        } elseif ($state==='completed' && $item['days']) {
            ensure(!shopActiveTerm($order['member'],$item['product'],$now),'This membership is already active.');
            add('shop_memberships',['item'=>$item['id'],'member'=>$order['member'],'product'=>$item['product'],
                'starts'=>$now,'expires'=>$now+86400*$item['days']]);
        }
    }
    query('UPDATE shop_orders SET state=?,updated=? WHERE id=?',[$state,$now,$id]);
    $channel=$gateway!==''?'Stripe '.$gateway:($payment?'Stripe '.$payment['mode']:'manual');
    if ($wallet!=='' || $paypal) $channel='PayPal '.($paypal['mode']??$wallet);
    audit($uid,"Changed $channel order #$id to $state");
    $_SESSION['notice']='Order updated.';
    return '?p='.($manage?'commerce-orders':'orders').'&id='.$id;
}
function commerceAction(string $action,int $id): string {
    global $admin,$db;
    $uid=member();
    ensure($db->inTransaction(),'Store changes require a transaction.',500);
    switch ($action) {
        case 'commerce-add': case 'commerce-update': case 'commerce-remove': return shopCartChange($action,$id,$uid);
        case 'commerce-checkout': return shopCheckout($uid);
        case 'commerce-give': return donationGive($id,$uid);
        case 'commerce-pay': return StripeCheckout::reserve($id,$uid);
        case 'commerce-cancel': return shopOrderChange($id,$uid,false);
    }
    ensure($admin,'Administrator access required.',403);
    switch ($action) {
        case 'commerce-donations-save': return donationSave($uid);
        case 'commerce-goal-save': return donationGoalSave($id,$uid);
        case 'commerce-plan': case 'commerce-billing': return billingChange($action,$id,$uid);
        case 'commerce-settings':
            $access=shopChoice('access',SHOP_ACCESS);
            $hint=null;
            if (array_key_exists('country_hint',$_POST)) {
                ensure(getenv('CX_COMMERCE_GEOIP')==='1','The server has disabled country estimates. Reload store settings.',409);
                $hint=shopChoice('country_hint',SHOP_COUNTRY_HINT);
                configure('commerce_country_hint',$hint);
            }
            configure('commerce_access',$access);
            audit($uid,"Changed manual store access to $access".($hint===null?'':", cart country hint $hint"));
            $_SESSION['notice']='Store settings saved.';
            return '?p=commerce-admin';
        case 'commerce-save': return shopProductSave($id,$uid);
        case 'commerce-order': return shopOrderChange($id,$uid,true);
        case 'commerce-end':
            ensure(isset($_POST['confirmed']),'Confirm early expiry first.');
            $now=time();
            ensure(query('UPDATE shop_memberships SET ended=? WHERE item=? AND ended IS NULL AND expires>?',[$now,$id,$now])->rowCount()===1,
                'Active membership not found.',404);
            audit($uid,"Ended membership for order item #$id");
            $_SESSION['notice']='Membership ended.';
            return '?p=commerce-orders&filter=memberships';
        default: throw new Problem('Unknown store action.',400);
    }
}

function shopNavigation(bool $manage=false): string {
    global $me,$admin,$route;
    $links=[];
    if (commerceDirectoryVisible()) $links['shop']='Store';
    if (donationVisible()) $links['donate']='Donate';
    if ($manage && $admin) $links+=['commerce-admin'=>'Store settings','commerce-products'=>'Products',
        'commerce-orders'=>'Orders','commerce-orders&filter=memberships'=>'Memberships','commerce-plans'=>'Manage plans','commerce-subscriptions'=>'Subscriptions','commerce-history'=>'Imported history','commerce-donations'=>'Donate settings'];
    else {
        if ($me) $links+=['cart'=>'Cart','orders'=>'My orders','memberships'=>'My memberships','subscriptions'=>'Subscriptions'];
        if ($admin) $links['commerce-admin']='Manage store';
    }
    $html='';
    foreach ($links as $key=>$label) if ($route!==$key || param('id')!=='' || param('filter')!=='')
        $html.='<a class="btn soft" href="?p='.esc($key).'">'.cxHtml($label).'</a>';
    return $html;
}
function shopPlan(int $days): string {
    return $days?cxHtml('{days}-day membership',['days'=>$days]):cxHtml('One-time item');
}

// Presence checks explain what the web PHP process can see. Never interpolate
// credential values, webhook secrets or the operator's private installation URL.
function shopSetupFields(array $fields): void {
    echo '<ul>';
    foreach ($fields as $name=>$description) {
        $state=(string)getenv($name)===''?'<strong>Missing</strong>':'Present';
        echo '<li><code>'.esc($name).'</code> · '.$state.' · '.esc($description).'</li>';
    }
    echo '</ul>';
}

function shopSetupStatus(string $mode,string $modeKey): string {
    if ($mode==='live') return 'Live mode · Local checks passed';
    if ($mode==='test') return 'Test mode · No real payments';
    if ($mode==='sandbox') return 'Sandbox · No real payments';
    return (string)getenv($modeKey)===''?'Off on this server':'Unavailable · Check server settings';
}

function shopPaymentSetup(): void {
    global $secure;
    // These are the same local gates used by checkout. No remote calls.
    $stripe=StripeCheckout::mode();
    $paypal=PayPalCheckout::mode();
    $tax=StripeCheckout::tax();
    $billing=getenv('CX_STRIPE_BILLING')==='1';
    $enrolling=setting('billing_enabled','0')==='1';
    $base='HTTPS forum root including its subfolder, without credentials, port, query or fragment';
    ?>
    <section class="card pad stack" id="payment-setup">
        <h2>Hosted payments</h2>
        <p>Manual orders work without a provider. Keep payment keys in the server environment for web PHP. Start with a private test store, reload PHP after changes and reopen this page. These checks never contact a provider.</p>
        <p><strong>HTTPS</strong> · <?=($secure??false)?'Detected':'Required for checkout'?> &nbsp; <strong>PHP cURL</strong> · <?=extension_loaded('curl')?'Loaded':'Ask the host to enable it'?></p>
        <small>Use one provider account and mode per setup. A present value may still be invalid. Verify a complete sandbox payment and signed webhook delivery before switching to live keys.</small>
        <details>
            <summary><strong>Stripe Checkout</strong> · <?=shopSetupStatus($stripe,'CX_STRIPE_MODE')?></summary>
            <?php shopSetupFields([
                'CX_STRIPE_MODE'=>'test for rehearsal or live for real payments',
                'CX_STRIPE_BASE'=>$base,
                'CX_STRIPE_SECRET'=>'Secret or restricted key for this mode with Checkout Session creation and read access',
                'CX_STRIPE_WEBHOOK'=>'Signing secret for this endpoint beginning with whsec_'
            ]);?>
            <p>Append <code>/?p=stripe-webhook</code> to the forum root without its trailing slash. Register the resulting HTTPS endpoint for <code>checkout.session.completed</code> and <code>checkout.session.expired</code> snapshot events. Allow signed POST requests without redirects. See COMMERCE.md for API version and retry checks.</p>
        </details>
        <details>
            <summary><strong>PayPal</strong> · <?=shopSetupStatus($paypal,'CX_PAYPAL_MODE')?></summary>
            <?php shopSetupFields([
                'CX_PAYPAL_MODE'=>'sandbox for rehearsal or live for real payments',
                'CX_PAYPAL_BASE'=>$base,
                'CX_PAYPAL_CLIENT'=>'REST app client ID',
                'CX_PAYPAL_SECRET'=>'Secret for the same app',
                'CX_PAYPAL_MERCHANT'=>'Receiving account’s 13-character merchant ID',
                'CX_PAYPAL_WEBHOOK'=>'Webhook ID for this endpoint on the same app'
            ]);?>
            <p>Append <code>/?p=paypal-webhook</code> to the forum root without its trailing slash. Register that HTTPS endpoint for the capture, refund, reversal and dispute events in PAYPAL.md. Test with separate sandbox buyer and merchant accounts. Compare the captured amount in both systems.</p>
        </details>
        <details>
            <summary><strong>Sales tax</strong> · <?=$tax?'Exclusive Stripe Tax':(in_array((string)getenv('CX_STRIPE_TAX'),['','off'],true)?'Automatic calculation off':'Invalid server setting')?></summary>
            <p>Configure Stripe Tax for the catalog first. Set <code>CX_STRIPE_TAX</code> to <code>exclusive</code> to add applicable tax at Stripe checkout using the billing address. Leave it unset or use <code>off</code> for the original order amount. Check an order subtotal, tax and final total in test mode.</p>
            <small>Resolve outstanding payments before changing the mode, account, tax setting or site URL.</small>
        </details>
        <?php if ($tax):?><p class="notice">Exclusive Stripe Tax prevents new PayPal checkouts. <?=$stripe===''?'Stripe Checkout is unavailable. Check its settings above.':'Use Stripe for eligible hosted orders.'?></p><?php endif;?>
        <div id="subscription-setup">
            <h3>Stripe subscriptions</h3>
            <p><?=!$billing?'Server opt-in is off.':($stripe===''?'Stripe Checkout needs configuration.':'Stripe Billing is enabled on the server.')?>
            <?=$enrolling?'Enrollment selected.':'Enrollment closed.'?></p>
            <details><summary>Set up recurring plans</summary>
                <ol>
                    <li>Complete Stripe Checkout setup in test mode. Add the subscription, invoice and charge events in COMMERCE.md to the same endpoint. Grant the billing permissions listed there.</li>
                    <li>Configure the Stripe customer portal for invoice history, payment method updates and end-of-period cancellation. Set <code>CX_STRIPE_BILLING=1</code> in web PHP and reload it.</li>
                    <li>Open the store to members, offer a plan and select <strong>Accept new subscriptions</strong> in <a href="?p=commerce-plans">Manage plans</a>. Confirm an invoice, renewal and cancellation in test mode.</li>
                </ol>
            </details>
            <small>Closing enrollment leaves existing renewals and the customer portal intact.</small>
        </div>
    </section>
    <?php
}

function shopAdmin(): void {
    titleBar('Store settings',shopNavigation(true));
    echo '<div class="columns admin"><div class="stack"><section class="card pad"><h2>Order requests</h2>';
    echo form('commerce-settings').'<label>Store audience<select name="access">'.options(
        ['hidden'=>'Closed','members'=>'Members','public'=>'Everyone'],setting('commerce_access','hidden')).'</select></label>';
    echo '<small>Only members can place orders. Closing the store stops new orders. Members can still see their history.</small>';
    echo '<h3>Country estimate</h3>';
    if (getenv('CX_COMMERCE_GEOIP')==='1') {
        echo '<label>Cart display<select name="country_hint">'.options(SHOP_COUNTRY_HINT,setting('commerce_country_hint','show')).'</select></label>';
        echo '<small>'.(commerceCountry($_SERVER)?'A country code is available for this request.':'No valid country code on this request. The cart omits the estimate.').'</small>';
    } else echo '<p>GeoIP is off on the server.</p>';
    echo '<details><summary>Set up GeoIP</summary><p>Ask the host to resolve trusted proxies and set <code>GEOIP_COUNTRY_CODE</code> in the web server’s GeoIP module. Use an uppercase two-letter country code. Client headers are ignored. Set <code>CX_COMMERCE_GEOIP=1</code> for web PHP, reload it and return here to choose whether to show the estimate.</p>';
    echo '<small>The estimate is advisory. It never determines sales tax.</small></details>';
    echo '<button class="primary">Save store settings</button></form></section>';
    shopPaymentSetup();
    echo '</div>';
    echo '<aside class="card pad"><h2>Order queue</h2>';
    foreach (['submitted'=>'Awaiting confirmation','confirmed'=>'Awaiting fulfillment'] as $key=>$label)
        echo '<a class="row stat" href="?p=commerce-orders&amp;filter='.$key.'"><span>'.$label.'</span><b>'
            .number_format(value('SELECT count(*) FROM shop_orders WHERE state=?',[$key])).'</b></a>';
    echo '<p>Review and fulfill each order manually. Completing an order starts any membership terms. Automatic renewal, file access and group changes are outside this workflow.</p></aside></div>';
}
function shopPaymentNotice(): string {
    $mode=StripeCheckout::mode();
    if (!$mode) return cxHtml('Staff review and fulfill requests manually. No online payment is taken.');
    if ($mode==='test') return cxHtml('Stripe is in test mode. Do not enter real payment details.');
    return cxHtml('Staff review orders before offering payment. Eligible orders can use Stripe Checkout.').
        (StripeCheckout::tax()?' '.cxHtml('Prices exclude tax. Stripe adds applicable tax before you pay.'):'');
}
function shopProductForm(int $id): void {
    $row=$id?shopProduct($id,true):[];
    titleBar($id?'Edit product':'Add product','<a class="btn soft" href="?p=commerce-products">All products</a>');
    echo '<div class="columns admin"><section class="card pad">'.form('commerce-save',$id).($id?shopRevision($row):'');
    echo input('name','Product name',$row['name']??'','text',160).input('category','Category',$row['category']??'','text',120,false);
    echo '<label>Description<textarea name="description" rows="6" maxlength="20000">'.esc($row['description']??'').'</textarea></label>';
    echo '<label>Audience<select name="access">'.options(SHOP_ACCESS,$row['access']??'hidden').'</select></label>';
    echo '<label>Currency<select name="currency">'.options(SHOP_CURRENCIES,$row['currency']??'USD').'</select></label>';
    echo input('price','Unit price',isset($row['price'])?shopDecimal($row['price']):'','text',11,false);
    echo '<small>Use two decimal places. Enter 0 for a free item. Only hidden drafts can have a blank price.</small>';
    echo '<label>Available units<input type="number" name="stock" min="0" max="999999999" value="'.esc($row['stock']??'').'"></label>';
    echo '<small>Leave blank for unlimited availability. Zero means out of stock. Open orders have already reserved their units.</small>';
    echo '<label>Membership length in days<input type="number" name="days" min="0" max="3650" required value="'.($row['days']??0).'"></label>';
    echo '<small>Use 0 for a one-time item. Memberships start on manual completion and expire without renewal.</small>';
    echo box('reviewed','I checked the product, terms, price and audience before publication.',false);
    echo '<button class="primary">Save product</button></form></section><aside class="stack">';
    if (!empty($row['source_id'])) {
        echo '<section class="card pad"><h2>Catalog import</h2>';
        if ($row['source_plan']) echo '<p class="notice">The source suggests a subscription. Set a length or choose a one-time item after checking the original terms.</p>';
        $prices=json_decode($row['source_prices']??'{}',true,8,JSON_THROW_ON_ERROR);
        echo '<p>Source price references</p>';
        foreach ($prices as $code=>$minor) echo '<div class="row stat">'.shopMoney($minor,$code).'</div>';
        if (!$prices) echo '<small>No recognized price was found.</small>';
        echo '<p>Check inventory and restricted audiences before listing.</p></section>';
    }
    echo '<section class="card pad"><h2>Manual fulfillment</h2><p>Describe what the member will receive. A membership records a term only. Staff fulfill any benefits separately.</p><p>Existing orders keep the name, price and duration accepted at checkout.</p></section></aside></div>';
}
// A renewal has its own plan ID. In older catalogs the source category name
// lives only on the ordinary products imported from the same group.
function shopImportedPlanCategories(): array {
    $store=json_decode(setting('invision_store','{}'),true);
    if (!is_array($store)) return [];
    $categories=$groups=[];
    foreach ($store as $link) {
        if (!is_int($link['plan']??null) || $link['plan']<1 || !is_int($link['category']??null)) continue;
        if (is_string($link['category_label']??null)) $categories[$link['plan']]=$link['category_label'];
        else $groups[$link['plan']]=$link['category'];
    }
    if (!$groups) return $categories;
    $names=[];
    foreach (rows("SELECT id,source_id,category FROM shop_products WHERE source_id IS NOT NULL AND category<>''") as $row) {
        $link=$store[$row['source_id']]??null;
        if (($link['product']??null)!==$row['id'] || !is_int($link['category']??null)) continue;
        $names[$link['category']][$row['category']]=true;
    }
    foreach ($groups as $id=>$group) {
        $labels=$names[$group]??[];
        $categories[$id]=count($labels)===1?(string)array_key_first($labels):'';
    }
    return $categories;
}

function shopCatalog(bool $manage): void {
    global $me,$admin,$offset;
    $actions=$manage?'<a class="btn primary" href="?p=commerce-products&amp;edit=new">Add product</a>':'';
    titleBar($manage?cxText('Products'):cxText('Store'),$actions.shopNavigation($manage));
    if (!$manage) {
        if ($admin && !commerceOpen()) echo '<p class="notice">The store is closed. This is an administrator preview.</p>';
        echo '<p>'.shopPaymentNotice().'</p>';
    }
    $q=param('q');
    $category=param('category');
    $filter=param('filter','all');
    $filters=['all'=>'All products','plans'=>'Memberships','single'=>'One-time items'];
    if ($manage) $filters+=['recurring'=>'Recurring plans','hidden'=>'Hidden drafts','imports'=>'Catalog imports','empty'=>'Out of stock'];
    ensure(isset($filters[$filter]),'Unknown catalog filter.',404);
    $scope=$manage?'1':($me?"access IN ('members','public')":"access='public'");
    $planCategories=$manage?shopImportedPlanCategories():[];
    $categories=[];
    foreach (rows("SELECT DISTINCT category FROM shop_products WHERE $scope AND category<>'' ORDER BY category COLLATE NOCASE") as $row)
        $categories[$row['category']]=$row['category'];
    if ($planCategories) {
        foreach ($planCategories as $label) if ($label!=='') $categories[$label]=$label;
        natcasesort($categories);
    }
    $categories=[''=>cxText('All categories')]+$categories;
    $p=$manage?'commerce-products':'shop';
    echo '<form class="tools filters browse-filters" method="get"><input type="hidden" name="p" value="'.$p.'">';
    echo '<label class="grow">'.cxHtml('Search').'<input type="search" name="q" maxlength="250" value="'.esc($q).'"></label>';
    echo '<label>'.cxHtml('Category').'<select name="category">'.options($categories,$category).'</select></label>';
    echo '<label>'.cxHtml('Show').'<select name="filter">'.options(array_map('cxText',$filters),$filter).'</select></label>';
    echo '<button class="primary">'.cxHtml('Filter').'</button><a class="btn soft" href="?p='.$p.'">'.cxHtml('Clear').'</a></form>';
    // Keep public browsing and checkout product-only. Combine the two types
    // before counting and paging so search results share a single stable order.
    $fields='id,name,access,days,category,price,currency,stock';
    $source='shop_products';
    $order='name COLLATE NOCASE,id';
    if ($manage) {
        $source="(SELECT $fields,description,source_id,NULL AS cadence,NULL AS interval_count FROM shop_products
            UNION ALL SELECT id,name,CASE WHEN active=1 THEN 'offered' ELSE 'hidden' END,NULL,'',price,currency,
                NULL,description,NULL,cadence,interval_count FROM billing_plans) AS catalog";
        $fields.=',cadence,interval_count';
        $order.=',cadence';
    }
    $where=" FROM $source WHERE $scope";
    $args=[];
    if ($q!=='') {$where.=' AND (instr(lower(name),lower(?)) OR instr(lower(description),lower(?)))';$args=[$q,$q];}
    if ($category!=='') {$args[]=$category;}
    if ($category!=='' || $filter==='imports') {
        $plans=$planCategories;
        if ($category!=='') $plans=array_filter($plans,static fn($name)=>$name===$category);
        $match=$category!==''?'category=?':'source_id IS NOT NULL';
        if ($filter==='imports' && $category!=='') $match.=' AND source_id IS NOT NULL';
        // Keys are validated positive integer plan IDs, never request text.
        if ($plans) $match.=' OR (cadence IS NOT NULL AND id IN ('.implode(',',array_keys($plans)).'))';
        $where.=' AND ('.$match.')';
    }
    $where.=match($filter) {
        'plans'=>' AND days>0','single'=>' AND days=0','hidden'=>" AND access='hidden'",
        'recurring'=>' AND cadence IS NOT NULL','empty'=>' AND stock=0',default=>''
    };
    $count=value('SELECT count(*)'.$where,$args);
    $pages=pageCount($count);
    pagination($pages,'Top');
    echo '<div class="card list">';
    if (!$count) echo '<p class="empty">'.cxHtml('No matching products.').'</p>';
    foreach (rows("SELECT $fields".$where." ORDER BY $order LIMIT ".PAGE.' OFFSET '.$offset,$args) as $row) {
        if (isset($row['cadence'])) {
            $label=$planCategories[$row['id']]??'';
            $status=$row['access']==='hidden'?'Hidden':'Offered';
            echo '<a class="line row" href="?p=commerce-plans&amp;id='.$row['id'].'"><div class="grow"><b>'.esc($row['name']).'</b>';
            echo ' <span class="badge">'.cxHtml($status).'</span><div class="muted">'.($label!==''?esc($label).' · ':'').cxHtml('Recurring plan').'</div></div>';
            echo '<b>'.billingTerms($row).'</b></a>';
            continue;
        }
        $url='?p='.($manage?'commerce-products':'product').'&amp;id='.$row['id'];
        echo '<a class="line row" href="'.$url.'"><div class="grow"><b>'.esc($row['name']).'</b>';
        if ($manage) echo ' <span class="badge">'.SHOP_ACCESS[$row['access']].'</span>';
        echo '<div class="muted">'.($row['category']!==''?esc($row['category']).' · ':'').shopPlan($row['days']);
        if ($row['stock']===0) echo ' · '.cxHtml('Out of stock');
        echo '</div></div><b>'.($row['price']===null?cxHtml('Unpriced'):shopMoney($row['price'],$row['currency'])).'</b></a>';
    }
    echo '</div>';
    pagination($pages);
}

function shopQuantity(array $row,int $quantity=1): string {
    $max=$row['days']?1:min(99,$row['stock']??99);
    return '<input type="hidden" name="revision" value="'.$row['revision'].'"><label>'.cxHtml('Quantity').'<input type="number" name="quantity" min="1" max="'.$max
        .'" value="'.min($quantity,$max).'" required></label>';
}
function shopProductPage(int $id): void {
    global $me;
    $row=shopProduct($id);
    titleBar($row['name'],shopNavigation());
    echo '<div class="columns"><article class="card pad"><small>'.esc($row['category']).'</small>';
    echo '<div class="body">'.nl2br(esc($row['description'])).'</div></article><aside class="card pad stack">';
    echo '<h2>'.shopMoney($row['price'],$row['currency']).'</h2><b>'.shopPlan($row['days']).'</b>';
    if ($row['days']) echo '<p>'.cxHtml('Starts when staff complete the order. This term expires automatically. There is no automatic renewal.').'</p>';
    if ($row['stock']===0) echo '<p class="notice">'.cxHtml('Out of stock').'</p>';
    elseif (!shopGatewayReady($row)) echo '<p class="muted">'.cxHtml('Online checkout is currently unavailable.').'</p>';
    elseif (!$me) echo '<a class="btn primary" href="?p=login">'.cxHtml('Sign in to order').'</a>';
    elseif (commerceOpen()) {
        if ($row['stock']!==null) echo '<small>'.number_format($row['stock']).' '.cxHtml('available').'</small>';
        if ($row['days'] && (shopActiveTerm($me['id'],$id,time()) || shopPendingTerm($me['id'],$id)))
            echo '<p class="notice">'.cxHtml('This membership is active or awaiting fulfillment.').'</p>';
        else echo form('commerce-add',$id).shopQuantity($row).'<button class="primary">'.cxHtml('Add to cart').'</button></form>';
    }
    echo '<small>'.shopPaymentNotice().'</small></aside></div>';
}

function shopCartPage(int $uid): void {
    titleBar(cxText('Cart'),shopNavigation());
    commerceLocationNotice();
    $rows=shopCartRows($uid);
    if (!$rows) {echo '<p class="empty">'.cxHtml('Your cart is empty.').'</p>';return;}
    $ready=true;
    $currency=null;
    $total=0;
    echo '<div class="stack">';
    foreach ($rows as $row) {
        echo '<section class="card pad stack">';
        if ($row['access']==='hidden' || !commerceOpen()) {
            $ready=false;
            echo '<b>'.cxHtml('Item unavailable').'</b>';
        } else {
            $currency??=$row['currency'];
            echo '<a class="more" href="?p=product&amp;id='.$row['id'].'">'.esc($row['name']).'</a>';
            echo '<div class="row"><span class="grow">'.shopPlan($row['days']).' · '.shopMoney($row['price'],$row['currency']).' × '.$row['quantity'].'</span>';
            echo '<b>'.shopMoney($row['quantity']*$row['price'],$row['currency']).'</b></div>';
            if ($row['revision']!==$row['accepted'] || !shopAvailable($row,$row['quantity']) || $row['currency']!==$currency) {
                echo '<p class="notice">'.cxHtml('Review changed terms, availability and currency. Update this item or remove it before ordering.').'</p>';
                $ready=false;
            }
            if ($row['stock']!==0)
                echo form('commerce-update',$row['id'],'tools').shopQuantity($row,$row['quantity']).'<button class="soft">'.cxHtml('Update item').'</button></form>';
            $total+=$row['quantity']*$row['price'];
        }
        echo actionBtn('commerce-remove',$row['id'],'Remove').'</section>';
    }
    if ($ready) {
        echo '<section class="card pad"><h2>'.(StripeCheckout::mode() && StripeCheckout::tax()?cxHtml('Subtotal'):cxHtml('Total')).' · '.shopMoney($total,$currency).'</h2>';
        echo '<p>'.shopPaymentNotice().'</p>';
        echo form('commerce-checkout').shopRevision($rows).box('manual','I understand this is a manual order request. No payment will be taken here.',false);
        echo '<button class="primary">'.cxHtml('Submit order request').'</button></form></section>';
    }
    echo '</div>';
}

function shopPaymentLabel(array $p,string $state): string {
    $status=match($p['state']) {
        'ready'=>'Awaiting payment','starting'=>'Preparing checkout','open'=>'Awaiting payment confirmation',
        'expired'=>'Checkout expired','paid'=>$p['mode']==='test'?'Simulated payment':'Paid'
    };
    if ($state==='cancelled' && $p['state']!=='paid') $status='Closed without payment';
    return ($p['mode']==='test'?cxHtml('Stripe test'):'Stripe').' · '.cxHtml($status);
}
function shopPaymentPanel(array $order,?array $p,bool $manage): void {
    $id=$order['id'];
    $mode=StripeCheckout::mode();
    $currency=$order['currency'];
    if (!$p) {
        $methods=shopOrderMethods($id);
        $offer=$order['state']==='submitted' && $mode && in_array('Stripe',$methods,true) && commerceOpen() && StripeCheckout::eligible($order);
        echo '<h2>'.($offer && StripeCheckout::tax()?cxHtml('Subtotal'):cxHtml('Total')).' · '.shopMoney($order['total'],$currency).'</h2>';
        if ($offer) {
            echo '<p>'.shopPaymentNotice().'</p>';
            if ($manage) echo form('commerce-order',$id).shopRevision([$order,$mode,StripeCheckout::tax()])
                .'<input type="hidden" name="previous" value="submitted"><input type="hidden" name="state" value="confirmed">'
                .'<input type="hidden" name="stripe" value="'.$mode.'"><button class="primary">Confirm for Stripe '
                .($mode==='test'?'test checkout':'payment').'</button></form>';
        }
        $wallet=PayPalCheckout::mode();
        if ($order['state']==='submitted' && $wallet && in_array('PayPal',$methods,true) && commerceOpen() && PayPalCheckout::eligible($order)) {
            echo '<p>PayPal '.($wallet==='sandbox'?'sandbox · No real payments':'checkout available').'</p>';
            if ($manage) echo form('commerce-order',$id).shopRevision([$order,'paypal',$wallet])
                .'<input type="hidden" name="previous" value="submitted"><input type="hidden" name="state" value="confirmed">'
                .'<input type="hidden" name="paypal" value="'.$wallet.'"><button class="primary">Confirm for PayPal '.$wallet.'</button></form>';
        } elseif (!$offer) echo '<p>'.cxHtml('Staff handle this order manually.').'</p>';
        return;
    }
    echo '<h2>'.shopPaymentLabel($p,$order['state']).'</h2>';
    echo '<div class="row stat"><span>'.cxHtml('Subtotal').'</span><b>'.shopMoney($order['total'],$currency).'</b></div>';
    if ($p['mode']==='test') echo '<p class="notice">'.cxHtml('Test order only. No real payment or fulfillment.').'</p>';
    if ($p['state']==='paid') {
        echo '<div class="row stat"><span>'.($p['tax_enabled']?cxHtml('Sales tax'):cxHtml('Additional tax')).'</span><b>'.shopMoney($p['tax'],$currency).'</b></div>';
        echo '<div class="row stat"><b>'.($p['mode']==='test'?cxHtml('Test total'):cxHtml('Total paid')).'</b><b>'.shopMoney($p['paid_total'],$currency).'</b></div>';
        echo '<small>'.cxHtml('Payment confirmed').' '.ago($p['updated']).'</small>';
        if ($manage) echo '<small>Stripe payment reference '.esc($p['intent']).'. Review refunds and disputes in Stripe before fulfillment.</small>';
        return;
    }
    if ($order['state']!=='confirmed') return;
    if ($p['tax_enabled']) echo '<p>'.cxHtml('Stripe will calculate applicable sales tax from your billing address and show the final total before payment.').'</p>';
    if ($p['state']==='open') echo '<p>'.cxHtml('Return here after checkout and refresh to see payment confirmation. Leaving checkout keeps the order open.').'</p>';
    if ($manage) return;
    if (!commerceOpen() || $mode!==$p['mode'] || StripeCheckout::tax()!==$p['tax_enabled']) {
        echo '<p>'.cxHtml('Checkout is paused. Please contact staff.').'</p>';
    } elseif ($link=StripeCheckout::link($p)) {
        echo '<a class="btn primary" rel="noreferrer" href="'.esc($link).'">'.cxHtml($p['mode']==='test'?'Continue to Stripe test checkout':'Continue to Stripe').'</a>';
    } elseif (in_array($p['state'],['starting','open'],true) && $p['expires']<=time() &&
        ($p['state']==='open' || $p['expires']+300>=time())) {
        echo '<p>'.cxHtml('Waiting for the checkout status. Contact staff if the order does not update.').'</p>';
    } else {
        echo form('commerce-pay',$id).shopRevision([$order,$p])
            .'<button class="primary">'.cxHtml($p['mode']==='test'?'Prepare Stripe test checkout':'Prepare Stripe checkout').'</button></form>';
    }
}

function shopPayPalPanel(array $order,array $p,bool $manage): void {
    $id=$order['id'];
    echo '<h2>PayPal · '.esc($p['state']).'</h2><b>'.shopMoney($p['amount'],$p['currency']).'</b>';
    if ($p['mode']==='sandbox') echo '<p class="notice">Sandbox order. No real payment or fulfillment.</p>';
    if ($manage && $p['intent']) echo '<small>Capture reference '.esc($p['intent']).'</small>';
    if ($p['state']==='review') echo '<p class="notice">Staff review required. Do not retry payment.</p>';
    if ($manage || $order['state']!=='confirmed' || $p['mode']!==PayPalCheckout::mode()) return;
    if (in_array($p['state'],['open','capturing','pending'],true)) {
        echo '<p>After approving at PayPal, confirm here to finish the payment. A return from PayPal alone does not complete the order.</p>';
        echo form('commerce-capture',$id).shopRevision([$order,$p]).'<button class="primary">'
            .($p['state']==='pending'?'Check payment status':($p['state']==='open'?'Confirm PayPal payment of ':'Retry or verify PayPal payment of ').shopMoney($p['amount'],$p['currency'])).'</button></form>';
    }
    if (commerceOpen() && !StripeCheckout::tax() && in_array($p['state'],['ready','starting','open','expired'],true)) {
        echo form('commerce-paypal',$id).shopRevision([$order,$p]).'<button class="soft">Open PayPal '.esc($p['mode']).' checkout</button></form>';
    }
}

function shopOrdersPage(int $uid,bool $manage,int $id): void {
    global $offset;
    $route=$manage?'commerce-orders':'orders';
    if ($id) {
        $order=shopOrder($id,$uid,$manage);
        titleBar(cxText('Order').' #'.$id,shopNavigation($manage));
        echo '<section class="card pad stack"><div class="row"><b>'.cxHtml(SHOP_STATES[$order['state']]).'</b>'.ago($order['created']).'</div>';
        if ($manage) echo '<p>Requested by '.profileName((int)$order['member'],$order['username']).'</p>';
        $gift=one('SELECT title FROM donation_gifts WHERE order_id=?',[$id]);
        if ($gift) echo '<div class="row stat"><div class="grow"><b>'.esc($gift['title']).'</b><br><small>One-time donation</small></div><b>'.
            shopMoney($order['total'],$order['currency']).'</b></div>';
        foreach (rows('SELECT * FROM shop_items WHERE order_id=? ORDER BY id',[$id]) as $item) {
            echo '<div class="row stat"><div class="grow"><b>'.esc($item['name']).'</b><br><small>'.shopPlan($item['days'])
                .' · '.$item['quantity'].' × '.shopMoney($item['price'],$order['currency']).'</small></div>';
            echo '<b>'.shopMoney($item['quantity']*$item['price'],$order['currency']).'</b></div>';
        }
        $payment=StripeCheckout::payment($id);
        $paypal=PayPalCheckout::payment($id);
        ensure(!$payment || !$paypal,'Payment history needs review.',409);
        if ($paypal) shopPayPalPanel($order,$paypal,$manage);
        else shopPaymentPanel($order,$payment,$manage);
        $choices=StripeCheckout::transitions($payment,shopTransitions($order['state'],$manage));
        foreach (PayPalCheckout::transitions($paypal,$choices) as $state=>$label) {
            echo form($manage?'commerce-order':'commerce-cancel',$id);
            if ($payment || $paypal) echo shopRevision([$order,$payment??$paypal]);
            if ($state==='confirmed') $label='Confirm manual order';
            echo '<input type="hidden" name="previous" value="'.$order['state'].'"><input type="hidden" name="state" value="'.$state.'">';
            if ($state==='completed') echo box('fulfilled','I verified manual fulfillment and approve starting the membership terms.',false);
            echo '<button class="'.(in_array($state,['declined','cancelled'],true)?'soft':'primary').'">'.cxHtml($label).'</button></form>';
        }
        echo '</section>';
        return;
    }
    titleBar($manage?cxText('Orders'):cxText('My orders'),shopNavigation($manage));
    $filter=param('filter','all');
    $filters=['all'=>'All orders']+SHOP_STATES;
    ensure(isset($filters[$filter]),'Unknown order status.',404);
    echo '<form method="get" class="tools filters"><input type="hidden" name="p" value="'.$route.'">';
    echo '<label>'.cxHtml('Status').'<select name="filter">'.options(array_map('cxText',$filters),$filter).'</select></label><button class="primary">'.cxHtml('Filter').'</button></form>';
    $where=' FROM shop_orders o JOIN users u ON u.id=o.member WHERE '.($manage?'1':'o.member=?');
    $args=$manage?[]:[$uid];
    if ($filter!=='all') {$where.=' AND o.state=?';$args[]=$filter;}
    $count=value('SELECT count(*)'.$where,$args);
    $pages=pageCount($count);
    pagination($pages,'Top');
    echo '<div class="card list">';
    if (!$count) echo '<p class="empty">'.cxHtml('No matching orders.').'</p>';
    foreach (rows('SELECT o.*,u.name username'.$where.' ORDER BY o.id DESC LIMIT '.PAGE.' OFFSET '.$offset,$args) as $row) {
        $payment=StripeCheckout::payment($row['id']);
        $paypal=PayPalCheckout::payment($row['id']);
        echo '<div class="line row"><div class="grow"><b><a href="?p='.$route.'&amp;id='.$row['id'].'">'.cxHtml('Order').' #'.$row['id'].'</a></b>';
        echo ' <span class="badge">'.cxHtml(SHOP_STATES[$row['state']]).'</span><div class="muted">'.($manage?profileName((int)$row['member'],$row['username']).' · ':'').ago($row['created']).'</div>';
        if ($paypal) echo '<small>PayPal · '.esc($paypal['state']).'</small>';
        if ($payment) {
            echo '<small>'.shopPaymentLabel($payment,$row['state']);
            if ($payment['state']==='paid' && $payment['tax_enabled']) echo ' · '.cxHtml('Tax').' '.shopMoney($payment['tax'],$row['currency']);
            echo '</small>';
        }
        echo '</div><b>'.shopMoney($payment['paid_total']??$row['total'],$row['currency']).'</b></div>';
    }
    echo '</div>';
    pagination($pages);
}
function shopMembershipsPage(int $uid,bool $manage): void {
    global $offset;
    titleBar($manage?cxText('Memberships'):cxText('My memberships'),shopNavigation($manage));
    $where=' FROM shop_memberships m JOIN shop_items i ON i.id=m.item JOIN users u ON u.id=m.member'.($manage?'':' WHERE m.member=?');
    $args=$manage?[]:[$uid];
    $count=value('SELECT count(*)'.$where,$args);
    $pages=pageCount($count);
    $now=time();
    pagination($pages,'Top');
    echo '<div class="stack">';
    if (!$count) echo '<p class="empty">'.cxHtml('No membership terms yet.').'</p>';
    foreach (rows('SELECT m.*,i.order_id,i.name,u.name username'.$where.' ORDER BY m.expires DESC,m.item DESC LIMIT '.PAGE.' OFFSET '.$offset,$args) as $row) {
        $state=$row['ended']?'Ended':($row['expires']<=$now?'Expired':'Active');
        echo '<section class="card pad stack"><div class="row"><b>'.esc($row['name']).'</b><span class="badge">'.cxHtml($state).'</span></div>';
        if ($manage) echo '<p>'.profileName((int)$row['member'],$row['username']).'</p>';
        echo '<small>'.esc(siteDate('M j, Y H:i',$row['starts'])).' – '.esc(siteDate('M j, Y H:i e',$row['ended']??$row['expires'])).'</small>';
        echo '<a class="more" href="?p='.($manage?'commerce-orders':'orders').'&amp;id='.$row['order_id'].'">'.cxHtml('Order').' #'.$row['order_id'].'</a>';
        if ($manage && $state==='Active') echo form('commerce-end',$row['item']).box('confirmed','Confirm early expiry',false).'<button class="soft">End membership</button></form>';
        echo '</section>';
    }
    echo '</div>';
    pagination($pages);
}
function commercePage(string $route,int $id): void {
    global $admin;
    if (str_starts_with($route,'commerce-')) ensure($admin,'Administrator access required.',403);
    if (in_array($route,['shop','product'],true)) ensure(commerceDirectoryVisible(),'The store is closed.',404);
    match($route) {
        'shop'=>shopCatalog(false),'product'=>shopProductPage($id),'cart'=>shopCartPage(member()),
        'orders'=>shopOrdersPage(member(),false,$id),'memberships'=>shopMembershipsPage(member(),false),
        'commerce-admin'=>shopAdmin(),
        'commerce-plans'=>billingPlansPage($id),
        'donate'=>donatePage($id),'commerce-donations'=>donationAdminPage(),
        'commerce-subscriptions'=>billingPage(member(),true,$id),
        'subscriptions'=>billingPage(member(),false,$id),
        'commerce-history'=>shopHistoryPage($id),
        'commerce-products'=>$id || param('edit')==='new'?shopProductForm($id):shopCatalog(true),
        'commerce-orders'=>param('filter')==='memberships'?shopMembershipsPage(member(),true):shopOrdersPage(member(),true,$id),
        default=>throw new Problem('Store page not found.',404)
    };
}
