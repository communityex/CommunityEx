<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

require_once __DIR__.'/OfflineSource.php';
require_once __DIR__.'/Import.php';

function blogImportCommand(array $args): array {
    $apply=end($args)==='--apply';
    if ($apply) array_pop($args);
    ensure(in_array(count($args),[2,3],true) && in_array($args[0],['4','5'],true),
        'Expected blog-import 4|5 FILE [PREFIX] [--apply].');
    $prefix=$args[2]??'';
    ensure(preg_match('/^[A-Za-z0-9_]{0,64}$/D',$prefix),'Use a simple SQL table prefix.');
    return (new BlogImporter())->run($args[0],$args[1],$prefix,$apply);
}

// Read data literals with the shared dump reader. Store only the fields needed
// by Blogs in a disposable SQLite file. Tables can arrive in any order.
final class BlogImporter {
    private PDO $stage;
    private array $skipped=[];
    private array $counts=['categories'=>0,'entries'=>0,'comments'=>0,'unmappedAuthors'=>0];

    private static function number(?string $value): int {
        if ($value===null || $value==='') return 0;
        ensure(ctype_digit($value) && (string)(int)$value===$value,'Invalid blog source ID or timestamp.');
        return (int)$value;
    }
    private static function text(?string $value): string {
        ensure(mb_check_encoding($value??'','UTF-8'),'Use a UTF-8 SQL backup.');
        return trim(preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/u',' ',plain($value??'')));
    }
    private function skip(string $reason): void {
        $this->skipped[$reason]=1+($this->skipped[$reason]??0);
    }
    private function project(string $kind,array $r): ?array {
        $id=self::number($r[$kind.'_id']??null);
        ensure($id>0,'Missing blog source record ID.');
        foreach (['deleted','hidden','disabled','queued','is_future','future','is_private','private','club_id','draft'] as $flag) {
            if (!empty($r[$kind.'_'.$flag])) {$this->skip("$kind restricted or unpublished");return null;}
        }
        if ($kind==='blog') {
            $name=self::text($r['blog_name']??$r['blog_title']??'');
            return [$id,0,['name'=>mb_substr($name?:'Imported blog '.$id,0,120),
                'description'=>mb_substr(self::text($r['blog_description']??null),0,2000)]];
        }
        $entry=$kind==='entry';
        $parent=self::number($entry?($r['blog_id']??$r['entry_blog_id']??null):($r['entry_id']??$r['comment_entry_id']??null));
        $created=self::number($r[$kind.'_date']??$r[$kind.'_created']??null);
        $status=strtolower((string)($r[$kind.'_status']??''));
        $approved=$r[$kind.'_approved']??null;
        $published=in_array($status,['published','approved','1'],true);
        if (!$parent || $created>time() || ($status!=='' && !$published) || ($approved!==null && $approved!=='1')
            || (!$published && $approved!=='1' && ($r[$kind.'_queued']??null)!=='0')) {
            $this->skip("$kind without publication evidence");return null;
        }
        $title=$entry?self::text($r['entry_name']??$r['entry_title']??null):'';
        $body=self::text($r[$kind]??$r[$kind.'_content']??$r[$kind.'_body']??$r[$kind.'_text']??null);
        if (($entry && $title==='') || $body==='') {$this->skip("$kind empty text");return null;}
        $anonymous=!empty($r[$kind.'_anonymous']) || !empty($r[$kind.'_is_anon']) || !empty($r[$kind.'_is_anonymous']);
        $author=$anonymous?0:self::number($r[$kind.'_author_id']??$r[$kind.'_member_id']??null);
        return [$id,$parent,['title'=>mb_substr($title,0,180),'body'=>$body,'created'=>$created,'author'=>$author]];
    }
    private function stage(string $file,string $prefix,string $version): void {
        $this->stage=new PDO('sqlite:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $this->stage->exec('PRAGMA trusted_schema=OFF; CREATE TABLE source(kind TEXT,id INTEGER,parent INTEGER,data TEXT,PRIMARY KEY(kind,id)) WITHOUT ROWID');
        $this->stage->beginTransaction();
        $insert=$this->stage->prepare('INSERT OR IGNORE INTO source VALUES(?,?,?,?)');
        (new DumpReader())->read($file,function(string $table,array $fields) use ($prefix,$version,$insert) {
            if ($table===$prefix.'core_applications') {
                return static function(array $r) use ($version) {
                    if (($r['app_directory']??null)==='blog' && preg_match('/^([45])\./',$r['app_version']??'',$match))
                        ensure($match[1]===$version,'Blog source version mismatch.');
                };
            }
            $kind=match($table) {
                $prefix.'blog_blogs'=>'blog',$prefix.'blog_entries'=>'entry',$prefix.'blog_comments'=>'comment',default=>null
            };
            if (!$kind) return null;
            ensure(in_array($kind.'_id',$fields,true),'Unsupported blog source fields.');
            if ($kind!=='blog') ensure(array_intersect([$kind,$kind.'_content',$kind.'_body',$kind.'_text'],$fields)
                && array_intersect([$kind.'_status',$kind.'_approved',$kind.'_queued'],$fields),'Unsupported blog content or status fields.');
            return function(array $r) use ($kind,$insert): void {
                $row=$this->project($kind,$r);
                if (!$row) return;
                [$id,$parent,$data]=$row;
                $insert->execute([$kind,$id,$parent,json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
                ensure($insert->rowCount()===1,'Duplicate blog source record.');
            };
        });
        $this->stage->commit();
    }
    private function copy(): void {
        $source=$this->stage->prepare('SELECT * FROM source WHERE kind=? ORDER BY id');
        foreach (['blog','entry','comment'] as $kind) {
            $source->execute([$kind]);
            foreach ($source as $record) {
                $data=json_decode($record['data'],true,16,JSON_THROW_ON_ERROR);
                $id=$record['id'];
                if ($kind==='blog') {
                    add('blog_categories',$data+['access'=>'admin','locked'=>1,'source_id'=>$id]);
                    $this->counts['categories']++;
                    continue;
                }
                $entry=$kind==='entry';
                $parent=value($entry?'SELECT id FROM blog_categories WHERE source_id=?':'SELECT id FROM blog_entries WHERE source_id=?',[$record['parent']]);
                if (!$parent) {$this->skip("$kind missing or restricted parent");continue;}
                // Never treat a legacy account number as a local identity.
                $author=$data['author']?value("SELECT u.id FROM legacy l JOIN users u ON u.id=l.local_id
                    WHERE l.kind='members' AND l.source_id=? AND u.role='member' AND u.blocked=0",[(string)$data['author']]):false;
                if (!$author) $this->counts['unmappedAuthors']++;
                $base=['source_id'=>$id,'body'=>$data['body'],'author'=>$author?:null,'state'=>'staged',
                    'created'=>$data['created'],'updated'=>$data['created']];
                if ($entry) {
                    add('blog_entries',$base+['category'=>$parent,'title'=>$data['title'],'comments_open'=>0,'published'=>$data['created']?:null]);
                    $this->counts['entries']++;
                } else {
                    add('blog_comments',$base+['entry'=>$parent]);
                    $this->counts['comments']++;
                }
            }
        }
    }
    public function run(string $version,string $path,string $prefix,bool $apply): array {
        $digest=OfflineSource::read($path,fn($file)=>$this->stage($file,$prefix,$version));
        return importModule(function() use ($digest,$version,$apply) {
            ensure(setting('blog_import_digest')==='' && !value('SELECT 1 FROM blog_categories WHERE source_id IS NOT NULL'),
                'Blogs already imported. Use a fresh rehearsal database for another source.');
            $this->copy();
            ensure($this->counts['entries']>0,'No eligible blog entries. Check the backup, publication fields and table prefix.');
            configure('blog_import_digest',$digest);
            add('audit',['actor'=>null,'event'=>'Staged '.$this->counts['entries'].' blog entries for private review','created'=>time()]);
            return ['status'=>$apply?'imported privately':'preview only','version'=>$version,'skipped'=>$this->skipped]+$this->counts;
        },!$apply);
    }
}
