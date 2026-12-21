<?php
declare(strict_types=1);
require_once __DIR__.'/Source.php';
require_once __DIR__.'/ContentImport.php';
require_once __DIR__.'/InvisionGroupLimits.php';

/** Convert an offline SQL backup into the same auditable interchange used by REST.
 * Source IDs remain stable until the destination transaction creates the local IDs.
 */
final class Backup {
    private array $words=[];
    private string $policy='';
    public static function privacyText(string $raw): string {
        if ($raw==='' || strlen($raw)>500000 || preg_match('~<\?|\{\{|\{%|\{\$|\{(?:template|expression|include|plugin)\b~i',$raw)) return '';
        $text=importedDownloadText($raw,false);
        return mb_strlen($text)<=100000?$text:'';
    }
    private array $groups=[];
    private array $polls=[];
    private array $report=[];
    private array $tags=[];
    private array $pageTitles=[];
    private array $anonymousOpeners=[];
    private string $dir;
    private Source $s;

    public const NEED_VERSION='An Invision forum was found. Choose Invision Community 4 or 5 to confirm its version.';
    public function convert(string $version,string $backup,string $dir,string $prefix='',?ImportMediaHints $hints=null,?ThemeBackup $themes=null): array {
        ensure(in_array($version,['4','5','auto'],true),'Choose Invision version 4 or 5.');
        ensure($dir!=='' && !file_exists($dir),'Choose a new private output directory.');
        ensure(mkdir($dir,0700,true),'Cannot create output directory.');
        $this->dir=realpath($dir);
        ensure(!str_starts_with(strtolower($this->dir.DIRECTORY_SEPARATOR),strtolower(__DIR__.DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR)),'Never store exports in the public web directory.');
        echo "Reading backup into private staging tables…\n";
        $this->s=Source::open($backup,$prefix,$hints,$themes);
        $actual=$this->s->all("SELECT app_version FROM core_applications WHERE app_directory='forums'")->fetchColumn();
        if ($version==='auto') {
            $versions=$this->s->all("SELECT DISTINCT app_version FROM core_applications WHERE app_directory='forums'")->fetchAll(PDO::FETCH_COLUMN);
            ensure(count($versions)===1 && preg_match('/^([45])(?:\.|$)/',(string)$actual,$detected),self::NEED_VERSION);
            $version=$detected[1];
        }
        if ($actual && preg_match('/^([45])\./',$actual,$matches)) ensure($matches[1]===$version,'Backup version does not match selected version.');
        $this->report=$this->s->inventory();
        $m=['format'=>1,'version'=>(int)$version,'source'=>'mysql-backup','detected'=>$actual?:null,'files'=>[]];
        // Optional module imports can bind to the exact uncompressed SQL and prefix.
        if ($this->s->inputDigest()!==null) {
            $m['inputSha256']=$this->s->inputDigest();
            $m['prefix']=$prefix;
        }
        $this->setup();
        $kinds=['groups','members','forums','topics','posts','reactions','follows','boardFollows','conversations','messages','participants','collections','downloads','media'];
        if ($this->s->has('cms_pages','page_id')) $kinds[]='sitePages';
        if ($this->s->has('core_menu','id')) $kinds[]='menuItems';
        $kinds[]='history';
        foreach ($kinds as $kind) {
            if (class_exists('ImportJobs',false)) ImportJobs::progress('Preparing '.$kind);
            $m['files'][$kind]=snapshotFile($dir,$kind,$this->$kind());
            echo $kind.': '.$m['files'][$kind]['rows']."\n";
        }
        foreach (['manifest'=>$m,'inventory'=>$this->report] as $file=>$data) {
            $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT);
            ensure(file_put_contents("$dir/$file.json",$json)===strlen($json),'Cannot write manifest.');
        }
        return $this->report;
    }
    private function review(string $label,int $count=1): void {
        if ($count>0) $this->report['review'][$label]=($this->report['review'][$label]??0)+$count;
    }
    private function setup(): void {
        $lang=(int)(getenv('CX_LANGUAGE_ID')?:$this->s->all('SELECT lang_id FROM core_sys_lang_words GROUP BY lang_id ORDER BY count(*) DESC LIMIT 1')->fetchColumn());
        foreach ($this->s->all("SELECT word_key,word_default,word_custom FROM core_sys_lang_words WHERE lang_id='$lang'") as $row) {
            if ($row['word_key']==='privacy_text_value' && $this->s->hasInternalPolicy()) {
                $this->policy=self::privacyText(($row['word_custom']??'')!==''?$row['word_custom']:($row['word_default']??''));
            }
            if (!preg_match('/^(forums_forum_|downloads_category_|core_group_|reaction_|core_reaction_|calendar_calendar_|nexus_package_[0-9]+$|menu_item_[0-9]+$)/',$row['word_key'])) continue;
            // Editor markup can leave a visually empty override, including a non-breaking space.
            $word=plain($row['word_custom']??'');
            if (!preg_match('/\S/u',$word)) $word=plain($row['word_default']??'');
            if (preg_match('/\S/u',$word)) $this->words[$row['word_key']]=$word;
        }
        foreach (['core_polls','forums_polls'] as $table)
            foreach ($this->s->all("SELECT * FROM $table") as $poll) $this->polls[$poll['pid']]=$poll;
        foreach ($this->s->all("SELECT * FROM core_tags WHERE tag_meta_app='forums'") as $tag)
            $this->tags[$tag['tag_meta_id']][]=$tag['tag_text'];
    }
    private function groups(): Generator {
        foreach ($this->s->all('SELECT * FROM core_groups') as $g) {
            $id=(int)$g['g_id'];
            $this->groups[$id]=true;
            $policy=InvisionGroupLimits::project($g);
            foreach ($policy['limitsReview']??[] as $code) $this->review(GroupLimitImport::REVIEW[$code]);
            // A plugin can extend this JSON object. Only keep the normalized fields.
            unset($g['idm_restrictions']);
            yield ['id'=>$id,'name'=>$this->words["core_group_$id"]??$g['g_name']??$g['g_title']??"Group $id",'original'=>$g]+$policy;
        }
    }
    private function members(): Generator {
        // A visit can be an existing session. Only use actual login records
        // for the profile's successful sign-in field.
        $now=time();
        $sql="SELECT m.*,logins.latest,EXISTS(SELECT 1 FROM core_validating v WHERE v.member_id=m.member_id AND v.new_reg='1') validating
            FROM core_members m LEFT JOIN (SELECT member_id,MAX(CAST(member_timestamp AS INTEGER)) latest
                FROM core_members_logins WHERE member_timestamp NOT GLOB '*[^0-9]*'
                AND CAST(member_timestamp AS INTEGER) BETWEEN 1 AND $now GROUP BY member_id) logins
            ON logins.member_id=m.member_id";
        foreach ($this->s->all($sql) as $m) {
            $primary=(int)$m['member_group_id'];
            if (!isset($this->groups[$primary])) $this->review('members missing a primary group');
            $other=[];
            foreach (array_filter(array_map('intval',explode(',',(string)$m['mgroup_others']))) as $id) {
                if (isset($this->groups[$id])) $other[]=$id; else $this->review('retired secondary groups');
            }
            $ban=(int)$m['temp_ban'];
            $restricted=(int)$m['restrict_post'];
            $login=max(array_map(static fn($t)=>ctype_digit((string)$t) && (int)$t<=$now?(int)$t:0,[$m['last_login'],$m['latest']]));
            yield ['id'=>(int)$m['member_id'],'name'=>$m['name'],'email'=>$m['email'],'joined'=>(int)$m['joined'],
                'lastActivity'=>(int)$m['last_activity'],'lastLogin'=>$login>=(int)$m['joined']?$login:0,
                'primaryGroup'=>isset($this->groups[$primary])?$primary:null,
                'secondaryGroups'=>$other,'reputationPoints'=>(int)$m['pp_reputation_points'],
                'validating'=>(bool)$m['validating'],'banned'=>!isset($this->groups[$primary]) || $ban===-1 || $ban>time() || $restricted===-1 || $restricted>time(),
                'profile'=>array_intersect_key($m,array_flip(['pp_main_photo','pp_thumb_photo','signature','member_title','member_posts','restrict_post','temp_ban','members_bitoptions','members_bitoptions2','member_group_id','mgroup_others']))];
        }
    }
    private function forums(): Generator {
        // A duplicate or missing ACL must not become a grant, even if one
        // of its rows would have been public in isolation.
        $sql="SELECT f.*,p.perm_view,p.perm_2,p.perm_3,p.perm_4 FROM forums_forums f LEFT JOIN (
            SELECT perm_type_id,perm_view,perm_2,perm_3,perm_4 FROM core_permission_index
            WHERE app='forums' AND perm_type='forum' GROUP BY perm_type_id HAVING COUNT(*)=1
                AND COALESCE(owner_only,'0')='0' AND COALESCE(friend_only,'0')='0' AND COALESCE(authorized_users,'0')='0'
        ) p ON p.perm_type_id=f.id";
        $guests=$this->s->all("SELECT g_view_board FROM core_groups WHERE g_id='2'")->fetchColumn()==='1';
        $protected=$this->s->has('forums_forums','password_protected');
        $typed=$this->s->has('forums_forums','forum_type');
        foreach ($this->s->all($sql) as $f) {
            $id=(int)$f['id'];
            $type=match(true) {
                $f['redirect_on']==='1'=>'redirect',
                $f['sub_can_post']==='0'=>'category',
                $f['forum_type']==='questions'=>'questions',default=>'discussions'
            };
            $restricted=!empty($f['password']) || !empty($f['club_id']) || $f['can_view_others']==='0' || !empty($f['password_protected']);
            $acl=['visible'=>$f['perm_view'],'readable'=>$f['perm_2'],'topics'=>$f['perm_3'],'replies'=>$f['perm_4'],'restricted'=>(int)$restricted];
            // Only a root category can act as a label without seeing other
            // members' topics. All discussions need explicit read permissions.
            $label=$type==='category' && in_array($f['parent_id'],['-1','0'],true)
                && in_array($f['can_view_others'],['0','1'],true);
            $discussion=$type==='discussions' && $f['sub_can_post']==='1' && $f['can_view_others']==='1'
                && $f['perm_2']!==null && $f['perm_2']!=='';
            if (($label || $discussion) && $f['perm_view']!==null && $f['perm_view']!==''
                && $id>0 && (string)$id===$f['id'] && preg_match('/^(?:-1|0|[1-9][0-9]*)$/D',$f['parent_id']??'')
                && $f['redirect_on']==='0' && $f['hide_last_info']==='0'
                && (!$protected || in_array($f['password_protected'],['0','1'],true)) && in_array($f['club_id'],[null,'0'],true)
                && (!$typed || in_array($f['forum_type'],['traditional','discussion','discussions','forum'],true))) {
                if ($f['password']==='0' && (!$protected || $f['password_protected']==='0')) {
                    $acl['safeBranch']=true;
                    if ($guests && $f['perm_view']==='*' && ($label || $f['perm_2']==='*')) $acl['guest']=true;
                } elseif ($discussion && $f['password']==='1' && $f['password_override']!==null) {
                    // Never mark a passworded forum public, even when both ACLs are wildcards.
                    $acl['passwordGroups']=$f['password_override'];
                }
            }
            yield ['id'=>$id,'name'=>$this->words["forums_forum_$id"]??$f['name']??$f['name_seo']??"Forum $id",
                'description'=>$this->words["forums_forum_{$id}_desc"]??$f['description']??'','parentId'=>max(0,(int)$f['parent_id']),
                'position'=>(int)$f['position'],'type'=>$type,'redirectUrl'=>$f['redirect_url']??$f['forum_redirect_url'],
                'acl'=>$acl,'clubId'=>(int)$f['club_id']];
        }
    }
    private function topics(): Generator {
        $this->findAnonymousOpeners();
        $sql='SELECT t.*,m.member_id,p.pid first_pid,p.topic_id first_topic,a.pid answer_pid,a.topic_id answer_topic
              FROM forums_topics t LEFT JOIN core_members m ON m.member_id=t.starter_id
              LEFT JOIN forums_posts p ON p.pid=t.topic_firstpost LEFT JOIN forums_posts a ON a.pid=t.topic_answered_pid';
        foreach ($this->s->all($sql) as $t) {
            $tid=(int)$t['tid'];
            $author=['id'=>(int)$t['member_id'],'name'=>$t['starter_name']];
            $pid=$t['first_topic']===$t['tid']?(int)$t['first_pid']:null;
            if (isset($this->anonymousOpeners[$tid]) || !empty($t['is_anon'])) {
                $author=['id'=>0,'name'=>'Anonymous'];
                $pid=$this->anonymousOpeners[$tid]['first']??$pid;
            }
            $answer=$t['answer_topic']===$t['tid']?(int)$t['answer_pid']:null;
            yield ['id'=>$tid,'forum'=>(int)$t['forum_id'],'title'=>$t['title']??'(untitled)',
                'firstPost'=>['id'=>$pid,'author'=>$author,'date'=>(int)$t['start_date']],
                'pinned'=>!empty($t['pinned']),'locked'=>$t['state']!=='open',
                'hidden'=>$t['approved']!=='1' || !empty($t['is_future_entry']) || !empty($t['moved_to']),
                'featured'=>!empty($t['featured']) || !empty($t['topic_featured']),
                'archived'=>!empty($t['topic_archive_status']),'views'=>(int)$t['views'],
                'tags'=>$this->tags[$tid]??[],'bestAnswer'=>$answer,'poll'=>$this->polls[(int)$t['poll_state']]??null,
                'sourceState'=>$t['approved'],'movedTo'=>$t['moved_to']];
        }
    }

    // The destination can infer the topic byline from the earliest imported
    // post. Protect both that row and the designated opener, including when
    // the source splits them between its active and archived tables.
    private function findAnonymousOpeners(): void {
        $this->anonymousOpeners=[];
        $sql=<<<'SQL'
            WITH candidates(tid) AS (
                SELECT tid FROM forums_topics WHERE is_anon<>'0'
                UNION SELECT topic_id FROM forums_posts WHERE is_anon<>'0' OR post_is_anon<>'0'
                UNION SELECT archive_topic_id FROM forums_archive_posts
                    WHERE archive_is_anon<>'0' OR archive_post_is_anon<>'0' OR is_anon<>'0'
            ), entries AS (
                SELECT topic_id tid,pid,0 archived,p.rowid seq,COALESCE(CAST(post_date AS INTEGER),0) stamp,
                    new_topic,is_anon<>'0' OR post_is_anon<>'0' anonymous,NULL archive_id
                FROM forums_posts p WHERE topic_id IN (SELECT tid FROM candidates)
                UNION ALL
                SELECT archive_topic_id,CASE WHEN CAST(archive_original_pid AS INTEGER)>0 THEN archive_original_pid ELSE archive_id END,
                    1,a.rowid,COALESCE(CAST(archive_content_date AS INTEGER),0),NULL,
                    archive_is_anon<>'0' OR archive_post_is_anon<>'0' OR is_anon<>'0',archive_id
                FROM forums_archive_posts a WHERE archive_topic_id IN (SELECT tid FROM candidates)
            )
            SELECT e.*,t.topic_firstpost,t.is_anon,t.starter_id FROM entries e JOIN forums_topics t ON t.tid=e.tid
            ORDER BY e.tid,e.stamp,e.archived,e.seq
            SQL;
        $candidates=[];
        foreach ($this->s->all($sql) as $p) {
            $tid=(int)$p['tid'];
            $pid=(int)$p['pid'];
            $first=(int)$p['topic_firstpost'];
            $candidates[$tid]??=['earliest'=>$pid,'first'=>null,'starter'=>(int)$p['starter_id'],
                'anonymous'=>!empty($p['is_anon']) || !empty($p['anonymous'])];
            $matched=$first>0 && ($first===$pid || $first===(int)$p['archive_id']);
            if ($matched) {
                // The archive's own ID and an original post ID can coincide.
                // Prefer the original ID for the link, protecting both bylines.
                $candidates[$tid]['matches'][$pid]=true;
                if ($first===$pid || !$candidates[$tid]['first']) $candidates[$tid]['first']=$pid;
            }
            if (($matched || $p['new_topic']==='1') && $p['anonymous']) $candidates[$tid]['anonymous']=true;
        }
        foreach ($candidates as $tid=>$row) {
            if (!$row['anonymous']) continue;
            if (!$row['first']) $this->review('anonymous topics with uncertain opener');
            $this->anonymousOpeners[$tid]=$row;
        }
    }

    private function anonymousPost(int $tid,int $pid,int $author): bool {
        $opener=$this->anonymousOpeners[$tid]??null;
        if (!$opener) return false;
        if (isset($opener['matches'][$pid]) || $pid===$opener['earliest']) return true;
        // A missing or stale pointer cannot safely distinguish another post
        // by the starter from the anonymous opener.
        return !$opener['first'] && (!$opener['starter'] || !$author || $author===$opener['starter']);
    }

    private function posts(): Generator {
        $sql='SELECT p.*,m.member_id FROM forums_posts p LEFT JOIN core_members m ON p.author_id=m.member_id ORDER BY p.rowid';
        foreach ($this->s->all($sql) as $p) {
            $author=['id'=>(int)$p['member_id'],'name'=>$p['author_name']];
            $tid=(int)$p['topic_id'];
            $anonymous=!empty($p['is_anon']) || !empty($p['post_is_anon']) ||
                $this->anonymousPost($tid,(int)$p['pid'],(int)$p['author_id']) ||
                (isset($this->anonymousOpeners[$tid]) && $p['new_topic']==='1');
            if ($anonymous) $author=['id'=>0,'name'=>'Anonymous'];
            yield ['id'=>(int)$p['pid'],'item_id'=>(int)$p['topic_id'],'date'=>(int)$p['post_date'],'content'=>$p['post']??'',
                'author'=>$author,'hidden'=>$p['queued']!=='0','sourceState'=>$p['queued'],'edited'=>$p['edit_time']?(int)$p['edit_time']:null,
                'editName'=>$anonymous || isset($this->anonymousOpeners[$tid])?null:$p['edit_name']];
        }
        foreach ($this->s->all('SELECT a.*,m.member_id FROM forums_archive_posts a LEFT JOIN core_members m ON m.member_id=a.archive_author_id ORDER BY a.rowid') as $p) {
            $pid=(int)$p['archive_original_pid']>0?(int)$p['archive_original_pid']:(int)$p['archive_id'];
            $tid=(int)$p['archive_topic_id'];
            $anonymous=!empty($p['archive_is_anon']) || !empty($p['archive_post_is_anon']) || !empty($p['is_anon']) ||
                $this->anonymousPost($tid,$pid,(int)$p['archive_author_id']);
            if ($p['archive_queued']===null) $this->review('archived posts without a visibility flag');
            yield ['id'=>$pid,'item_id'=>$tid,
                'date'=>(int)$p['archive_content_date'],'content'=>$p['archive_content']??'',
                'author'=>$anonymous?['id'=>0,'name'=>'Anonymous']:['id'=>(int)$p['member_id'],'name'=>$p['archive_author_name']],
                'hidden'=>$p['archive_queued']!=='0','archived'=>true];
        }
    }
    private function reactions(): Generator {
        $labels=[];
        foreach ($this->s->all('SELECT * FROM core_reactions') as $r) {
            $id=$r['reaction_id'];
            $title=$this->words["reaction_title_$id"]??$this->words["reaction_$id"]??
                $this->words["core_reaction_$id"]??plain($r['reaction_title']??'');
            $labels[$id]=preg_match('/\S/u',$title)?$title:"Reaction $id";
        }
        foreach ($this->s->all("SELECT r.*,m.member_id uid,p.pid FROM core_reputation_index r LEFT JOIN core_members m ON m.member_id=r.member_id LEFT JOIN forums_posts p ON p.pid=r.type_id WHERE r.app='forums' AND r.type='pid' ORDER BY CAST(r.rep_date AS INTEGER),CAST(r.id AS INTEGER)") as $r) {
            if (!$r['pid'] || !$r['uid']) {$this->review('unattached reactions');continue;}
            yield ['member'=>$r['uid'],'post'=>$r['pid'],'title'=>$labels[(int)$r['reaction']]??'Like','date'=>$r['rep_date'],'value'=>$r['rep_rating']];
        }
    }
    private function follows(): Generator {
        foreach ($this->s->all("SELECT f.*,m.member_id,t.tid FROM core_follow f LEFT JOIN core_members m ON m.member_id=f.follow_member_id LEFT JOIN forums_topics t ON t.tid=f.follow_rel_id WHERE f.follow_app='forums' AND f.follow_area='topic'") as $r) {
            if (!$r['tid'] || !$r['member_id']) {$this->review('retired topic follows');continue;}
            yield ['member'=>$r['member_id'],'topic'=>$r['tid'],'created'=>$r['follow_added']];
        }
    }
    private function boardFollows(): Generator {
        foreach ($this->s->all("SELECT f.*,m.member_id,b.id FROM core_follow f JOIN core_members m ON m.member_id=f.follow_member_id JOIN forums_forums b ON b.id=f.follow_rel_id WHERE f.follow_app='forums' AND f.follow_area='forum'") as $r)
            yield ['member'=>$r['member_id'],'forum'=>$r['id']];
    }
    private function conversations(): Generator {
        foreach ($this->s->all('SELECT * FROM core_message_topics') as $r)
            yield ['id'=>$r['mt_id'],'title'=>$r['mt_title']??'(untitled)','date'=>(int)($r['mt_date']?:$r['mt_start_time']),'deleted'=>(bool)$r['mt_is_deleted']];
    }
    private function messages(): Generator {
        foreach ($this->s->all('SELECT p.*,m.member_id FROM core_message_posts p LEFT JOIN core_members m ON m.member_id=p.msg_author_id') as $r)
            yield ['id'=>$r['msg_id'],'conversation'=>$r['msg_topic_id'],'author'=>(int)$r['member_id'],'date'=>(int)$r['msg_date'],'content'=>$r['msg_post']??''];
    }
    private function participants(): Generator {
        if (!$this->s->has('core_message_topic_user_map','map_user_active') || !$this->s->has('core_message_topic_user_map','map_user_banned')) return;
        $allowed="a.map_user_active='1' AND a.map_user_banned='0' AND COALESCE(a.map_left_time,'0')='0'";
        if ($this->s->has('core_message_topic_user_map','map_user_left')) $allowed.=" AND a.map_user_left='0'";
        if ($this->s->has('core_message_topics','mt_is_deleted')) $allowed.=" AND t.mt_is_deleted='0'";
        // Filter after grouping. A contradictory, missing or former membership
        // must veto a positive row for the same person and conversation.
        $sql="SELECT m.member_id,t.mt_id,MAX(CASE WHEN a.map_has_unread='1' THEN 1 ELSE 0 END) map_has_unread
            FROM core_message_topic_user_map a JOIN core_members m ON m.member_id=a.map_user_id
            JOIN core_message_topics t ON t.mt_id=a.map_topic_id
            GROUP BY a.map_topic_id,a.map_user_id
            HAVING MIN(CASE WHEN $allowed THEN 1 ELSE 0 END)=1";
        foreach ($this->s->all($sql) as $r)
            yield ['member'=>$r['member_id'],'conversation'=>$r['mt_id'],'seen'=>empty($r['map_has_unread'])];
    }
    private function collections(): Generator {
        foreach ($this->s->all('SELECT * FROM downloads_categories') as $r) {
            $id=(int)$r['cid'];
            yield ['id'=>$id,'name'=>$this->words["downloads_category_$id"]??$r['cname']??"Category $id",
                'description'=>$this->words["downloads_category_{$id}_desc"]??$r['cdesc']??'','parent'=>max(0,(int)$r['cparent']),
                'openCategory'=>$this->s->has('downloads_categories','cclub_id') && in_array($r['cclub_id'],[null,'0'],true) && $r['copen']==='1'];
        }
    }
    // A purchasable flag can be on for every file, including free ones.
    // Require an explicit price and store projection before treating it as
    // free. A missing field in a partial dump must not unlock a paid file.
    public static function downloadRequiresPurchase(array $row): bool {
        $flag=(string)($row['file_purchasable']??'');
        if (!in_array($flag,['','0','1',"\0","\1"],true)) return true;
        if (in_array($flag,['1',"\1"],true)) {
            foreach (['file_cost','file_nexus','file_renewal_term','file_renewal_price'] as $field)
                if (!array_key_exists($field,$row) || $row[$field]==='__not_exported__') return true;
        }
        foreach (['file_nexus','file_renewal_term'] as $field)
            if (!in_array(trim((string)($row[$field]??'')),['','0','[]','{}','__not_exported__'],true)) return true;
        foreach (['file_cost','file_renewal_price'] as $field) {
            $raw=trim((string)($row[$field]??''));
            if ($raw==='__not_exported__' && !in_array($flag,['1',"\1"],true)) continue;
            if ($raw==='' || preg_match('/^0(?:\.0+)?$/D',$raw)) continue;
            if (strlen($raw)>8192) return true;
            $amounts=json_decode($raw,true,5);
            if (!is_array($amounts)) return true;
            foreach ($amounts as $currency=>$entry) {
                if (!preg_match('/^[A-Z]{3}$/D',(string)$currency) || !is_array($entry)
                    || count($entry)!==2 || ($entry['currency']??null)!==$currency
                    || !isset($entry['amount']) || (!is_string($entry['amount']) && !is_int($entry['amount']))
                    || !preg_match('/^0(?:\.0+)?$/D',(string)$entry['amount'])) return true;
            }
        }
        return false;
    }
    private function downloads(): Generator {
        foreach ($this->s->all('SELECT f.*,m.member_id,t.tid FROM downloads_files f LEFT JOIN core_members m ON m.member_id=f.file_submitter LEFT JOIN forums_topics t ON t.tid=f.file_topicid') as $r)
            yield ['id'=>$r['file_id'],'collection'=>$r['file_cat'],'title'=>$r['file_name']??'(untitled)','content'=>$r['file_desc']??'',
                'author'=>!empty($r['file_is_anon'])?0:(int)$r['member_id'],'created'=>(int)$r['file_submitted'],'updated'=>(int)($r['file_updated']?:$r['file_submitted']),
                'version'=>$r['file_version'],'topic'=>(int)$r['tid'],'hits'=>(int)$r['file_downloads'],'views'=>(int)($r['file_views']??0),'hidden'=>$r['file_open']!=='1' || (int)$r['file_published']>time(),
                'pinned'=>($r['file_pinned']??null)==='1','featured'=>($r['file_featured']??null)==='1',
                'paid'=>self::downloadRequiresPurchase($r)];
    }
    // Keep exact storage keys, including case, spaces and literal '#' characters.
    // Never fetch a URL or guess a parent from the original filename.
    private function mediaLocation(?string $path): ?string {
        if ($path===null || trim($path)==='' || preg_match('~[\x00-\x1f\x7f:]~',$path)) return null;
        $path=str_replace('\\','/',$path);
        if (preg_match('~(^|/)(?:\.|[ /]|$)|[. ](?:/|$)~',$path)) return null;
        return $path;
    }
    private function mediaSize(?string $size): bool {
        return $size===null || (ctype_digit($size) && (string)(int)$size===$size);
    }
    private function media(): Generator {
        $seq=0;
        $this->report['media']=['posts'=>0,'archived posts'=>0,'messages'=>0,'download descriptions'=>0,
            'avatars'=>0,'download packages'=>0,'screenshots'=>0];
        $this->review('attachments without a source mapping',(int)$this->s->all(
            'SELECT COUNT(*) FROM core_attachments a WHERE NOT EXISTS
             (SELECT 1 FROM core_attachments_map m WHERE m.attachment_id=a.attach_id)')->fetchColumn());
        // Group only identical mappings. One original may legitimately be attached
        // to more than one post. Each local copy must inherit its own parent's ACL.
        $sql=<<<'SQL'
            WITH links AS (
                SELECT attachment_id, location_key, id1, id2, id3, MIN(rowid) seq, COUNT(*) n
                FROM core_attachments_map GROUP BY attachment_id, location_key, id1, id2, id3
            )
            SELECT a.attach_id,a.attach_file,a.attach_location,a.attach_filesize,a.attach_moderation_status,
                   m.location_key,m.id1,m.id2,m.id3,m.n,p.pid,d.msg_id,t.mt_id,t.mt_is_deleted,f.file_id,
                   CASE WHEN m.location_key='forums_Forums' AND p.pid IS NULL THEN EXISTS(
                       SELECT 1 FROM forums_archive_posts ap WHERE ap.archive_topic_id=m.id1
                       AND CASE WHEN CAST(ap.archive_original_pid AS INTEGER)>0
                                THEN ap.archive_original_pid ELSE ap.archive_id END=m.id2
                   ) ELSE 0 END archived,
                   CASE WHEN m.location_key='forums_Forums' THEN EXISTS(
                       SELECT 1 FROM forums_archive_posts ap WHERE ap.archive_topic_id=m.id1
                       AND ap.archive_id=m.id2 AND CAST(ap.archive_original_pid AS INTEGER)>0
                       AND ap.archive_original_pid<>m.id2
                   ) ELSE 0 END conflicting_archive_id
            FROM links m
            LEFT JOIN core_attachments a ON a.attach_id=m.attachment_id
            LEFT JOIN forums_posts p ON p.pid=m.id2 AND p.topic_id=m.id1
            LEFT JOIN core_message_posts d ON d.msg_id=m.id2 AND d.msg_topic_id=m.id1
            LEFT JOIN core_message_topics t ON t.mt_id=d.msg_topic_id
            LEFT JOIN downloads_files f ON f.file_id=m.id1
            ORDER BY m.seq
            SQL;
        $moderated=$this->s->has('core_attachments','attach_moderation_status');
        $hasDeleted=$this->s->has('core_message_topics','mt_is_deleted');
        $hasSecondId=$this->s->has('core_attachments_map','id2');
        foreach ($this->s->all($sql) as $r) {
            $this->review('duplicate attachment associations',(int)$r['n']-1);
            if (!$r['attach_id']) {$this->review('missing attachment records');continue;}
            if ($moderated && !in_array($r['attach_moderation_status'],['skipped','approved'],true)) {
                $this->review('withheld or unknown attachment moderation');continue;
            }
            $empty=in_array($r['id3'],[null,'','0'],true);
            // Comments, reviews and prior versions have their own visibility.
            // Attaching their files directly to the download would bypass it.
            $link=match($r['location_key']) {
                'forums_Forums'=>$empty && !$r['conflicting_archive_id'] && ($r['pid'] || $r['archived'])?
                    ['post',$r['id2'],$r['archived']?'archived posts':'posts']:null,
                'core_Messaging'=>$empty && $r['msg_id'] && $r['mt_id'] && (!$hasDeleted || $r['mt_is_deleted']==='0')
                    ?['message',$r['msg_id'],'messages']:null,
                'downloads_Downloads'=>$r['file_id'] && $hasSecondId && in_array($r['id2'],[null,'','0'],true)
                    && ($empty || $r['id3']==='desc')?['download',$r['file_id'],'download descriptions']:null,
                default=>null
            };
            if (!$link) {
                $this->review(match($r['location_key']) {
                    'forums_Forums'=>'unmatched post attachments',
                    'core_Messaging'=>'unmatched or deleted message attachments',
                    'downloads_Downloads'=>'download attachments requiring separate visibility review',
                    default=>'unsupported attachment locations'
                });
                continue;
            }
            $path=$this->mediaLocation($r['attach_location']);
            if (!$path || !$this->mediaSize($r['attach_filesize'])) {$this->review('invalid attachment locations or sizes');continue;}
            $this->report['media'][$link[2]]++;
            yield ['id'=>++$seq,'kind'=>$link[0],'parent'=>$link[1],'root'=>'uploads','path'=>$path,
                'name'=>$r['attach_file']?:basename($path),'bytes'=>(int)$r['attach_filesize'],'source'=>$r['attach_id']];
        }
        foreach ($this->s->all("SELECT member_id,pp_main_photo,pp_thumb_photo FROM core_members WHERE pp_photo_type='custom' ORDER BY rowid") as $r) {
            $thumb=$r['pp_main_photo']===null || $r['pp_main_photo']==='';
            $path=$this->mediaLocation($thumb?$r['pp_thumb_photo']:$r['pp_main_photo']);
            if (!$path) {$this->review('custom avatars without a usable storage path');continue;}
            if ($thumb) $this->review('custom avatars using only a thumbnail');
            $this->report['media']['avatars']++;
            yield ['id'=>++$seq,'kind'=>'avatar','parent'=>$r['member_id'],'root'=>'uploads','path'=>$path,'name'=>basename($path),'bytes'=>0];
        }
        $sql="SELECT r.*,f.file_id FROM downloads_files_records r LEFT JOIN downloads_files f ON f.file_id=r.record_file_id ORDER BY r.rowid";
        foreach ($this->s->all($sql) as $r) {
            if (!$r['file_id']) {$this->review('unmatched download records');continue;}
            if ($r['record_backup']!=='0' || $r['record_hidden']!=='0') {
                $this->review('hidden, historical or uncertain download records');continue;
            }
            $root=match($r['record_type']) {'upload'=>'downloads','ssupload'=>'screenshots',default=>null};
            if (!$root) {$this->review('external or unsupported download records');continue;}
            $path=$this->mediaLocation($r['record_location']);
            if (!$path || !$this->mediaSize($r['record_size'])) {$this->review('invalid download locations or sizes');continue;}
            $this->report['media'][$root==='downloads'?'download packages':'screenshots']++;
            yield ['id'=>++$seq,'kind'=>'download','parent'=>$r['record_file_id'],'root'=>$root,'path'=>$path,
                'name'=>$r['record_realname']?:basename($path),'bytes'=>(int)$r['record_size'],'source'=>$r['record_id']];
        }
    }
    private function sitePages(): Generator {
        $pages=$this->s->all('SELECT * FROM cms_pages ORDER BY CAST(page_id AS INTEGER)');
        $areas=$this->s->all('SELECT area_page_id,area_widgets FROM cms_page_widget_areas');
        foreach (projectSitePages($pages,$areas) as $page) {
            $this->pageTitles[$page['id']]=$page['title'];
            if ($page['body']==='') $this->review('pages requiring manual content');
            yield $page;
        }
    }
    private function menuItems(): Generator {
        $menu=$this->s->all('SELECT * FROM core_menu ORDER BY CAST(parent AS INTEGER),CAST(position AS INTEGER),CAST(id AS INTEGER)');
        foreach (projectMenuItems($menu,$this->words,$this->pageTitles) as $item) {
            // A donation menu can provide an informational landing page before a
            // campaign exists. No products, prices, payment endpoints or orders.
            if ($item['kind']==='donate' && $item['audience']==='*' && !$item['parent']
                && ctype_digit($item['target']) && $this->s->has('nexus_packages','p_renew_options')) {
                $cat=(int)$item['target'];
                $names=[];
                foreach ($this->s->all("SELECT p.p_id FROM nexus_packages p JOIN nexus_package_groups g ON g.pg_id=p.p_group
                    WHERE g.pg_id='$cat' AND g.pg_parent='0' AND p.p_store='1' AND p.p_member_groups='*' AND p.p_type='product'
                    AND p.p_renew_options='0' AND COALESCE(p.p_subscription,'0')='0' ORDER BY CAST(p.p_position AS INTEGER) LIMIT 24") as $r) {
                    $name=trim($this->words['nexus_package_'.$r['p_id']]??'');
                    if ($name!=='' && mb_strlen($name)<=100 && !preg_match('~[<>{}@\p{C}]|://|recurring|subscription~iu',$name)) $names[]=$name;
                }
                if ($names) $item['contributions']=array_values(array_unique($names));
            }
            if ($item['kind']==='unmapped') $this->review('menu items requiring a destination');
            if ($item['restricted']) $this->review('menu permissions requiring review');
            yield $item;
        }
    }
    private function history(): Generator {
        // Preserve older versions, unmatched mappings and supplemental data in a
        // sealed archive. No application route reads these rows as HTML or ACLs.
        $tables=['core_members_warn_logs','core_rc_index','core_rc_reports','core_follow','core_permission_index',
            'core_tags','core_pfields_data','core_pfields_content','core_reputation_index','core_voters','core_polls',
            'core_clubs','core_clubs_memberships','core_clubs_members','core_message_topic_user_map',
            'core_attachments','core_attachments_map','downloads_files_records','downloads_comments','downloads_reviews',
            'calendar_calendars','calendar_events','calendar_event_comments'];
        $id=0;
        if ($this->policy!=='') yield ['id'=>++$id,'dataset'=>'community_privacy','item'=>1,'data'=>['text'=>$this->policy]];
        foreach ($this->s->all("SELECT member_id,pp_cover_photo,pp_cover_offset FROM core_members
            WHERE pp_cover_photo IS NOT NULL AND pp_cover_photo<>'' ORDER BY rowid") as $member) {
            $cover=importedProfileCover($member['pp_cover_photo'],$member['pp_cover_offset']);
            if (!$cover) {$this->review('profile covers requiring storage review');continue;}
            yield ['id'=>++$id,'dataset'=>'core_member_covers','item'=>$member['member_id'],'data'=>$cover];
        }
        foreach ($tables as $table) {
            $row=0;
            foreach ($this->s->all("SELECT * FROM $table") as $r) {
                // In exports with a byline column but no anonymity feature,
                // older reviews can have only a member reference.
                if ($table==='downloads_reviews' && !$this->s->has($table,'review_is_anon')
                    && $this->s->has($table,'review_author_name')) $r['review_member_byline']=true;
                yield ['id'=>++$id,'dataset'=>$table,'item'=>++$row,'data'=>$r];
            }
        }
    }
}

// Use only a new SQL import's explicit guest evidence. A visible category
// is a label, and is needed only when at least one safe discussion uses it.
function restorePublicImportedBoards(): int {
    global $db;
    ensure($db->inTransaction(),'Restore forum access during import.',500);
    if (!value("SELECT 1 FROM imports WHERE source='mysql-backup' AND version IN (4,5)")) return 0;
    $eligible=[];
    foreach (query("SELECT b.id,b.parent,b.kind,l.source_id,l.original,a.visible,a.readable,a.restricted
        FROM boards b JOIN source_acl a ON a.board=b.id
        JOIN legacy l ON l.kind='forums' AND l.local_id=b.id WHERE b.access='admin'") as $row) {
        $source=json_decode($row['original'],true,32,JSON_THROW_ON_ERROR);
        $acl=$source['acl']??[];
        if (($acl['guest']??false)!==true || ($acl['safeBranch']??false)!==true ||
            ($source['id']??null)!==(int)$row['source_id'] || ($source['type']??null)!==$row['kind'] ||
            ($source['clubId']??null)!==0 || !is_int($source['parentId']??null) ||
            $row['visible']!=='*' || ($acl['visible']??null)!==$row['visible'] ||
            ($acl['readable']??null)!==$row['readable'] || ($acl['restricted']??null)!==$row['restricted']) continue;
        if ($row['kind']==='category') {
            if ($row['parent']!==null || $source['parentId']!==0) continue;
        } elseif ($row['kind']!=='discussions' || $row['readable']!=='*' || $row['restricted']) continue;
        $eligible[$row['id']]=['parent'=>$row['parent'],'source'=>$source['id'],
            'sourceParent'=>$source['parentId'],'kind'=>$row['kind']];
    }
    $allowed=[];
    foreach ($eligible as $id=>$board) {
        if ($board['kind']!=='discussions') continue;
        $path=[];
        for ($key=$id;;$key=$parent) {
            if (isset($path[$key])) continue 2;
            $path[$key]=true;
            $parent=$eligible[$key]['parent'];
            $expected=$eligible[$key]['sourceParent'];
            if ($parent===null) {
                if ($expected!==0) continue 2;
                break;
            }
            if (($eligible[$parent]['source']??null)!==$expected) continue 2;
        }
        $allowed+=$path;
    }
    $now=time();
    foreach (array_chunk(array_keys($allowed),300) as $ids) {
        $slots=implode(',',array_fill(0,count($ids),'?'));
        // Keep unpublishable content out of search, file routes and direct links.
        query("UPDATE topics SET hidden=1 WHERE board IN ($slots) AND hidden=0
            AND (archived=1 OR created<=0 OR created>? OR board IN (SELECT id FROM boards WHERE kind='category'))",
            [...$ids,$now]);
        query("UPDATE posts SET hidden=1 WHERE topic IN (SELECT id FROM topics WHERE board IN ($slots))
            AND hidden=0 AND (created<=0 OR created>?)",[...$ids,$now]);
        query("UPDATE boards SET access='public',readonly=1 WHERE id IN ($slots) AND access='admin'",$ids);
    }
    return count($allowed);
}
