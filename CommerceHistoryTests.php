<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/CommerceHistory.php';

function commerceHistoryTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $site=$dir.'/archive-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true),'Cannot create synthetic archive fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
        'CX_CHALLENGE_LOGIN'=>null,'CX_SECURITY_PROFILE'=>'standard','CX_AUDIT_KEY'=>null] as $key=>$value) {
        $restore[$key]=getenv($key);
        putenv($value===null?$key:$key.'='.$value);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        ensure(realpath(one('PRAGMA database_list')['file'])===realpath($site.'/private/community.sqlite'),'Wrong test database.');
        foreach ([
            ['0.10','0.20','0.30'],['-0.7','0.060','-0.640'],['0.99','-1','-0.01'],['-2.33','-1.9','-4.23'],
            ['-0.001','0.001','0.000'],['999999999999999.99999999','0.00000001','1000000000000000.00000000']
        ] as [$a,$b,$expected]) {
            check(shopHistorySum($a,$b)===$expected && shopHistorySum($b,$a)===$expected,'exact signed decimal archive sum');
        }
        check(shopHistoryLineTotal('100000000000000.00000001',999999999)==='99999999900000000000009.99999999',
            'large invoice line total stays exact');
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Buyer'=>'member','Helper'=>'moderator'] as $name=>$role) {
            add('users',['name'=>$name,'role'=>$role,'joined'=>time(),'email'=>strtolower($name).'@example.test','password'=>$hash]);
        }
        configure('title','Synthetic commerce archive');
        withServer($site,static function(string $origin) use ($password): void {
            $login=static function(string $name) use ($origin,$password): TestClient {
                $client=new TestClient($origin);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request('?p=settings');
                return $client;
            };
            $route='?p=commerce-history';
            $admin=$login('owner');
            $buyer=$login('buyer');
            $mod=$login('helper');
            $guest=new TestClient($origin);
            $guest->request();
            check(str_contains($admin->request($route),'No matching records'),'empty archive has clear status');
            $stamp=gmmktime(10,15,0,9,19,2025);
            $member=['member'=>2,'source_member'=>810];
            $charge=$member+['currency'=>'GBP','created'=>$stamp];
            $invoice=$charge+['invoice_id'=>302];
            $row=static fn(string $kind,int $src,array $fields): int=>add('commerce_history',['kind'=>$kind,'source_id'=>$src]+$fields);
            $customer=$row('customer',810,$member);
            $row('spend',810,['part'=>1,'amount'=>'7.2000']+$charge);
            $row('spend',810,['part'=>2,'currency'=>'USD','amount'=>'3.50']+$member);
            $record=$row('invoice',302,['label'=>'<b>Archive & order</b>','status'=>'paid','amount'=>'7.20',
                'tax'=>'1.20','credit'=>'0.06','discount'=>'0.75','paid'=>$stamp+300]+$charge);
            $row('item',302,['label'=>'Source line','part'=>1,'product_id'=>19,'quantity'=>3,'amount'=>'2.40']+$invoice);
            $row('item',302,['label'=>'Missing unit price','part'=>2,'quantity'=>2]+$invoice);
            $transaction=$row('transaction',510,['label'=>'Synthetic payment','amount'=>'7.200','refunded'=>'1.30','status'=>'paid']+$invoice);
            $row('purchase',810,['label'=>'Archived license','expires'=>$stamp+3600,'product_id'=>19]+$invoice);
            $row('invoice',303,['label'=>'Different source','currency'=>'GBP','amount'=>'-0.10','source_member'=>811]);
            $row('invoice',304,['label'=>'Unmapped source','currency'=>'USD','amount'=>'1000000000000.01000001','source_member'=>812]);
            $goal=$row('goal',610,['label'=>'Annual campaign','currency'=>'EUR','amount'=>'25.00']);
            $row('donation',920,['label'=>'Anonymous gift','goal_id'=>610,'currency'=>'EUR','amount'=>'8.10']);
            for ($i=1;$i<=PAGE+1;$i++)
                $row('transaction',700+$i,['amount'=>'0.00000001','created'=>$stamp+$i,
                    'label'=>'Row marker '.str_pad((string)$i,2,'0',STR_PAD_LEFT)]+$charge);
            $snapshot=static fn(): array=>[
                rows('SELECT * FROM commerce_history ORDER BY id'),rows('SELECT * FROM shop_orders'),
                rows('SELECT * FROM shop_memberships'),rows('SELECT * FROM shop_products')
            ];
            $before=$snapshot();
            foreach ([$guest,$buyer,$mod] as $visitor) {
                foreach (['','&id='.$record,'&area=customer&q=810','&filter=transaction'] as $suffix) {
                    $body=$visitor->request($route.$suffix,null,403);
                    check(!str_contains($body,'Synthetic payment') && !str_contains($body,'Archive &amp; order'),
                        'history access denied before disclosure');
                }
            }
            $list=$admin->request($route);
            check(str_contains($list,'Read-only migration archive') && str_contains($list,'Archive totals')
                && stripos($admin->headers,'no-store')!==false && stripos($admin->headers,'Referrer-Policy: no-referrer')!==false,
                'private read-only archive with no referring page');
            check(str_contains($list,'GBP 7.10') && str_contains($list,'GBP 7.20000021') && str_contains($list,'USD 1000000000000.01000001')
                && str_contains($list,'EUR 8.10') && str_contains($list,'EUR 25.00') && str_contains($list,'Line totals <b>GBP 7.20'),
                'totals include all pages without combining record types or currencies');
            check(str_contains($list,'Row marker 21') && !str_contains($list,'Row marker 01') && str_contains($list,'rel="next"'),
                'first page has deterministic latest-first order');
            $query='&filter=transaction&area=customer&q=810&category=GBP';
            $next=$admin->request($route.$query.'&page=2');
            check(str_contains($next,'Row marker 01') && !str_contains($next,'Row marker 21') && str_contains($next,'Synthetic payment')
                && str_contains($next,'name="category" value="GBP"') && str_contains($next,'name="q" value="810"')
                && str_contains($next,'name="area" value="customer"') && str_contains($next,'name="filter" value="transaction"'),
                'archive pagination preserves all filters');
            $linked=$admin->request($route.'&area=invoice&q=302');
            check(str_contains($linked,'&lt;b&gt;Archive &amp; order&lt;/b&gt;') && !str_contains($linked,'<b>Archive & order</b>')
                && str_contains($linked,'Unit price <b>GBP 2.40') && str_contains($linked,'Quantity <b>3')
                && str_contains($linked,'Archived license') && str_contains($linked,'Synthetic payment') &&
                !str_contains($linked,'Row marker') && !str_contains($linked,'Different source'),'linked invoice filter uses only its order records');
            $detail=$admin->request($route.'&id='.$transaction);
            check(str_contains($detail,'Related records') && str_contains($detail,'Source invoice #302') && str_contains($detail,'Source line')
                && str_contains($detail,'Refunded <b>GBP 1.30') && str_contains($detail,'Source customer #810')
                && !str_contains($detail,'buyer@example.test') && !str_contains($detail,'?p=commerce-orders&amp;id=302'),
                'transaction links to archived details without local order or contact confusion');
            check(str_contains($admin->request($route.'&id='.$customer.'&page=2'),'Source line'),'customer details page shows linked records');
            $anonymous=$admin->request($route.'&id='.$goal);
            check(str_contains($anonymous,'Anonymous gift') && !str_contains($anonymous,'Source customer #'),'anonymous donations stay anonymous');
            $specific=$admin->request($route.'&area=transaction&q=510');
            check(str_contains($specific,'Synthetic payment') && !str_contains($specific,'Source line'),'transaction lookup is exact');
            $local=$admin->request($route.'&area=member&q=2&filter=invoice');
            check(str_contains($local,'Archive &amp; order') && !str_contains($local,'Unmapped source'),'local member lookup respects imported mapping');
            check(str_contains($admin->request($route.'&area=customer&q=812'),'Unmapped source'),'source-only customers remain reviewable');
            check(str_contains($admin->request($route.'&area=product&q=19'),'Archived license'),'product source filter');
            check(str_contains($admin->request($route.'&area=purchase&q=810'),'Archived license'),'purchase source filter');
            check(str_contains($admin->request($route.'&category=JPY'),'No matching records'),'empty currency filter');
            foreach (['&area=bogus','&q=-2','&q=buyer%40example.test','&q[]=1','&filter=bogus','&category=usd'] as $suffix)
                $admin->request($route.$suffix,null,400);
            $admin->request($route.'&id=99999',null,404);
            $admin->request($route.'&id=1a',null,404);
            check($snapshot()===$before,'archive lookup and detail views never mutate imported or live commerce data');
        });
        verifyDatabase();
        echo "Read-only commerce history, exact currency totals, filters and privacy checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($restore as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-history-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create a temporary history fixture.');
    try {
        commerceHistoryTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
