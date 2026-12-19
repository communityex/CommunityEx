<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/OfflineSource.php';

function statusSourceNumber(mixed $value): int {
    if (!is_string($value) || !ctype_digit($value) || strlen($value)>10) return 0;
    return (int)$value;
}

// Strip markup, including embedded scripts and styles. No source profile links,
// attachments or remote images are fetched. The destination renders plain text.
function statusSourceBody(?string $value): string {
    $text=$value??'';
    ensure(mb_check_encoding($text,'UTF-8'),'Use UTF-8 member update text.');
    $text=preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is','',$text);
    $text=preg_replace('~<(?:br\b[^>]*|/p|/div|/li|/blockquote|/tr)\s*>~i',"\n",$text??'');
    $text=html_entity_decode(strip_tags($text??''),ENT_QUOTES|ENT_HTML5,'UTF-8');
    return trim(preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/u',' ',$text)??'');
}

function importStatuses(int $version,string $file,string $prefix='',bool $apply=false): array {
    global $db;
    ensure(in_array($version,[4,5],true) && preg_match('/^[A-Za-z0-9_]{0,64}$/D',$prefix),'Choose a valid version and prefix.');
    $source=new PDO('sqlite:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $source->exec('CREATE TABLE items(reply INTEGER,source INTEGER,parent INTEGER,author INTEGER,created INTEGER,body TEXT,locked INTEGER,
        PRIMARY KEY(reply,source)) WITHOUT ROWID');
    $insert=$source->prepare('INSERT OR IGNORE INTO items VALUES(?,?,?,?,?,?,?)');
    $counts=['updates'=>0,'replies'=>0,'not_approved'=>0,'invalid'=>0,'unmapped_members'=>0,
        'unmapped_parents'=>0,'already_staged'=>0];
    $recognized=false;
    $source->beginTransaction();
    OfflineSource::read($file,static function(string $path) use($prefix,$version,$insert,&$counts,&$recognized): void {
        (new DumpReader())->read($path,static function(string $table,array $columns) use($prefix,$version,$insert,&$counts,&$recognized) {
            if ($table===$prefix.'core_applications') {
                return static function(array $row) use($version): void {
                    if (($row['app_directory']??'')==='core' && preg_match('/^([45])\./',$row['app_version']??'',$m))
                        ensure((int)$m[1]===$version,'The selected Invision version does not match this backup.');
                };
            }
            $reply=$table===$prefix.'core_member_status_replies';
            if (!$reply && $table!==$prefix.'core_member_status_updates') return null;
            $required=$reply?['reply_id','reply_status_id','reply_member_id','reply_date','reply_content','reply_approved']:
                ['status_id','status_member_id','status_date','status_content','status_is_locked','status_author_id','status_approved'];
            ensure(!array_diff($required,$columns),'Unsupported member update fields. Include approval and authorship columns.');
            if (!$reply) $recognized=true;
            return static function(array $row) use($reply,$insert,&$counts): void {
                $base=$reply?'reply_':'status_';
                if (($row[$base.'approved']??null)!=='1') {$counts['not_approved']++;return;}
                $id=statusSourceNumber($row[$base.'id']);
                $parent=statusSourceNumber($row[$reply?'reply_status_id':'status_member_id']);
                $author=statusSourceNumber($row[$reply?'reply_member_id':'status_author_id']);
                $created=statusSourceNumber($row[$base.'date']);
                $body=statusSourceBody($row[$base.'content']);
                if (!$id || !$parent || !$author || !$created || $created>time() || $body==='' || mb_strlen($body)>50000) {
                    $counts['invalid']++;return;
                }
                $locked=!$reply && $row['status_is_locked']!=='0';
                $insert->execute([(int)$reply,$id,$parent,$author,$created,$body,(int)$locked]);
                ensure($insert->rowCount()===1,'Duplicate member update or reply in the SQL backup.');
            };
        });
    });
    ensure($recognized,'No supported member updates table. Check the SQL export and prefix.');
    $source->commit();

    // Resolve source IDs only through explicit member mappings. Process replies
    // last and require the approved parent from this same source projection.
    return importModule(static function() use($db,$source,$apply,$counts,$version): array {
        $lookup=$db->prepare("SELECT u.id FROM legacy l JOIN users u ON u.id=l.local_id WHERE l.kind='members' AND l.source_id=? AND u.id<>1");
        $resolve=static function(int $id) use($lookup): int {
            $lookup->execute([(string)$id]);
            return (int)$lookup->fetchColumn();
        };
        $update=$db->prepare('INSERT INTO status_updates(source_id,profile,author,created,updated,body,locked)
            VALUES(?,?,?,?,?,?,?) ON CONFLICT(source_id) DO NOTHING');
        $reply=$db->prepare('INSERT INTO status_replies(source_id,parent,author,created,updated,body)
            VALUES(?,?,?,?,?,?) ON CONFLICT(source_id) DO NOTHING');
        $parents=[];
        foreach ($source->query('SELECT * FROM items ORDER BY reply,source') as $item) {
            $author=$resolve($item['author']);
            $parent=$item['reply']?($parents[$item['parent']]??0):$resolve($item['parent']);
            if ($item['reply'] && !$parent) {$counts['unmapped_parents']++;continue;}
            if (!$author || !$parent) {$counts['unmapped_members']++;continue;}
            $params=[$item['source'],$parent,$author,$item['created'],$item['created'],$item['body']];
            if ($item['reply']) {
                $reply->execute($params);
                $counts[$reply->rowCount()?'replies':'already_staged']++;
            } else {
                $update->execute([...$params,$item['locked']]);
                $counts[$update->rowCount()?'updates':'already_staged']++;
                $match=value('SELECT id FROM status_updates WHERE source_id=? AND author=? AND profile=?',[$item['source'],$author,$parent]);
                ensure($match,'Source update mapping changed. Review the previous import before continuing.');
                $parents[$item['source']]=$match;
            }
        }
        if ($apply && ($counts['updates'] || $counts['replies'])) {
            add('audit',['actor'=>null,'event'=>"Staged private member update drafts from version $version",'created'=>time()]);
        }
        return ['status'=>$apply?'applied':'preview']+$counts;
    },!$apply);
}
