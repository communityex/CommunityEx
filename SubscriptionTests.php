<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/Commerce.php';

function subscriptionTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/billing-front';
    ensure(mkdir($site,0700),'Cannot create isolated billing fixture.');
    $before=[];
    foreach (['CX_DATA'=>$site,'CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>'1','CX_SECURITY_PROFILE'=>'standard',
        'CX_STRIPE_BILLING'=>'1','CX_STRIPE_MODE'=>'test','CX_STRIPE_BASE'=>'https://shop.example.test',
        'CX_STRIPE_SECRET'=>'sk_test_'.bin2hex(random_bytes(20)),'CX_STRIPE_WEBHOOK'=>'whsec_'.bin2hex(random_bytes(20)),
        'CX_STRIPE_TAX'=>'off','CX_CHALLENGE_LOGIN'=>null,'CX_CAPTCHA_MODE'=>'off'] as $key=>$value) {
        $before[$key]=getenv($key);putenv($key.($value===null?'':'='.$value));
    }
    try {
        $db=connect(true);
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Reader'=>'member','Other'=>'member','Helper'=>'moderator'] as $name=>$role) {
            add('users',['name'=>$name,'email'=>strtolower($name).'@example.test','joined'=>1,'role'=>$role,'password'=>$hash]);
        }
        configure('commerce_access','members');
        withServer($site,static function(string $base) use ($password) {
            $login=static function($name)use($base,$password) {
                $client=new TestClient($base);
                $client->request('?p=login');
                $client->action('login',['email'=>strtolower($name).'@example.test','password'=>$password]);
                $client->request('?p=settings');
                return $client;
            };
            $token=static function(string $html,string $action): string {
                check((bool)preg_match('~name="action" value="'.$action.'"[^>]*>.*?name="revision" value="([a-f0-9]{64})"~s',$html,$m),'signed '.$action.' form');
                return $m[1];
            };
            $owner=$login('owner');$member=$login('reader');$other=$login('other');$mod=$login('helper');
            foreach ([$member,$mod] as $client) {
                $client->request('?p=commerce-plans',null,403);
                $client->request('?p=commerce-subscriptions',null,403);
                $client->action('commerce-billing',['enabled'=>'on'],403);
                $client->action('commerce-plan',['name'=>'Bad'],403);
            }
            $screen=$owner->request('?p=commerce-plans');
            $draft=['id'=>'0','name'=>'Friends <team>','description'=>'<b>Friends</b>','price'=>'9.95',
                'currency'=>'GBP','cadence'=>'month','interval_count'=>'1','active'=>'on','revision'=>$token($screen,'commerce-plan')];
            $owner->action('commerce-plan',['price'=>'-1']+$draft,422);
            $owner->action('commerce-plan',['cadence'=>'year','interval_count'=>'4']+$draft,422);
            $owner->action('commerce-plan',['currency'=>'ABC']+$draft,422);
            $owner->action('commerce-plan',$draft);
            check(!str_contains($member->request('?p=subscriptions'),'Friends'),'closed enrollment');
            $owner->action('commerce-billing',['enabled'=>'on','revision'=>$token($screen,'commerce-billing')]);
            $html=$member->request('?p=subscriptions&plan=1');
            check(str_contains($html,'GBP 9.95 every month') && str_contains($html,'Friends &lt;team&gt;')
                && str_contains($html,'&lt;b&gt;Friends&lt;/b&gt;') && str_contains($html,'Test mode'),'terms and escaped descriptions');
            $member->request('?p=subscriptions&plan=999',null,404);
            $member->request('?p=subscriptions&plan=bad',null,404);
            $offer=['id'=>'1','revision'=>$token($html,'commerce-subscribe')];
            $member->action('commerce-subscribe',$offer,422);
            $other->action('commerce-subscribe',$offer+['consent'=>'on'],409);
            $edit=['id'=>'1','price'=>'10.00','revision'=>$token($owner->request('?p=commerce-plans&id=1'),'commerce-plan')]+$draft;
            $owner->action('commerce-plan',$edit);
            $owner->action('commerce-plan',$edit,409);
            $member->action('commerce-subscribe',$offer+['consent'=>'on'],409);
            check(!value('SELECT 1 FROM billing_customers'),'unconfirmed requests never contacted Stripe');
            $private=bin2hex(random_bytes(24));
            add('billing_customers',['mode'=>'test','member'=>2,'customer'=>'cus_abcdefg','reference'=>$private,'created'=>time()]);
            $entry=['member'=>2,'mode'=>'test','plan'=>1,'revision'=>1,'name'=>'Original terms','currency'=>'GBP','price'=>995,
                'cadence'=>'month','interval_count'=>1,'customer'=>'cus_abcdefg','reference'=>bin2hex(random_bytes(24)),
                'tax_enabled'=>0,'state'=>'active','expires'=>time()+3600,'paid_until'=>time()+86400,'created'=>time(),'updated'=>time()];
            $id=add('billing_subscriptions',$entry);
            add('billing_invoices',['invoice'=>'in_a1234567','entry'=>$id,'state'=>'paid','total'=>995,'tax'=>0,'currency'=>'GBP',
                'starts'=>time(),'ends'=>time()+86400,'created'=>time(),'updated'=>time()]);
            check(billingCurrent($entry) && !billingCurrent(['paid_until'=>time()]+$entry)
                && !billingCurrent(['state'=>'review']+$entry),'current only while paid and active');
            configure('commerce_access','hidden');
            configure('billing_enabled','0');
            $history=$member->request('?p=subscriptions');
            check(str_contains($history,'Original terms') && str_contains($history,'Manage billing at Stripe')
                && !str_contains($history,$private) && !str_contains($history,'cus_abcdefg'),'private portal after enrollment closes');
            $detail=$member->request('?p=subscriptions&id='.$id);
            check(str_contains($detail,'in_a1234567') && str_contains($detail,'9.95') && !str_contains($detail,'10.00'),'invoice and original terms');
            $other->request('?p=subscriptions&id='.$id,null,404);
            $other->action('commerce-portal',['revision'=>$token($history,'commerce-portal')],409);
            check(str_contains($owner->request('?p=commerce-subscriptions&id='.$id),'cus_abcdefg'),'admin customer review');
            check(!str_contains($other->request('?p=subscriptions'),'Original terms'),'no other user subscription history');
        });
        echo "Subscription settings, member billing, consent and invoice isolation passed.\n";
    } finally {
        $db=$old;
        foreach ($before as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-plan-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create isolated test folder.');
    try {subscriptionTests($dir);echo "PASS $checks assertions.\n";} finally {clearTestDir($dir);}
}
