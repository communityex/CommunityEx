<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

require_once __DIR__.'/OfflineSource.php';
require_once __DIR__.'/Import.php';

function commerceImportCommand(array $args): array {
    $apply=end($args)==='--apply';
    if ($apply) array_pop($args);
    ensure(in_array(count($args),[2,3],true) && in_array($args[0],['4','5'],true),
        'Expected commerce-import 4|5 FILE [PREFIX] [--apply].');
    $prefix=$args[2]??'';
    ensure(preg_match('/^[A-Za-z0-9_]{0,64}$/D',$prefix),'Use a simple SQL table prefix.');
    return (new CommerceImporter())->run($args[0],$args[1],$prefix,$apply);
}

// Catalog-only projection. The reader skips every unlisted table, including
// all customer activity. A legacy price is a hint for manual review only.
final class CommerceImporter {
    private PDO $stage;
    private array $counts=['products'=>0,'withPriceReferences'=>0,'possiblePlans'=>0,'missingLabels'=>0,'incompleteGroups'=>0];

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
            $value=trim($row[$currency]??'');
            if (preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,2})0*)?$/D',$value,$m))
                $prices[$currency]=(int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
        }
        return $prices;
    }
    private function stage(string $file,string $prefix,string $version): void {
        $this->stage=new PDO('sqlite:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $this->stage->exec('PRAGMA trusted_schema=OFF;
            CREATE TABLE data(kind TEXT,id INTEGER,record TEXT,PRIMARY KEY(kind,id)) WITHOUT ROWID;
            CREATE TABLE words(name TEXT PRIMARY KEY,lang INTEGER,value TEXT) WITHOUT ROWID');
        $this->stage->beginTransaction();
        $insert=$this->stage->prepare('INSERT OR IGNORE INTO data VALUES(?,?,?)');
        $word=$this->stage->prepare('INSERT INTO words VALUES(?,?,?)
            ON CONFLICT(name) DO UPDATE SET lang=excluded.lang,value=excluded.value WHERE excluded.lang<words.lang');
        (new DumpReader())->read($file,function(string $table,array $fields) use ($prefix,$version,$insert,$word) {
            if ($table===$prefix.'core_applications') {
                return static function(array $row) use ($version) {
                    if (($row['app_directory']??null)==='nexus' && preg_match('/^([45])\./',$row['app_version']??'',$m))
                        ensure($m[1]===$version,'Catalog source version mismatch.');
                };
            }
            if ($table===$prefix.'core_sys_lang_words') {
                return static function(array $row) use ($word) {
                    $key=$row['word_key']??'';
                    if (!preg_match('/^nexus_(?:pgroup_[0-9]+|package(?:_group)?(?:_name|_desc|_description)?_[0-9]+(?:_name|_desc|_description)?)$/D',$key)) return;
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
            return static function(array $r) use ($kind,$key,$insert) {
                $id=self::id($r[$key]);
                ensure($id>0,'Missing catalog source record number.');
                $record=match($kind) {
                    'group'=>['parent'=>self::id($r['pg_parent']??null),'name'=>self::text($r['pg_name']??null,120),
                        'slug'=>self::text($r['pg_seo_name']??null,120)],
                    'price'=>self::prices($r),
                    'flags'=>['plan'=>(int)!empty($r['p_subscription'])],
                    'product'=>['name'=>self::text($r['p_name']??null,160),'slug'=>self::text($r['p_seo_name']??null,160),
                        'description'=>self::text($r['p_desc']??null,20000),'group'=>self::id($r['p_group']??null),
                        'price'=>ctype_digit($r['p_base_price']??'')?self::id($r['p_base_price']):0,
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
    public function run(string $version,string $path,string $prefix,bool $apply): array {
        $digest=OfflineSource::read($path,fn($file)=>$this->stage($file,$prefix,$version));
        return atomic(function() use ($digest,$apply,$version) {
            ensure(setting('commerce_import_digest')==='' && !value('SELECT 1 FROM shop_products WHERE source_id IS NOT NULL'),
                'Catalog already imported. Use another rehearsal database for a different source.');
            $now=time();
            foreach ($this->stage->query("SELECT id,record FROM data WHERE kind='product' ORDER BY id") as $record) {
                $id=$record['id'];
                $data=json_decode($record['record'],true,8,JSON_THROW_ON_ERROR);
                $prices=$this->get('price',$data['price']);
                $plan=$this->get('flags',$id)['plan']??0;
                add('shop_products',['source_id'=>$id,'access'=>'hidden','name'=>mb_substr($this->label('product',$id,$data['name'],$data['slug']),0,160),
                    'description'=>$this->label('description',$id,$data['description']),'category'=>$this->category($data['group']),
                    'source_prices'=>json_encode($prices,JSON_THROW_ON_ERROR),'currency'=>array_key_first($prices)??'USD',
                    'source_plan'=>$plan,'stock'=>$data['stock'],'created'=>$now,'updated'=>$now]);
                $this->counts['products']++;
                if ($prices) $this->counts['withPriceReferences']++;
                if ($plan) $this->counts['possiblePlans']++;
            }
            ensure($this->counts['products']>0,'No catalog products found. Check the backup and prefix.');
            configure('commerce_import_digest',$digest);
            add('audit',['actor'=>null,'event'=>'Imported '.$this->counts['products'].' hidden catalog drafts','created'=>time()]);
            return ['status'=>$apply?'imported privately':'preview only','version'=>$version]+$this->counts;
        },!$apply);
    }
}
