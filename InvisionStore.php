<?php
declare(strict_types=1);

/** Only a complete migration may expose catalog entries. The standalone
 * commerce archive stays private. Never stage gateway settings or agreements. */
trait InvisionStore {
    private bool $withStore=false;
    private bool $storeApplication=false;
    private array $storeOptions=[];
    private array $storeMethods=[];

    public function readStore(string $file,string $prefix,string $version): void {
        ensure(PHP_SAPI==='cli' && !defined('HOSTED_PATH') && in_array($version,['4','5'],true)
            && preg_match('/^[A-Za-z0-9_]{0,64}$/D',$prefix) && !isset($this->stage),'Invalid store source.',409);
        $this->withStore=true;
        OfflineSource::read($file,fn($path)=>$this->stage($path,$prefix,$version));
    }

    private function storeOption(array $r): void {
        $key=$r['conf_key']??'';
        if (!in_array($key,['nexus_store_access','nexus_store_online','nexus_currency'],true)) return;
        $v=$r['conf_value']??'';
        if ($v==='') $v=$r['conf_default']??'';
        $this->storeOptions[$key]=array_key_exists($key,$this->storeOptions)?null:$v;
    }

    // A public recurring offer is a price and a cadence. Never infer either
    // from the product name or copy an existing customer's renewal terms.
    private static function offer(array $r): array {
        if (($r['p_store']??'')!=='1' || ($r['p_type']??'')!=='product' || ($r['p_member_groups']??'')!=='*'
            || ($r['p_tax']??'')!=='0' || !array_key_exists('p_renew_options',$r)
            || !preg_match('/^(?:-1|0|[1-9][0-9]{0,8})$/D',$r['p_stock']??'')
            || !preg_match('/^(?:\*|,?[1-9][0-9]*(?:,[1-9][0-9]*)*,?)$/D',$r['p_methods']??'')
            || self::marked($r['p_subscription']??null)) return [];
        $data=['methods'=>$r['p_methods'],'position'=>(int)($r['p_position']??0),
            'stock'=>$r['p_stock']==='-1'?null:(int)$r['p_stock']];
        if (!self::marked($r['p_renew_options'])) return $data;
        $rates=self::json($r['p_renew_options']);
        if (!is_array($rates) || count($rates)!==1 || !is_array($rates[0]??null) || $r['p_stock']!=='-1') return [];
        $rate=$rates[0];
        $unit=match($rate['unit']??'') {'m','month'=>'month','y','year'=>'year',default=>''};
        $term=self::positive($rate['term']??null);
        if (!$unit || !$term || $term>($unit==='year'?3:36) || !is_array($rate['cost']??null)
            || !in_array($rate['add']??false,[0,false,'0'],true)) return [];
        return $data+['cadence'=>$unit,'interval_count'=>$term,'renew'=>self::prices($rate['cost'])];
    }

    private function storeCurrency(): string {
        $raw=$this->storeOptions['nexus_currency']??'';
        if (in_array($raw,['USD','EUR','GBP'],true)) return $raw;
        $available=self::json($raw)??[];
        $currency=array_key_first($available);
        return in_array($currency,['USD','EUR','GBP'],true)?$currency:'';
    }

    private function storeGateways(string $methods): array {
        $allowed=$methods==='*'?$this->storeMethods:
            array_intersect_key($this->storeMethods,array_flip(explode(',',trim($methods,','))));
        return array_values(array_unique(array_filter($allowed)));
    }

    /** Reuses the same staged, allowlisted projection when completing a
     * previous private catalog import. Runs inside the caller's transaction. */
    public function restoreStore(): array {
        global $db;
        ensure($this->withStore && $db->inTransaction() && PHP_SAPI==='cli','A staged catalog and import transaction are required.',409);
        $counts=['publishedProducts'=>0,'publishedPlans'=>0];
        $currency=$this->storeCurrency();
        $guest=json_decode((string)value("SELECT original FROM legacy WHERE kind='groups' AND source_id='2'"),true);
        if (!$this->storeApplication || !$currency || ($guest['original']['g_view_board']??'')!=='1'
            || ($this->storeOptions['nexus_store_online']??'')!=='1'
            || !in_array($this->storeOptions['nexus_store_access']??null,['','*'],true)
            || setting('invision_store')!=='' || setting('commerce_access')!=='' || setting('billing_enabled')!==''
            || value("SELECT 1 FROM shop_products WHERE access<>'hidden' OR source_id IS NULL OR revision<>1 LIMIT 1")
            || value('SELECT 1 FROM billing_plans LIMIT 1') || value('SELECT 1 FROM shop_orders LIMIT 1')
            || value('SELECT 1 FROM donation_settings WHERE enabled=1 OR revision<>1')) return $counts;

        $catalog=[];
        foreach ($this->stage->query("SELECT id,record FROM data WHERE kind='product' ORDER BY id") as $entry) {
            $id=(int)$entry['id'];
            $data=json_decode($entry['record'],true,10,JSON_THROW_ON_ERROR);
            $offer=$data['offer']??[];
            if (!$offer || !empty($this->get('flags',$id)['skip'])) continue;
            $category=$data['group'];
            if (empty($this->get('group',$category)['root'])) continue;
            $methods=$this->storeGateways($offer['methods']);
            $prices=$data['prices']?:$this->get('price',$data['price']);
            $amount=$prices[$currency]??0;
            if (!$methods || $amount<($currency==='GBP'?30:50) || $amount>99999999) continue;
            $name=$this->label('product',$id,$data['name'],$data['slug']);
            $desc=$this->label('description',$id,$data['description']);
            if (preg_match('/^Imported product \d+$|[\p{C}]/u',$name) || mb_strlen($name)>160) continue;
            $listing=['category'=>$category,'position'=>$offer['position'],'prices'=>$prices,'gateways'=>$methods];
            if (isset($offer['cadence'])) {
                if (!in_array('Stripe',$methods,true) || mb_strlen($name)>100 || mb_strlen($desc)>1200
                    || $offer['renew']!=$prices) continue;
                // A group may contain only renewals, with no product to supply its label.
                $listing['category_label']=$this->category($category);
                $now=time();
                $listing['plan']=add('billing_plans',compact('name','currency')+['price'=>$amount,'description'=>$desc,
                    'active'=>1,'cadence'=>$offer['cadence'],'interval_count'=>$offer['interval_count'],'created'=>$now,'updated'=>$now]);
                $counts['publishedPlans']++;
            } else {
                $p=one('SELECT * FROM shop_products WHERE source_id=? AND source_plan=0',[$id]);
                if (!$p || $p['price']!==null || $p['name']!==$name || $p['description']!==$desc
                    || json_decode($p['source_prices']??'',true)!==$prices) continue;
                $listing['product']=(int)$p['id'];
                ensure(query("UPDATE shop_products SET access='public',currency=?,price=?,stock=?
                    WHERE id=? AND access='hidden' AND price IS NULL AND revision=1",
                    [$currency,$amount,$offer['stock'],$p['id']])->rowCount()===1,'A store draft changed.',409);
                $counts['publishedProducts']++;
            }
            $catalog[$id]=$listing;
        }
        if ($catalog) {
            configure('invision_store',json_encode($catalog,JSON_THROW_ON_ERROR));
            configure('commerce_access','public');
            if ($counts['publishedPlans']) configure('billing_enabled','1');
        }
        return $counts;
    }
}
