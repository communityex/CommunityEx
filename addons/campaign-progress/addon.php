<?php
declare(strict_types=1);

// The sidebar never records a visit or submits an order. It uses the same
// published campaign and viewer-specific choices as the Donate page.
return [
    'home.aside'=>static function(AddonContext $ctx): string {
        if (!donationVisible()) return '';
        $s=donationSettings();
        $products=donationProducts();
        $plans=donationPlans();
        if (!$s['enabled'] || (!$products && !$plans)) return '';
        $available=count(array_filter($products,static fn(array $p):bool=>shopAvailable($p,1)));
        $o=$ctx->options;
        $html='<section class="card pad ax-campaign" id="addon-campaign-progress" aria-labelledby="ax-campaign-title">'.
            '<h2 id="ax-campaign-title">'.icon('heart',19).'<span>'.esc($s['title']).'</span></h2>';
        if ($o['intro']==='show' && trim($s['message'])!=='')
            $html.='<p>'.esc(mb_strimwidth(trim($s['message']),0,160,'…','UTF-8')).'</p>';

        // A zero goal suppresses all amounts. Never infer a members-only
        // product from a plan visible to a guest.
        $goal=(int)$s['goal'];
        if ($goal>0 && $products) {
            $raised=donationTotal($s);
            $value=min($raised,$goal);
            $percent=intdiv($value*100,$goal);
            $html.='<div class="ax-campaign-meter"><div class="ax-campaign-pair"><strong>'.
                shopMoney($raised,$s['currency']).'</strong><span class="badge">'.$percent.'%</span></div>'.
                '<progress max="'.$goal.'" value="'.$value.'" aria-label="'.esc($ctx->text('one-time')).'">'.$percent.'%</progress>'.
                '<div class="ax-campaign-pair"><span>'.esc($ctx->text('goal')).'</span><b>'.shopMoney($goal,$s['currency']).'</b></div>'.
                '<small>'.esc($value===$goal?$ctx->text('reached'):$ctx->text('one-time')).'</small></div>';
        }
        if ($o['choices']==='show' && ($available || $plans)) {
            $html.='<dl>';
            foreach (['products'=>$available,'recurring'=>count($plans)] as $label=>$count)
                if ($count) $html.='<div class="ax-campaign-pair"><dt>'.esc($ctx->text($label)).'</dt><dd>'.$count.'</dd></div>';
            $html.='</dl>';
        }
        // Only a signed-in member with one recurring choice may go straight
        // to the review screen. The native page rechecks plan availability.
        $direct=$ctx->member && !$available && count($plans)===1;
        $href=$direct?'?p=subscriptions&amp;plan='.(int)$plans[0]['id']:'?p=donate';
        $label=$direct?'review':($available || $plans?'support':'view');
        return $html.'<a class="btn '.($label==='view'?'soft':'primary').'" href="'.$href.'">'.
            esc($ctx->text($label)).icon('next',16).'</a></section>';
    },
    'admin.dashboard'=>static function(AddonContext $ctx): string {
        global $admin;
        if (!$admin || !$ctx->member || $ctx->options['summary']!=='show') return '';
        $s=donationSettings();
        $html='<section class="card pad ax-campaign-admin"><div class="ax-campaign-pair"><h2>'.
            icon('heart',18).' '.esc($s['title']).'</h2><a class="more" href="?p=commerce-donations">Donation settings</a></div>';
        if (!donationVisible())
            return $html.'<p>The campaign is closed. Check the store audience and select at least one current product or plan.</p></section>';

        // Match donationTotal's settlement rules. Count each order once even
        // when several of its lines contributed to the same campaign.
        $counts=one("SELECT COUNT(DISTINCT o.id) settled,COUNT(DISTINCT p.order_id) paypal,COUNT(DISTINCT s.order_id) stripe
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
            [$s['campaign'],$s['currency']]);
        $manual=$counts['settled']-$counts['paypal']-$counts['stripe'];
        $html.='<dl>';
        foreach (['One-time total'=>shopMoney(donationTotal($s),$s['currency']),'Completed orders'=>number_format($counts['settled']),
            'PayPal'=>number_format($counts['paypal']),'Stripe'=>number_format($counts['stripe']),'Manual'=>number_format($manual)] as $name=>$value)
            $html.='<div><dt>'.$name.'</dt><dd>'.$value.'</dd></div>';
        return $html.'</dl><small>Only completed one-time contributions to the current campaign count. Test payments, subscriptions and tax are excluded.</small></section>';
    }
];
