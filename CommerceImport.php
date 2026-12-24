<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

require_once __DIR__.'/OfflineSource.php';
require_once __DIR__.'/Import.php';
require_once __DIR__.'/InvisionStore.php';

function commerceImportCommand(array $args): array {
    $apply=end($args)==='--apply';
    if ($apply) array_pop($args);
    $history=end($args)==='--history';
    if ($history) array_pop($args);
    ensure(in_array(count($args),[2,3],true) && in_array($args[0],['4','5'],true)
        && !str_starts_with($args[1],'--'),'Expected commerce-import 4|5 FILE [PREFIX] [--history] [--apply].');
    $prefix=$args[2]??'';
    ensure(preg_match('/^[A-Za-z0-9_]{0,64}$/D',$prefix),'Use a simple SQL table prefix.');
    return (new CommerceImporter())->run($args[0],$args[1],$prefix,$apply,$history);
}

// The default remains a private catalog preview. Historical records are
// opt-in, never inserted into live orders, subscriptions or payment tables.
final class CommerceImporter {
    use InvisionStore;
    private PDO $stage;
    private PDOStatement $historyWriter;
    private PDOStatement $invoiceMarker;
    private string $inputDigest;
    private string $addressKey;
    private bool $history=false;
    private array $excludedTables=[];
    private array $counts=['products'=>0,'withPriceReferences'=>0,'excludedSubscriptionProducts'=>0,
        'missingLabels'=>0,'incompleteGroups'=>0];

    private static function text(?string $value,int $max): string {
        ensure(mb_check_encoding($value??'','UTF-8'),'Use a UTF-8 catalog backup.');
        return mb_substr(trim(preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/u',' ',plain($value??''))),0,$max);
    }
    private static function id(?string $value): int {
        if ($value===null || $value==='' || $value==='-1') return 0;
        ensure(ctype_digit($value) && (string)(int)$value===$value,'Invalid catalog source reference.');
        return (int)$value;
    }
    private static function prices(array $row): array {
        $prices=[];
        foreach (['USD','GBP','EUR'] as $currency) {
            $value=$row[$currency]??'';
            if (is_array($value)) {
                // Nested price objects must declare the same currency as
                // their outer key. Never reuse an amount across currencies.
                if (($value['currency']??null)!==$currency) continue;
                $value=$value['amount']??null;
            }
            if (!is_int($value) && !is_string($value)) continue;
            $value=trim((string)$value);
            if (preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,2})0*)?$/D',$value,$m))
                $prices[$currency]=(int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
        }
        return $prices;
    }
    private static function json(?string $json): ?array {
        if ($json===null || strlen($json)>1048576 || !json_validate($json,16)) return null;
        // Preserve bare JSON decimals as exact strings. Skip quoted JSON
        // strings entirely, including their escaped quotes and backslashes.
        $text=preg_replace('~"(?:[^"\\\\]++|\\\\.)*+"(*SKIP)(*F)|(?<![0-9.-])-?[0-9]++\.[0-9]++(?![eE])~','"$0"',$json);
        $data=$text!==null?json_decode($text,true,16,JSON_BIGINT_AS_STRING):null;
        return is_array($data)?$data:null;
    }
    private function stage(string $file,string $prefix,string $version): void {
        $this->stage=new PDO('sqlite:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $this->stage->exec('PRAGMA trusted_schema=OFF;
            CREATE TABLE data(kind TEXT,id INTEGER,record TEXT,PRIMARY KEY(kind,id)) WITHOUT ROWID;
            CREATE TABLE words(name TEXT PRIMARY KEY,lang INTEGER,value TEXT) WITHOUT ROWID;
            CREATE TABLE archive(kind TEXT,id INTEGER,part INTEGER,record TEXT,PRIMARY KEY(kind,id,part)) WITHOUT ROWID;
            CREATE TABLE accounts(id INTEGER PRIMARY KEY,address TEXT,member INTEGER);
            CREATE INDEX account_address ON accounts(address)');
        $this->stage->beginTransaction();
        $this->addressKey=random_bytes(32);
        $this->historyWriter=$this->stage->prepare('INSERT OR IGNORE INTO archive VALUES(?,?,?,?)');
        $this->invoiceMarker=$this->stage->prepare("INSERT OR IGNORE INTO data VALUES('invoiceState',?,?)");
        $insert=$this->stage->prepare('INSERT OR IGNORE INTO data VALUES(?,?,?)');
        $word=$this->stage->prepare('INSERT INTO words VALUES(?,?,?)
            ON CONFLICT(name) DO UPDATE SET lang=excluded.lang,value=excluded.value WHERE excluded.lang<words.lang');
        $this->inputDigest=(new DumpReader())->read($file,function(string $table,array $fields) use ($prefix,$version,$insert,$word) {
            if (!str_starts_with($table,$prefix)) return null;
            $name=substr($table,strlen($prefix));
            if ($this->withStore && $name==='core_sys_conf_settings') return $this->storeOption(...);
            if ($this->withStore && $name==='nexus_paymethods') {
                return function(array $r) {
                    $id=self::positive($r['m_id']??null);
                    if (!$id) return;
                    $this->storeMethods[$id]=!isset($this->storeMethods[$id]) && ($r['m_active']??'')==='1'
                        && ($r['m_countries']??'')==='*' && in_array($r['m_gateway']??'',['Stripe','PayPal'],true)
                        ?$r['m_gateway']:'';
                };
            }
            if (in_array($name,['nexus_billing_agreements','nexus_subscriptions','nexus_member_subscriptions',
                'nexus_member_subscription_packages','nexus_paymethods','nexus_customer_cards','nexus_licensekeys'],true)) {
                $this->excludedTables[$name]=true;
                return null;
            }
            if ($this->history && ($name==='core_members' || isset(self::HISTORY[$name]))) {
                return $this->historyReader($name,$fields);
            }
            if ($table===$prefix.'core_applications') {
                return function(array $row) use ($version) {
                    if (($row['app_directory']??'')==='nexus') $this->storeApplication=($row['app_enabled']??'')==='1'
                        && array_key_exists('app_disabled_groups',$row) && trim($row['app_disabled_groups']??'')==='';
                    if (in_array($row['app_directory']??null,['nexus','forums'],true) && preg_match('/^([45])\./',$row['app_version']??'',$m))
                        ensure($m[1]===$version,'Catalog source version mismatch.');
                };
            }
            if ($table===$prefix.'core_sys_lang_words') {
                return static function(array $row) use ($word) {
                    $key=$row['word_key']??'';
                    if (!preg_match('/^nexus_(?:pgroup_[0-9]+|(?:donate_?goal|donation_?goal|goal)_[0-9]+(?:_name)?|package(?:_group)?(?:_name|_desc|_description)?_[0-9]+(?:_name|_desc|_description)?)$/D',$key)) return;
                    $text=self::text(($row['word_custom']??'')!==''?$row['word_custom']:($row['word_default']??''),20000);
                    if ($text!=='') $word->execute([$key,self::id($row['lang_id']??null),$text]);
                };
            }
            $kind=match ($table) {
                $prefix.'nexus_packages'=>'product',
                $prefix.'nexus_package_groups'=>'group',
                $prefix.'nexus_package_base_prices'=>'price',
                $prefix.'nexus_packages_products'=>'flags',
                default=>null
            };
            if (!$kind) return null;
            $key=match($kind) {'group'=>'pg_id','price'=>'id',default=>'p_id'};
            ensure(in_array($key,$fields,true),'Unsupported catalog source fields.');
            return function(array $r) use ($kind,$key,$insert) {
                $id=self::id($r[$key]);
                ensure($id>0,'Missing catalog source record number.');
                $record=match($kind) {
                    'group'=>['parent'=>self::id($r['pg_parent']??null),'root'=>($r['pg_parent']??'')==='0','name'=>self::text($r['pg_name']??null,120),
                        'slug'=>self::text($r['pg_seo_name']??null,120)],
                    'price'=>self::prices($r),
                    'flags'=>['skip'=>self::marked($r['p_subscription']??null)],
                    'product'=>['offer'=>$this->withStore?self::offer($r):[],
                        'skip'=>self::marked($r['p_subscription']??null) || self::marked($r['p_renew_options']??null) ||
                        in_array(strtolower($r['p_type']??''),['subscription','subscriptions','recurring'],true),
                        'name'=>self::text($r['p_name']??null,160),'slug'=>self::text($r['p_seo_name']??null,160),
                        'description'=>self::text($r['p_desc']??null,20000),'group'=>self::id($r['p_group']??null),
                        'price'=>ctype_digit($r['p_base_price']??'')?self::id($r['p_base_price']):0,
                        'prices'=>self::prices(self::json($r['p_base_price']??null)??[]),
                        'stock'=>preg_match('/^[0-9]{1,9}$/D',$r['p_stock']??'')?(int)$r['p_stock']:0]
                };
                $insert->execute([$kind,$id,json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
                ensure($insert->rowCount()===1,'Duplicate catalog source record.');
            };
        });
        $this->stage->commit();
    }
    private function get(string $kind,int $id): array {
        if (!$id) return [];
        $statement=$this->stage->prepare('SELECT record FROM data WHERE kind=? AND id=?');
        $statement->execute([$kind,$id]);
        $value=$statement->fetchColumn();
        return $value===false?[]:json_decode($value,true,8,JSON_THROW_ON_ERROR);
    }
    private function label(string $type,int $id,string $raw,string $slug=''): string {
        $base=$type==='group'?'nexus_package_group':'nexus_package';
        $keys=$type==='description'?["{$base}_{$id}_desc","{$base}_desc_{$id}","{$base}_{$id}_description","{$base}_description_{$id}"]
            :["{$base}_{$id}","{$base}_{$id}_name","{$base}_name_{$id}"];
        if ($type==='group') array_unshift($keys,"nexus_pgroup_$id");
        if ($type==='goal') {
            $keys=[];
            foreach (['donate_goal','donategoal','donation_goal','donationgoal','goal'] as $stem) {
                $keys[]="nexus_{$stem}_$id";
                $keys[]="nexus_{$stem}_{$id}_name";
            }
        }
        $word=$this->stage->prepare('SELECT value FROM words WHERE name=?');
        foreach ($keys as $key) {
            $word->execute([$key]);
            if (($label=$word->fetchColumn())!==false) return $label;
        }
        if ($raw!=='' && !in_array($raw,$keys,true)) return $raw;
        if ($type==='description') return '';
        if ($slug!=='') return str_replace('-',' ',$slug);
        $this->counts['missingLabels']++;
        return 'Imported '.$type.' '.$id;
    }
    private function category(int $id): string {
        $trail=[];
        while ($id) {
            $row=$this->get('group',$id);
            if (!$row || isset($trail[$id])) {$this->counts['incompleteGroups']++;break;}
            $trail[$id]=$this->label('group',$id,$row['name'],$row['slug']);
            $id=$row['parent'];
        }
        return mb_substr(implode(' / ',array_reverse($trail)),0,120);
    }
    private const HISTORY=[
        'nexus_customers'=>['customer','member_id'],
        'nexus_customer_spend'=>['spend','spend_member_id'],
        'nexus_invoices'=>['invoice','i_id'],
        'nexus_transactions'=>['transaction','t_id'],
        'nexus_purchases'=>['purchase','ps_id'],
        'nexus_donate_goals'=>['goal','d_id'],
        'nexus_donate_logs'=>['donation','dl_id']
    ];
    private static function marked(mixed $v): bool {
        if ($v===null || $v===false || $v===[] || $v===0) return false;
        if (!is_string($v)) return true;
        $v=strtolower(trim($v));
        return !in_array($v,['','0','[]','{}','null','false','a:0:{}'],true) && !preg_match('/^0+\.0+$/D',$v);
    }
    private static function positive(mixed $v): ?int {
        if (is_int($v)) return $v>0?$v:null;
        return is_string($v) && ctype_digit($v) && (int)$v>0 && (string)(int)$v===$v?(int)$v:null;
    }
    private static function date(mixed $v): ?int {
        $date=self::positive($v);
        return $date && $date<=253402300799?$date:null;
    }
    private static function currency(mixed $v): string {
        return is_string($v) && preg_match('/^[a-zA-Z]{3}$/D',$v)?strtoupper($v):'';
    }
    // Preserve source precision, including zero and trailing decimal places.
    // Reject floats, exponents, localized numbers and arithmetic expressions.
    private function amount(mixed $v): ?string {
        if ($v===null || $v==='') return null;
        if ((is_int($v) || is_string($v)) && preg_match('/^-?[0-9]{1,15}(?:\.[0-9]{1,8})?$/D',(string)$v))
            return (string)$v;
        $this->counts['invalidAmounts']++;
        return null;
    }
    private static function magnitude(string $amount): string {
        $parts=explode('.',ltrim($amount,'-'));
        return str_pad($parts[0],15,'0',STR_PAD_LEFT).str_pad($parts[1]??'',8,'0');
    }
    private function refund(array $payment,?string $raw): ?string {
        $status=$payment['status'];
        $full=in_array($status,['rfnd','refunded'],true);
        $partial=in_array($status,['prfd','partially_refunded','part_refunded'],true);
        if (!$full && !$partial && !self::marked($raw)) return null;
        if ($full || $partial) $this->counts[$full?'fullRefunds':'partialRefunds']++;
        // A full reversal uses the entire payment. Partial amounts must be
        // positive, strictly smaller, and in the payment currency.
        if ($full && preg_match('/[1-9]/',$payment['amount'])) return ltrim($payment['amount'],'-');
        if ($partial) {
            $object=self::json($raw);
            if ($object!==null) $raw=($object['currency']??null)===$payment['currency']?($object['amount']??null):null;
            $part=$this->amount($raw);
            if ($part!==null && !str_starts_with($part,'-') && preg_match('/[1-9]/',$part) &&
                strcmp(self::magnitude($part),self::magnitude($payment['amount']))<0) return $part;
        }
        $this->counts['refundsNeedingReview']++;
        return null;
    }
    private function markInvoice(int $id,string $reason): void {
        $this->invoiceMarker->execute([$id,json_encode(['reason'=>$reason],JSON_THROW_ON_ERROR)]);
        ensure($this->invoiceMarker->rowCount()===1,'Duplicate commerce history record.');
    }
    private function address(mixed $email): ?string {
        if (!is_string($email)) return null;
        $email=strtolower(trim($email));
        return filter_var($email,FILTER_VALIDATE_EMAIL)?hash_hmac('sha256',$email,$this->addressKey):null;
    }
    private function historyReader(string $name,array $fields): ?Closure {
        if ($name==='core_members') {
            if (array_diff(['member_id','email'],$fields)) return null;
            $write=$this->stage->prepare('INSERT OR IGNORE INTO accounts(id,address) VALUES(?,?)');
            return function(array $r) use($write) {
                $id=self::positive($r['member_id']);
                if (!$id) return;
                $write->execute([$id,$this->address($r['email'])]);
                ensure($write->rowCount()===1,'Duplicate commerce identity.');
            };
        }
        [$kind,$key]=self::HISTORY[$name];
        ensure(in_array($key,$fields,true),'Unsupported commerce history layout.');
        return function(array $r) use($kind,$key) {
            $id=self::positive($r[$key]);
            if (!$id && in_array($kind,['spend','customer'],true)) {
                $this->counts['skippedCustomers']++;
                return;
            }
            ensure($id!==null,'Invalid commerce history identifier.');
            $this->project($kind,$id,$r);
        };
    }
    private function archive(string $kind,int $id,array $record,int $part=0): void {
        $this->historyWriter->execute([$kind,$id,$part,json_encode($record,JSON_THROW_ON_ERROR)]);
        ensure($this->historyWriter->rowCount()===1,'Duplicate commerce history record.');
    }
    private function project(string $kind,int $id,array $r): void {
        if ($kind==='customer') {
            $this->archive($kind,$id,['source_member'=>$id]);
            return;
        }
        if ($kind==='purchase') {
            $app=strtolower($r['ps_app']??'');
            $type=strtolower($r['ps_type']??'');
            if (self::marked($r['ps_billing_agreement']??null) || self::marked($r['ps_renewals']??null) ||
                self::marked($r['ps_renewal_price']??null) || str_contains($type,'subscr') || str_contains($type,'renew')) {
                $this->counts['excludedRecurringPurchases']++;
                return;
            }
            $product=$app==='nexus' && in_array($type,['package','product'],true)?self::positive($r['ps_item_id']??null):null;
            if (!$product && !($app==='downloads' && $type==='file')) {
                $this->counts['unsupportedPurchases']++;
                return;
            }
            $this->archive($kind,$id,['source_member'=>self::positive($r['ps_member']??null),
                'invoice_id'=>self::positive($r['ps_original_invoice']??$r['ps_invoice']??null),
                'product_id'=>$product,'created'=>self::date($r['ps_start']??null)??0,
                'expires'=>self::date($r['ps_expire']??null),
                'status'=>!empty($r['ps_cancelled'])?'canceled':(!empty($r['ps_active'])?'active':'inactive')]);
            return;
        }
        if ($kind==='goal') {
            $this->archive($kind,$id,['currency'=>self::currency($r['d_currency']??null),
                'title'=>self::text($r['d_name']??$r['d_title']??null,100),
                'amount'=>$this->amount($r['d_goal']??null),'status'=>!empty($r['d_goal_reached'])?'reached':'open']);
            return;
        }
        if ($kind==='donation') {
            // Anonymous gifts cannot be joined back to the donor via an invoice.
            $flags=array_intersect_key($r,['dl_anon'=>true,'dl_anonymous'=>true]);
            $anonymous=!$flags || array_filter($flags,static fn($v)=>$v!=='0');
            $currency=self::currency($r['dl_currency']??null);
            $this->archive($kind,$id,['source_member'=>$anonymous?null:self::positive($r['dl_member']??null),
                'invoice_id'=>$anonymous?null:self::positive($r['dl_invoice']??null),
                'currency'=>$currency,'invalidCurrency'=>$currency==='' && ($r['dl_currency']??'')!=='',
                'goal_id'=>self::positive($r['dl_goal']??null),'created'=>self::date($r['dl_date']??null)??0,
                'amount'=>$this->amount($r['dl_amount']??null),'status'=>$anonymous?'anonymous':'recorded']);
            return;
        }
        if ($kind==='spend') {
            $currency=self::currency($r['spend_currency']??null);
            $amount=$this->amount($r['spend_amount']??null);
            if ($currency==='' || $amount===null) {
                $this->counts['incompleteTotals']++;
                return;
            }
            // The source has a composite member + currency key.
            $part=ord($currency[0])*65536+ord($currency[1])*256+ord($currency[2]);
            $this->archive($kind,$id,['source_member'=>$id,'amount'=>$amount,'currency'=>$currency],$part);
            return;
        }
        $invoice=$kind==='invoice';
        $prefix=$invoice?'i_':'t_';
        $status=strtolower(trim($r[$prefix.'status']??''));
        $settled=$invoice?['paid','rfnd','prfd','refunded','partially_refunded','part_refunded']
            :['paid','okay','completed','settled','rfnd','prfd','refunded','partially_refunded','part_refunded'];
        if (!in_array($status,$settled,true)) {
            if ($invoice) $this->markInvoice($id,'unsettledInvoiceLinks');
            $this->counts['excludedUnsettled']++;
            return;
        }
        $data=['status'=>$status,'source_member'=>self::positive($r[$prefix.'member']??null),
            'currency'=>self::currency($r[$prefix.'currency']??null),'created'=>self::date($r[$prefix.'date']??null)??0,
            'amount'=>$this->amount($r[$invoice?'i_total':'t_amount']??null)];
        if ($data['currency']==='' || $data['amount']===null) {
            if ($invoice) $this->markInvoice($id,'incompleteInvoiceLinks');
            $this->counts['incompleteTotals']++;
            return;
        }
        if (!$invoice) {
            $this->archive($kind,$id,$data+['invoice_id'=>self::positive($r['t_invoice']??null),
                'refunded'=>$this->refund($data,$r['t_partial_refund']??null),'credit'=>$this->amount($r['t_credit']??null)]);
            return;
        }
        $this->markInvoice($id,'missingInvoiceLinks');
        $this->archive($kind,$id,$data+['paid'=>self::date($r['i_paid']??null),
            'tax'=>$this->amount($r['i_tax']??null),'discount'=>$this->amount($r['i_discount']??null)]);
        if (self::marked($r['i_renewal_ids']??null)) {
            $this->counts['excludedRenewalDetails']++;
            return;
        }
        $this->items($id,$r['i_items']??null,$data);
    }

    private function items(int $id,?string $json,array $invoice): void {
        if (!self::marked($json)) return;
        // No PHP deserialization, callbacks, custom fields or raw item blobs.
        $items=self::json($json);
        if (!is_array($items) || count($items)>2000) {
            $this->counts['unreadableItemLists']++;
            return;
        }
        $position=0;
        foreach ($items as $line) {
            $position++;
            $app=$line['app']??$line['itemApp']??null;
            $type=$line['type']??$line['itemType']??null;
            $product=self::positive($line['itemID']??$line['itemId']??$line['item_id']??$line['id']??null);
            if ($app!=='nexus' || !in_array($type,['package','product'],true) || !$product ||
                self::marked($line['renewals']??null) || self::marked($line['renewal']??null) ||
                self::positive($line['renew_units']??null) || self::positive($line['renew_term']??null) ||
                self::marked($line['renew_cost']??null) ||
                self::marked($line['subscription']??null)) {
                $this->counts['excludedItems']++;
                continue;
            }
            $price=$line['price']??$line['cost']??$line['unit_price']??null;
            $currency=self::currency($line['currency']??$invoice['currency']);
            if (is_array($price)) {
                $currency=self::currency($price['currency']??$currency);
                $price=$price['amount']??null;
            }
            $quantity=self::positive($line['quantity']??1);
            if ($currency!==$invoice['currency'] || !$quantity || $quantity>999999999) {
                $this->counts['excludedItems']++;
                continue;
            }
            $this->archive('item',$id,['invoice_id'=>$id,'source_member'=>$invoice['source_member'],
                'product_id'=>$product,'currency'=>$currency,'amount'=>$this->amount($price),
                'quantity'=>$quantity,'created'=>$invoice['created']],$position);
        }
    }

    private function bindMembers(string $version,string $prefix): void {
        $installed=one('SELECT source,version FROM imports');
        if (!$installed) return;
        ensure($installed['source']==='mysql-backup' && $installed['version']===(int)$version,
            'Commerce history requires a matching Invision SQL migration.');
        $digest=setting('mysql_import_digest');
        if ($digest!=='') {
            ensure(hash_equals($digest,$this->inputDigest) && setting('mysql_import_prefix')===$prefix,
                'Use the exact original forum SQL and prefix for commerce history.');
        }
        // Never equate a destination user ID with a source ID. Require the
        // imported mapping and the same unique mailbox in all three places.
        $bind=$this->stage->prepare('UPDATE accounts SET member=? WHERE id=? AND address=?
            AND NOT EXISTS(SELECT 1 FROM accounts x WHERE x.address=? AND x.id<>?)');
        $accounts=query("SELECT u.id,l.source_id,u.email,json_extract(l.original,'$.email') original_email,
            json_extract(l.original,'$.id') original_id FROM legacy l JOIN users u ON u.id=l.local_id
            WHERE l.kind='members' AND u.id>1 AND u.email IS NOT NULL AND NOT EXISTS
            (SELECT 1 FROM legacy x WHERE x.kind='members' AND x.local_id=u.id AND x.source_id<>l.source_id)");
        foreach ($accounts as $r) {
            $address=$this->address($r['email']);
            if ($address && $address===$this->address($r['original_email']) &&
                (string)$r['original_id']===$r['source_id']) {
                $bind->execute([$r['id'],$r['source_id'],$address,$address,$r['source_id']]);
            }
        }
        // Earlier snapshots lack a dump fingerprint. A second source account
        // might have disappeared from a more recent commerce backup.
        if ($digest==='') {
            $clear=$this->stage->prepare('UPDATE accounts SET member=NULL WHERE address=?');
            foreach (query("SELECT lower(trim(json_extract(original,'$.email'))) address FROM legacy
                WHERE kind='members' GROUP BY address HAVING COUNT(*)>1") as $row) {
                if ($address=$this->address($row['address'])) $clear->execute([$address]);
            }
        }
    }

    private function writeHistory(): array {
        $names=[];
        $lookup=$this->stage->prepare('SELECT member FROM accounts WHERE id=?');
        $product=$this->stage->prepare('SELECT product FROM catalog WHERE id=?');
        $query=$this->stage->query("SELECT * FROM archive ORDER BY CASE kind
            WHEN 'invoice' THEN 0 WHEN 'goal' THEN 1 ELSE 2 END,kind,id,part");
        foreach ($query as $row) {
            $kind=$row['kind'];
            $record=json_decode($row['record'],true,8,JSON_THROW_ON_ERROR);
            if (isset($record['product_id'])) {
                $product->execute([$record['product_id']]);
                $local=$product->fetchColumn();
                if (!$local) {
                    $source=$this->get('product',$record['product_id']);
                    $recurring=!empty($source['skip']) || !empty($this->get('flags',$record['product_id'])['skip']);
                    $this->counts[$recurring?'recurringProductLinks':'missingProductLinks']++;
                    $this->counts['excludedProductLinks']++;
                    continue;
                }
                $record['product']=$local;
            }
            if ($kind==='goal') {
                // Resolve translations after staging the whole backup. The archive
                // stores financial fields only, without a copy of the raw title.
                $names[$row['id']]=$this->label('goal',$row['id'],$record['title']);
                unset($record['title']);
            }
            // An explicitly malformed currency is ambiguous. Do not silently
            // count that amount toward a goal in a different currency.
            $invalidCurrency=$record['invalidCurrency']??false;
            unset($record['invalidCurrency']);
            if ($kind==='donation' && !$invalidCurrency && isset($record['goal_id']) && $record['currency']==='') {
                $record['currency']=value("SELECT currency FROM commerce_history WHERE kind='goal' AND source_id=?",
                    [$record['goal_id']])?:'';
            }
            if (isset($record['invoice_id'])) {
                $invoice=one("SELECT currency,source_member FROM commerce_history WHERE kind='invoice' AND source_id=?",
                    [$record['invoice_id']]);
                $reason=match(true) {
                    !$invoice=>$this->get('invoiceState',$record['invoice_id'])['reason']??'missingInvoiceLinks',
                    $invoice['source_member']!==($record['source_member']??null)=>'invoiceMemberConflicts',
                    $invalidCurrency || (!empty($record['currency']) && $invoice['currency']!==$record['currency'])=>'invoiceCurrencyConflicts',
                    default=>null
                };
                if ($reason!==null) {
                    $record['invoice_id']=null;
                    $this->counts[$reason]++;
                    $this->counts['unlinkedInvoices']++;
                } elseif ($kind==='donation') $record['currency']=$invoice['currency'];
            }
            if (isset($record['source_member'])) {
                $lookup->execute([$record['source_member']]);
                $record['member']=$lookup->fetchColumn()?:null;
                $this->counts[$record['member']?'linkedRecords':'unlinkedRecords']++;
            }
            add('commerce_history',['kind'=>$kind,'source_id'=>$row['id'],'part'=>$row['part']]+$record);
            $this->counts['history'][$kind]++;
            $this->counts['historyRecords']++;
        }
        return $names;
    }

    public function run(string $version,string $path,string $prefix,bool $apply,bool $history=false): array {
        ensure(PHP_SAPI==='cli' && !defined('HOSTED_PATH'),'Use a private operator console.',403);
        $this->history=$history;
        $this->withStore=class_exists(InvisionMigration::class,false) && InvisionMigration::joining();
        if ($history) {
            $this->counts+=array_fill_keys(['excludedRecurringPurchases','excludedUnsettled','skippedCustomers',
                'unsupportedPurchases','excludedRenewalDetails','unreadableItemLists','excludedItems','invalidAmounts',
                'fullRefunds','partialRefunds','refundsNeedingReview','recurringProductLinks','missingProductLinks',
                'unsettledInvoiceLinks','incompleteInvoiceLinks','missingInvoiceLinks','invoiceMemberConflicts','invoiceCurrencyConflicts',
                'incompleteTotals','unlinkedInvoices','linkedRecords','unlinkedRecords','excludedProductLinks','historyRecords'],0);
            $this->counts['history']=array_fill_keys([...array_column(self::HISTORY,0),'item'],0);
        }
        $digest=OfflineSource::read($path,fn($file)=>$this->stage($file,$prefix,$version));
        $this->counts['excludedSensitiveTables']=count($this->excludedTables);
        return importModule(function() use ($digest,$apply,$version,$prefix,$history) {
            $existing=setting('commerce_import_digest');
            if ($history) {
                ensure(setting('commerce_history_digest')==='' && !value('SELECT 1 FROM commerce_history'),
                    'Commerce history already imported. Restore a clean backup to repeat this transfer.');
                $this->bindMembers($version,$prefix);
            }
            if ($existing!=='') {
                ensure($history,'Catalog already imported. Use another rehearsal database for a different source.');
                ensure(hash_equals($existing,$digest) && setting('commerce_import_prefix',$prefix)===$prefix,
                    'Use the original catalog backup and prefix to add history.');
            } else {
                ensure(!value('SELECT 1 FROM shop_products WHERE source_id IS NOT NULL'),'Catalog already imported.');
            }
            $now=time();
            $this->stage->exec('CREATE TABLE catalog(id INTEGER PRIMARY KEY,product INTEGER)');
            $map=$this->stage->prepare('INSERT INTO catalog VALUES(?,?)');
            foreach ($this->stage->query("SELECT id,record FROM data WHERE kind='product' ORDER BY id") as $record) {
                $id=$record['id'];
                $data=json_decode($record['record'],true,8,JSON_THROW_ON_ERROR);
                if ($data['skip'] || !empty($this->get('flags',$id)['skip'])) {
                    $this->counts['excludedSubscriptionProducts']++;
                    continue;
                }
                if ($existing!=='') {
                    $local=value('SELECT id FROM shop_products WHERE source_id=? AND source_plan=0',[$id]);
                    if ($local) $map->execute([$id,$local]);
                    continue;
                }
                $prices=$data['prices']?:$this->get('price',$data['price']);
                $local=add('shop_products',['source_id'=>$id,'access'=>'hidden',
                    'name'=>mb_substr($this->label('product',$id,$data['name'],$data['slug']),0,160),
                    'description'=>$this->label('description',$id,$data['description']),'category'=>$this->category($data['group']),
                    'source_prices'=>json_encode($prices,JSON_THROW_ON_ERROR),'currency'=>array_key_first($prices)??'USD',
                    'stock'=>$data['stock'],'created'=>$now,'updated'=>$now]);
                $map->execute([$id,$local]);
                $this->counts['products']++;
                if ($prices) $this->counts['withPriceReferences']++;
            }
            if ($history) {
                $names=$this->writeHistory();
                ensure($this->counts['historyRecords']>0,'No eligible commerce history. Check the source and prefix.');
                $this->counts['donationGoals']=$names?restoreDonationGoals($GLOBALS['db'],$names):0;
                $this->counts['donationRecords']=$this->counts['history']['donation'];
                configure('commerce_history_digest',$this->inputDigest);
            } else ensure($this->counts['products']>0 || $this->counts['excludedSubscriptionProducts']>0,
                'No catalog products found. Check the backup and prefix.');
            if ($existing==='' && $this->counts['products']) {
                configure('commerce_import_digest',$digest);
                configure('commerce_import_prefix',$prefix);
            }
            if ($this->withStore) $this->counts+=$this->restoreStore();
            $event='Imported '.$this->counts['products'].' catalog products';
            if ($this->withStore) $event.=', opened '.$this->counts['publishedProducts'].' products and '.$this->counts['publishedPlans'].' plans';
            if ($history) $event.=' and '.$this->counts['historyRecords'].' private historical records';
            $audit=add('audit',['actor'=>null,'event'=>$event,'created'=>$now]);
            Assurance::event('admin-record',0,$audit,'ok',Assurance::recordDigest('audit',$audit));
            return ['status'=>$apply?'imported privately':'preview only','version'=>$version]+$this->counts;
        },!$apply);
    }
}
