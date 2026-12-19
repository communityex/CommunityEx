<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

require_once __DIR__.'/Import.php';
require_once __DIR__.'/ContentImport.php';
require_once __DIR__.'/OfflineSource.php';

function cmsImportCommand(array $args): array {
    $apply=end($args)==='--apply';
    if ($apply) array_pop($args);
    ensure(in_array(count($args),[2,3],true) && in_array($args[0],['4','5'],true),
        'Expected cms-import 4|5 FILE [PREFIX] [--apply].');
    $prefix=$args[2]??'';
    ensure(preg_match('/^[A-Za-z0-9_]{0,64}$/D',$prefix),'Use a simple SQL table prefix.');
    return (new CmsImporter())->run($args[0],$args[1],$prefix,$apply);
}

// Read definitions first. A column called field_10 has no meaning until the
// matching database definition establishes both its owner and its field type.
final class CmsImporter {
    private PDO $stage;
    private array $databases=[];
    private array $fields=[];
    private array $labels=[];
    private array $skipped=[];
    private array $counts=['sourceRecords'=>0,'records'=>0,'drafts'=>0,'tags'=>0,'additionalFields'=>0,'omittedValues'=>0];

    private function skip(string $why): void {
        $this->skipped[$why]=1+($this->skipped[$why]??0);
    }
    private static function prose(?string $raw): string {
        ensure(mb_check_encoding($raw??'','UTF-8'),'Use a UTF-8 CMS backup.');
        $text=ContentProjection::prose($raw);
        return trim(preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/u',' ',$text));
    }
    private static function label(?string $raw,int $length=120): string {
        return mb_substr(preg_replace('/\s+/u',' ',self::prose($raw)),0,$length);
    }
    private static function sensitive(string $label): bool {
        return (bool)preg_match('/(?:password|passphrase|secret|access.?key|api.?key|token|credential|email|e-mail|private|address|phone|ip.?address|payment|billing|account.?number|javascript|template|php.?code)/iu',$label);
    }
    private static function date(?string $raw): int {
        if ($raw===null || $raw==='' || $raw==='0') return 0;
        $n=ContentProjection::id($raw);
        ensure($n>0,'Invalid CMS record date.');
        return $n;
    }
    private function definitions(string $file,string $prefix,string $version): void {
        $tag=$this->stage->prepare('INSERT OR IGNORE INTO tags VALUES(?,?,?)');
        (new DumpReader())->read($file,function(string $table) use($prefix,$version,$tag) {
            if ($table===$prefix.'core_applications') {
                return static function(array $row) use($version) {
                    if (($row['app_directory']??'')==='cms' && preg_match('/^([45])\./',$row['app_version']??'',$m))
                        ensure($m[1]===$version,'CMS source version mismatch.');
                };
            }
            if ($table===$prefix.'cms_databases') return function(array $row) {
                $id=ContentProjection::id($row['database_id']??null);
                ensure($id && !isset($this->databases[$id]),'Invalid or duplicate CMS database ID.');
                $this->databases[$id]=['title'=>$row['database_field_title']??'','body'=>$row['database_field_content']??''];
            };
            if ($table===$prefix.'cms_database_fields') return function(array $row) {
                $db=ContentProjection::id($row['field_database_id']??null);
                $id=ContentProjection::id($row['field_id']??null);
                $type=strtolower(trim($row['field_type']??''));
                if (!$db || !$id || !in_array($type,['text','editor'],true)) return;
                ensure(!isset($this->fields[$db][$id]),'Duplicate CMS field definition.');
                $this->fields[$db][$id]=['id'=>$id,'key'=>self::label($row['field_key']??null),
                    'type'=>$type,'position'=>(int)($row['field_position']??0),'editable'=>($row['field_user_editable']??'0')==='1'];
            };
            if ($table===$prefix.'core_sys_lang_words') return function(array $row) {
                if (!preg_match('/^content_field_([1-9][0-9]*)$/D',$row['word_key']??'',$m)) return;
                $lang=ContentProjection::id($row['lang_id']??null);
                $label=self::label(($row['word_custom']??'')!==''?$row['word_custom']:($row['word_default']??null));
                if ($label!=='' && $lang<($this->labels[$m[1]]['lang']??PHP_INT_MAX))
                    $this->labels[$m[1]]=compact('lang','label');
            };
            if ($table===$prefix.'core_tags') return static function(array $row) use ($tag) {
                if (($row['tag_meta_app']??'')!=='cms' || !preg_match('/^(?:records?|database)_?([1-9][0-9]*)$/D',$row['tag_meta_area']??'',$m)) return;
                $id=ContentProjection::id($row['tag_meta_id']??null);
                $value=self::label($row['tag_text']??null);
                if ($id && $value!=='') $tag->execute([$m[1],$id,$value]);
            };
            return null;
        });
        ensure($this->databases,'No CMS database definitions. Check the backup and prefix.');
    }

    private function columns(int $db): array {
        $out=[];
        foreach ($this->fields[$db]??[] as $id=>$field) {
            $label=$this->labels[$id]['label']??str_replace('_',' ',$field['key']);
            if (self::sensitive($field['key'].' '.$label)) continue;
            $role='extra';
            $names=[(string)$id,'field_'.$id,'content_field_'.$id];
            if ($field['key']!=='') $names[]=$field['key'];
            foreach ($this->databases[$db] as $key=>$name) if (in_array($name,$names,true)) {$role=$key;break;}
            if ($role==='extra' && !$field['editable']) continue;
            $out[$id]=['role'=>$role,'label'=>$label?:'Field '.$id,'position'=>$field['position'],'type'=>$field['type']];
        }
        uasort($out,static fn($a,$b)=>$a['position']<=>$b['position']);
        return $out;
    }
    private function record(array $row,array $fields,int $db): ?array {
        $this->counts['sourceRecords']++;
        $id=ContentProjection::id($row['primary_id_field']??null);
        ensure($id>0,'Invalid custom record ID.');
        if (($row['record_approved']??null)!=='1' || !empty($row['record_hidden']) || !empty($row['record_deleted'])
            || !empty($row['record_future_date']) || !empty($row['record_is_future']) ||
            self::date($row['record_publish_date']??null)>time()) {
            $this->skip('unapproved, hidden or scheduled');return null;
        }
        $expiry=self::date($row['record_expiry_date']??null);
        if ($expiry && $expiry<=time()) {$this->skip('expired');return null;}
        if (!$fields) {$this->skip('no supported fields');return null;}
        $title=$body='';
        $extras=$metadata=[];
        foreach ($fields as $field=>$details) {
            $raw=$row['field_'.$field]??null;
            if ($raw===null || trim($raw)==='') continue;
            $value=self::prose($raw);
            if ($value==='') {$this->counts['omittedValues']++;continue;}
            $metadata[]=['id'=>$field,'label'=>$details['label'],'role'=>$details['role'],'type'=>$details['type']];
            if ($details['role']==='title') $title=mb_substr(preg_replace('/\s+/u',' ',$value),0,180);
            elseif ($details['role']==='body') $body=$value;
            else $extras[]='## '.$details['label']."\n".$value;
        }
        $body=trim(implode("\n\n",[$body,...$extras]));
        if ($body==='') {$this->skip('no eligible prose');return null;}
        $this->counts['additionalFields']+=count($extras);
        if ($title==='') $title="Imported article $db-$id";
        $slug='';
        foreach (['record_static_furl','record_dynamic_furl'] as $key) {
            $candidate=trim($row[$key]??'');
            if (preg_match('/^[a-z0-9_-]{1,90}$/iD',$candidate)) {$slug=siteSlug($candidate);break;}
        }
        $slug=$slug?:trim(substr(siteSlug($title),0,90),'-')?:"article-$db-$id";
        $source=['database'=>$db,'record'=>$id,'category'=>ContentProjection::id($row['category_id']??null),
            'saved'=>self::date($row['record_saved']??null),'updated'=>self::date($row['record_updated']??null),
            'locked'=>!empty($row['record_locked']),'featured'=>!empty($row['record_featured']),'fields'=>$metadata];
        return [$db,$id,$title,$slug,$body,json_encode($source,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)];
    }
    private function stage(string $file,string $prefix,string $version): void {
        $this->stage=new PDO('sqlite:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $this->stage->exec('PRAGMA trusted_schema=OFF;
            CREATE TABLE records(db INTEGER,id INTEGER,title TEXT,slug TEXT,body TEXT,source TEXT,PRIMARY KEY(db,id)) WITHOUT ROWID;
            CREATE TABLE tags(db INTEGER,id INTEGER,tag TEXT,PRIMARY KEY(db,id,tag)) WITHOUT ROWID');
        $this->stage->beginTransaction();
        $this->definitions($file,$prefix,$version);
        $insert=$this->stage->prepare('INSERT OR IGNORE INTO records VALUES(?,?,?,?,?,?)');
        (new DumpReader())->read($file,function(string $table,array $columns) use ($prefix,$insert) {
            if (!preg_match('/^'.$prefix.'cms_custom_database_([1-9][0-9]*)$/D',$table,$m)) return null;
            $db=ContentProjection::id($m[1]);
            if (!isset($this->databases[$db])) return null;
            ensure(!array_diff(['primary_id_field','record_approved'],$columns),'Unsupported CMS record identity or approval fields.');
            $fields=$this->columns($db);
            return function(array $row) use($fields,$db,$insert) {
                $data=$this->record($row,$fields,$db);
                if (!$data) return;
                $insert->execute($data);
                ensure($insert->rowCount()===1,'Duplicate CMS record in the backup.');
            };
        });
        $this->stage->commit();
    }

    // Keep large articles editable by splitting at paragraph boundaries when
    // possible. Each continuation remains a separate administrator draft.
    private static function parts(string $body): Generator {
        $length=mb_strlen($body);
        for ($start=0;$start<$length;$start+=$size) {
            $part=mb_substr($body,$start,250000);
            $size=mb_strlen($part);
            if ($start+$size<$length && ($cut=mb_strrpos($part,"\n\n"))!==false && $cut>125000) {
                $size=$cut+2;
                $part=mb_substr($part,0,$size);
            }
            yield $part;
        }
    }

    public function run(string $version,string $path,string $prefix,bool $apply): array {
        $digest=OfflineSource::read($path,fn($file)=>$this->stage($file,$prefix,$version));
        return importModule(function() use ($version,$digest,$apply) {
            ensure(setting('cms_import_digest')==='' && !value("SELECT 1 FROM legacy WHERE kind='cms-records' LIMIT 1"),
                'CMS records already imported. Restore the pre-import copy before retrying.');
            $tags=$this->stage->prepare('SELECT tag FROM tags WHERE db=? AND id=? ORDER BY tag');
            foreach ($this->stage->query('SELECT * FROM records ORDER BY db,id') as $row) {
                $pages=[];
                foreach (self::parts($row['body']) as $i=>$body) {
                    $suffix=$i?' (part '.($i+1).')':'';
                    $title=mb_substr($row['title'],0,180-mb_strlen($suffix)).$suffix;
                    $base=$row['slug'].($i?'-part-'.($i+1):'');
                    $slug=$base;
                    for ($n=2;value('SELECT 1 FROM site_pages WHERE slug=?',[$slug]);$n++)
                        $slug=substr($base,0,95).'-'.$n;
                    $pages[]=stagePage(['id'=>$row['id'],'title'=>$title,'slug'=>$slug,'body'=>$body]);
                    $this->counts['drafts']++;
                }
                $tags->execute([$row['db'],$row['id']]);
                $source=json_decode($row['source'],true,12,JSON_THROW_ON_ERROR);
                $source['tags']=$tags->fetchAll(PDO::FETCH_COLUMN);
                $source['pages']=$pages;
                $this->counts['tags']+=count($source['tags']);
                add('legacy',['kind'=>'cms-records','source_id'=>$row['db'].':'.$row['id'],'local_id'=>$pages[0],
                    'original'=>json_encode($source,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
                $this->counts['records']++;
            }
            if ($apply) {
                ensure($this->counts['drafts']>0,'No eligible CMS drafts. Review the preview report and field definitions.');
                configure('cms_import_digest',$digest);
                add('audit',['actor'=>null,'event'=>'Staged '.$this->counts['drafts'].' private CMS drafts','created'=>time()]);
            }
            return ['status'=>$apply?'imported privately':'preview only','version'=>$version,'skipped'=>$this->skipped]+$this->counts;
        },!$apply);
    }
}
