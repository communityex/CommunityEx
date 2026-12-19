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
    private array $groups=[];
    private array $polls=[];
    private array $report=[];
    private array $tags=[];
    private array $pageTitles=[];
    private array $anonymousOpeners=[];
    private string $dir;
    private Source $s;

    public function convert(string $version,string $backup,string $dir,string $prefix=''): array {
        ensure(in_array($version,['4','5'],true),'Choose Invision version 4 or 5.');
        ensure($dir!=='' && !file_exists($dir),'Choose a new private output directory.');
        ensure(mkdir($dir,0700,true),'Cannot create output directory.');
        $this->dir=realpath($dir);
        ensure(!str_starts_with(strtolower($this->dir.DIRECTORY_SEPARATOR),strtolower(__DIR__.DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR)),'Never store exports in the public web directory.');
        echo "Reading backup into private staging tables…\n";
        $this->s=Source::open($backup,$prefix);
        $actual=$this->s->all("SELECT app_version FROM core_applications WHERE app_directory='forums'")->fetchColumn();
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
            $m['files'][$kind]=snapshotFile($dir,$kind,$this->$kind());
            echo $kind.': '.$m['files'][$kind]['rows']."\n";
        }
        foreach (['manifest'=>$m,'inventory'=>$this->report] as $file=>$data) {
            $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT);
            ensure(file_put_contents("$dir/$file.json",$json)===strlen($json),'Cannot write manifest.');
        }
        return $this->report;
    }
    private function review(string $label): void {
        $this->report['review'][$label]=($this->report['review'][$label]??0)+1;
    }
    private function setup(): void {
        $lang=(int)(getenv('CX_LANGUAGE_ID')?:$this->s->all('SELECT lang_id FROM core_sys_lang_words GROUP BY lang_id ORDER BY count(*) DESC LIMIT 1')->fetchColumn());
        foreach ($this->s->all("SELECT word_key,word_default,word_custom FROM core_sys_lang_words WHERE lang_id='$lang'") as $row) {
            if (!preg_match('/^(forums_forum_|downloads_category_|core_group_|reaction_|core_reaction_|calendar_calendar_|menu_item_[0-9]+$)/',$row['word_key'])) continue;
            $this->words[$row['word_key']]=plain($row['word_custom']?:($row['word_default']??''));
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
        $sql="SELECT m.*,EXISTS(SELECT 1 FROM core_validating v WHERE v.member_id=m.member_id AND v.new_reg='1') validating FROM core_members m";
        foreach ($this->s->all($sql) as $m) {
            $primary=(int)$m['member_group_id'];
            if (!isset($this->groups[$primary])) $this->review('members missing a primary group');
            $other=[];
            foreach (array_filter(array_map('intval',explode(',',(string)$m['mgroup_others']))) as $id) {
                if (isset($this->groups[$id])) $other[]=$id; else $this->review('retired secondary groups');
            }
            $ban=(int)$m['temp_ban'];
            $restricted=(int)$m['restrict_post'];
            yield ['id'=>(int)$m['member_id'],'name'=>$m['name'],'email'=>$m['email'],'joined'=>(int)$m['joined'],
                'lastActivity'=>(int)$m['last_activity'],'primaryGroup'=>isset($this->groups[$primary])?$primary:null,
                'secondaryGroups'=>$other,'reputationPoints'=>(int)$m['pp_reputation_points'],
                'validating'=>(bool)$m['validating'],'banned'=>!isset($this->groups[$primary]) || $ban===-1 || $ban>time() || $restricted===-1 || $restricted>time(),
                'profile'=>array_intersect_key($m,array_flip(['pp_main_photo','pp_thumb_photo','signature','member_title','member_posts','restrict_post','temp_ban','members_bitoptions','members_bitoptions2','member_group_id','mgroup_others']))];
        }
    }
    private function forums(): Generator {
        $sql="SELECT f.*,p.perm_view,p.perm_2,p.perm_3,p.perm_4 FROM forums_forums f LEFT JOIN core_permission_index p ON p.app='forums' AND p.perm_type='forum' AND p.perm_type_id=f.id";
        foreach ($this->s->all($sql) as $f) {
            $id=(int)$f['id'];
            $type=match(true) {
                $f['redirect_on']==='1'=>'redirect',
                $f['sub_can_post']==='0'=>'category',
                $f['forum_type']==='questions'=>'questions',default=>'discussions'
            };
            $restricted=!empty($f['password']) || !empty($f['club_id']) || $f['can_view_others']==='0' || !empty($f['password_protected']);
            yield ['id'=>$id,'name'=>$this->words["forums_forum_$id"]??$f['name']??$f['name_seo']??"Forum $id",
                'description'=>$this->words["forums_forum_{$id}_desc"]??$f['description']??'','parentId'=>max(0,(int)$f['parent_id']),
                'position'=>(int)$f['position'],'type'=>$type,'redirectUrl'=>$f['redirect_url']??$f['forum_redirect_url'],
                'acl'=>['visible'=>$f['perm_view'],'readable'=>$f['perm_2'],'topics'=>$f['perm_3'],'replies'=>$f['perm_4'],'restricted'=>(int)$restricted],
                'clubId'=>(int)$f['club_id']];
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
            yield ['id'=>$pid,'item_id'=>$tid,
                'date'=>(int)$p['archive_content_date'],'content'=>$p['archive_content']??'',
                'author'=>$anonymous?['id'=>0,'name'=>'Anonymous']:['id'=>(int)$p['member_id'],'name'=>$p['archive_author_name']],
                'hidden'=>!empty($p['archive_queued']),'archived'=>true];
        }
    }
    private function reactions(): Generator {
        $labels=[];
        foreach ($this->s->all('SELECT * FROM core_reactions') as $r) {
            $id=$r['reaction_id'];
            $labels[$id]=$this->words["reaction_$id"]??$this->words["core_reaction_$id"]??$r['reaction_title']??"Reaction $id";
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
                'description'=>$this->words["downloads_category_{$id}_desc"]??$r['cdesc']??'','parent'=>max(0,(int)$r['cparent'])];
        }
    }
    private function downloads(): Generator {
        foreach ($this->s->all('SELECT f.*,m.member_id,t.tid FROM downloads_files f LEFT JOIN core_members m ON m.member_id=f.file_submitter LEFT JOIN forums_topics t ON t.tid=f.file_topicid') as $r)
            yield ['id'=>$r['file_id'],'collection'=>$r['file_cat'],'title'=>$r['file_name']??'(untitled)','content'=>$r['file_desc']??'',
                'author'=>!empty($r['file_is_anon'])?0:(int)$r['member_id'],'created'=>(int)$r['file_submitted'],'updated'=>(int)($r['file_updated']?:$r['file_submitted']),
                'version'=>$r['file_version'],'topic'=>(int)$r['tid'],'hits'=>(int)$r['file_downloads'],'hidden'=>$r['file_open']!=='1',
                'paid'=>!empty($r['file_cost']) || (float)$r['file_purchasable']>0];
    }
    private function media(): Generator {
        $seq=0;
        $sql="SELECT a.*,m.location_key,m.id1,m.id2,p.topic_id,d.msg_topic_id,f.file_id FROM core_attachments_map m
            JOIN core_attachments a ON a.attach_id=m.attachment_id
            LEFT JOIN forums_posts p ON p.pid=m.id2
            LEFT JOIN core_message_posts d ON d.msg_id=m.id2
            LEFT JOIN downloads_files f ON f.file_id=m.id1";
        foreach ($this->s->all($sql) as $r) {
            $link=match($r['location_key']) {
                'forums_Forums'=>($r['id2'] && $r['topic_id']===$r['id1'])?['post',$r['id2']]:null,
                'core_Messaging'=>($r['id2'] && $r['msg_topic_id']===$r['id1'])?['message',$r['id2']]:null,
                'downloads_Downloads'=>$r['file_id']?['download',$r['file_id']]:null,
                default=>null
            };
            if (!$link || !$r['attach_location'] || !in_array($r['attach_moderation_status'],['skipped','approved',null],true)) {
                $this->review('unmapped or withheld attachment associations');continue;
            }
            yield ['id'=>++$seq,'kind'=>$link[0],'parent'=>$link[1],'root'=>'uploads','path'=>$r['attach_location'],
                'name'=>$r['attach_file']?:basename($r['attach_location']),'bytes'=>(int)$r['attach_filesize'],'source'=>$r['attach_id']];
        }
        foreach ($this->s->all("SELECT member_id,pp_main_photo FROM core_members WHERE pp_photo_type='custom' AND pp_main_photo IS NOT NULL AND pp_main_photo!=''") as $r) {
            yield ['id'=>++$seq,'kind'=>'avatar','parent'=>$r['member_id'],'root'=>'uploads','path'=>$r['pp_main_photo'],'name'=>basename($r['pp_main_photo']),'bytes'=>0];
        }
        $sql="SELECT r.* FROM downloads_files_records r JOIN downloads_files f ON f.file_id=r.record_file_id WHERE COALESCE(r.record_backup,'0')='0' AND COALESCE(r.record_hidden,'0')='0'";
        foreach ($this->s->all($sql) as $r) {
            $root=match($r['record_type']) {'upload'=>'downloads','ssupload'=>'screenshots',default=>null};
            if (!$root || !$r['record_location']) {$this->review('external download records');continue;}
            yield ['id'=>++$seq,'kind'=>'download','parent'=>$r['record_file_id'],'root'=>$root,'path'=>$r['record_location'],
                'name'=>$r['record_realname']?:basename($r['record_location']),'bytes'=>(int)$r['record_size'],'source'=>$r['record_id']];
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
        foreach ($tables as $table) {
            $row=0;
            foreach ($this->s->all("SELECT * FROM $table") as $r)
                yield ['id'=>++$id,'dataset'=>$table,'item'=>++$row,'data'=>$r];
        }
    }
}
