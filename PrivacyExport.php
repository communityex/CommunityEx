<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Privacy.php';

// The CLI accepts only a case number. Neither an arbitrary account number nor
// a caller-supplied destination is a substitute for a verified privacy case.
function privacyExport(int $case): array {
    return PrivacyExport::prepare($case);
}

final class PrivacyExport {
    private static function eligible(int $case): array {
        $record=one('SELECT c.id,c.user,c.kind,c.status,c.revision,c.verified,c.verified_version,
            u.version,u.blocked,u.role FROM privacy_cases c JOIN users u ON u.id=c.user WHERE c.id=?',[$case]);
        ensure($record && $record['status']==='review' && in_array($record['kind'],['access','export'],true)
            && privacyVerified($record),'A current verified access or export request under review is required.',403);
        return $record;
    }

    private static function directory(): string {
        clearstatcache(true);
        $path=dataDir();
        $root=@realpath($path);
        $server=isServerDb($GLOBALS['db']);
        $main=$server?null:one("SELECT file FROM pragma_database_list WHERE name='main'");
        ensure($root && is_dir($root) && dirname($root)!==$root && !is_link($path) &&
            nativePathKey($path)===nativePathKey($root) && !str_starts_with(nativePathKey($root),nativePathKey(__DIR__.'/public')) &&
            ($server?DatabaseConfig::matches($root):(!is_link($root.'/community.sqlite') && $main && nativePathKey($main['file'])===nativePathKey($root.'/community.sqlite'))),
            'Use the private installation database and an absolute data directory.');
        $folder=$root.DIRECTORY_SEPARATOR.'exports';
        if (!is_dir($folder)) ensure(@mkdir($folder,0700),'Cannot create the private export directory.');
        clearstatcache(true);
        $resolved=@realpath($folder);
        ensure($resolved && !is_link($folder) && nativePathKey($resolved)===nativePathKey($folder) &&
            is_dir($resolved),'The private export directory is unavailable.');
        if (PHP_OS_FAMILY!=='Windows') {
            $stat=@stat($resolved);
            ensure($stat && ($stat['mode'] & 0077)===0 &&
                (!function_exists('posix_geteuid') || $stat['uid']===posix_geteuid()),
                'The export directory must be private to the operator.');
        }
        return $resolved.DIRECTORY_SEPARATOR;
    }

    // Positive field lists prevent new schema columns from entering exports by
    // accident. No thread subjects, other participants, credentials, file paths,
    // provider credentials, private staff notes, or imported raw records are queried.
    private static function sections(array $case): array {
        $allowed=accessible(['id'=>$case['user'],'role'=>$case['role']]);
        $boards=implode(',',array_map('intval',array_keys($allowed)))?:'0';
        $collections=collectionsFor(['id'=>$case['user'],'role'=>$case['role']]);
        $downloads=implode(',',array_map('intval',array_keys($collections)))?:'0';
        $topics="t.hidden=0 AND t.board IN ($boards)";
        $posts="p.author=:uid AND p.hidden=0 AND $topics";
        $edits=isServerDb($GLOBALS['db']) || (bool)value("SELECT 1 FROM sqlite_master WHERE type='table' AND name='post_revisions'");
        $ownBody=$edits?' AND NOT EXISTS (SELECT 1 FROM post_revisions e WHERE e.post=p.id AND e.editor<>:uid)':'';
        $queries=[
            'profile'=>'SELECT id,name,email,joined,last_login,seen,bio,listed,public_stats FROM users WHERE id=:uid',
            'profile_identity'=>'SELECT p.signature,p.signature_visible,p.show_signatures,p.legacy_reviewed,p.avatar_override,
                f.bytes AS uploaded_avatar_bytes FROM profile_identity p LEFT JOIN files f ON f.id=p.avatar_file AND f.avatar=p.member
                WHERE p.member=:uid',
            'theme'=>'SELECT theme FROM theme_choices WHERE user=:uid',
            'subscriptions'=>'SELECT id,name,mode,price,currency,cadence,interval_count,state,paid_until,cancel_at_period_end,created FROM billing_subscriptions WHERE member=:uid ORDER BY id',
            'invoices'=>'SELECT b.entry,b.state,b.total,b.tax,b.currency,b.starts,b.ends,b.created FROM billing_invoices b JOIN billing_subscriptions s ON s.id=b.entry WHERE s.member=:uid ORDER BY b.created',
            'requests'=>'SELECT id,kind,status,created,updated,closed FROM privacy_cases WHERE user=:uid ORDER BY id',
            'topics'=>"SELECT t.id,t.title,t.created,t.tags FROM topics t WHERE t.author=:uid AND $topics ORDER BY t.id",
            'posts'=>"SELECT p.id,p.topic,p.body,p.created,p.edited FROM posts p JOIN topics t ON t.id=p.topic
                WHERE $posts $ownBody ORDER BY p.id",
            'sent_messages'=>'SELECT m.id,m.body,m.created FROM messages m JOIN participants r ON r.thread=m.thread
                WHERE m.author=:uid AND r.user=:uid ORDER BY m.id',
            'bookmarks'=>"SELECT b.topic FROM bookmarks b JOIN topics t ON t.id=b.topic
                WHERE b.user=:uid AND $topics ORDER BY b.topic",
            'topic_follows'=>"SELECT f.topic FROM follows f JOIN topics t ON t.id=f.topic
                WHERE f.user=:uid AND $topics ORDER BY f.topic",
            'email_preferences'=>"SELECT topics,boards,downloads,staff,state FROM notification_mail WHERE user=:uid",
            'recent_transfers'=>"SELECT listing,recorded,handoff FROM download_receipts
                WHERE reader_id=:uid AND recorded>=".(setting('download_reader_history')==='all'?0:time()-30*86400)." ORDER BY recorded",
            'download_follows'=>"SELECT f.download,f.followed FROM download_follows f JOIN downloads d ON d.id=f.download
                WHERE f.user=:uid AND d.hidden=0 AND d.paid=0 AND d.collection IN ($downloads) ORDER BY f.download",
            'board_follows'=>"SELECT board FROM board_follows WHERE user=:uid AND board IN ($boards) ORDER BY board",
            'reactions'=>"SELECT r.post,r.label FROM reactions r JOIN posts p ON p.id=r.post JOIN topics t ON t.id=p.topic
                WHERE r.user=:uid AND p.hidden=0 AND $topics ORDER BY r.post",
            'blogs'=>"SELECT b.id,b.title,b.body,b.created,b.updated FROM blog_entries b
                JOIN blog_categories c ON c.id=b.category WHERE b.author=:uid AND b.state='published'
                AND c.access IN ('public','members') ORDER BY b.id",
            'blog_comments'=>"SELECT r.id,r.body,r.created,r.updated FROM blog_comments r JOIN blog_entries b ON b.id=r.entry
                JOIN blog_categories c ON c.id=b.category WHERE r.author=:uid AND r.state='published' AND b.state='published'
                AND c.access IN ('public','members') ORDER BY r.id",
            'club_posts'=>"SELECT p.id,p.body,p.created FROM club_posts p JOIN club_topics t ON t.id=p.topic JOIN clubs c ON c.id=t.club
                JOIN club_members m ON m.club=c.id AND m.user=:uid WHERE p.author=:uid AND p.hidden=0 AND t.hidden=0
                AND c.archived=0 AND m.state='active' ORDER BY p.id",
            'profile_updates'=>"SELECT id,body,created FROM status_updates WHERE author=:uid AND state='published' ORDER BY id",
            'update_replies'=>"SELECT r.id,r.body,r.created FROM status_replies r JOIN status_updates s ON s.id=r.parent
                WHERE r.author=:uid AND r.state='published' AND s.state='published' ORDER BY r.id",
            'gallery'=>"SELECT i.id,i.caption,i.created,i.width,i.height,i.mime,i.bytes FROM gallery_images i
                JOIN gallery_albums a ON a.id=i.album WHERE i.author=:uid AND i.state='published'
                AND a.archived=0 AND a.access IN ('members','public') ORDER BY i.id",
            'feedback'=>"SELECT id,kind,created,body,rating FROM feedback WHERE author=:uid AND state='published' ORDER BY id",
            'event_responses'=>'SELECT event,occurrence,response,updated FROM event_responses WHERE member=:uid ORDER BY event,occurrence',
            'course_enrollments'=>'SELECT course,joined FROM course_enrollments WHERE learner=:uid ORDER BY course',
            'lesson_progress'=>'SELECT lesson,version,attempts,score,completed,updated FROM course_progress
                WHERE learner=:uid ORDER BY lesson,version',
            'manual_badges'=>'SELECT a.badge,a.issued FROM achievement_awards a JOIN achievement_badges b ON b.id=a.badge
                WHERE a.recipient=:uid AND b.enabled=1 ORDER BY a.badge',
        ];
        if ($edits) {
            // A previous version could contain an intervening staff edit. Omit
            // every version of such a post rather than guessing its provenance.
            $queries['post_revisions']="SELECT r.id,r.post,r.previous,r.changed FROM post_revisions r
                JOIN posts p ON p.id=r.post JOIN topics t ON t.id=p.topic
                WHERE r.editor=:uid AND $posts $ownBody ORDER BY r.id";
        }
        require_once __DIR__.'/Chat.php';
        return $queries+chatExportQueries();
    }

    private static function write($handle,string $text): void {
        $length=strlen($text);
        for ($offset=0;$offset<$length;$offset+=$written) {
            $written=@fwrite($handle,$offset?substr($text,$offset):$text);
            ensure(is_int($written) && $written>0,'Cannot write the private export.');
        }
    }

    private static function stream($handle,array $case): array {
        $queries=self::sections($case);
        $total=0;
        self::write($handle,'{"format":"CommunityEx-1","created_utc":"'.gmdate('c').'","sections":{');
        $comma='';
        foreach ($queries as $name=>$sql) {
            self::write($handle,$comma."\n".json_encode($name,JSON_THROW_ON_ERROR).':[');
            $statement=query($sql,['uid'=>$case['user']]);
            $rowComma='';
            while ($row=$statement->fetch(PDO::FETCH_ASSOC)) {
                self::write($handle,$rowComma."\n".json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
                $rowComma=',';
                $total++;
            }
            $statement->closeCursor();
            self::write($handle,']');
            $comma=',';
        }
        self::write($handle,"\n}}\n");
        ensure(@fflush($handle) && @fsync($handle),'Cannot flush the private export.');
        return ['rows'=>$total,'sections'=>count($queries)];
    }

    private static function publish(string $source,string $destination,?string &$published): void {
        if (@link($source,$destination)) {
            $published=$destination;
            return;
        }
        // Some Windows storage providers prohibit hard links. Exclusive create
        // still protects existing files, including during concurrent exports.
        $in=@fopen($source,'rb');
        ensure($in,'Cannot read staged export.');
        $out=null;
        try {
            $out=@fopen($destination,'xb');
            ensure($out,'Cannot create a new private export.');
            $published=$destination;
            $length=@fstat($in)['size']??0;
            ensure($length>0 && @stream_copy_to_stream($in,$out)===$length && @fflush($out) && @fsync($out),
                'Cannot finish the private export.');
        } finally {
            if (is_resource($out)) @fclose($out);
            @fclose($in);
        }
    }

    public static function prepare(int $caseId): array {
        global $db;
        ensure(PHP_SAPI==='cli' && $caseId>0,'Choose a valid request number.',403);
        ensure(!$db->inTransaction(),'Run the privacy export in a separate CLI process.');
        $previous=umask(0077);
        $handle=null;
        $temporary=$published=null;
        try {
            // Stream one consistent SQLite snapshot without holding a writer lock.
            $db->beginTransaction();
            $case=self::eligible($caseId);
            $folder=self::directory();
            $base='request-'.bin2hex(random_bytes(20));
            $candidate=$folder.'.'.$base.'.part';
            $handle=@fopen($candidate,'xb');
            ensure($handle,'Cannot open a new private staging file.');
            $temporary=$candidate;
            $counts=self::stream($handle,$case);
            ensure(@fclose($handle),'Cannot finish the staged export.');
            $handle=null;
            $db->commit();

            // Recheck verification under a write lock before releasing the file.
            $result=atomic(static function() use($case,$caseId,$folder,$base,$counts,&$temporary,&$published): array {
                ensure(self::eligible($caseId)===$case,'The verified request changed during export.',403);
                ensure(self::directory()===$folder && !is_link($temporary),'The export directory changed.');
                $name=$base.'.json';
                self::publish($temporary,$folder.$name,$published);
                ensure(@unlink($temporary),'Cannot remove the staging file.');
                $temporary=null;
                $entry=add('audit',['actor'=>null,'event'=>'Prepared private data export for request #'.$caseId,'created'=>time()]);
                Assurance::event('admin-record',0,$entry,'ok',Assurance::recordDigest('audit',$entry));
                return ['status'=>'ready-for-review','case'=>$caseId,'file'=>$name]+$counts;
            });
            $published=null;
            return $result;
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            if ($error instanceof Problem && $error->getCode()===403) throw $error;
            throw new Problem('Private export failed. Check the private directory, available space and database integrity.',500);
        } finally {
            if (is_resource($handle)) @fclose($handle);
            if ($temporary!==null) @unlink($temporary);
            if ($published!==null) @unlink($published);
            umask($previous);
        }
    }
}
