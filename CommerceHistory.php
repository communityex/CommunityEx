<?php
declare(strict_types=1);

// The browser reads only the projected archive. No gateway, live billing,
// customer contact, credentials or raw migration tables participate.
const SHOP_HISTORY_KINDS=[
    'customer'=>'Customer','spend'=>'Customer spend','invoice'=>'Invoice','item'=>'Invoice item',
    'transaction'=>'Transaction','purchase'=>'Purchase','donation'=>'Donation','goal'=>'Donation goal'
];
const SHOP_HISTORY_FIELDS=['amount'=>'Amount','tax'=>'Tax','refunded'=>'Refunded','discount'=>'Discount','credit'=>'Credit'];
const SHOP_HISTORY_COLUMNS='id,kind,source_id,part,source_member,member,product,invoice_id,purchase_id,
    product_id,goal_id,label,status,currency,amount,tax,refunded,discount,credit,quantity,created,paid,expires';
const SHOP_HISTORY_LOOKUPS=[
    'customer'=>'Source customer','member'=>'Local member','invoice'=>'Source invoice','transaction'=>'Source transaction',
    'purchase'=>'Source purchase','product'=>'Source product','goal'=>'Source goal','source'=>'Source record'
];

// Source currencies can have different precision and an archive can exceed
// native integer range. Align the decimal points and sum digits without ever
// converting an amount to a floating-point value.
function shopHistorySum(string $total,string $amount): string {
    $parts=static function(string $raw): array {
        ensure(preg_match('/^([+-]?)([0-9]+)(?:\.([0-9]+))?$/D',$raw,$m),'Invalid archived amount.',500);
        return [$m[1]==='-',$m[2],$m[3]??''];
    };
    [$leftNegative,$a,$left]=$parts($total);
    [$rightNegative,$b,$right]=$parts($amount);
    $places=max(strlen($left),strlen($right));
    $digits=max(strlen($a),strlen($b));
    $a=str_pad($a,$digits,'0',STR_PAD_LEFT).str_pad($left,$places,'0');
    $b=str_pad($b,$digits,'0',STR_PAD_LEFT).str_pad($right,$places,'0');
    $sign=$leftNegative;
    if (strcmp($a,$b)<0) {
        [$a,$b]=[$b,$a];
        $sign=$rightNegative;
    }
    $factor=$leftNegative===$rightNegative?1:-1;
    $out='';
    $carry=0;
    for ($i=strlen($a)-1;$i>=0;$i--) {
        $value=(int)$a[$i]+$factor*(int)$b[$i]+$carry;
        $out=(string)(($value+10)%10).$out;
        $carry=$value<0?-1:intdiv($value,10);
    }
    if ($carry>0) $out='1'.$out;
    $minus=$sign && trim($out,'0')!==''?'-':'';
    $integer=ltrim(substr($out,0,strlen($out)-$places),'0');
    return $minus.($integer===''?'0':$integer).($places?'.'.substr($out,-$places):'');
}

function shopHistoryLookup(string $area,int $number): array {
    // All references apart from "member" refer to source identifiers. A
    // historical invoice number must never be treated as a live order ID.
    $condition=match($area) {
        'customer'=>"(source_member=? OR (kind IN ('customer','spend') AND source_id=?))",
        'member'=>'member=?',
        'invoice'=>"(invoice_id=? OR (kind='invoice' AND source_id=?))",
        'transaction'=>"(kind='transaction' AND source_id=?)",
        'purchase'=>"(purchase_id=? OR (kind='purchase' AND source_id=?))",
        'product'=>'product_id=?',
        'goal'=>"(goal_id=? OR (kind='goal' AND source_id=?))",
        'source'=>'source_id=?',
        default=>throw new Problem('Unknown archive lookup.',400)
    };
    return [$condition,array_fill(0,substr_count($condition,'?'),$number)];
}

function shopHistoryLineTotal(string $unit,int $quantity): string {
    ensure($quantity>=1 && $quantity<=999999999,'Invalid archived quantity.',500);
    if ($quantity===1) return $unit;
    $out='0';
    while ($quantity) {
        if ($quantity%2) $out=shopHistorySum($out,$unit);
        $quantity=intdiv($quantity,2);
        if ($quantity) $unit=shopHistorySum($unit,$unit);
    }
    return $out;
}

function shopHistoryReference(array $row,string $area): int {
    $kind=$row['kind'];
    return (int)match($area) {
        'customer'=>in_array($kind,['customer','spend'],true)?$row['source_id']:$row['source_member'],
        'invoice'=>$kind==='invoice'?$row['source_id']:$row['invoice_id'],
        'purchase'=>$kind==='purchase'?$row['source_id']:$row['purchase_id'],
        'goal'=>$kind==='goal'?$row['source_id']:$row['goal_id'],
        'product'=>$row['product_id'],
        'member'=>$row['member'],
        default=>null
    };
}

function shopHistoryFilters(): array {
    $kind=param('filter');
    $area=param('area','customer');
    $number=param('q');
    $currency=param('category');
    ensure(($kind==='' || isset(SHOP_HISTORY_KINDS[$kind])) && isset(SHOP_HISTORY_LOOKUPS[$area]),
        'Unknown archive filter.',400);
    ensure($number==='' || (preg_match('/^[1-9][0-9]*$/D',$number) && (string)(int)$number===$number),
        'Use a positive record number.',400);
    ensure($currency==='' || preg_match('/^[A-Z]{3}$/D',$currency),'Invalid archive currency.',400);
    [$where,$args]=$number!==''?shopHistoryLookup($area,(int)$number):['1',[]];
    if ($kind!=='') {$where.=' AND kind=?';$args[]=$kind;}
    if ($currency!=='') {$where.=' AND currency=?';$args[]=$currency;}
    $codes=[''=>cxText('All currencies')];
    foreach (query("SELECT DISTINCT currency FROM commerce_history WHERE currency GLOB '[A-Z][A-Z][A-Z]' ORDER BY currency") as $row)
        $codes[$row['currency']]=$row['currency'];
    if ($currency!=='') $codes[$currency]=$currency;
    echo '<form method="get" class="tools filters"><input type="hidden" name="p" value="commerce-history">'.
        '<label>'.cxHtml('Record type').'<select name="filter">'.options([''=>cxText('All records')]+array_map('cxText',SHOP_HISTORY_KINDS),$kind).'</select></label>'.
        '<label>'.cxHtml('Currency').'<select name="category">'.options($codes,$currency).'</select></label>'.
        '<label>'.cxHtml('Find by').'<select name="area">'.options(array_map('cxText',SHOP_HISTORY_LOOKUPS),$area).'</select></label>'.
        '<label>'.cxHtml('Number').'<input name="q" inputmode="numeric" pattern="[1-9][0-9]*" maxlength="19" value="'.esc($number).'"></label>'.
        '<button class="primary">'.cxHtml('Filter').'</button><a class="btn soft" href="?p=commerce-history">'.cxHtml('Reset').'</a></form>';
    return [$where,$args];
}

function shopHistoryAmounts(array $fields): string {
    $out='';
    foreach (SHOP_HISTORY_FIELDS as $field=>$label) {
        if (!isset($fields[$field])) continue;
        if ($fields['kind']==='item' && $field==='amount') $label=isset($fields['count'])?'Line totals':'Unit price';
        $out.='<span>'.cxHtml($label).' <b>'.esc($fields['currency']).' '.esc($fields[$field]).'</b></span>';
    }
    return $out;
}

function shopHistoryTotals(string $where,array $args): int {
    $groups=[];
    $total=0;
    foreach (query("SELECT kind,currency,amount,tax,refunded,discount,credit,quantity FROM commerce_history WHERE $where",$args) as $row) {
        $key=$row['kind'].'/'.$row['currency'];
        $groups[$key]??=['kind'=>$row['kind'],'currency'=>$row['currency'],'count'=>0];
        $groups[$key]['count']++;
        $total++;
        if ($row['kind']==='item' && $row['amount']!==null)
            $row['amount']=shopHistoryLineTotal($row['amount'],(int)$row['quantity']);
        foreach (SHOP_HISTORY_FIELDS as $field=>$label) {
            if ($row[$field]!==null)
                $groups[$key][$field]=shopHistorySum($groups[$key][$field]??'0',$row[$field]);
        }
    }
    if (!$total) return 0;
    ksort($groups);
    echo '<section class="card pad"><h2>'.cxHtml('Archive totals').'</h2>'.
        '<p class="muted">'.cxHtml('Totals use available amounts across all matching pages. An invoice and its transactions can describe the same sale. Keep each record type and currency separate.').'</p>';
    foreach ($groups as $group) {
        echo '<div class="line row"><div class="grow"><b>'.cxHtml(SHOP_HISTORY_KINDS[$group['kind']]).'</b>'.
            ($group['currency']!==''?' · '.esc($group['currency']):'').' · '.number_format($group['count']).' '.
            cxHtml($group['count']===1?'record':'records').'</div><div class="tools">'.shopHistoryAmounts($group).'</div></div>';
    }
    echo '</section>';
    return $total;
}

function shopHistoryCard(array $row,bool $detail=false): void {
    $heading=cxHtml(SHOP_HISTORY_KINDS[$row['kind']]).' #'.(int)$row['source_id'];
    if ($row['part']>0) $heading.=' · '.cxHtml('Part').' '.(int)$row['part'];
    echo '<article class="card pad stack"><div class="row"><div class="grow"><h2>'.$heading.'</h2>';
    if ($row['label']!=='') echo '<p>'.esc($row['label']).'</p>';
    if ($row['status']!=='') echo '<span class="badge">'.esc($row['status']).'</span>';
    echo '</div>';
    if (!$detail) echo '<a class="btn soft" href="?p=commerce-history&amp;id='.(int)$row['id'].'">'.cxHtml('Details').'</a>';
    echo '</div><div class="tools">';
    if ($row['quantity']!==null) echo '<span>'.cxHtml('Quantity').' <b>'.(int)$row['quantity'].'</b></span>';
    echo shopHistoryAmounts($row).'</div>';
    echo '<div class="tools">';
    foreach (['customer','member','invoice','purchase','product','goal'] as $area) {
        $number=shopHistoryReference($row,$area);
        if ($number>0) echo '<a class="more" href="?p=commerce-history&amp;area='.$area.'&amp;q='.$number.'">'.
            cxHtml(SHOP_HISTORY_LOOKUPS[$area]).' #'.$number.'</a>';
    }
    if ($detail && $row['product']) echo '<span>'.cxHtml('Local product').' #'.(int)$row['product'].'</span>';
    echo '</div><div class="tools muted">';
    foreach (['created'=>'Created','paid'=>'Paid','expires'=>'Expires'] as $field=>$label)
        if ($row[$field]>0) echo '<small>'.cxHtml($label).' '.esc(siteDate('Y-m-d H:i T',(int)$row[$field])).'</small>';
    echo '</div></article>';
}

function shopHistoryPage(int $id): void {
    global $admin,$me,$offset;
    ensure($admin && ($me['role']??'')==='admin' && !$me['blocked'],'Administrator access required.',403);
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: no-referrer');
    $raw=param('id');
    ensure($raw==='' || ($id>0 && (string)$id===$raw),'Archive record not found.',404);
    titleBar(cxText('Commerce history'),shopNavigation(true));
    echo '<p class="notice">'.cxHtml('Read-only migration archive. Source numbers refer to the previous store. These records do not create orders, payments or memberships here.').'</p>';
    if ($id) {
        $row=one('SELECT '.SHOP_HISTORY_COLUMNS.' FROM commerce_history WHERE id=?',[$id]);
        ensure($row,'Archive record not found.',404);
        echo '<a class="btn soft" href="?p=commerce-history">'.cxHtml('Back to archive').'</a>';
        shopHistoryCard($row,true);
        // Focus a detail page on one order. Broader customer lists are available
        // through the explicit reference links, including unmatched customers.
        $relation=match($row['kind']) {
            'customer','spend'=>'customer',
            'goal'=>'goal',
            default=>shopHistoryReference($row,'invoice')?'invoice':
                (shopHistoryReference($row,'purchase')?'purchase':'goal')
        };
        $number=shopHistoryReference($row,$relation);
        if (!$number) return;
        [$where,$args]=shopHistoryLookup($relation,$number);
        $where.=' AND id<>?';
        $args[]=$id;
        $total=(int)value("SELECT count(*) FROM commerce_history WHERE $where",$args);
        if (!$total) return;
        echo '<h2>'.cxHtml('Related records').' · '.cxHtml(SHOP_HISTORY_LOOKUPS[$relation]).' #'.$number.'</h2>';
    } else {
        [$where,$args]=shopHistoryFilters();
        $total=shopHistoryTotals($where,$args);
        if (!$total) {
            echo '<section class="card pad"><h2>'.cxHtml('No matching records').'</h2>'.
                '<p>'.cxHtml('Check your filters or ask the server operator whether historical records were imported.').'</p></section>';
            return;
        }
    }
    $pages=pageCount($total);
    echo '<div class="stack">';
    foreach (query('SELECT '.SHOP_HISTORY_COLUMNS." FROM commerce_history WHERE $where ORDER BY created DESC,id DESC LIMIT ".PAGE.' OFFSET '.$offset,$args) as $record)
        shopHistoryCard($record);
    echo '</div>';
    pagination($pages);
}
