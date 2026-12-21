<?php
declare(strict_types=1);
require_once __DIR__.'/GroupQuotas.php';
require_once __DIR__.'/Embeds.php';

/**
 * Experimental MySQL adapters. Column allowlists prevent password hashes,
 * recovery tokens and unrelated data from entering the temporary database.
 */
final class OtherForums {
    private const PHPBB=[
        'groups'=>'group_id group_name group_message_limit group_max_recipients',
        'users'=>'user_id username user_email group_id user_regdate user_type user_lastvisit user_sig',
        'user_group'=>'group_id user_id user_pending',
        'forums'=>'forum_id parent_id forum_name forum_desc forum_type forum_status left_id',
        'topics'=>'topic_id forum_id topic_title topic_poster topic_time topic_status topic_type topic_visibility topic_approved topic_views topic_moved_id poll_title poll_max_options poll_start',
        'poll_options'=>'topic_id poll_option_id poll_option_text poll_option_total',
        'posts'=>'post_id topic_id poster_id post_username post_time post_text post_visibility post_approved post_edit_time',
        'attachments'=>'attach_id post_msg_id in_message is_orphan physical_filename real_filename filesize',
        'bots'=>'user_id',
        'topics_watch'=>'topic_id user_id',
        'forums_watch'=>'forum_id user_id',
        'bookmarks'=>'topic_id user_id'
    ];
    private const XF=[
        'user_group'=>'user_group_id title',
        'user_profile'=>'user_id signature',
        'user'=>'user_id username email user_group_id secondary_group_ids register_date user_state is_banned last_activity',
        'node'=>'node_id parent_node_id node_type_id title description display_order',
        'thread'=>'thread_id node_id title user_id post_date discussion_open sticky discussion_state view_count discussion_type',
        'post'=>'post_id thread_id user_id username post_date message message_state last_edit_date',
        'attachment'=>'attachment_id data_id content_type content_id unassociated',
        'attachment_data'=>'data_id filename file_size file_hash file_key file_path',
        'forum_watch'=>'node_id user_id',
        'bookmark_item'=>'user_id content_type content_id',
        'thread_watch'=>'thread_id user_id'
    ];
    private const SMF=[
        'calendar'=>'id_event start_date end_date start_time end_time timezone title location id_member id_board id_topic',
        'membergroups'=>'id_group group_name max_messages',
        'members'=>'id_member member_name real_name email_address date_registered last_login id_group additional_groups id_post_group is_activated signature',
        'ban_items'=>'id_member',
        'categories'=>'id_cat name cat_order',
        'boards'=>'id_board id_cat id_parent name description board_order redirect',
        'topics'=>'id_topic id_board id_first_msg locked is_sticky num_views approved id_redirect_topic id_poll',
        'polls'=>'id_poll question max_votes hide_results',
        'poll_choices'=>'id_poll id_choice label votes',
        'messages'=>'id_msg id_topic id_member poster_name poster_time subject body modified_time approved',
        'log_notify'=>'id_member id_topic id_board',
        'attachments'=>'id_attach id_msg id_folder attachment_type filename file_hash size approved'
    ];
    private const MYBB=[
        'events'=>'eid uid name description visible private starttime endtime timezone usingtime repeats',
        'usergroups'=>'gid title isbannedgroup maxposts attachquota pmquota maxpmrecipients canpostattachments',
        'users'=>'uid username email usergroup additionalgroups regdate lastactive reputation signature avatar avatartype',
        'banned'=>'uid',
        'awaitingactivation'=>'uid type',
        'forums'=>'fid pid name description type disporder active open link linkto',
        'threads'=>'tid fid subject uid username dateline closed sticky views visible poll prefix',
        'threadprefixes'=>'pid prefix',
        'polls'=>'pid tid question options votes numoptions multiple maxoptions',
        'posts'=>'pid tid uid username dateline message edittime visible',
        'threadsubscriptions'=>'uid tid',
        'forumsubscriptions'=>'uid fid',
        'attachments'=>'aid pid filename attachname filesize visible'
    ];
    private const REQUIRED=[
        'phpbb'=>['users'=>'user_id','groups'=>'group_id','forums'=>'forum_id','topics'=>'topic_id','posts'=>'post_id'],
        'xenforo'=>['user'=>'user_id','user_group'=>'user_group_id','node'=>'node_id','thread'=>'thread_id','post'=>'post_id'],
        'smf'=>['membergroups'=>'id_group group_name','members'=>'id_member','categories'=>'id_cat name',
            'boards'=>'id_board id_cat id_parent name','topics'=>'id_topic id_board id_first_msg',
            'messages'=>'id_msg id_topic poster_time subject body'],
        'mybb'=>['usergroups'=>'gid title','users'=>'uid username','forums'=>'fid pid type name',
            'threads'=>'tid fid subject dateline','posts'=>'pid tid dateline message']
    ];
    private array $map;
    private PDO $db;
    private array $found=[];
    private array $skipped=[];
    // Shared settings tables also contain secrets. Retain only the named
    // numeric options in memory, never the configuration rows themselves.
    private const OPTIONS=[
        'smf'=>['settings','variable','value',['attachmentNumPerPostLimit','attachmentSizeLimit','attachmentPostLimit','attachmentEnable']],
        'mybb'=>['settings','name','value',['maxattachments','enableattachments']],
        'phpbb'=>['config','config_name','config_value',['max_attachments','max_filesize','attachment_quota','allow_attachments']],
        'xenforo'=>['option','option_id','option_value',['attachmentMaxPerMessage','attachmentMaxFileSize']]
    ];
    private array $options=[];
    private bool $sharedAttachmentLimits=false;
    private bool $smfDat=false;
    private ?bool $smf20=null;
    private string $prefix;
    public function __construct(private readonly string $family,?string $prefix=null,private readonly ?ImportMediaHints $hints=null,
        private readonly ?ForumTheme $theme=null,private readonly array $smfModules=[],
        private readonly ?SmfBoardRights $smfRights=null) {
        $this->map=match ($family) {
            'phpbb'=>self::PHPBB,'xenforo'=>self::XF,'smf'=>self::SMF,'mybb'=>self::MYBB,
            default=>throw new Problem('Choose phpbb, xenforo, smf or mybb.')
        };
        $this->prefix=$prefix??($family==='xenforo'?'xf_':$family.'_');
        ensure(preg_match('/^[A-Za-z0-9_]*$/D',$this->prefix),'Use an alphanumeric table prefix with optional underscores.');
        $this->db=new PDO('sqlite:',null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $this->db->beginTransaction();
        foreach ($this->map as $table=>$fields) {
            $names=implode(' TEXT, ',explode(' ',$fields));
            $this->db->exec("CREATE TABLE src_$table ($names TEXT)");
        }
    }
    private function prepare(string $table,array $fields): ?Closure {
        $core=$this->prepareCore($table,$fields);
        if (!$this->smfRights || $this->family!=='smf') return $core;
        // ACL records overlap the ordinary board, member, and settings rows.
        // Observe both during one pass of the exact same SQL stream.
        $rights=$this->smfRights->reader($table,$fields);
        if (!$core || !$rights) return $core??$rights;
        return static function(#[SensitiveParameter] array $row)use($core,$rights): void {
            $core($row);
            $rights($row);
        };
    }
    private function prepareCore(string $table,array $fields): ?Closure {
        if (!str_starts_with($table,$this->prefix)) return null;
        $name=substr($table,strlen($this->prefix));
        // Selected SMF modules own separate tables. Read them once alongside
        // the forum, without storing the add-ons' raw payloads in the snapshot.
        if ($name!=='settings' && ($reader=$this->theme?->reader($table,$this->prefix))) return $reader;
        if ($this->family==='smf') {
            if ($name!=='settings') foreach ($this->smfModules as $module) {
                if ($read=$module->reader($table,$this->prefix)) return $read;
            }
        }
        [$config,$key,$value,$allowed]=self::OPTIONS[$this->family];
        if ($name===$config) {
            if (array_diff([$key,$value],$fields)) return null;
            return function(array $r) use($key,$value,$allowed): void {
                $option=$r[$key]??null;
                if ($this->hints && is_string($option)) $this->hints->setting($this->family,$option,$r[$value]??null);
                if (is_string($option)) $this->theme?->setting($option,$r[$value]??null);
                if ($this->family==='smf' && is_string($option)) {
                    foreach ($this->smfModules as $module)
                        if ($module instanceof SmfGallery || $module instanceof SmfPages) $module->setting($option,$r[$value]??null);
                }
                if ($this->family==='smf' && $option==='smfVersion') {
                    $this->smfDat=(bool)preg_match('/^2\.1(?:\.|$)/D',(string)($r[$value]??''));
                    // Only one explicit 2.0 version can select the legacy naming convention.
                    $this->smf20=$this->smf20===null && preg_match('/^2\.0(?:\.[0-9]+)?$/D',(string)($r[$value]??''));
                }
                if (!in_array($option,$allowed,true)) return;
                // Reject duplicate keys rather than taking the last row.
                $this->options[$option]=array_key_exists($option,$this->options)?null:self::quantity($r[$value]);
            };
        }
        if (!isset($this->map[$name])) return null;
        $cols=array_values(array_intersect(explode(' ',$this->map[$name]),$fields));
        ensure($cols,"Unsupported schema for $table.");
        $this->found[$name]=array_unique(array_merge($this->found[$name]??[],$cols));
        $list=implode(',',$cols);
        $marks=implode(',',array_fill(0,count($cols),'?'));
        $stmt=$this->db->prepare("INSERT INTO src_$name ($list) VALUES ($marks)");
        return static function($r) use($cols,$stmt) {
            $stmt->execute(array_map(static fn($k)=>$r[$k]??null,$cols));
        };
    }
    private function scan(string $sql): PDOStatement {return $this->db->query($sql);}
    // A private suggestion only. The normal signature reviewer will strip links
    // and markup again and still requires the owner to publish it explicitly.
    private static function draftSignature(string $value): array {
        $text=trim(mb_substr($value,0,8192));
        if ($text==='') return [];
        $text=preg_replace('~<(script|style|iframe|object)\b[^>]*>.*?</\1\s*>~is','',$text)??'';
        $text=preg_replace('~<br\s*/?>\n?~i',"\n",$text)??'';
        $text=trim(strip_tags($text));
        return $text===''?[]:['signature'=>$text];
    }

    /** Old SMF add-ons stored either a video ID or a URL. Only the ID survives
     * validation. The reader's normal embed settings still govern playback. */
    private static function forumVideo(string $source,bool $allowId=false): string {
        $source=trim($source);
        if ($allowId && preg_match('/^[A-Za-z0-9_-]{11}$/D',$source)) $id=$source;
        else {
            if (strlen($source)>2048 || !preg_match('~^(?:https?:)?//([a-z0-9.-]+)/(.+)$~iD',$source,$m)) return '';
            // Historical regional and Gaming share links use the same video IDs.
            $host=strtolower($m[1]);
            if (in_array($host,['se.youtube.com','au.youtube.com','gaming.youtube.com'],true)) $host='www.youtube.com';
            // Older /v/ links used an ampersand before the first option.
            $path=preg_replace('~^v/([A-Za-z0-9_-]{11})&~','v/$1?',$m[2]);
            $id=PostEmbeds::video('https://'.$host.'/'.$path);
        }
        return $id===''?'':'https://www.youtube.com/watch?v='.$id;
    }

    /** Convert the source's text syntax, never run a source formatter or fetch media. */
    private static function postText(string $raw,bool $phpbb=false,bool $smf=false,bool $mybb=false): string {
        $raw=str_replace(["\r\n","\r"],"\n",$raw);
        $s9e=$phpbb && preg_match('~^\s*<[rt]>~',$raw);
        // s9e stores the original opening/closing BBCode in <s>/<e> text.
        // A <br/> followed by its source newline is one break. Ignore all XML
        // attributes and never expand a document type or an external entity.
        if ($s9e) {
            $raw=preg_replace('~<br\s*/?>\n?~i',"\n",$raw);
            $raw=preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is','',$raw)??$raw;
            $text=html_entity_decode(strip_tags($raw),ENT_QUOTES|ENT_HTML5,'UTF-8');
        } else $text=plain($raw);
        if (str_contains($text,'[') && !($s9e && str_starts_with(ltrim($raw),'<t>'))) {
            // Older phpBB versions suffix tag names with a per-post UID.
            if ($phpbb) $text=preg_replace('~\[(/?(?:[bius*]|url|quote|list|code|img)(?:=[^\]\n]{1,2048})?):[a-z0-9]{5,12}\]~i','[$1]',$text)??$text;
            if (($smf || $mybb) && stripos($text,'youtu')!==false && preg_match('~\x60{3}|‵‵‵~',$text)) {
                // Leave literal fenced samples alone, including unclosed fences.
                $parts=preg_split('~(^[ \t]*(?:\x60{3}|‵‵‵)[a-z0-9_+.-]{0,24}[ \t]*$)~im',$text,-1,PREG_SPLIT_DELIM_CAPTURE);
                foreach ($parts as $i=>$part) if ($i%4===0) $parts[$i]=self::bbText($part,$smf,$mybb);
                $text=implode('',$parts);
            } else $text=self::bbText($text,$smf,$mybb);
        }
        // Other remote URLs must stay links even when video cards are on.
        if (stripos($text,'http')!==false || ($smf && stripos($text,'youtu')!==false)) {
            $fenced=false;
            $blocks='~^[ \t]*(?:(?:\x60{3}|‵‵‵)[a-z0-9_+.-]{0,24}|((?:https?:)?//[^\s<>]{1,2048}))[ \t]*$~im';
            $text=preg_replace_callback($blocks,static function(array $m) use (&$fenced,$smf,$mybb):string {
                if (!isset($m[1])) $fenced=!$fenced;
                if ($fenced || !isset($m[1])) return $m[0];
                if (($smf || $mybb) && ($video=self::forumVideo($m[1]))!=='') return $video;
                return str_starts_with($m[1],'//')?$m[0]:'Link: '.$m[1];
            },$text)??$text;
        }
        // Snapshot content is passed through importedPostText once more.
        return htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE|ENT_HTML5,'UTF-8');
    }
    private static function bbText(string $text,bool $smf=false,bool $mybb=false): string {
        $extra=$smf?'|iurl|move|glow|shadow|sup|sub|table|tr|td|hr|me':'';
        if ($smf && stripos($text,'youtu')!==false) $extra.='|php|nobbc';
        $pattern='~\[(/?)(b|i|u|s|strike|del|list|li|\*|quote|code|url|img|media|video|youtube|size|color|font|center'.$extra.')([ =][^\]\n]{0,2048})?\]~i';
        $marks=['b'=>'**','i'=>'*','u'=>'++','s'=>'~~','strike'=>'~~','del'=>'~~'];
        $out='';$cursor=0;$number=0;$quoteDepth=0;
        $fence=str_repeat(chr(96),3);
        while (preg_match($pattern,$text,$m,PREG_OFFSET_CAPTURE,$cursor)) {
            [$literal,$pos]=$m[0];
            $part=substr($text,$cursor,$pos-$cursor);
            $out.=$quoteDepth?str_replace("\n","\n> ",$part):$part;
            $cursor=$pos+strlen($literal);
            $tag=strtolower($m[2][0]);$end=$m[1][0]==='/';
            $option=trim($m[3][0]??''," =\"'");
            if (isset($marks[$tag])) $out.=$marks[$tag];
            elseif (in_array($tag,['code','php','nobbc'],true) && !$end) {
                $close='[/'.$tag.']';
                $stop=stripos($text,$close,$cursor);
                if ($stop===false) return $out.$literal.substr($text,$cursor);
                $out.="\n".$fence."\n".substr($text,$cursor,$stop-$cursor)."\n".$fence."\n";
                $cursor=$stop+strlen($close);
            } elseif (!$end && (($smf && in_array($tag,['youtube','media','video'],true))
                    || ($mybb && $tag==='video' && strtolower($option)==='youtube'))) {
                if (!preg_match('~\G([^\[\]]{1,2048})\[/'.$tag.'\]~i',$text,$clip,0,$cursor)) continue;
                $video=self::forumVideo($clip[1],$tag==='youtube' || strtolower($option)==='youtube');
                if ($video==='') continue;
                $cursor+=strlen($clip[0]);
                if (!$quoteDepth && $out!=='' && !str_ends_with($out,"\n")) $out.="\n";
                $out.=$video;
                if (!$quoteDepth && isset($text[$cursor]) && $text[$cursor]!=="\n") $out.="\n";
            } elseif (($tag==='url' || $tag==='iurl') && !$end) {
                if (!preg_match('~\G([^\[\]\n]{1,2048})\[/'.$tag.'\]~i',$text,$url,0,$cursor)) continue;
                $cursor+=strlen($url[0]);
                $label=trim($url[1]);$href=$option?:$label;
                if ($smf && ($video=self::forumVideo($href))!=='') {
                    if ($label===$href || self::forumVideo($label)===$video) {
                        $out.=$video;
                        continue;
                    }
                    $href=$video;
                }
                $out.=strlen($label)<=300 && strlen($href)<=2048 && preg_match('~^https?://[^\s<>"()\\\\]+$~iD',$href)
                    && filter_var($href,FILTER_VALIDATE_URL) && parse_url($href,PHP_URL_USER)===null
                    ?'['.$label.']('.$href.')':$label;
            } elseif ($tag==='table' || $tag==='tr') {
                // Preserve readable rows without importing HTML or presentation effects.
                if ($out!=='' && !str_ends_with($out,"\n")) $out.="\n";
            } elseif ($tag==='td' && $end && preg_match('~\G[ \t]*\[td\]~i',$text,$next,0,$cursor)) {
                $out.=' | ';
            } elseif ($tag==='hr' && !$end) {
                $out.="\n---\n";
            } elseif ($tag==='me' && !$end) {
                $out.='* '.($option!==''?$option.' ':'');
            } elseif ($tag==='list') {
                $number=!$end && in_array(strtolower($option),['1','a','decimal','type=decimal'],true)?1:0;
                if ($end && isset($text[$cursor]) && $text[$cursor]!=="\n") $out.="\n";
            } elseif (($tag==='li' || $tag==='*') && !$end) {
                if ($out!=='' && !str_ends_with($out,"\n")) $out.="\n";
                $out.=$number?$number++.'. ':'- ';
            } elseif ($tag==='quote') {
                if (!$end && ++$quoteDepth===1) {
                    if ($out!=='' && !str_ends_with($out,"\n")) $out.="\n";
                    $out.='> ';
                } elseif ($end && $quoteDepth>0 && --$quoteDepth===0) {
                    if (isset($text[$cursor]) && $text[$cursor]!=="\n") $out.="\n";
                }
            }
        }
        return $out.substr($text,$cursor);
    }
    private static function quantity(?string $raw): ?int {
        return $raw!==null && preg_match('/^(?:0|[1-9][0-9]{0,9})$/D',$raw)?(int)$raw:null;
    }
    private function groupRecord(array $r): array {
        $group=['id'=>$r['id'],'name'=>$r['name']];
        $limits=$review=[];
        $disabled=($this->options['attachmentEnable']??1)===0 || ($this->options['enableattachments']??1)===0;
        foreach ($this->options as $key=>$n) {
            // These are shared posting ceilings, not permissions. Applying
            // them to existing groups cannot cover ungrouped or future users.
            $review['unsupported-scope']=true;
            if ($n===null) {$review['invalid-value']=true;continue;}
            if (!$n || $disabled) continue; // No inferred denial from a zero source value.
            switch ($key) {
                case 'attachmentNumPerPostLimit':
                case 'maxattachments':
                case 'attachmentMaxPerMessage':
                    if ($n<=20) $limits['attachment_count']=$n;
                    else $review['invalid-value']=true;
                    break;
                case 'attachmentPostLimit':
                    if ($n<=GROUP_QUOTA_FIELDS['attachment_total_kib'][1]) $limits['attachment_total_kib']=$n;
                    else $review['invalid-value']=true;
                    break;
                case 'attachmentSizeLimit':
                    if ($n>5120) $review['invalid-value']=true;
                    elseif ($n%1024===0) $limits['attachment_mib']=intdiv($n,1024);
                    else $limits['attachment_kib']=$n;
                    break;
                case 'attachmentMaxFileSize':
                    $review['unsupported-unit']=true;
                    break;
                default:
                    // phpBB allows attachment exemptions and extension-specific
                    // overrides. Its board storage ceiling is not per member.
                    break;
            }
        }
        if ($limits) $this->sharedAttachmentLimits=true;
        foreach (['max_messages','pmquota','maxpmrecipients','group_message_limit','group_max_recipients'] as $key) {
            if (!isset($r[$key])) continue;
            $n=self::quantity($r[$key]);
            if ($n===null) $review['invalid-value']=true;
            elseif ($n>0) $review['unsupported-scope']=true; // Mailbox capacity or recipients, never daily sends.
        }
        if (isset($r['canpostattachments']) && $r['canpostattachments']!=='1')
            $review['unsupported-scope']=true; // Forum overrides can change the permission.
        if (isset($r['attachquota'])) {
            // MyBB stores a retained KiB quota. Zero means unlimited there.
            $kb=self::quantity($r['attachquota']);
            if ($kb===null || $kb>1024000000) $review['invalid-value']=true;
            elseif ($kb>0) {
                if ($kb%1024===0) $limits['attachment_storage_mib']=intdiv($kb,1024);
                else $limits['attachment_storage_kib']=$kb;
            }
        }
        if (isset($r['maxposts'])) {
            $n=self::quantity($r['maxposts']);
            if ($n===null || $n>10000) $review['invalid-value']=true;
            elseif ($n>0) {
                // Preserve MyBB's number but flag the change from a moving
                // 24-hour window to CommunityEx's UTC calendar day.
                $limits['posts']=$n;
                $review['rolling-window']=true;
            }
        }
        if ($limits) $group['limits']=$limits;
        if ($review) $group['limitsReview']=array_keys($review);
        return $group;
    }
    private function validateTables(): void {
        foreach (self::REQUIRED[$this->family] as $table=>$columns) {
            ensure(isset($this->found[$table]),"Missing tables. Check forum type and prefix (expected $table).");
            $keys=explode(' ',$columns);
            $missing=array_diff($keys,$this->found[$table]);
            ensure(!$missing,"Missing fields in $table: ".implode(', ',$missing));
            $this->db->exec("CREATE UNIQUE INDEX pk_$table ON src_$table ($keys[0])");
        }
        // Never resolve a duplicate source ID to the first file or post that happens to match.
        $ids=match($this->family){
            'xenforo'=>['attachment'=>'attachment_id','attachment_data'=>'data_id'],
            'smf'=>['attachments'=>'id_attach'],'mybb'=>['attachments'=>'aid'],'phpbb'=>['attachments'=>'attach_id']
        };
        foreach ($ids as $table=>$key) {
            $this->db->exec("CREATE INDEX owner_$table ON src_$table ($key)");
            $this->db->exec("CREATE TEMP VIEW linked_$table AS SELECT s.* FROM src_$table s
                WHERE NOT EXISTS (SELECT 1 FROM src_$table d WHERE d.$key=s.$key AND d.rowid<>s.rowid)");
        }
        // Apply the same exclusions to topics, posts, subscriptions and files.
        // All views are in the temporary SQLite store. The dump stays read-only.
        if ($this->family==='smf') {
            ensure(array_intersect(['member_name','real_name'],$this->found['members']),'Missing SMF member names.');
            $this->db->exec("CREATE TEMP VIEW transfer_topics AS SELECT * FROM src_topics WHERE COALESCE(id_redirect_topic,'0')='0'");
            $this->db->exec('CREATE TEMP VIEW transfer_posts AS SELECT m.* FROM src_messages m JOIN transfer_topics t ON t.id_topic=m.id_topic');
            // A missing board ID could otherwise accidentally match a generated category ID.
            ensure(!$this->scan('SELECT 1 FROM transfer_topics t LEFT JOIN src_boards b ON t.id_board=b.id_board WHERE b.id_board IS NULL LIMIT 1')->fetchColumn(),'Missing SMF board for topic.');
            $this->skipped['redirects']=(int)$this->scan("SELECT count(*) FROM src_topics WHERE id_redirect_topic<>'0'")->fetchColumn();
            $this->skipped['unlinked posts']=(int)$this->scan('SELECT count(*) FROM src_messages m LEFT JOIN src_topics t ON t.id_topic=m.id_topic WHERE t.id_topic IS NULL')->fetchColumn();
        } elseif ($this->family==='mybb') {
            $this->db->exec('CREATE INDEX poll_thread ON src_polls(tid,pid)');
            $this->db->exec("CREATE TEMP VIEW transfer_topics AS SELECT * FROM src_threads
                WHERE COALESCE(visible,'0')<>'-2' AND COALESCE(closed,'') NOT LIKE 'moved|%'");
            $this->db->exec("CREATE TEMP VIEW transfer_posts AS SELECT p.* FROM src_posts p JOIN transfer_topics t ON p.tid=t.tid WHERE COALESCE(p.visible,'0')<>'-2'");
            $this->skipped['redirects']=(int)$this->scan("SELECT count(*) FROM src_threads WHERE closed LIKE 'moved|%'")->fetchColumn();
            $this->skipped['draft topics']=(int)$this->scan("SELECT count(*) FROM src_threads WHERE visible='-2'")->fetchColumn();
            $this->skipped['draft posts']=(int)$this->scan("SELECT count(*) FROM src_posts WHERE visible='-2'")->fetchColumn();
            $this->skipped['unlinked posts']=(int)$this->scan("SELECT count(*) FROM src_posts p LEFT JOIN src_threads t ON p.tid=t.tid WHERE t.tid IS NULL AND COALESCE(p.visible,'0')<>'-2'")->fetchColumn();
        } elseif ($this->family==='phpbb') {
            $this->db->exec('CREATE INDEX poll_topic ON src_poll_options(topic_id)');
            // Exclude only known crawler accounts, never members whose name looks like a bot.
            $this->db->exec('CREATE INDEX bot_accounts ON src_bots(user_id)');
            $this->db->exec("CREATE TEMP VIEW transfer_users AS SELECT u.* FROM src_users u
                WHERE u.user_id<>'1' AND NOT EXISTS (SELECT 1 FROM src_bots b WHERE b.user_id=u.user_id)");
            $bots=(int)$this->scan('SELECT COUNT(*) FROM src_users WHERE user_id IN (SELECT user_id FROM src_bots)')->fetchColumn();
            if ($bots) $this->skipped['phpBB bot accounts']=$bots;
            $this->db->exec("CREATE TEMP VIEW transfer_posts AS SELECT p.* FROM src_posts p LEFT JOIN src_topics t ON t.topic_id=p.topic_id
                WHERE COALESCE(t.topic_moved_id,'0')='0'");
        } else {
            $this->db->exec("CREATE TEMP VIEW transfer_posts AS SELECT p.* FROM src_post p LEFT JOIN src_thread t ON t.thread_id=p.thread_id
                WHERE COALESCE(t.discussion_type,'')<>'redirect'");
        }
    }
    private static function smfLegacySuffix(?string $filename): ?string {
        if ($filename===null || strlen($filename)>255) return null;
        $name=html_entity_decode($filename,ENT_QUOTES|ENT_HTML5,'UTF-8');
        if (!preg_match('~^[\x20-\x7e]+$~D',$name) || preg_match('~[\\\\/:?<>|*"]~',$name)
            || str_contains($name,'..') || str_starts_with($name,'.') || $name!==trim($name)) return null;
        $stem=str_replace(' ','_',preg_replace('~[^a-zA-Z0-9._ -]~','',$name));
        if (!preg_match('/[a-zA-Z0-9]/',$stem)) return null;
        // SMF used MD5 of the normalized filename as part of the storage key.
        // The media scanner checks the actual bytes separately.
        return str_replace('.','_',$stem).md5($stem);
    }
    private function media(): Generator {
        $query=match ($this->family) {
            'smf'=>"SELECT a.id_attach id,a.id_msg parent,a.filename,a.size bytes,a.file_hash,a.id_folder
                FROM linked_attachments a JOIN transfer_posts p ON p.id_msg=a.id_msg WHERE a.attachment_type='0' AND a.approved='1'",
            'mybb'=>"SELECT a.aid id,a.pid parent,a.filename,a.filesize bytes,a.attachname path
                FROM linked_attachments a JOIN transfer_posts p ON p.pid=a.pid WHERE a.visible='1'",
            'phpbb'=>"SELECT a.attach_id id,a.post_msg_id parent,a.real_filename filename,a.filesize bytes,a.physical_filename path
                FROM linked_attachments a JOIN transfer_posts p ON p.post_id=a.post_msg_id WHERE a.in_message='0' AND a.is_orphan='0'",
            'xenforo'=>"SELECT a.attachment_id id,a.content_id parent,d.data_id,d.filename,d.file_size bytes,d.file_key,d.file_hash,d.file_path
                FROM linked_attachment a JOIN linked_attachment_data d ON d.data_id=a.data_id
                JOIN transfer_posts p ON p.post_id=a.content_id WHERE a.content_type='post' AND a.unassociated='0'"
        };
        $multi=false;
        if ($this->family==='smf') {
            // Preserve the flat layout on single-folder installations. A copy
            // from multiple directories is staged beneath numeric folder IDs.
            $legacy=$this->smf20?" OR file_hash=''":'';
            $folders=(int)$this->scan("SELECT count(DISTINCT id_folder) FROM ($query)
                WHERE ((length(file_hash)=40 AND file_hash NOT GLOB '*[^0-9A-Fa-f]*')$legacy)
                AND id_folder<>'' AND id_folder NOT GLOB '*[^0-9]*'")->fetchColumn();
            $multi=$folders>1;
            if ($multi) $this->skipped['SMF upload folders to arrange by ID']=$folders;
        }
        $table=$this->family==='xenforo'?'src_attachment':'src_attachments';
        $excluded=(int)$this->scan("SELECT count(*) FROM $table")->fetchColumn();
        foreach ($this->scan($query) as $r) {
            $excluded--;
            if (!self::quantity($r['id']) || !self::quantity($r['parent']) ||
                (int)$r['bytes']<1 || (string)(int)$r['bytes']!==$r['bytes']) {
                $this->recordSkip('invalid attachment IDs or sizes');
                continue;
            }
            $path=$r['path']??'';
            $extra=[];
            if ($this->family==='smf') {
                $suffix=null;
                if (preg_match('/^[a-f0-9]{40}$/iD',$r['file_hash']??'')) {
                    $suffix=$r['file_hash'].($this->smfDat?'.dat':'');
                } elseif ($this->smf20 && $r['file_hash']==='') {
                    $suffix=self::smfLegacySuffix($r['filename']);
                }
                if ($suffix===null) {
                    $this->recordSkip('legacy filenames');
                    continue;
                }
                $folder=$r['id_folder'];
                if (($multi || $folder!==null) && self::quantity($folder)===null) {
                    $this->recordSkip('invalid SMF attachment folders');
                    continue;
                }
                $path=($multi?$folder.'/':'').$r['id'].'_'.$suffix;
                $extra=['sourceFolder'=>$folder];
            } elseif ($this->family==='xenforo') {
                // Native originals live under internal_data/attachments.
                // Never use an add-on's file_path or a thumbnail as the original.
                if (($r['file_path']??'')!=='') {
                    $this->recordSkip('custom XenForo attachment storage');
                    continue;
                }
                $dataId=self::quantity($r['data_id']);
                $hasKey=in_array('file_key',$this->found['attachment_data']??[],true);
                $key=$hasKey?$r['file_key']:$r['file_hash'];
                if (!$dataId || !preg_match($hasKey?'/^[a-zA-Z0-9_-]{1,128}$/D':'/^[a-f0-9]{32}$/iD',$key??'')) {
                    $this->recordSkip('invalid XenForo attachment keys');
                    continue;
                }
                $path=intdiv($dataId,1000).'/'.$dataId.'-'.$key.'.data';
                $extra=['sourceDataId'=>$dataId];
            } elseif ($this->family==='mybb') $extra=['sourceFolder'=>null];
            // These adapters use generated physical names. The display name
            // is never a fallback path, even when the backup omits a column.
            if (!self::validPath($path)) {
                $this->recordSkip('invalid paths');
                continue;
            }
            yield ['id'=>$r['id'],'kind'=>'post','parent'=>$r['parent'],'root'=>'uploads','path'=>$path,
                'name'=>$r['filename']?:basename($path),'bytes'=>(int)$r['bytes']]+$extra;
        }
        $this->skipped['unlinked or excluded attachments']=$excluded;
        if ($this->family==='mybb') {
            // Uploaded MyBB avatars belong under the same approved uploads root.
            // Never fetch remote avatars or accept an arbitrary path from a profile.
            $seq=(int)$this->scan('SELECT MAX(CAST(aid AS INTEGER)) FROM src_attachments')->fetchColumn();
            foreach ($this->scan("SELECT uid,avatar FROM src_users WHERE avatartype='upload' AND avatar<>''") as $row) {
                if (!preg_match('~^(?:\./)?uploads/(avatars/avatar_([1-9]\d{0,9})\.(?:png|jpe?g|gif|webp))(?:\?dateline=\d{1,12})?$~iD',$row['avatar'],$m)
                    || $m[2]!==$row['uid'] || $seq>=PHP_INT_MAX) {
                    $this->recordSkip('unsupported MyBB avatar paths');
                    continue;
                }
                yield ['id'=>++$seq,'kind'=>'avatar','parent'=>$row['uid'],'root'=>'uploads',
                    'path'=>$m[1],'name'=>basename($m[1]),'bytes'=>0];
            }
        }
    }
    private function recordSkip(string $reason): void {
        $this->skipped[$reason]=1+($this->skipped[$reason]??0);
    }
    private static function validPath(string $path): bool {
        if (strlen($path)>4096) return false;
        foreach (explode('/',$path) as $part) {
            if (!preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._-]{0,254}$/D',$part) || str_ends_with($part,'.') ||
                preg_match('/^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)/iD',$part)) return false;
        }
        return true;
    }
    // Use the same private, hidden event projection as the other importers.
    // MyBB's serialized repetition settings must never be deserialized.
    private function calendar(bool $smf): Generator {
        $table=$smf?'src_calendar':'src_events';
        foreach ($this->scan("SELECT * FROM $table") as $r) {
            if (!$smf && $r['private']!=='0') {
                $this->recordSkip('private or unclassified calendar events');
                continue;
            }
            $id=filter_var($smf?$r['id_event']:$r['eid'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$id) {
                $this->recordSkip('invalid calendar event IDs');
                continue;
            }
            if ($smf) {
                $allDay=($r['start_time']??'')==='';
                $start=trim($r['start_date'].' '.$r['start_time']);
                $end=$r['end_date']?trim($r['end_date'].' '.$r['end_time']):'';
                $info=['event_timezone'=>$r['timezone']?:'UTC','event_member_id'=>$r['id_member'],
                    'event_title'=>$r['title'],'event_content'=>$r['location'],
                    'source_board_id'=>$r['id_board'],'source_topic_id'=>$r['id_topic']];
            } else {
                $allDay=$r['usingtime']!=='1';
                // Timed values are Unix timestamps. Restore the calendar day
                // for date-only values using the original numeric UTC offset.
                $offset=is_numeric($r['timezone']) && abs((float)$r['timezone'])<=14?(int)round((float)$r['timezone']*3600):0;
                $date=static fn(?string $stamp):string=>preg_match('/^[1-9]\d{8,9}$/D',$stamp??'')
                    ?($allDay?gmdate('Y-m-d',(int)$stamp+$offset):$stamp):'';
                $start=$date($r['starttime']);$end=$date($r['endtime']);
                $repeating=!in_array($r['repeats'],[null,'','0','a:0:{}'],true);
                if ($repeating) $end=''; // End of the series is not the end of the first occurrence.
                $info=['event_timezone'=>'UTC','event_member_id'=>$r['uid'],'event_title'=>$r['name'],
                    'event_content'=>self::postText((string)$r['description']),'event_approved'=>$r['visible']==='1'?1:0,
                    'event_recurring'=>$repeating?'review':'','source_offset_seconds'=>$offset];
            }
            $info+=['event_id'=>$id,'event_start_date'=>$start,'event_end_date'=>$end,
                'event_all_day'=>(int)$allDay,'event_is_anon'=>0];
            yield ['id'=>$id,'item'=>$id,'dataset'=>'calendar_events','data'=>$info];
        }
    }
    // The normal importer stages these totals for review. No voter or ballot
    // records enter the snapshot, even for public results.
    private function smfPoll(string $id): ?array {
        if (!self::quantity($id)) return null;
        $poll=$this->db->prepare('SELECT question,max_votes,hide_results FROM src_polls WHERE id_poll=?
            AND (SELECT count(*) FROM src_topics WHERE id_poll=?)=1 LIMIT 2');
        $poll->execute([$id,$id]);
        $polls=$poll->fetchAll();
        if (count($polls)!==1 || $polls[0]['hide_results']!=='0') return null;
        $question=$polls[0]['question']??'';
        $max=self::quantity($polls[0]['max_votes']);
        if (!$max || mb_strlen($question)>2000 || plain($question)==='') return null;
        $labels=$votes=[];
        $choices=$this->db->prepare('SELECT id_choice,label,votes FROM src_poll_choices WHERE id_poll=?
            ORDER BY CAST(id_choice AS INTEGER) LIMIT 501');
        $choices->execute([$id]);
        foreach ($choices as $row) {
            $key=self::quantity($row['id_choice']);
            $n=self::quantity($row['votes']);
            $label=$row['label']??'';
            if ($key===null || isset($labels[$key]) || $n===null || $n>2147483647 ||
                mb_strlen($label)>3000 || plain($label)==='') return null;
            $labels[$key]=$label;
            $votes[$key]=$n;
        }
        if (count($labels)<max(2,$max) || count($labels)>500) return null;
        return ['choices'=>[['question'=>$question,'multi'=>$max>1,
            'choice'=>array_values($labels),'votes'=>array_values($votes)]]];
    }
    // Only retain aggregate poll totals. Match the thread as well as the poll
    // ID so a damaged reference cannot borrow another discussion's results.
    private function boardPoll(array $topic,bool $phpbb): ?array {
        $labels=$votes=[];
        if ($phpbb) {
            $max=self::quantity($topic['poll_max_options']);
            $question=$topic['poll_title'];
            if (!$max || !self::quantity($topic['poll_start'])) return null;
            $q=$this->db->prepare('SELECT * FROM src_poll_options WHERE topic_id=? ORDER BY CAST(poll_option_id AS INTEGER) LIMIT 501');
            $q->execute([$topic['topic_id']]);
            foreach ($q as $row) {
                $key=self::quantity($row['poll_option_id']);
                if ($key===null || array_key_exists($key,$labels)) return null;
                $labels[$key]=$row['poll_option_text'];
                $votes[$key]=self::quantity($row['poll_option_total']);
            }
            $multi=$max>1;
        } else {
            if (!self::quantity($topic['poll'])) return null;
            $q=$this->db->prepare('SELECT * FROM src_polls WHERE tid=? AND pid=? LIMIT 2');
            $q->execute([$topic['tid'],$topic['poll']]);
            $p=$q->fetch();
            if (!$p || $q->fetch() || !in_array($p['multiple'],['0','1'],true)) return null;
            $question=$p['question'];
            $multi=$p['multiple']==='1';
            $max=$multi?self::quantity($p['maxoptions']):1;
            $labels=explode('||~|~||',$p['options']??'',501);
            $votes=array_map(self::quantity(...),explode('||~|~||',$p['votes']??'',501));
            if (count($labels)!==self::quantity($p['numoptions']) || count($votes)!==count($labels) || $max===null) return null;
        }
        if (count($labels)<max(2,$max) || count($labels)>500 || !is_string($question)
            || mb_strlen($question)>2000 || plain($question)==='') return null;
        foreach ($labels as $key=>$label) {
            if (!is_string($label) || mb_strlen($label)>3000 || plain($label)==='' ||
                $votes[$key]===null || $votes[$key]>2147483647) return null;
        }
        return ['choices'=>[['question'=>$question,'multi'=>$multi,'choice'=>array_values($labels),'votes'=>array_values($votes)]]];
    }
    // SMF and phpBB store display labels as HTML entities. Decode exactly once here.
    // All renderers still escape these values as ordinary text.
    public static function smfTitle(string $name): string {
        return html_entity_decode($name,ENT_QUOTES|ENT_HTML5,'UTF-8');
    }
    private function smfAndMybb(string $kind): Generator {
        $smf=$this->family==='smf';
        switch ($kind) {
            case 'history':
                yield from $this->calendar($smf);
                return;
            case 'groups':
                $q=$smf?'SELECT id_group id,group_name name,max_messages FROM src_membergroups':
                    'SELECT gid id,title name,maxposts,attachquota,pmquota,maxpmrecipients,canpostattachments FROM src_usergroups';
                foreach ($this->scan($q) as $r) if ((int)$r['id']>0) {
                    if ($smf) $r['name']=self::smfTitle($r['name']);
                    yield $this->groupRecord($r);
                }
                return;
            case 'members':
                $q=$smf?
                    "SELECT id_member id,COALESCE(NULLIF(real_name,''),member_name) name,email_address email,date_registered joined,last_login seen,
                        id_group main,additional_groups extra,id_post_group post_group,0 reputation,signature,
                        (COALESCE(is_activated,'0')<>'1' OR id_member IN (SELECT id_member FROM src_ban_items WHERE id_member IS NOT NULL)) blocked
                     FROM src_members":
                    "SELECT uid id,username name,email,regdate joined,lastactive seen,usergroup main,additionalgroups extra,NULL post_group,reputation,signature,
                        (usergroup='5' OR usergroup IN (SELECT gid FROM src_usergroups WHERE isbannedgroup='1')
                        OR uid IN (SELECT uid FROM src_banned) OR uid IN (SELECT uid FROM src_awaitingactivation WHERE type='r')) blocked
                     FROM src_users";
                $keys=$smf?'SELECT id_group FROM src_membergroups':'SELECT gid FROM src_usergroups';
                $groups=array_fill_keys($this->scan($keys)->fetchAll(PDO::FETCH_COLUMN),true);
                foreach ($this->scan($q) as $r) {
                    $main=(int)$r['main'];
                    $extra=[];
                    foreach ([...explode(',',(string)$r['extra']),$r['post_group']] as $group) {
                        $group=trim((string)$group);
                        if ($group==='' || $group==='0') continue;
                        if (!ctype_digit($group) || !isset($groups[$group])) {
                            $this->skipped['unknown secondary groups']=1+($this->skipped['unknown secondary groups']??0);
                            continue;
                        }
                        if ((int)$group!==$main) $extra[$group]=(int)$group;
                    }
                    // SMF group zero means ordinary members and has no membergroups row.
                    yield ['id'=>$r['id'],'name'=>$smf?self::smfTitle($r['name']):$r['name'],'email'=>$r['email'],'joined'=>(int)$r['joined'],'lastActivity'=>(int)$r['seen'],
                        'lastLogin'=>$smf?(int)$r['seen']:0,'profile'=>self::draftSignature($r['signature']??''),
                        'primaryGroup'=>$main>0 && isset($groups[$main])?$main:null,'secondaryGroups'=>array_values($extra),
                        'reputationPoints'=>(int)$r['reputation'],'banned'=>(bool)$r['blocked'] || ($main>0 && !isset($groups[$main]))];
                }
                return;
            case 'forums':
                if ($smf) {
                    // SMF stores categories and boards in separate ID spaces. Preserve
                    // board IDs, then assign category IDs above the largest board ID.
                    $base=(int)$this->scan('SELECT max(CAST(id_board AS INTEGER)) FROM src_boards')->fetchColumn();
                    foreach ($this->scan('SELECT * FROM src_categories') as $r)
                        yield ['id'=>$base+(int)$r['id_cat'],'type'=>'category','name'=>self::smfTitle($r['name']),'position'=>(int)$r['cat_order'],'sourceCategory'=>$r['id_cat']];
                    foreach ($this->scan('SELECT * FROM src_boards') as $r) {
                        $parent=(int)$r['id_parent'];
                        ensure($parent>=0 && $parent<=$base && ($parent>0 || (int)$r['id_cat']>0),'Invalid SMF board hierarchy.');
                        yield ['id'=>$r['id_board'],'name'=>self::smfTitle($r['name']),'description'=>$r['description'],'position'=>(int)$r['board_order'],
                            'parentId'=>$parent?:$base+(int)$r['id_cat'],'readonly'=>!empty($r['redirect'])];
                    }
                } else {
                    foreach ($this->scan('SELECT * FROM src_forums') as $r)
                        yield ['id'=>$r['fid'],'name'=>$r['name'],'description'=>$r['description'],'position'=>(int)$r['disporder'],
                            'type'=>$r['type']==='c'?'category':'discussions','parentId'=>$r['pid'],
                            'readonly'=>$r['open']!=='1' || $r['active']!=='1' || !empty($r['linkto']) || !empty($r['link'])];
                }
                return;
            case 'topics':
                if ($smf) {
                    if (in_array('id_poll',$this->found['topics'],true)) {
                        foreach (['topics','polls','poll_choices'] as $table)
                            $this->db->exec("CREATE INDEX poll_$table ON src_$table (id_poll)");
                    }
                    // The subject, date and author belong to the opening message.
                    $q='SELECT t.*,m.subject,m.poster_time,m.poster_name,m.approved first_approved,u.id_member author
                        FROM transfer_topics t LEFT JOIN src_messages m ON m.id_msg=t.id_first_msg AND m.id_topic=t.id_topic
                        LEFT JOIN src_members u ON u.id_member=m.id_member';
                    foreach ($this->scan($q) as $r) {
                        ensure(isset($r['subject'],$r['poster_time']),'Missing SMF first message for topic '.$r['id_topic'].'.');
                        $topic=['id'=>$r['id_topic'],'forum'=>$r['id_board'],'title'=>plain($r['subject']),'date'=>(int)$r['poster_time'],
                            'author'=>['id'=>(int)$r['author'],'name'=>self::smfTitle((string)$r['poster_name'])],'firstPost'=>['id'=>$r['id_first_msg']],
                            'locked'=>$r['locked']!=='0','pinned'=>!empty($r['is_sticky']),'views'=>(int)$r['num_views'],
                            'hidden'=>$r['approved']!=='1' || $r['first_approved']!=='1'];
                        if (!empty($r['id_poll'])) {
                            $poll=$topic['hidden']?null:$this->smfPoll($r['id_poll']);
                            if ($poll===null) $this->recordSkip('hidden or invalid SMF polls');
                            else $topic['poll']=$poll;
                        }
                        yield $topic;
                    }
                } else {
                    // A MyBB prefix is a single topic label. Ignore display templates,
                    // and never duplicate a thread when a prefix ID is ambiguous.
                    $q='SELECT t.*,u.uid author,x.label FROM transfer_topics t LEFT JOIN src_users u ON t.uid=u.uid
                        LEFT JOIN (SELECT pid,MAX(prefix) label FROM src_threadprefixes GROUP BY pid HAVING COUNT(*)=1) x
                        ON t.prefix=x.pid';
                    foreach ($this->scan($q) as $r) {
                        $topic=['id'=>$r['tid'],'forum'=>$r['fid'],'title'=>plain($r['subject']),'date'=>(int)$r['dateline'],
                            'author'=>['id'=>(int)$r['author'],'name'=>$r['username']],'locked'=>!in_array($r['closed'],['0',''],true),
                            'pinned'=>!empty($r['sticky']),'views'=>(int)$r['views'],'hidden'=>$r['visible']!=='1'];
                        if (!empty($r['prefix'])) {
                            $tag=plain($r['label']??'');
                            if (self::quantity($r['prefix']) && $tag!=='' && mb_strlen($tag)<=150 && !preg_match('/[<>,\p{Cc}]/u',$tag))
                                $topic['prefix']=$tag;
                            else $this->recordSkip('unavailable or invalid MyBB thread prefixes');
                        }
                        if (!empty($r['poll'])) {
                            if (!$topic['hidden'] && ($poll=$this->boardPoll($r,false))) $topic['poll']=$poll;
                            else $this->recordSkip('hidden or invalid MyBB polls');
                        }
                        yield $topic;
                    }
                }
                return;
            case 'posts':
                $q=$smf?
                    'SELECT id_msg id,id_topic topic,u.id_member author,poster_name name,poster_time created,modified_time edited,body,approved visible
                     FROM transfer_posts p LEFT JOIN src_members u ON u.id_member=p.id_member':
                    'SELECT pid id,tid topic,u.uid author,p.username name,dateline created,edittime edited,message body,visible
                     FROM transfer_posts p LEFT JOIN src_users u ON u.uid=p.uid';
                foreach ($this->scan($q) as $r) {
                    $body=(string)$r['body'];
                    // MyBB can place a file marker between two paragraphs.
                    // Remove standalone lines only for unique, visible files
                    // on this post. Leave quotes and literal examples intact.
                    if (!$smf && stripos($body,'[attachment=')!==false
                        && !preg_match('/\[(?:code|php|quote|noparse|nobbc)|\x60{3}|‵‵‵/i',$body)) {
                        $attachment??=$this->db->prepare("SELECT attachname,filesize FROM linked_attachments WHERE aid=? AND pid=? AND visible='1'");
                        $clean=preg_replace_callback('/^[ \t]*\[attachment=([1-9]\d{0,9})\][ \t]*(?:\n|\z)/im',
                            static function(array $match) use ($attachment,$r): string {
                                $attachment->execute([$match[1],$r['id']]);
                                $linked=$attachment->fetch();
                                return $linked && self::quantity($linked['filesize']) && self::validPath($linked['attachname']??'')
                                    ? '':$match[0];
                            },str_replace(["\r\n","\r"],"\n",$body),128);
                        if (trim($clean??'')!=='') $body=$clean;
                    }
                    yield ['id'=>$r['id'],'item_id'=>$r['topic'],'author'=>['id'=>(int)$r['author'],'name'=>$smf?self::smfTitle((string)$r['name']):$r['name']],
                        'date'=>(int)$r['created'],'edited'=>(int)$r['edited']?:null,'content'=>self::postText($body,smf:$smf,mybb:!$smf),'hidden'=>$r['visible']!=='1'];
                }
                return;
            case 'follows':
                yield from $this->scan($smf?
                    'SELECT DISTINCT w.id_member member,w.id_topic topic FROM src_log_notify w JOIN src_members u ON w.id_member=u.id_member JOIN transfer_topics t ON w.id_topic=t.id_topic':
                    'SELECT DISTINCT w.uid member,w.tid topic FROM src_threadsubscriptions w JOIN src_users u ON w.uid=u.uid JOIN transfer_topics t ON w.tid=t.tid');
                return;
            case 'boardFollows':
                yield from $this->scan($smf?
                    "SELECT DISTINCT w.id_member member,w.id_board forum FROM src_log_notify w JOIN src_members u ON w.id_member=u.id_member JOIN src_boards b ON w.id_board=b.id_board WHERE COALESCE(w.id_topic,'0')='0'":
                    'SELECT DISTINCT w.uid member,w.fid forum FROM src_forumsubscriptions w JOIN src_users u ON w.uid=u.uid JOIN src_forums f ON w.fid=f.fid');
                return;
        }
    }
    private function records(string $kind): Generator {
        if ($kind==='media') {
            yield from $this->media();
            return;
        }
        if ($this->family==='smf' || $this->family==='mybb') {
            yield from $this->smfAndMybb($kind);
            return;
        }
        $bb=$this->family==='phpbb';
        switch ($kind) {
            case 'groups':
                $q=$bb?'SELECT group_id id,group_name name,group_message_limit,group_max_recipients FROM src_groups':
                    'SELECT user_group_id id,title name FROM src_user_group';
                foreach ($this->scan($q) as $row) {
                    if ($bb) $row['name']=self::smfTitle((string)$row['name']);
                    yield $this->groupRecord($row);
                }
                return;
            case 'members':
                $q=$bb?
                    "SELECT u.*,group_concat(g.group_id) secondary FROM transfer_users u LEFT JOIN src_user_group g ON u.user_id=g.user_id AND g.user_pending='0' GROUP BY u.user_id":
                    "SELECT u.*,u.secondary_group_ids secondary,p.signature FROM src_user u LEFT JOIN
                        (SELECT user_id,MIN(signature) signature FROM src_user_profile GROUP BY user_id HAVING COUNT(*)=1) p
                        ON p.user_id=u.user_id";
                foreach ($this->scan($q) as $r) {
                    $blocked=$bb?!in_array($r['user_type'],['0','3'],true):($r['user_state']!=='valid' || !empty($r['is_banned']));
                    yield ['id'=>(int)$r['user_id'],'name'=>$bb?self::smfTitle((string)$r['username']):$r['username'],'email'=>$bb?$r['user_email']:$r['email'],
                        'joined'=>(int)($bb?$r['user_regdate']:$r['register_date']),'lastActivity'=>(int)($bb?$r['user_lastvisit']:$r['last_activity']),
                        'profile'=>self::draftSignature(($bb?$r['user_sig']:$r['signature'])??''),
                        'primaryGroup'=>(int)($bb?$r['group_id']:$r['user_group_id'])?:null,
                        'secondaryGroups'=>array_values(array_filter(array_map('intval',explode(',',(string)$r['secondary'])))),'banned'=>$blocked];
                }
                return;
            case 'forums':
                if ($bb) {
                    foreach ($this->scan('SELECT * FROM src_forums') as $r) {
                        yield ['id'=>$r['forum_id'],'name'=>self::smfTitle($r['forum_name']),'description'=>$r['forum_desc'],'parentId'=>$r['parent_id'],
                            'type'=>$r['forum_type']==='0'?'category':'discussions','position'=>(int)$r['left_id'],'readonly'=>$r['forum_status']!=='0' || $r['forum_type']==='2'];
                    }
                    if ($this->scan("SELECT COUNT(*) FROM src_topics WHERE forum_id='0'")->fetchColumn())
                        yield ['id'=>2147483647,'name'=>'Global announcements','readonly'=>true];
                } else foreach ($this->scan('SELECT * FROM src_node') as $r) {
                    yield ['id'=>$r['node_id'],'name'=>$r['title'],'parentId'=>$r['parent_node_id'],'description'=>$r['description'],
                        'position'=>(int)$r['display_order'],'type'=>$r['node_type_id']==='Forum'?'discussions':'category'];
                }
                return;
            case 'topics':
                $q=$bb?"SELECT t.*,u.user_id uid FROM src_topics t LEFT JOIN transfer_users u ON u.user_id=t.topic_poster":
                    "SELECT t.*,u.user_id uid FROM src_thread t LEFT JOIN src_user u ON u.user_id=t.user_id";
                foreach ($this->scan($q) as $r) {
                    if (($bb && !empty($r['topic_moved_id'])) || (!$bb && $r['discussion_type']==='redirect')) {
                        $this->skipped['redirects']=1+($this->skipped['redirects']??0);
                        continue;
                    }
                    $id=$bb?$r['topic_id']:$r['thread_id'];
                    $author=(int)$r['uid'];
                    $topic=['id'=>$id,'forum'=>$bb?((int)$r['forum_id']?:2147483647):$r['node_id'],
                        'title'=>$bb?self::smfTitle($r['topic_title']):$r['title'],'date'=>(int)($bb?$r['topic_time']:$r['post_date']),
                        'author'=>$bb && $author===1?0:$author,'locked'=>$bb?$r['topic_status']!=='0':$r['discussion_open']!=='1',
                        'views'=>(int)($bb?$r['topic_views']:$r['view_count']),'pinned'=>$bb?!empty($r['topic_type']):!empty($r['sticky']),
                        'hidden'=>$bb?($r['topic_visibility']??$r['topic_approved'])!=='1':$r['discussion_state']!=='visible'];
                    if ($bb && !empty($r['poll_title'])) {
                        if (!$topic['hidden'] && ($poll=$this->boardPoll($r,true))) $topic['poll']=$poll;
                        else $this->recordSkip('hidden or invalid phpBB polls');
                    }
                    yield $topic;
                }
                return;
            case 'posts':
                $q=$bb?'SELECT p.*,u.user_id uid FROM transfer_posts p LEFT JOIN transfer_users u ON u.user_id=p.poster_id':
                    'SELECT p.*,u.user_id uid FROM transfer_posts p LEFT JOIN src_user u ON u.user_id=p.user_id';
                foreach ($this->scan($q) as $r) {
                    $author=(int)$r['uid'];
                    yield ['id'=>$r['post_id'],'item_id'=>$bb?$r['topic_id']:$r['thread_id'],'date'=>(int)($bb?$r['post_time']:$r['post_date']),
                        'author'=>['id'=>$bb && $author===1?0:$author,'name'=>$bb?self::smfTitle($r['post_username']??''):$r['username']],
                        'content'=>self::postText((string)($bb?$r['post_text']:$r['message']),$bb),'edited'=>(int)($bb?$r['post_edit_time']:$r['last_edit_date'])?:null,
                        'hidden'=>$bb?($r['post_visibility']??$r['post_approved'])!=='1':$r['message_state']!=='visible'];
                }
                return;
            case 'boardFollows':
                if ($bb) yield from $this->scan('SELECT DISTINCT w.user_id member,w.forum_id forum FROM src_forums_watch w
                    JOIN transfer_users u ON u.user_id=w.user_id JOIN src_forums f ON f.forum_id=w.forum_id');
                else yield from $this->scan("SELECT DISTINCT w.user_id member,w.node_id forum
                    FROM src_forum_watch w JOIN src_user u ON u.user_id=w.user_id
                    JOIN src_node n ON n.node_id=w.node_id WHERE n.node_type_id='Forum'");
                return;
            case 'follows':case 'bookmarks':
                if (!$bb && $kind==='bookmarks') {
                    // CommunityEx saves topics. Collapse several saved posts in
                    // one discussion and never carry over private bookmark notes.
                    yield from $this->scan("SELECT DISTINCT b.user_id member,t.thread_id topic
                        FROM src_bookmark_item b JOIN src_user u ON u.user_id=b.user_id
                        JOIN src_post p ON p.post_id=b.content_id JOIN src_thread t ON t.thread_id=p.thread_id
                        WHERE b.content_type='post' AND p.message_state='visible'
                        AND t.discussion_state='visible' AND COALESCE(t.discussion_type,'')!='redirect'");
                    return;
                }
                $table=$kind==='bookmarks'?'bookmarks':($bb?'topics_watch':'thread_watch');
                $q=$bb?"SELECT DISTINCT w.user_id member,w.topic_id topic FROM src_$table w JOIN transfer_users u ON u.user_id=w.user_id JOIN src_topics t ON t.topic_id=w.topic_id WHERE COALESCE(t.topic_moved_id,'0')='0'":
                    "SELECT w.user_id member,w.thread_id topic FROM src_thread_watch w JOIN src_user u ON u.user_id=w.user_id JOIN src_thread t ON w.thread_id=t.thread_id WHERE COALESCE(t.discussion_type,'')!='redirect'";
                foreach ($this->scan($q) as $r) yield $r;
                return;
        }
    }
    public function convert(string $input,string $dest): array {
        ensure($dest!=='' && !file_exists($dest) && mkdir($dest,0700,true),'Supply a new snapshot directory.');
        ensure(!str_starts_with(strtolower(realpath($dest).DIRECTORY_SEPARATOR),strtolower(__DIR__.DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR)),'Choose a private directory.');
        $digest=(new DumpReader())->read($input,$this->prepare(...));
        if ($this->family==='smf') $this->smfRights?->seal($digest);
        $this->validateTables();
        $this->db->commit();
        $version=match($this->family){'phpbb'=>3,'mybb'=>1,default=>2};
        $m=['format'=>1,'source'=>$this->family,'version'=>$version,'inputSha256'=>$digest,'prefix'=>$this->prefix,'files'=>[]];
        $kinds=['groups','members','forums','topics','posts','follows','bookmarks','media'];
        $kinds[]='boardFollows';
        if (in_array($this->family,['smf','mybb'],true)) $kinds[]='history';
        foreach ($kinds as $kind)
            $m['files'][$kind]=snapshotFile($dest,$kind,$this->records($kind));
        if ($this->options) {
            $this->skipped['shared attachment settings requiring review']=count($this->options);
            if ($this->sharedAttachmentLimits && $this->family==='smf') {
                // SMF's ordinary members can have no named group at all.
                $count=(int)$this->scan("SELECT count(*) FROM src_members
                    WHERE COALESCE(id_group,'0')='0' AND COALESCE(id_post_group,'0')='0'
                        AND COALESCE(additional_groups,'') IN ('','0')")->fetchColumn();
                if ($count) $this->skipped['ungrouped members outside attachment limits']=$count;
            }
        }
        $m['skipped']=$this->skipped;
        $json=json_encode($m,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
        ensure(file_put_contents($dest.'/manifest.json',$json)===strlen($json),'Cannot save snapshot.');
        return $m;
    }
}
