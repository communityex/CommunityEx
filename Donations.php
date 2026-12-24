<?php
declare(strict_types=1);

// Store contributions and standalone goals share the Donate page and checkout.
function donationSettings(): array {
    return one('SELECT * FROM donation_settings WHERE id=1');
}
function donationProducts(bool $exists=false): array {
    global $me;
    $scope=$me?"p.access IN ('members','public')":"p.access='public'";
    return rows('SELECT '.($exists?'1':'p.*').' FROM donation_products d
        JOIN shop_products p ON p.id=d.product AND p.revision=d.revision
        JOIN donation_settings s ON s.enabled=1 AND s.currency=p.currency
        WHERE p.days=0 AND p.price>0 AND '.$scope.($exists?' LIMIT 1':' ORDER BY p.price,p.name COLLATE NOCASE,p.id'));
}
function donationPlans(): array {
    if (billingMode()==='' || setting('billing_enabled','0')!=='1') return [];
    return rows('SELECT p.* FROM donation_plans d
        JOIN billing_plans p ON p.id=d.plan AND p.revision=d.revision
        JOIN donation_settings s ON s.enabled=1 AND s.currency=p.currency
        WHERE p.active=1 ORDER BY p.price,p.id');
}
function donationVisible(): bool {
    return donationCatalogVisible() || (donationAccess() && value('SELECT 1 FROM donation_goals WHERE enabled=1 LIMIT 1'));
}
function donationCatalogVisible(): bool {
    global $me;
    $access=setting('commerce_access','hidden');
    return ($access==='public' || ($me && $access==='members')) && (donationProducts(true) || donationPlans());
}

// Only submitted contribution lines count. A mixed order's remaining products
// and any tax charged by Stripe are excluded. Manual fulfillment is the staff
// confirmation of settlement. A PayPal reversal also removes prior progress.
function donationTotal(array $settings): int {
    $amount=value("SELECT COALESCE(sum(i.price*i.quantity),0)
        FROM donation_items d JOIN shop_items i ON i.id=d.item JOIN shop_orders o ON o.id=i.order_id
        LEFT JOIN shop_payments s ON s.order_id=o.id AND s.state<>'expired'
        LEFT JOIN shop_paypal p ON p.order_id=o.id AND p.state<>'expired'
        WHERE d.campaign=? AND o.currency=? AND o.state='completed' AND (
            (NOT EXISTS (SELECT 1 FROM shop_payments WHERE order_id=o.id)
                AND NOT EXISTS (SELECT 1 FROM shop_paypal WHERE order_id=o.id))
            OR (s.mode='live' AND s.state='paid' AND s.member=o.member AND s.amount=o.total AND s.currency=o.currency
                AND NOT EXISTS (SELECT 1 FROM shop_paypal WHERE order_id=o.id))
            OR (p.mode='live' AND p.state='paid' AND p.member=o.member AND p.paid_total=o.total AND p.currency=o.currency
                AND NOT EXISTS (SELECT 1 FROM shop_payments WHERE order_id=o.id)))",
        [$settings['campaign'],$settings['currency']]);
    return (int)$amount;
}

function donationSave(int $uid): string {
    global $admin,$me,$db;
    ensure($db->inTransaction() && $admin && $uid===($me['id']??null),'Administrator access required.',403);
    $s=donationSettings();
    shopVerify(['donate',$s]);
    $title=field('title',100);
    $message=field('message',4000,false);
    $currency=shopChoice('currency',SHOP_CURRENCIES);
    $goal=shopPrice(field('goal',11,false)?:'0');
    $enabled=(int)(field('enabled',4,false)==='on');
    $new=field('new_campaign',4,false)==='on';
    ensure($currency===$s['currency'] || $new ||
        !value('SELECT 1 FROM donation_items WHERE campaign=? LIMIT 1',[$s['campaign']]),
        'Start a new campaign before changing the currency for existing contributions.');
    $selected=$_POST['products']??[];
    $recurring=$_POST['plans']??[];
    ensure(is_array($selected) && array_is_list($selected) && is_array($recurring) && array_is_list($recurring) &&
        count($selected)+count($recurring)<=24,'Choose up to 24 products and plans in total.');
    ensure(!$enabled || $selected || $recurring,'Choose a product or plan before opening this page.');
    ensure(!$enabled || $selected || !$goal,'Select a one-time product or clear the goal.');
    $products=[];
    foreach ($selected as $choice) {
        ensure(is_string($choice) && preg_match('/^([1-9][0-9]{0,15}):([1-9][0-9]{0,15})$/D',$choice,$m) &&
            !isset($products[$m[1]]),'Choose each contribution product once.');
        $p=one("SELECT revision FROM shop_products WHERE id=? AND revision=? AND price>0 AND days=0
            AND currency=? AND access IN ('public','members')",[$m[1],$m[2],$currency]);
        ensure($p,'Choose listed one-time products in the selected currency. Reload if the catalog changed.',409);
        $products[$m[1]]=$p['revision'];
    }
    $plans=[];
    foreach ($recurring as $choice) {
        ensure(is_string($choice) && preg_match('/^([1-9][0-9]{0,15}):([1-9][0-9]{0,15})$/D',$choice,$m) &&
            !isset($plans[$m[1]]),'Choose each recurring plan once.');
        $plan=one('SELECT price,currency,revision FROM billing_plans WHERE id=? AND revision=? AND active=1 AND currency=?',
            [$m[1],$m[2],$currency]);
        ensure($plan && StripeCheckout::eligible(['currency'=>$currency,'total'=>$plan['price']]),
            'Choose active plans in the selected currency. Reload if a plan changed.',409);
        $plans[$m[1]]=$plan['revision'];
    }
    query('UPDATE donation_settings SET title=?,message=?,enabled=?,currency=?,goal=?,campaign=?,revision=revision+1
        WHERE id=1',[$title,$message,$enabled,$currency,$goal,$s['campaign']+(int)$new]);
    query('DELETE FROM donation_products');
    foreach ($products as $id=>$revision)
        query('INSERT INTO donation_products(product,revision) VALUES(?,?)',[$id,$revision]);
    query('DELETE FROM donation_plans');
    foreach ($plans as $id=>$revision)
        query('INSERT INTO donation_plans(plan,revision) VALUES(?,?)',[$id,$revision]);
    audit($uid,($new?'Started a new donation campaign':'Saved donation settings').
        ' ('.count($products).' products, '.count($plans).' plans, '.($enabled?'enabled':'disabled').')');
    $_SESSION['notice']='Donation settings saved.';
    return '?p=commerce-donations';
}

function donationAdminPage(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $s=donationSettings();
    titleBar('Donations',shopNavigation(true));
    donationGoalAdmin();
    $chosen=array_column(rows('SELECT product,revision FROM donation_products'),'revision','product');
    $products=rows("SELECT id,revision,name,access,price,currency,stock FROM shop_products
        WHERE price>0 AND days=0 AND access IN ('public','members') ORDER BY currency,price,name COLLATE NOCASE,id");
    echo '<div class="columns"><section class="card pad stack"><h2>Donate page</h2>';
    echo form('commerce-donations-save').shopRevision(['donate',$s]).input('title','Page title',$s['title'],'text',100);
    echo '<label>Introduction<textarea name="message" rows="5" maxlength="4000">'.esc($s['message']).'</textarea></label>';
    echo '<label>Currency<select name="currency">'.options(SHOP_CURRENCIES,$s['currency']).'</select></label>';
    echo input('goal','Goal (optional)',$s['goal']?shopDecimal($s['goal']):'','text',11,false);
    echo '<small>Leave blank or set zero to hide the total. A positive goal publishes aggregate completed one-time contributions, including member purchases. Names remain private.</small>';
    echo '<fieldset class="stack"><legend>Suggested products</legend>';
    echo '<p>Choose up to 24 products and plans in the same currency. Purchases of designated products from the regular store count too.</p>';
    foreach ($products as $p) {
        $selected=($chosen[$p['id']]??null)===$p['revision'];
        if ($selected) unset($chosen[$p['id']]);
        echo '<label class="check"><input type="checkbox" name="products[]" value="'.$p['id'].':'.$p['revision'].'"'.
            ($selected?' checked':'').'><span>'.esc($p['name']).' · '.shopMoney($p['price'],$p['currency']).
            ' · '.esc(SHOP_ACCESS[$p['access']]).($p['stock']===0?' · Out of stock':'').'</span></label>';
    }
    if (!$products) echo '<p>No priced one-time products are listed yet.</p>';
    if ($chosen) echo '<p class="notice">Some selections changed or became unavailable. Review and reselect eligible products before saving.</p>';
    echo '<a href="?p=commerce-products&amp;edit=new">Add a product</a></fieldset>';
    $plans=array_column(rows('SELECT plan,revision FROM donation_plans'),'revision','plan');
    echo '<fieldset class="stack"><legend>Optional recurring support</legend>';
    echo '<p>Members review renewal terms and opt in separately on the Subscriptions page. These payments are excluded from the one-time goal.</p>';
    foreach (rows('SELECT * FROM billing_plans WHERE active=1 ORDER BY currency,price,id') as $p) {
        $selected=($plans[$p['id']]??null)===$p['revision'];
        if ($selected) unset($plans[$p['id']]);
        echo '<label class="check"><input type="checkbox" name="plans[]" value="'.$p['id'].':'.$p['revision'].'"'.
            ($selected?' checked':'').'><span>'.esc($p['name']).' · '.billingTerms($p).'</span></label>';
    }
    if ($plans) echo '<p class="notice">Review changed or unavailable plans and select their current terms if appropriate.</p>';
    if (billingMode()==='' || setting('billing_enabled','0')!=='1')
        echo '<small>Plans stay hidden until Stripe Billing and new enrollment are enabled.</small>';
    echo '<a href="?p=commerce-plans">Manage plans</a></fieldset>';
    echo box('enabled','Show the Donate page when the store is open',$s['enabled']===1);
    echo box('new_campaign','Start a new campaign with zero progress. Keep previous orders in history.',false);
    echo '<button class="primary">Save donation settings</button></form></section>';
    echo '<aside class="card pad stack"><h2>Campaign progress</h2><b>'.shopMoney(donationTotal($s),$s['currency']).'</b>';
    echo '<p>Staff must verify settlement before completing each order. Only designated items on completed orders count toward the goal.</p>';
    echo '<p>Use dedicated products with no membership term. Editing a product pauses its listing here until you select it again. Disabling the page leaves the products in the store.</p>';
    if (donationVisible()) echo '<a class="btn soft" href="?p=donate">View Donate page</a>';
    else echo '<p class="muted">The page needs an open store, an enabled campaign and a visible product or plan.</p>';
    echo '</aside></div>';
}

// Imported donation links may be public before checkout is configured. A
// disabled link, a private menu or an edited campaign must never reopen it.
function importedDonationInfo(): ?array {
    if (setting('imported_navigation')!=='1' || setting('navigation','append')==='standard') return null;
    $settings=donationSettings();
    if ((int)$settings['revision']!==1 || $settings['enabled']) return null;
    foreach (query("SELECT l.original FROM menu_items m JOIN legacy l ON l.local_id=m.id AND l.kind='menuItems'
        WHERE m.kind='donate' AND m.enabled=1 AND m.access='public' AND m.parent IS NULL AND m.revision=2
        ORDER BY m.position,m.id") as $row) {
        $o=json_decode($row['original'],true,16);
        if (($o['kind']??'')!=='donate' || ($o['audience']??null)!=='*' || !empty($o['parent'])) continue;
        $info=['options'=>is_array($o['contributions']??null)?array_slice($o['contributions'],0,24):[]];
        if (ctype_digit((string)($o['target']??''))) $info['category']=(int)$o['target'];
        return $info;
    }
    return null;
}

function importedStoreListings(int $category): array {
    return importedStoreItems($category,null);
}

// Header buttons need only the IDs of their two mapped offers. Apply the
// same eligibility checks as the store, without fetching other product rows.
function importedStoreItems(int $category,?array $buttons): array {
    if ($category<1 || setting('commerce_access')!=='public') return [];
    $items=[];
    $fields=$buttons===null?'*':'id';
    foreach ($buttons??json_decode(setting('invision_store','{}'),true)??[] as $source=>$link) {
        if ($link['category']!==$category) continue;
        if (isset($link['plan'])) {
            if (!($billing??=setting('billing_enabled')==='1')) continue;
            $item=one("SELECT $fields FROM billing_plans WHERE id=? AND active=1",[$link['plan']]);
        } else {
            $item=one("SELECT $fields FROM shop_products WHERE id=? AND source_id=? AND access='public' AND price IS NOT NULL",
                [$link['product'],$source]);
        }
        if (!$item) continue;
        if ($buttons!==null) {$items[$source]=$item;continue;}
        // After an administrator edits the offer, use only the new local terms.
        if ($item['revision']>1) $link['prices']=[];
        $items[$source]=$item+$link;
    }
    if ($buttons===null) uasort($items,static fn($a,$b)=>$a['position']<=>$b['position']);
    return $items;
}

function importedStorePage(array $items,int $selected): void {
    global $me;
    ensure(!$selected || isset($items[$selected]),'Product unavailable.',404);
    $heading='';
    foreach ($items as $item) {
        if (!empty($item['category']) && is_string($item['category'])) {$heading=$item['category'];break;}
    }
    if (!$heading) $heading=cxText('Donate');
    titleBar($selected?$items[$selected]['name']:$heading,$selected?'<a class="btn soft" href="?p=donate">'.esc($heading).'</a>':'');
    if (!$selected) donationGoalList();
    echo '<div class="stack">';
    foreach ($items as $source=>$item) {
        if ($selected && $selected!==$source) continue;
        $url='?p=donate&amp;id='.(int)$source;
        $recurring=isset($item['plan']);
        echo '<div class="columns"><article class="card pad stack">';
        if (!$selected) echo '<h2><a href="'.$url.'">'.esc($item['name']).'</a></h2>';
        echo '<span class="badge">'.($recurring?cxHtml('Recurring support'):cxHtml('One-time contribution')).'</span>';
        $lines=preg_split('/\R+/u',$item['description'],-1,PREG_SPLIT_NO_EMPTY);
        if ($lines) echo '<p>'.esc(array_shift($lines)).'</p>';
        if ($lines) {
            echo '<ul>';
            foreach ($lines as $line) if (trim($line)!=='') echo '<li>'.esc(trim($line)).'</li>';
            echo '</ul>';
        }
        echo '</article><aside class="card pad stack"><h2>'.($recurring?billingTerms($item):shopMoney($item['price'],$item['currency'])).'</h2>';
        $other=[];
        foreach ($item['prices'] as $code=>$minor) if ($code!==$item['currency']) $other[]=shopMoney($minor,$code);
        if ($other) echo '<small>'.implode(' · ',$other).'</small>';
        if (!$selected) echo '<a class="btn primary" href="'.$url.'">'.cxHtml('View product').'</a>';
        elseif (($item['stock']??null)===0) echo '<p>'.cxHtml('Out of stock').'</p>';
        elseif ($recurring?billingMode()==='':!shopGatewayReady($item)) echo '<p class="muted">'.cxHtml('Online checkout is currently unavailable.').'</p>';
        elseif (!$me) echo '<a class="btn primary" href="?p=login">'.cxHtml('Sign in to order').'</a>';
        elseif ($recurring) echo '<a class="btn primary" href="?p=subscriptions&amp;plan='.$item['id'].'">'.cxHtml('Review subscription').'</a>';
        else echo form('commerce-add',$item['id']).shopQuantity($item).'<button class="primary">'.cxHtml('Add to cart').'</button></form>';
        echo '</aside></div>';
    }
    echo '</div>';
}

function importedSupportLink(string $key,string $href,?array $info): ?string {
    return importedSupportLinks([$key=>$href],$info)[$key]??null;
}

function importedSupportLinks(array $urls,?array $info): array {
    if (!isset($info['category'])) return [];
    $sources=$buttons=$offers=[];
    foreach ($urls as $key=>$href) {
        if (!in_array($key,['support_url','annual_url'],true)
            || !preg_match('~^https://[^/?#@]+/(?:[^?#]+/)?store/product/([1-9][0-9]{0,17})(?:-[^/?#]*)?/?$~iD',$href,$m)) continue;
        $map??=json_decode(setting('invision_store','{}'),true)??[];
        $item=$map[$m[1]]??null;
        if (!$item || $item['category']!==$info['category'] || isset($item['plan'])!==($key==='annual_url')) continue;
        $sources[$key]=$m[1];
        $buttons[$m[1]]=$item;
    }
    if (!$buttons) return [];
    $visible=importedStoreItems($info['category'],$buttons);
    // Suppress a mapped but unavailable offer. Only unmapped URLs may fall
    // back to an external link in the theme.
    foreach ($sources as $key=>$source) $offers[$key]=isset($visible[$source])?'?p=donate&id='.$source:'';
    return $offers;
}

function donatePage(int $selected=0): void {
    global $me;
    $requested=param('goal');
    if ($requested!=='') {
        ensure(!$selected && preg_match('/^[1-9][0-9]{0,15}$/D',$requested),'Invalid goal.',400);
        donationGoalPage((int)$requested);
        return;
    }
    if (!donationCatalogVisible()) {
        $info=importedDonationInfo();
        if (!$selected && donationVisible() && (!$info || !importedStoreListings($info['category']??0))) {
            titleBar(cxText('Donate'),shopNavigation());
            donationGoalList();
            return;
        }
        ensure($info!==null,'Page unavailable.',404);
        $items=importedStoreListings($info['category']??0);
        if ($items) {importedStorePage($items,$selected);return;}
        ensure(!$selected,'Product unavailable.',404);
        titleBar(cxText('Donate'));
        echo '<section class="card pad stack"><h2>Support '.esc(setting('title','CommunityEx')).'</h2>';
        if ($info['options'] && setting('invision_store')==='') {
            echo '<ul>';
            foreach ($info['options'] as $name) if (is_string($name)) echo '<li>'.esc($name).'</li>';
            echo '</ul>';
        }
        echo '<p>Online donations are currently closed.</p>';
        if (!empty($GLOBALS['admin'])) echo '<a class="btn soft" href="?p=commerce-donations">Donation settings</a>';
        echo '</section>';
        return;
    }
    $s=donationSettings();
    $products=donationProducts();
    $plans=donationPlans();
    ensure($s['enabled'] && ($products || $plans),'Page unavailable.',404);
    titleBar($s['title'],shopNavigation());
    donationGoalList();
    echo '<section class="card pad stack">';
    if ($s['message']!=='') echo '<p>'.nl2br(esc($s['message'])).'</p>';
    if ($s['goal']>0 && $products) {
        $amount=donationTotal($s);
        echo '<label>One-time contributions · '.shopMoney($amount,$s['currency']).' raised toward '.shopMoney($s['goal'],$s['currency']).
            ' <progress max="'.$s['goal'].'" value="'.min($amount,$s['goal']).'"></progress></label>';
    }
    if ($products) echo '<p>Choose a one-time contribution. You can review the cart before submitting your request. Adding an item never takes a payment.</p>';
    if (!$me) echo '<a class="btn primary" href="?p=login">'.cxHtml('Sign in to order').'</a>';
    echo '</section>';
    if ($products) echo '<section class="card pad stack"><h2>One-time contributions</h2>';
    foreach ($products as $p) {
        echo '<article class="row stat"><div class="grow"><h3><a href="?p=product&amp;id='.$p['id'].'">'.
            esc($p['name']).'</a></h3><b>'.shopMoney($p['price'],$p['currency']).'</b>';
        if ($p['description']!=='') echo '<p>'.nl2br(esc(mb_strimwidth($p['description'],0,360,'…','UTF-8'))).'</p>';
        echo '</div>';
        if ($p['stock']===0) echo '<span class="badge">'.cxHtml('Out of stock').'</span>';
        elseif (commerceOpen()) echo form('commerce-add',$p['id'],'inline').
            '<input type="hidden" name="revision" value="'.$p['revision'].'"><input type="hidden" name="quantity" value="1">'.
            '<button class="primary">'.cxHtml('Add to cart').'</button></form>';
        echo '</article>';
    }
    if ($products) echo '</section>';
    if (!$plans) return;
    echo '<section class="card pad stack"><h2>Recurring support</h2>';
    echo '<p>These subscriptions renew automatically until cancelled through Stripe. Review the terms and confirm separately before subscribing.</p>';
    if (billingMode()==='test') echo '<b class="notice">Test mode · No real payments or membership benefits.</b>';
    foreach ($plans as $p) {
        echo '<article class="row stat"><div class="grow"><h3>'.esc($p['name']).'</h3><b>'.
            billingTerms($p).(StripeCheckout::tax()?' plus applicable tax':'').'</b></div>';
        if ($me) echo '<a class="btn soft" href="?p=subscriptions&amp;plan='.$p['id'].'">Review subscription</a>';
        echo '</article>';
    }
    echo '</section>';
}

// A gift is a one-time order with an immutable goal attribution. It never
// touches the cart, stock, membership terms or recurring payment instructions.
function donationAccess(): bool {
    return commerceOpen() || setting('commerce_access','hidden')==='public';
}
function donationGoal(int $id,bool $all=false): array {
    if (!$id || (!$all && !donationAccess())) return [];
    return one('SELECT * FROM donation_goals WHERE id=?'.($all?'':' AND enabled=1'),[$id])?:[];
}
function donationGoalTotal(array $goal): int {
    return (int)$goal['opening']+(int)value("SELECT COALESCE(SUM(o.total),0)
        FROM donation_gifts d JOIN shop_orders o ON o.id=d.order_id
        WHERE d.goal=? AND o.currency=? AND o.state='completed' AND (
            (NOT EXISTS (SELECT 1 FROM shop_payments WHERE order_id=o.id)
                AND NOT EXISTS (SELECT 1 FROM shop_paypal WHERE order_id=o.id))
            OR (EXISTS (SELECT 1 FROM shop_payments s WHERE s.order_id=o.id AND s.mode='live' AND s.state='paid'
                    AND s.member=o.member AND s.amount=o.total AND s.currency=o.currency)
                AND NOT EXISTS (SELECT 1 FROM shop_paypal WHERE order_id=o.id))
            OR (EXISTS (SELECT 1 FROM shop_paypal p WHERE p.order_id=o.id AND p.mode='live' AND p.state='paid'
                    AND p.member=o.member AND p.paid_total=o.total AND p.currency=o.currency)
                AND NOT EXISTS (SELECT 1 FROM shop_payments WHERE order_id=o.id)))",
        [$goal['id'],$goal['currency']]);
}
function donationGoalSave(int $id,int $uid): string {
    $old=$id?donationGoal($id,true):[];
    ensure(!$id || $old,'Goal unavailable.',404);
    shopVerify(['goal',$old]);
    $currency=shopChoice('currency',SHOP_CURRENCIES);
    $target=shopPrice(field('target',11,false)?:'0');
    $title=field('title',100);
    $message=field('message',4000,false);
    $enabled=(int)(field('enabled',4,false)==='on');
    if ($id) {
        ensure($old['currency']===$currency || (!$old['source_id'] &&
            !value('SELECT 1 FROM donation_gifts WHERE goal=? LIMIT 1',[$id])),
            'An imported goal or a goal with orders must keep its currency.');
        ensure(query('UPDATE donation_goals SET title=?,message=?,currency=?,target=?,enabled=?,revision=revision+1
            WHERE id=? AND revision=?',[$title,$message,$currency,$target,$enabled,$id,$old['revision']])->rowCount()===1,
            'The goal has changed. Please reload.',409);
    } else {
        $id=add('donation_goals',compact('title','message','currency','target','enabled'));
    }
    audit($uid,'Saved donation goal #'.$id.($enabled?' (published)':' (closed)'));
    $_SESSION['notice']='Donation goal saved.';
    return '?p=commerce-donations&goal='.$id;
}
function donationGive(int $id,int $uid): string {
    ensure(commerceOpen(),'The store is closed.',403);
    $goal=donationGoal($id);
    ensure($goal,'Goal unavailable.',404);
    $nonce=field('request_key',64);
    ensure(preg_match('/^[a-f0-9]{64}$/D',$nonce),'Invalid donation request.');
    shopVerify(['give',$uid,$goal,$nonce]);
    ensure(field('confirm',4,false)==='on','Confirm your one-time donation request.');
    $total=shopPrice(field('amount',11));
    ensure($total>0 && $total<=99999999,'Choose an amount from 0.01 to 999999.99.');
    $prior=one('SELECT o.id,o.total FROM donation_gifts d JOIN shop_orders o ON o.id=d.order_id
        WHERE d.request_key=? AND d.goal=? AND o.member=?',[$nonce,$id,$uid]);
    if ($prior) {
        ensure((int)$prior['total']===$total,'This form has already been used. Refresh to make another donation.',409);
        return '?p=orders&id='.$prior['id'];
    }
    throttle('shop:'.$uid,5,600);
    $now=time();
    $order=add('shop_orders',['member'=>$uid,'state'=>'submitted','currency'=>$goal['currency'],
        'total'=>$total,'created'=>$now,'updated'=>$now]);
    query('INSERT INTO donation_gifts(order_id,goal,title,request_key) VALUES(?,?,?,?)',
        [$order,$id,$goal['title'],$nonce]);
    audit($uid,'Submitted donation order #'.$order.' for goal #'.$id);
    $_SESSION['notice']='Donation requested. No payment has been taken. Check this order for payment options after confirmation.';
    return '?p=orders&id='.$order;
}
function donationGoalAdmin(): void {
    $requested=param('goal');
    ensure($requested==='' || preg_match('/^[1-9][0-9]{0,15}$/D',$requested),'Invalid goal.',400);
    $id=(int)$requested;
    $old=donationGoal($id,true);
    ensure(!$id || $old,'Goal unavailable.',404);
    echo '<section class="card pad stack"><div class="row"><h2 class="grow">Donation goals</h2>';
    if ($id) echo '<a class="btn soft" href="?p=commerce-donations">New goal</a>';
    echo '</div><p>Members choose their own one-time amounts. Each goal can appear on the Donate page and in a Donations block.</p>';
    if (!donationAccess()) echo '<p class="notice">The store is closed. Use <a href="?p=commerce-admin">store settings</a> to make published goals available.</p>';
    foreach (query('SELECT * FROM donation_goals ORDER BY id DESC') as $g) {
        echo '<div class="row stat"><div class="grow"><b>'.esc($g['title']).'</b> <small>'.
            ($g['source_id']?'Imported #'.(int)$g['source_id'].' &middot; ':'').($g['enabled']?'Published':'Closed').
            ' &middot; '.shopMoney(donationGoalTotal($g),$g['currency']).' raised</small></div>'.
            '<a class="btn soft" href="?p=commerce-donations&amp;goal='.$g['id'].'">Edit</a></div>';
    }
    echo '<h3>'.($id?'Edit goal':'New goal').'</h3>'.form('commerce-goal-save',$id).shopRevision(['goal',$old]).
        input('title','Goal title',$old['title']??'','text',100).
        '<label>Description<textarea name="message" rows="3" maxlength="4000">'.esc($old['message']??'').'</textarea></label>'.
        '<label>Currency<select name="currency">'.options(SHOP_CURRENCIES,$old['currency']??'USD').'</select></label>'.
        input('target','Target amount (optional)',!empty($old['target'])?shopDecimal($old['target']):'','text',11,false).
        '<small>A positive target displays progress, including matching historical gifts. Leave blank to hide the total. Donors stay private.</small>'.
        box('enabled','Publish and accept new donation requests',!empty($old['enabled'])).
        '<div><button class="primary">'.($id?'Save goal':'Create goal').'</button></div></form></section>';
}
function donationGoalInfo(array $goal): string {
    $out='';
    if ($goal['message']!=='') $out.='<p>'.nl2br(esc($goal['message'])).'</p>';
    if ($goal['target']>0) {
        $total=donationGoalTotal($goal);
        $balance=strtr(cxHtml('{raised} raised toward {target}'),[
            '{raised}'=>'<b>'.shopMoney($total,$goal['currency']).'</b>',
            '{target}'=>'<span>'.shopMoney($goal['target'],$goal['currency']).'</span>']);
        $out.='<label class="donation-progress"><span>'.$balance.
            '</span><progress max="'.$goal['target'].'" value="'.min($total,$goal['target']).'"></progress></label>';
    }
    return $out;
}
function donationGoalCard(int $id): string {
    $g=donationGoal($id);
    if (!$g) return '';
    return '<div class="stack donation-goal"><h3>'.esc($g['title']).'</h3>'.donationGoalInfo($g).
        '<div><a class="btn primary" href="?p=donate&amp;goal='.$id.'">'.icon('heart',16).cxHtml('Donate').'</a></div></div>';
}
function donationGoalPage(int $id): void {
    global $me;
    $goal=donationGoal($id);
    ensure($goal,'Goal unavailable.',404);
    titleBar($goal['title'],shopNavigation());
    echo '<section class="card pad stack donation-checkout">'.donationGoalInfo($goal);
    if (!$me) {
        echo '<p>Sign in to choose an amount.</p><div><a class="btn primary" href="?p=login">'.cxHtml('Sign in').'</a></div>';
    } else {
        $nonce=bin2hex(random_bytes(32));
        echo form('commerce-give',$id).shopRevision(['give',$me['id'],$goal,$nonce]).
            '<input type="hidden" name="request_key" value="'.$nonce.'">'.
            '<label>One-time amount ('.esc($goal['currency']).')<input name="amount" inputmode="decimal" required maxlength="9" placeholder="15.00"></label>'.
            '<small>Use a decimal point. Staff confirm the request before payment. You can check the payment options in your order.</small>'.
            box('confirm','I confirm this one-time donation request. No payment will be taken now.',false).
            '<div><button class="primary">Request donation checkout</button></div></form>';
    }
    echo '</section>';
}
function donationGoalList(): void {
    if (!donationAccess()) return;
    foreach (rows('SELECT id FROM donation_goals WHERE enabled=1 ORDER BY id DESC') as $goal)
        echo '<section class="card pad">'.donationGoalCard((int)$goal['id']).'</section>';
}
