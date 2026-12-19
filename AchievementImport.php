<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

require_once __DIR__.'/OfflineSource.php';

// Deliberately discard rules, recognition text, actor references, artwork and
// unrelated member columns. The private projection is independent of row order.
final class AchievementSource {
    private PDO $stage;
    private bool $recognized=false;

    public function __construct() {
        $this->stage=new PDO('sqlite:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $this->stage->exec('CREATE TABLE ranks(id INTEGER PRIMARY KEY,points INTEGER,title TEXT);
            CREATE TABLE badges(id INTEGER PRIMARY KEY);
            CREATE TABLE members(id INTEGER PRIMARY KEY,points INTEGER);
            CREATE TABLE awards(id INTEGER PRIMARY KEY,member INTEGER,badge INTEGER,issued INTEGER);
            CREATE TABLE words(term TEXT,language INTEGER,label TEXT,PRIMARY KEY(term,language)) WITHOUT ROWID');
    }

    private static function number(?string $raw,int $min=1,int $max=4294967295): int {
        $number=filter_var($raw,FILTER_VALIDATE_INT);
        ensure($number!==false && $number>=$min && $number<=$max,'Invalid achievement source number.');
        return $number;
    }

    private static function text(?string $text,int $length=100): string {
        ensure(mb_check_encoding($text??'','UTF-8'),'Use UTF-8 achievement labels.');
        $label=html_entity_decode(strip_tags($text??''),ENT_QUOTES|ENT_HTML5,'UTF-8');
        $label=preg_replace('/[\p{Cc}\p{Cf}\s]+/u',' ',$label);
        return mb_substr(trim($label),0,$length);
    }

    public function read(string $file,int $version,string $prefix): void {
        $this->stage->beginTransaction();
        $writes=[];
        foreach (['ranks'=>'?,?,?','badges'=>'?','members'=>'?,?','awards'=>'?,?,?,?','words'=>'?,?,?'] as $table=>$values) {
            $writes[$table]=$this->stage->prepare("INSERT OR IGNORE INTO $table VALUES ($values)");
        }
        $put=static function(string $key,array $fields) use($writes): void {
            $writes[$key]->execute($fields);
            ensure($key==='words' || $writes[$key]->rowCount()===1,'Duplicate achievement record in backup.');
        };
        (new DumpReader())->read($file,function(string $table,array $columns) use($prefix,$version,$put) {
            if (!str_starts_with($table,$prefix)) return null;
            $name=substr($table,strlen($prefix));
            if ($name==='core_applications') {
                return static function(array $row) use($version): void {
                    if (($row['app_directory']??'')==='core' && preg_match('/^([45])\./',$row['app_version']??'',$m))
                        ensure((int)$m[1]===$version,'The selected Invision version does not match this backup.');
                };
            }
            if ($name==='core_sys_lang_words') {
                return static function(array $row) use($put): void {
                    $term=strtolower($row['word_key']??'');
                    if (!preg_match('/^(?:core_)?(?:member_)?(?:badges?|ranks?)(?:_title|_name|_desc|_description)?_[0-9]{1,10}(?:_title|_name|_desc|_description)?$/D',$term)) return;
                    $label=self::text($row['word_custom']??'',500)?:self::text($row['word_default']??'',500);
                    if ($label!=='') $put('words',[$term,self::number($row['lang_id']??'0',0),$label]);
                };
            }
            $required=match ($name) {
                'core_member_ranks'=>['id','points'],
                'core_badges'=>['id'],
                'core_member_badges'=>['id','member','badge'],
                'core_members'=>['member_id','achievements_points'],
                default=>null
            };
            if (!$required) return null;
            if ($name==='core_members' && !in_array('achievements_points',$columns,true)) return null;
            ensure(!array_diff($required,$columns),'Unsupported achievement fields. Check the SQL export.');
            $this->recognized=true;
            return static function(array $row) use($name,$put): void {
                if ($name==='core_members') {
                    if ($row['achievements_points']!==null) {
                        $put('members',[self::number($row['member_id']),self::number($row['achievements_points'],-2147483648,2147483647)]);
                    }
                    return;
                }
                $id=self::number($row['id']);
                if ($name==='core_member_ranks') {
                    $put('ranks',[$id,self::number($row['points'],0,2147483647),self::text($row['title']??'')]);
                } elseif ($name==='core_badges') {
                    $put('badges',[$id]);
                } elseif ($name==='core_member_badges') {
                    $put('awards',[$id,self::number($row['member'],0),self::number($row['badge'],0),self::number($row['datetime']??'0',0)]);
                }
            };
        });
        ensure($this->recognized,'No supported achievement tables. Check the version and prefix.');
        $this->stage->commit();
    }

    private function label(string $kind,int $id,bool $description=false): string {
        $terms=[];
        foreach (['core_','core_member_','member_',''] as $base) {
            foreach ([$kind,$kind.'s'] as $key) {
                $stem=$base.$key;
                if (!$description) $terms[]=$stem.'_'.$id;
                foreach ($description?['desc','description']:['title','name'] as $type) {
                    $terms[]=$stem.'_'.$type.'_'.$id;
                    $terms[]=$stem.'_'.$id.'_'.$type;
                }
            }
        }
        $query=$this->stage->prepare('SELECT label FROM words WHERE term IN ('.
            implode(',',array_fill(0,count($terms),'?')).') ORDER BY language,term LIMIT 1');
        $query->execute($terms);
        return mb_substr((string)$query->fetchColumn(),0,$description?500:100);
    }

    public function apply(): array {
        global $db;
        $counts=['ranks'=>0,'badges'=>0,'member_totals'=>0,'awards'=>0,'unmapped_members'=>0,'unmapped_badges'=>0,'already_staged'=>0];
        $mapping=$db->prepare("SELECT u.id FROM legacy l JOIN users u ON u.id=l.local_id
            WHERE l.kind='members' AND l.source_id=? AND u.id<>1");
        $insertPoints=$db->prepare('INSERT INTO achievement_legacy_points(recipient,points,source_id) VALUES(?,?,?) ON CONFLICT DO NOTHING');
        $insertAward=$db->prepare('INSERT INTO achievement_legacy_awards(source_id,recipient,badge,issued) VALUES(?,?,?,?) ON CONFLICT DO NOTHING');
        foreach ($this->stage->query('SELECT * FROM ranks ORDER BY id') as $row) {
            $source=$row['id'];
            $title=$this->label('rank',$source)?:($row['title']?:'Imported rank '.$source);
            $saved=query('INSERT INTO achievement_ranks(source_id,title,points) VALUES(?,?,?) ON CONFLICT(source_id) DO NOTHING',
                [$source,$title,$row['points']]);
            $counts[$saved->rowCount()?'ranks':'already_staged']++;
        }
        foreach ($this->stage->query('SELECT id FROM badges ORDER BY id') as $row) {
            $source=$row['id'];
            $saved=query('INSERT INTO achievement_badges(source_id,title,description) VALUES(?,?,?) ON CONFLICT(source_id) DO NOTHING',
                [$source,$this->label('badge',$source)?:'Imported badge '.$source,$this->label('badge',$source,true)]);
            $counts[$saved->rowCount()?'badges':'already_staged']++;
        }
        $badges=array_column(rows('SELECT source_id,id FROM achievement_badges WHERE source_id IS NOT NULL'),'id','source_id');
        foreach (['members','awards'] as $table) {
            foreach ($this->stage->query("SELECT * FROM $table ORDER BY id") as $row) {
                $mapping->execute([(string)($row['member']??$row['id'])]);
                $recipient=$mapping->fetchColumn();
                if (!$recipient) { $counts['unmapped_members']++;continue; }
                if ($table==='members') {
                    $insertPoints->execute([$recipient,$row['points'],$row['id']]);
                    $counts[$insertPoints->rowCount()?'member_totals':'already_staged']++;
                } else {
                    if (!isset($badges[$row['badge']])) { $counts['unmapped_badges']++;continue; }
                    $insertAward->execute([$row['id'],$recipient,$badges[$row['badge']],$row['issued']]);
                    $counts[$insertAward->rowCount()?'awards':'already_staged']++;
                }
            }
        }
        return $counts;
    }
}

function importAchievements(int $version,string $file,string $prefix='',bool $apply=false): array {
    ensure(in_array($version,[4,5],true) && preg_match('/^[a-zA-Z0-9_]{0,64}$/D',$prefix),'Use version 4 or 5 and a valid table prefix.');
    $source=new AchievementSource();
    OfflineSource::read($file,static fn($path)=>$source->read($path,$version,$prefix));
    return importModule(static function() use($source,$apply,$version): array {
        $counts=$source->apply();
        if ($apply && array_sum(array_intersect_key($counts,array_flip(['ranks','badges','member_totals','awards'])))) {
            add('audit',['actor'=>null,'event'=>"Staged private achievement records from version $version",'created'=>time()]);
        }
        return ['status'=>$apply?'applied':'preview']+$counts;
    },!$apply);
}
