<?php
declare(strict_types=1);
require_once __DIR__.'/DumpReader.php';

/** An allowlisted column projection shared by SQL dumps and read-only PDO sources.
 * All identifiers used in local SQL come from MAP. Unknown tables and account
 * authentication fields are excluded before staging, even if the backup contains them.
 */
final class Source {
    public const MAP=[
        'core_applications'=>'app_directory app_version app_long_version',
        'core_sys_lang_words'=>'lang_id word_key word_default word_custom',
        'nexus_packages'=>'p_id p_group p_store p_member_groups p_type p_position p_renew_options p_subscription',
        'nexus_package_groups'=>'pg_id pg_parent',
        'core_menu'=>'id app extension config position parent permissions is_menu_child',
        'cms_pages'=>'page_id page_name page_title page_seo_name page_full_path page_type page_content page_folder_id page_has_error',
        'cms_page_widget_areas'=>'area_page_id area_widgets',
        'core_groups'=>'g_id g_name g_title g_view_board g_use_search g_access_cp g_hide_from_list g_post_new_topics g_reply_own_topics g_reply_other_topics g_ppd_limit g_ppd_unit g_use_pm g_pm_perday g_pm_flood_mins g_attach_max g_attach_per_post idm_restrictions idm_wait_period idm_throttling',
        'core_members'=>'member_id name email joined member_group_id mgroup_others last_activity last_visit last_login member_last_post temp_ban members_bitoptions members_bitoptions2 member_posts pp_reputation_points pp_main_photo pp_thumb_photo pp_photo_type pp_cover_photo pp_cover_offset signature member_title restrict_post achievements_points',
        'core_validating'=>'member_id new_reg',
        'core_members_logins'=>'member_id member_timestamp',
        'core_pfields_content'=>'member_id',
        'core_pfields_data'=>'pf_id pf_type pf_member_hide pf_admin_only pf_topic_hide pf_group_id pf_contains_pii',
        'core_rc_index'=>'id class content_id perm_id status num_reports first_report_date last_updated author item_id node_id',
        'core_rc_reports'=>'id rid report report_by date_reported report_type',
        'core_members_warn_logs'=>'wl_id wl_member wl_moderator wl_date wl_reason wl_points wl_note_member wl_note_mods wl_suspend wl_expire_date wl_removed_on',
        'core_voters'=>'vid vote_date tid member_id forum_id member_choices poll',
        'core_clubs_memberships'=>'club_id member_id joined status',
        'downloads_comments'=>'comment_id comment_fid comment_mid comment_date comment_open comment_text comment_is_anon',
        'downloads_reviews'=>'review_id review_fid review_mid review_date review_approved review_text review_rating review_author_response review_is_anon review_version review_author_name',
        'calendar_calendars'=>'cal_id cal_position cal_title_seo cal_color cal_club_id',
        'calendar_events'=>'event_id event_calendar_id event_member_id event_content event_title event_approved event_start_date event_end_date event_all_day event_timezone event_is_anon event_url event_recurring event_recurring_end_date event_cover_photo',
        'calendar_event_comments'=>'comment_id comment_eid comment_mid comment_date comment_approved comment_text comment_is_anon',
        'forums_forums'=>'id parent_id position name description sub_can_post forum_type forums_bit_type can_view_others hide_last_info password password_override name_seo redirect_url forum_redirect_url redirect_on password_protected club_id forums_bitoptions topics posts',
        'forums_topics'=>'tid forum_id title starter_id starter_name start_date last_post last_poster_id pinned state approved views posts topic_firstpost topic_archive_status topic_answered_pid topic_answered topic_featured poll_state featured moved_to is_anon is_future_entry',
        'forums_posts'=>'pid topic_id author_id author_name post_date post queued edit_time edit_name post_htmlstate new_topic is_anon post_is_anon',
        'forums_archive_posts'=>'archive_id archive_topic_id archive_author_id archive_author_name archive_content_date archive_content archive_queued archive_edit_time archive_original_pid archive_is_anon archive_post_is_anon is_anon',
        'core_tags'=>'tag_id tag_meta_app tag_meta_area tag_meta_id tag_text tag_prefix',
        'core_permission_index'=>'perm_type perm_type_id app perm_view perm_2 perm_3 perm_4 perm_5 perm_6 perm_7 owner_only friend_only authorized_users',
        'core_reactions'=>'reaction_id reaction_title reaction_value',
        'core_reputation_index'=>'id app type type_id member_id reaction rep_rating rep_date member_received',
        'core_follow'=>'follow_app follow_area follow_rel_id follow_member_id follow_added follow_notify_do',
        'core_attachments'=>'attach_id attach_file attach_location attach_member_id attach_filesize attach_date attach_ext attach_thumb_location attach_moderation_status attach_is_image attach_img_width attach_img_height attach_thumb_width attach_thumb_height',
        'core_attachments_map'=>'attachment_id location_key id1 id2 id3',
        'core_message_topics'=>'mt_id mt_title mt_date mt_start_time mt_starter_id mt_last_post_time mt_first_msg_id mt_is_deleted',
        'core_message_posts'=>'msg_id msg_topic_id msg_author_id msg_date msg_post msg_post_key',
        'core_message_topic_user_map'=>'map_topic_id map_user_id map_user_active map_user_banned map_has_unread map_user_left map_left_time',
        'core_polls'=>'pid tid choices start_date votes poll_question poll_only',
        'forums_polls'=>'pid tid choices start_date votes poll_question poll_only',
        'downloads_categories'=>'cid cparent cposition cname cdesc cclub_id copen',
        'downloads_files'=>'file_id file_name file_desc file_cat file_submitter file_submitted file_updated file_version file_open file_downloads file_views file_topicid file_pinned file_featured file_cost file_is_anon file_purchasable file_nexus file_renewal_term file_renewal_price file_published',
        'downloads_files_records'=>'record_id record_file_id record_type record_location record_realname record_size record_backup record_hidden',
        'core_clubs'=>'id name type created about owner',
        'core_clubs_members'=>'club_id member_id status joined'
    ];
    private const REQUIRED=[
        'core_groups'=>'g_id',
        'core_members'=>'member_id name member_group_id',
        'forums_forums'=>'id parent_id',
        'forums_topics'=>'tid forum_id title approved',
        'forums_posts'=>'pid topic_id author_id post_date post queued'
    ];
    private PDO $stage;
    private array $seen=[];
    private array $writers=[];
    private array $unknown=[];
    private ?string $inputDigest=null;
    private ?bool $internalPolicy=null;
    public function hasInternalPolicy(): bool {return $this->internalPolicy===true;}
    private string $prefix;
    private function __construct(string $prefix, private readonly ?ImportMediaHints $hints=null, private readonly ?ThemeBackup $themes=null) {
        ensure(preg_match('/^[a-zA-Z0-9_]*$/D',$prefix),'Table prefix must be alphanumeric or underscores.');
        $this->prefix=$prefix;
        // SQLite creates a temporary on-disk database and removes it when closed.
        $this->stage=new PDO('sqlite:',null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $this->stage->exec('PRAGMA trusted_schema=OFF; PRAGMA temp_store=FILE; PRAGMA cache_size=-16384');
        $this->stage->beginTransaction();
        foreach (self::MAP as $name=>$fields) {
            $cols=implode(' TEXT, ',explode(' ',$fields)).' TEXT';
            // An omitted nullable forum field is not proof of a public forum.
            // SQLite applies these defaults to missing columns in each INSERT
            // independently, even when a dump mixes different column lists.
            if ($name==='forums_forums') $cols=str_replace('club_id TEXT',"club_id TEXT DEFAULT 'unknown'",$cols);
            if ($name==='downloads_files') {
                // Distinguish an explicit SQL NULL from a price column omitted by the exporter.
                foreach (['file_cost','file_nexus','file_renewal_term','file_renewal_price'] as $field)
                    $cols=str_replace($field.' TEXT',$field." TEXT DEFAULT '__not_exported__'",$cols);
            }
            $this->stage->exec("CREATE TABLE $name ($cols)");
        }
    }
    private function table(string $table): ?string {
        if (!str_starts_with($table,$this->prefix)) return null;
        $name=substr($table,strlen($this->prefix));
        if (isset(self::MAP[$name])) return $name;
        if (preg_match('/^[a-zA-Z0-9_]+$/D',$name)) $this->unknown[$name]=true;
        return null;
    }
    private function writer(string $table,array $names): ?Closure {
        if ($table===$this->prefix.'core_sys_conf_settings') {
            $media=$this->hints?->invision('core_sys_conf_settings',$names);
            return function(array $row) use($media) {
                if ($media) $media($row);
                if (($row['conf_key']??null)!=='privacy_type') return;
                $mode=($row['conf_value']??'')!==''?$row['conf_value']:($row['conf_default']??'');
                $this->internalPolicy=$this->internalPolicy===null && $mode==='internal';
            };
        }
        // Feed the same SQL stream to the optional theme reader. Templates, scripts
        // and unrelated columns are never projected into the target database.
        if ($this->themes && $table!==$this->prefix.'core_applications') {
            $reader=$this->themes->reader($table,$this->prefix);
            if ($reader) return $reader;
        }
        if ($this->hints && str_starts_with($table,$this->prefix)) {
            $handler=$this->hints->invision(substr($table,strlen($this->prefix)),$names);
            if ($handler) return $handler;
        }
        $name=$this->table($table);
        if (!$name) return null;
        $fields=explode(' ',self::MAP[$name]);
        if ($name==='core_pfields_content') {
            foreach ($names as $candidate) {
                if (!preg_match('/^field_[0-9]{1,8}$/D',$candidate)) continue;
                if (!in_array($candidate,$this->seen[$name]??[],true))
                    $this->stage->exec("ALTER TABLE core_pfields_content ADD COLUMN $candidate TEXT");
                $fields[]=$candidate;
            }
        }
        // An absent club column must never be mistaken for an explicit SQL NULL.
        $club=match($name) {
            'calendar_calendars'=>'cal_club_id','downloads_categories'=>'cclub_id','forums_forums'=>'club_id',default=>null
        };
        $missingClub=$club && !in_array($club,$names,true);
        if ($missingClub) $names[]=$club;
        $columns=array_intersect($fields,$names);
        $this->seen[$name]=array_values(array_unique(array_merge($this->seen[$name]??[],$columns)));
        if (!$columns) return null;
        $key=$name.($missingClub?':unknown':'').':'.implode(',',$columns);
        if (isset($this->writers[$key])) return $this->writers[$key];
        $fields=implode(',',$columns);
        $slots=implode(',',array_fill(0,count($columns),'?'));
        $stmt=$this->stage->prepare("INSERT INTO $name ($fields) VALUES ($slots)");
        $themeWords=$name==='core_sys_lang_words'?$this->themes:null;
        return $this->writers[$key]=static function(array $r) use($stmt,$columns,$name,$missingClub,$themeWords,$club){
            if ($themeWords) $themeWords->languageWord($r);
            if ($missingClub) $r[$club]='unknown';
            $values=[];
            foreach ($columns as $field) {
                $v=$r[$field]??null;
                // Some review exports use a public byline instead of an
                // anonymity column. Never infer a name over an explicit flag.
                if ($field==='review_author_name' && array_key_exists('review_is_anon',$r)) $v=null;
                // Only retain whether an individual override exists.
                if ($name==='core_permission_index' && $field==='authorized_users') $v=($v===null || $v==='')?'0':'1';
                // Import no renewal details. These flags only exclude recurring packages.
                if ($name==='nexus_packages' && in_array($field,['p_renew_options','p_subscription'],true))
                    $v=in_array(strtolower(trim((string)$v)),['','0','[]','{}','null','false','a:0:{}'],true)?'0':'1';
                // Even a one-character numeric password is a restriction.
                if ($name==='forums_forums' && $field==='password') $v=($v===null || $v==='')?'0':'1';
                if ($name==='forums_forums' && $field==='password_override') $v=self::overrideGroups($v);
                if ($v!==null) ensure(mb_check_encoding((string)$v,'UTF-8'),"Invalid UTF-8 in $name.$field. Export as utf8mb4.");
                $values[]=$v;
            }
            $stmt->execute($values);
        };
    }
    // Only an explicit list of source group IDs can exempt members from a
    // forum password. Discard the whole value on ambiguous or invalid input.
    public static function overrideGroups(mixed $value): ?string {
        if (!is_string($value) && !is_int($value)) return null;
        $value=(string)$value;
        return strlen($value)<=8192 && preg_match('/^,?[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9})*,?$/D',$value)
            ?trim($value,','):null;
    }
    private function finish(): void {
        foreach (self::REQUIRED as $name=>$keys) {
            $missing=array_diff(explode(' ',$keys),$this->seen[$name]??[]);
            ensure(!$missing,"Missing required fields on $name: ".implode(', ',$missing).'. Check the table prefix and backup format.');
        }
        foreach (['core_members'=>'member_id','core_groups'=>'g_id','forums_forums'=>'id','forums_topics'=>'tid','forums_posts'=>'pid','core_attachments'=>'attach_id','core_message_topics'=>'mt_id','core_message_posts'=>'msg_id','downloads_files'=>'file_id'] as $name=>$key)
            $this->stage->exec("CREATE UNIQUE INDEX pk_$name ON $name($key)");
        foreach (['forums_posts'=>'topic_id','core_tags'=>'tag_meta_id','core_validating'=>'member_id','core_permission_index'=>'perm_type_id','core_attachments_map'=>'attachment_id','core_message_topic_user_map'=>'map_topic_id','core_message_posts'=>'msg_topic_id','downloads_files_records'=>'record_file_id'] as $name=>$key)
            $this->stage->exec("CREATE INDEX idx_$name ON $name($key)");
        // The archive's internal ID is not necessarily the original forum post ID.
        // Match the same key emitted by Backup::posts without scanning a whole thread for each file.
        $this->stage->exec('CREATE INDEX idx_archive_topic ON forums_archive_posts(archive_topic_id,
            CASE WHEN CAST(archive_original_pid AS INTEGER)>0 THEN archive_original_pid ELSE archive_id END)');
        $this->stage->exec('CREATE INDEX idx_archive_internal ON forums_archive_posts(archive_topic_id,archive_id)');
        $this->stage->commit();
        $this->writers=[];
    }
    public static function open(string $path,string $prefix,?ImportMediaHints $hints=null,?ThemeBackup $themes=null): self {
        $src=new self($prefix,$hints,$themes);
        if ($path==='@mysql') $src->mysql();
        else $src->inputDigest=(new DumpReader())->read($path,$src->writer(...));
        $src->finish();
        return $src;
    }
    public function inputDigest(): ?string {
        return $this->inputDigest;
    }
    private function mysql(): void {
        ensure(extension_loaded('pdo_mysql'),'Enable pdo_mysql or supply a .sql backup.');
        $name=getenv('CX_MYSQL_DATABASE')?:'';
        $user=getenv('CX_MYSQL_USER')?:'';
        $password=getenv('CX_MYSQL_PASSWORD')?:'';
        $port=(int)(getenv('CX_MYSQL_PORT')?:3306);
        ensure(preg_match('/^[A-Za-z0-9_-]+$/D',$name) && $user!=='' && $password!=='' && $port>0 && $port<=65535,'Set CX_MYSQL_DATABASE, CX_MYSQL_USER and CX_MYSQL_PASSWORD for a local read-only restored copy.');
        $pdo=new PDO("mysql:host=127.0.0.1;port=$port;dbname=$name;charset=utf8mb4",$user,$password,[
            PDO::ATTR_EMULATE_PREPARES=>false, PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            (PHP_VERSION_ID>=80400?Pdo\Mysql::ATTR_USE_BUFFERED_QUERY:PDO::MYSQL_ATTR_USE_BUFFERED_QUERY)=>false,
            (PHP_VERSION_ID>=80400?Pdo\Mysql::ATTR_MULTI_STATEMENTS:PDO::MYSQL_ATTR_MULTI_STATEMENTS)=>false
        ]);
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        $q=chr(96);
        try {
            $tables=$pdo->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tables as $table) {
                $name=$this->table($table);
                if (!$name) continue;
                $columns=$pdo->query("SHOW COLUMNS FROM $q$table$q")->fetchAll(PDO::FETCH_COLUMN);
                $write=$this->writer($table,$columns);
                if (!$write) continue;
                $fields=$q.implode($q.','.$q,$this->seen[$name]).$q;
                if ($name==='forums_forums') $fields=str_replace($q.'password'.$q,
                    "CASE WHEN COALESCE(OCTET_LENGTH(password),0)=0 THEN NULL ELSE 1 END AS ".$q.'password'.$q,$fields);
                foreach ($pdo->query("SELECT $fields FROM $q$table$q",PDO::FETCH_ASSOC) as $row) $write($row);
            }
        } finally {$pdo->exec('ROLLBACK');}
    }
    public function all(string $sql): PDOStatement {
        return $this->stage->query($sql);
    }
    public function has(string $table,string $column=''): bool {
        return isset($this->seen[$table]) && ($column==='' || in_array($column,$this->seen[$table],true));
    }
    public function inventory(): array {
        $counts=[];
        foreach ($this->seen as $table=>$fields) $counts[$table]=(int)$this->all("SELECT count(*) FROM $table")->fetchColumn();
        return ['tables'=>$counts,'unmappedTables'=>array_keys($this->unknown),'memberPoints'=>$this->has('core_members','achievements_points')];
    }
}
