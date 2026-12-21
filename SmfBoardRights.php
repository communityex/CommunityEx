<?php
declare(strict_types=1);
require_once __DIR__.'/NativeStorage.php';
require_once __DIR__.'/DumpReader.php';

/**
 * Operator opt-in during a fresh SMF import. No promotion to staff and no
 * interpretation of group titles, post counts, or a missing primary group.
 * Use save() in the Migrator callback, including its rollback preview.
 */
final class SmfBoardRights {
    private const FIELDS=[
        'settings'=>'variable value','membergroups'=>'id_group id_parent min_posts',
        'members'=>'id_member id_group additional_groups id_post_group is_activated',
        'permission_profiles'=>'id_profile','board_permissions'=>'id_profile id_group permission add_deny',
        'categories'=>'id_cat','boards'=>'id_board id_parent id_cat id_profile member_groups redirect'
    ];
    private array $seen=[],$settings=[],$members=[],$groups=[],$categories=[],$boards=[],$profiles=[],$rules=[],$view=[];
    private array $permissionGroups=[];
    private ?string $digest=null;
    public function __construct(private readonly string $prefix) {
        ensure(PHP_SAPI==='cli' && preg_match('/^[a-zA-Z0-9_]{0,64}$/D',$prefix),'Use the original SMF table prefix with PHP CLI.');
    }

    public static function scan(string $file,string $prefix='smf_'): self {
        require_once __DIR__.'/OfflineSource.php';
        $out=new self($prefix);
        OfflineSource::read($file,static function(string $local)use($out){
            $out->seal((new DumpReader())->read($local,$out->reader(...)));
        });
        return $out;
    }

    public function reader(string $table,array $columns): ?Closure {
        ensure($this->digest===null,'SMF permissions are already prepared.');
        if (!str_starts_with($table,$this->prefix)) return null;
        $t=substr($table,strlen($this->prefix));
        $fields=match($t) {
            'board_permissions_view'=>'id_group id_board deny',
            'permissions'=>'id_group permission add_deny',
            default=>self::FIELDS[$t]??null
        };
        if ($fields===null) return null;
        ensure(!array_diff(explode(' ',$fields),$columns),'Incomplete SMF permission columns.');
        $this->seen[$t]=true;
        return fn(#[SensitiveParameter] array $row)=>$this->row($t,$row);
    }

    public function seal(string $digest): void {
        ensure($this->digest===null && preg_match('/^[0-9a-f]{64}$/D',$digest),'Invalid SMF source fingerprint.');
        ensure(!array_diff_key(self::FIELDS,$this->seen) && $this->boards && $this->members
            && preg_match('/^2\.[01](?:\.[0-9]+)?$/D',$this->settings['smfVersion']??'')
            && $this->postGroupsDisabled()
            && in_array($this->settings['permission_enable_deny']??null,['0','1'],true)
            && in_array($this->settings['allow_guestAccess']??null,['0','1'],true),
            'Unverified SMF access rules or enabled post-count permissions. Keep the import private.');
        if (str_starts_with($this->settings['smfVersion'],'2.1')) {
            foreach ($this->boards as $board) ensure($board['hasDeny'],'Missing SMF 2.1 denied board groups.');
            ensure(isset($this->seen['board_permissions_view']),'Missing SMF 2.1 board visibility records.');
        }
        $this->digest=$digest;
    }

    // Some 2.1 upgrades omit this unchecked setting. SMF removes rank grants
    // and inheritance when disabled, but redundant board visibility can remain.
    // Only accept that shape with both permission tables and no rank authority.
    private function postGroupsDisabled(): bool {
        if (array_key_exists('permission_enable_postgroups',$this->settings))
            return $this->settings['permission_enable_postgroups']==='0';
        if (!str_starts_with($this->settings['smfVersion'],'2.1') || !isset($this->seen['permissions'],$this->seen['board_permissions_view'])) return false;
        $ranks=array_filter($this->groups,static fn(array $g)=>!$g['named']);
        if (!$ranks || array_intersect_key($ranks,$this->permissionGroups)
            || array_diff_key($this->permissionGroups,$this->groups,[-1=>true,0=>true])) return false;
        foreach ($this->groups as $group) {
            if (isset($ranks[$group['parent']]) || (!$group['named'] && $group['parent']!==-2)) return false;
        }
        foreach ($this->members as [$group,,$rank]) {
            if (!isset($ranks[$rank]) || ($group && empty($this->groups[$group]['named']))) return false;
        }
        foreach ($this->boards as $id=>$board) {
            $view=$this->view[$id]??[];
            if (array_intersect_key($ranks,$board['deny']+($view['deny']??[]))) return false;
            $allowed=array_intersect_key($ranks,$board['allow']);
            if ($allowed!=array_intersect_key($ranks,$view['allow']??[])) return false;
            if ($allowed && (!$this->readable($id,-1) || !$this->readable($id,0))) return false;
        }
        return true;
    }

    private static function number(mixed $v,int $minimum=1): int {
        ensure(is_string($v) && preg_match('/^(?:-1|-2|0|[1-9][0-9]{0,9})$/D',$v) && (int)$v>=$minimum,'Unverified SMF access identifier.');
        return (int)$v;
    }

    private static function ids(mixed $list): array {
        ensure(is_string($list) && strlen($list)<=4096,'Unverified SMF group list.');
        if ($list==='') return [];
        $ids=[];
        foreach (explode(',',$list) as $v) {
            $id=self::number($v,-1);
            ensure(!isset($ids[$id]),'Ambiguous SMF group list.');
            $ids[$id]=true;
        }
        return $ids;
    }

    private function row(string $kind,#[SensitiveParameter] array $row): void {
        ensure($this->digest===null,'SMF permissions are already prepared.');
        switch ($kind) {
            case 'settings':
                $key=$row['variable'];
                if (!in_array($key,['smfVersion','permission_enable_postgroups','permission_enable_deny','allow_guestAccess','recycle_board'],true)) return;
                ensure(!array_key_exists($key,$this->settings),'Duplicate SMF access setting.');
                $this->settings[$key]=$row['value'];return;
            case 'members':
                $id=self::number($row['id_member']);
                ensure(!isset($this->members[$id]),'Duplicate SMF member.');
                $this->members[$id]=[self::number($row['id_group'],0),$row['additional_groups']==='' && $row['is_activated']==='1',$row['id_post_group']];
                return;
            case 'membergroups':
                $id=self::number($row['id_group']);
                ensure(!isset($this->groups[$id]),'Duplicate SMF group.');
                $this->groups[$id]=['parent'=>self::number($row['id_parent'],-2),'named'=>$row['min_posts']==='-1'];
                return;
            case 'categories':
                $id=self::number($row['id_cat']);
                ensure(!isset($this->categories[$id]),'Duplicate SMF category.');
                $this->categories[$id]=true;return;
            case 'boards':
                $id=self::number($row['id_board']);
                ensure(!isset($this->boards[$id]),'Duplicate SMF board.');
                $hasDeny=array_key_exists('deny_member_groups',$row);
                $this->boards[$id]=['category'=>self::number($row['id_cat']),'parent'=>self::number($row['id_parent'],0),
                    'profile'=>self::number($row['id_profile']),'allow'=>self::ids($row['member_groups']),
                    'deny'=>self::ids($hasDeny?$row['deny_member_groups']:''),'hasDeny'=>$hasDeny,'redirect'=>$row['redirect']!==''];
                return;
            case 'permission_profiles':
                $id=self::number($row['id_profile']);
                ensure(!isset($this->profiles[$id]),'Duplicate SMF permission profile.');
                $this->profiles[$id]=true;return;
            case 'board_permissions_view':
                $id=self::number($row['id_board']);$g=self::number($row['id_group'],-1);
                ensure(in_array($row['deny'],['0','1'],true),'Invalid SMF group visibility.');
                $this->view[$id][$row['deny']==='1'?'deny':'allow'][$g]=true;
                return;
            case 'permissions':
            case 'board_permissions':
                $g=self::number($row['id_group'],-1);
                $this->permissionGroups[$g]=true;
                if ($kind==='permissions') return;
                $op=$row['permission'];
                if (!in_array($op,['post_new','post_reply_any','post_reply_own','post_attachment','view_attachments'],true)) return;
                $id=self::number($row['id_profile']);
                ensure(in_array($row['add_deny'],['0','1'],true) && !isset($this->rules[$id][$g][$op]),'Ambiguous SMF permission.');
                $this->rules[$id][$g][$op]=$row['add_deny']==='1';return;
        }
    }

    // A deny always wins. An unresolved or cyclic inheritance never adds access.
    private function check(int $profile,int $g,string $op): bool {
        $seen=[];
        while (true) {
            if (isset($seen[$g]) || count($seen)>64 || in_array($g,[1,3],true)) return false;
            $seen[$g]=true;
            $rule=$this->rules[$profile][$g][$op]??null;
            if ($rule===false) return false;
            if ($g<=0) return $rule===true;
            if (empty($this->groups[$g]['named'])) return false;
            $parent=$this->groups[$g]['parent'];
            if ($parent===-2) return $rule===true;
            $g=$parent;
        }
    }

    private function readable(int $id,int $g): bool {
        $seen=[];
        while ($id) {
            $b=$this->boards[$id]??null;
            if (!$b || isset($seen[$id]) || count($seen)>64 || !isset($this->profiles[$b['profile']])
                || $b['redirect'] || $id===(int)($this->settings['recycle_board']??0)
                || !isset($b['allow'][$g]) || isset($b['deny'][$g])) return false;
            // SMF 2.1 also stores effective board visibility separately. A
            // stale group list cannot override that table or a denied group.
            if (isset($this->seen['board_permissions_view']) &&
                (!isset($this->view[$id]['allow'][$g]) || isset($this->view[$id]['deny'][$g]))) return false;
            $seen[$id]=true;
            $id=$b['parent'];
        }
        return true;
    }

    private function teams(): array {
        $mapped=[];
        foreach (rows("SELECT l.source_id,t.id FROM legacy l JOIN teams t ON t.id=l.local_id WHERE l.kind='groups'") as $r) {
            $id=(int)$r['source_id'];
            ensure(isset($this->groups[$id]) && !isset($mapped[$id]),'Unverified SMF team mapping.');
            $mapped[$id]=(int)$r['id'];
        }
        ensure(count($mapped)===count($this->groups) && count(array_unique($mapped))===count($mapped),'Incomplete SMF team mapping.');
        $verified=[];$regular=[];$seen=[];
        foreach (query("SELECT l.source_id,u.id,u.blocked,u.role FROM legacy l JOIN users u ON u.id=l.local_id WHERE l.kind='members'") as $r) {
            $source=(int)$r['source_id'];$uid=(int)$r['id'];
            ensure(!isset($seen[$uid]) && isset($this->members[$source]),'Unverified SMF member mapping.');
            $seen[$uid]=true;
            [$group,$simple]=$this->members[$source];
            if (!$simple || $r['blocked'] || $r['role']!=='member') continue;
            if ($group===0) $regular[]=$uid;
            elseif (!in_array($group,[1,3],true) && !empty($this->groups[$group]['named'])) $verified[$uid]=$mapped[$group];
        }
        ensure(count($seen)===count($this->members),'Incomplete SMF member mapping.');
        $teams=[];$conflicts=[];
        foreach (query('SELECT user,team,main FROM membership') as $m) {
            $t=(int)$m['team'];
            if (!$m['main'] || ($verified[(int)$m['user']]??null)!==$t) $conflicts[$t]=true;
            else $teams[$t][]=(int)$m['user'];
        }
        $allow=array_intersect($mapped,array_keys(array_diff_key($teams,$conflicts)));
        // A secondary or unverified membership makes a grant to the entire
        // team unsafe. Isolate only verified single-group primary members,
        // preserving their original teams, ranks and posting restrictions.
        foreach ($mapped as $group=>$team) {
            if (!isset($conflicts[$team],$teams[$team])) continue;
            $allow[$group]=add('teams',['name'=>'Verified SMF primary group '.$group]);
            foreach ($teams[$team] as $uid)
                add('membership',['user'=>$uid,'team'=>$allow[$group],'main'=>0]);
        }
        // SMF has no membergroups row for ID 0. Use a separate local team,
        // without changing the source ranks or promoting a rank to primary.
        if ($regular) {
            $allow[0]=add('teams',['name'=>'Imported SMF regular members']);
            foreach ($regular as $user) add('membership',['user'=>$user,'team'=>$allow[0],'main'=>0]);
        }
        return $allow;
    }

    public function save(bool $apply): array {
        global $db;
        ensure(PHP_SAPI==='cli' && $this->digest!==null && $db->inTransaction(),'Review SMF rights inside the import transaction.');
        $source=one("SELECT p.digest,p.prefix FROM imports i JOIN import_password_sources p ON p.source=i.source WHERE i.source='smf'");
        ensure($source && hash_equals($source['digest'],$this->digest) && $source['prefix']===$this->prefix,
            'Use the exact original SMF backup and prefix for permissions.');
        ensure(!setting('source_board_writes') && !value('SELECT 1 FROM grants LIMIT 1')
            && !value("SELECT 1 FROM boards WHERE access<>'admin' LIMIT 1"),'Restore SMF permissions only on untouched private imports.');
        $local=[];$base=max(array_keys($this->boards));
        foreach (rows("SELECT b.id,b.kind,b.parent,b.destination,l.source_id FROM boards b LEFT JOIN legacy l ON l.kind='forums' AND l.local_id=b.id") as $r) {
            $id=(int)$r['source_id'];
            ensure(!isset($local[$id]) && !$r['destination'] && ($r['kind']==='category'?isset($this->categories[$id-$base]) && !$r['parent']:
                $r['kind']==='discussions' && isset($this->boards[$id])),'Unverified SMF forum mapping.');
            $local[$id]=$r;
        }
        ensure(count($local)===count($this->boards)+count($this->categories),'Incomplete SMF forum mapping.');
        $teams=$this->teams();$writes=[];$grants=[];$public=[];
        $hasFiles=array_flip(array_column(rows('SELECT DISTINCT t.board FROM files f JOIN posts p ON p.id=f.post JOIN topics t ON t.id=p.topic'),'board'));
        foreach ($this->boards as $id=>$b) {
            $target=(int)$local[$id]['id'];$category=$base+$b['category'];$parent=$b['parent']?:$category;
            ensure(isset($this->categories[$b['category']],$local[$parent]) && (int)$local[$id]['parent']===(int)$local[$parent]['id']
                && (!$b['parent'] || ($this->boards[$parent]['category']??0)===$b['category']),'SMF forum ancestry changed.');
            $cat=(int)$local[$category]['id'];$profile=$b['profile'];
            $writes[$target]=['new'=>[],'reply'=>[]];
            $visible=fn(int $group)=>$this->readable($id,$group)
                && (!isset($hasFiles[$target]) || $this->check($profile,$group,'view_attachments'));
            // CommunityEx public visibility includes members. Avoid publishing
            // guest-readable material that excludes a signed-in source group.
            $everyone=$this->settings['allow_guestAccess']==='1' && $visible(-1) && $visible(0) && !$b['deny'] && empty($this->view[$id]['deny']);
            foreach ($this->groups as $group=>$g) if ($g['named'] && !in_array($group,[1,3],true) && !$visible($group)) $everyone=false;
            if ($everyone) $public[$target]=$public[$cat]=true;
            foreach ($teams as $group=>$team) {
                if (!$visible($group)) continue;
                $grants[$target][$team]=$grants[$cat][$team]=true;
                if (!$this->check($profile,$group,'post_attachment')) continue;
                if ($this->check($profile,$group,'post_new')) $writes[$target]['new'][]=$team;
                if ($this->check($profile,$group,'post_reply_any') && $this->check($profile,$group,'post_reply_own')) $writes[$target]['reply'][]=$team;
            }
        }
        $report=['status'=>$apply?'imported':'preview only','public'=>0,'groups'=>0,'admin'=>0,'post'=>0,'reply'=>0];
        $opened=[];
        foreach ($local as $r) {
            $id=(int)$r['id'];$access=isset($public[$id])?'public':(!empty($grants[$id])?'groups':'admin');
            $post=!empty($writes[$id]['new']);$reply=!empty($writes[$id]['reply']);
            $report[$access]++;$report['post']+=(int)$post;$report['reply']+=(int)$reply;
            query('UPDATE boards SET access=?,readonly=? WHERE id=?',[$access,(int)!($post||$reply),$id]);
            if ($access==='groups') foreach (array_keys($grants[$id]) as $team) add('grants',['board'=>$id,'team'=>$team]);
            if ($access!=='admin') $opened[]=$id;
        }
        // Keep the same publication boundary as a native board restoration.
        // A grant on the board cannot release scheduled or undated content.
        $now=time();
        foreach (array_chunk($opened,300) as $ids) {
            $slots=implode(',',array_fill(0,count($ids),'?'));
            query("UPDATE topics SET hidden=1 WHERE board IN ($slots) AND hidden=0 AND
                (archived=1 OR created<=0 OR created>? OR board IN (SELECT id FROM boards WHERE kind='category'))",[...$ids,$now]);
            query("UPDATE posts SET hidden=1 WHERE topic IN (SELECT id FROM topics WHERE board IN ($slots))
                AND hidden=0 AND (created<=0 OR created>?)",[...$ids,$now]);
        }
        configure('source_board_writes',json_encode($writes,JSON_THROW_ON_ERROR));
        return $report;
    }
}
