<?php
declare(strict_types=1);

/**
 * Operator-only SMF 2.0.19 eligibility review. The SQL stream is never run.
 * This pass makes no authentication decisions for a live session, retains
 * no credentials, and grants no roles. The caller must verify the original
 * import digest, source ID, destination identity and local account state.
 */
final class SmfEligibility {
    private const TABLES=[
        'settings'=>'variable value',
        'members'=>'id_member member_name real_name email_address is_activated id_group additional_groups id_post_group passwd_flood validation_code',
        'membergroups'=>'id_group min_posts',
        'permissions'=>'id_group permission add_deny',
        'ban_groups'=>'id_ban_group expire_time cannot_access cannot_login cannot_post cannot_register',
        'ban_items'=>'id_ban_group id_member email_address'
    ];
    private const STAFF=[1=>'admin',2=>'moderator'];
    private array $members=[],$identities=[],$groups=[],$groupsByUser=[],$permissions=[];
    private array $banGroups=[],$rules=[],$seen=[];
    private ?string $version=null;
    private bool $external=false;
    private string $digest;
    private array $stats=['total'=>0,'eligible'=>0,'roles'=>['member'=>0,'moderator'=>0,'admin'=>0],
        'excluded'=>[],'expiredRules'=>0,'networkRules'=>0,'historicalFailures'=>0];

    private function __construct(private readonly int $now) {}

    public static function scan(string $file,string $prefix='smf_'): self {
        ensure(PHP_SAPI==='cli' && preg_match('/^[a-z0-9_]{0,64}$/iD',$prefix),'Use the CLI with the original SQL prefix.');
        require_once __DIR__.'/OfflineSource.php';
        $scan=new self(time());
        OfflineSource::read($file,static function(string $path) use($scan,$prefix) {
            $scan->digest=(new DumpReader())->read($path,static function(string $table,array $columns) use($scan,$prefix) {
                if (!str_starts_with($table,$prefix)) return null;
                $kind=substr($table,strlen($prefix));
                if (!isset(self::TABLES[$kind])) return null;
                ensure(!array_diff(explode(' ',self::TABLES[$kind]),$columns),'Incomplete SMF account or access-control columns.');
                $scan->seen[$kind]=true;
                return static fn(#[SensitiveParameter] array $row)=>$scan->accept($kind,$row);
            });
        });
        $scan->finish();
        return $scan;
    }

    public function digest(): string {return $this->digest;}
    public function report(): array {return $this->stats;}
    public function __debugInfo(): array {return $this->report();}
    public function __serialize(): array {throw new LogicException('The identity review must stay in memory.');}

    /** Source IDs are numeric keys. A non-empty reason always prevents activation. */
    public function entries(): array {return $this->members;}

    private static function number(mixed $value): ?int {
        if (!is_string($value) || !preg_match('/^(?:0|[1-9][0-9]{0,9})$/D',$value)) return null;
        return (int)$value;
    }
    private static function positive(mixed $value): int {
        $id=self::number($value);
        ensure($id!==null && $id>0,'Invalid SMF access record ID.');
        return $id;
    }
    private function accept(string $kind,#[SensitiveParameter] array $r): void {
        switch ($kind) {
            case 'members': $this->member($r);break;
            case 'membergroups':
                $id=self::positive($r['id_group']);
                ensure(!array_key_exists($id,$this->groups),'Duplicate SMF group.');
                ensure($r['min_posts']==='-1' || self::number($r['min_posts'])!==null,'Invalid SMF group rank.');
                $this->groups[$id]=$r['min_posts']==='-1';
                break;
            case 'permissions':
                if ($r['permission']!=='moderate_forum') break;
                $group=self::number($r['id_group']);
                if ($r['id_group']==='-1') break; // Guest-only permission.
                ensure($group!==null && in_array($r['add_deny'],['0','1'],true),'Invalid moderator permission.');
                ensure(!array_key_exists($group,$this->permissions),'Ambiguous moderator permissions.');
                $this->permissions[$group]=$r['add_deny']==='1';
                break;
            case 'settings':
                if ($r['variable']==='smfVersion') {
                    ensure($this->version===null && $r['value']==='2.0.19','Expected one SMF 2.0.19 version marker.');
                    $this->version=$r['value'];
                }
                if (in_array($r['variable'],['integrate_verify_password','integrate_validate_login','integrate_login',
                    'tfa_mode','enable_2fa','enable_mfa','ldap_enabled'],true) && !empty($r['value'])) $this->external=true;
                break;
            case 'ban_groups':
                $id=self::positive($r['id_ban_group']);
                ensure(!isset($this->banGroups[$id]),'Duplicate ban group.');
                $expires=$r['expire_time']===null?0:self::number($r['expire_time']);
                ensure($expires!==null,'Invalid ban expiration.');
                $restricted=false;
                foreach (['cannot_access','cannot_login','cannot_post','cannot_register'] as $key) {
                    ensure(in_array($r[$key],['0','1'],true),'Unsupported ban group.');
                    if ($key!=='cannot_register' && $r[$key]==='1') $restricted=true;
                }
                // A posting ban also blocks transfer because an ordinary account
                // would otherwise regain the ability to post on the new site.
                $this->banGroups[$id]=$expires && $expires<=$this->now?'expired':($restricted?'restricted':'registration');
                break;
            case 'ban_items':
                $g=self::positive($r['id_ban_group']);
                $id=self::number($r['id_member']);
                $mail=strtolower(trim((string)$r['email_address']));
                ensure($id!==null && strlen($mail)<=254 && !preg_match('~[^\x21-\x7e]|\\\\~',$mail),'Unsupported SMF ban rule.');
                $network=!empty($r['hostname']) || !empty($r['ip_low1']) || !empty($r['ip_high1']);
                ensure($id || $mail!=='' || $network,'Unmapped SMF ban item.');
                $this->rules[]=[$g,$id,$mail,$network];
                break;
        }
    }

    private function member(#[SensitiveParameter] array $r): void {
        $id=self::positive($r['id_member']);
        ensure(!isset($this->members[$id]),'Duplicate source member ID.');
        $username=(string)$r['member_name'];
        $name=trim(($r['real_name']??'')!==''?$r['real_name']:$username);
        $email=strtolower(trim((string)$r['email_address']));
        $reason='';
        if ($r['is_activated']!=='1') $reason=$r['is_activated']==='11'?'blocked':'inactive';
        elseif ($name==='' || $username!==trim($username) || !preg_match('/^[\x20-\x7e]{1,80}$/D',$username)
            || !mb_check_encoding($name,'UTF-8') || mb_strlen($name)>255 || preg_match('/[\p{C}<>]/u',$name)
            || strlen($email)>254 || !filter_var($email,FILTER_VALIDATE_EMAIL)) $reason='identity';
        elseif (self::hold($r)) $reason='unsupported';
        // An active account can have a pending password reminder. Do not
        // copy any reminder token or treat it as evidence of activation.
        elseif ($r['validation_code']!=='' && !preg_match('/^[a-f0-9]{10}$/iD',$r['validation_code']??'')) $reason='validation';
        elseif ($r['passwd_flood']!=='') {
            // Keep a full day of distance from a failed attempt. Unknown and
            // future timestamps must never be treated as expired.
            if (!preg_match('/^([1-9][0-9]{8,9})\|([0-9]{1,9})$/D',$r['passwd_flood']??'',$m)
                || (int)$m[1]>=$this->now-86400) $reason='login hold';
            else $this->stats['historicalFailures']++;
        }
        foreach ([$username,$name,$email] as $identity) {
            $key=mb_strtolower(trim($identity),'UTF-8');
            if ($key==='') continue;
            if (isset($this->identities[$key]) && $this->identities[$key]!==$id) $this->identities[$key]=0;
            else $this->identities[$key]=$id;
        }
        $this->groupsByUser[$id]=[$r['id_group'],$r['additional_groups'],$r['id_post_group']];
        $this->members[$id]=compact('id','username','name','email','reason')+['sourceRole'=>'member'];
    }
    private static function hold(#[SensitiveParameter] array $row): bool {
        foreach (['blocked','banned','disabled','is_banned','is_locked','locked','locked_until','suspended','pending',
            'failed_login_count','failed_logins','lockout','login_attempts','openid_uri','auth_provider','password_expired',
            'force_password_reset','password_locked','tfa_secret','tfa_backup','mfa_secret','two_factor','two_step',
            'otp_secret','warning'] as $key) {
            if (array_key_exists($key,$row) && !in_array($row[$key],['','0',null],true)) return true;
        }
        return false;
    }

    // SMF's SQL LIKE rules use % and _. Accept the equivalent * and ? input
    // without turning admin-controlled patterns into regular expressions.
    private static function matches(string $pattern,string $mail): bool {
        $p=$i=0;$star=-1;$retry=0;$size=strlen($pattern);$len=strlen($mail);
        while ($i<$len) {
            if ($p<$size && ($pattern[$p]==='%' || $pattern[$p]==='*')) {
                $star=$p++;$retry=$i;
            } elseif ($p<$size && ($pattern[$p]===$mail[$i] || $pattern[$p]==='_' || $pattern[$p]==='?')) {
                $p++;$i++;
            } elseif ($star>=0) {$p=$star+1;$i=++$retry;}
            else return false;
        }
        while ($p<$size && ($pattern[$p]==='%' || $pattern[$p]==='*')) $p++;
        return $p===$size;
    }

    private function role(int $id): ?string {
        [$main,$extra,$post]=$this->groupsByUser[$id];
        $main=self::number($main);$post=self::number($post);
        if ($main===null || $post===null || isset(self::STAFF[$post]) || ($post && ($this->groups[$post]??true)) ||
            !is_string($extra) || strlen($extra)>4096) return null;
        $groups=$main?[$main]:[];
        if ($extra!=='') foreach (explode(',',$extra) as $g) {
            $group=self::number($g);
            if (!$group || in_array($group,$groups,true)) return null;
            $groups[]=$group;
        }
        foreach ($groups as $group) if (!isset($this->groups[$group])) return null;
        // Board moderators (group 3), group moderators, ranks and similarly
        // named custom groups never grant a site-wide role.
        if (in_array(1,$groups,true)) return $this->groups[1]?'admin':null;
        if (in_array(2,$groups,true)) {
            if (!$this->groups[2] || empty($this->permissions[2])) return null;
            foreach ([0,...$groups,$post] as $group) if (($this->permissions[$group]??true)===false) return null;
            return 'moderator';
        }
        return 'member';
    }

    private function finish(): void {
        ensure($this->version==='2.0.19' && $this->members && $this->groups && !$this->external,
            'Incomplete or unsupported source authentication settings.');
        ensure(isset($this->seen['ban_items'],$this->seen['ban_groups']),'Unable to verify the SMF ban tables.');
        $ids=$exact=$masks=[];
        foreach ($this->rules as [$group,$id,$mail,$network]) {
            ensure(isset($this->banGroups[$group]),'Unknown SMF ban group.');
            if ($this->banGroups[$group]==='expired') {$this->stats['expiredRules']++;continue;}
            if ($this->banGroups[$group]!=='restricted') continue;
            // IP and hostname bans describe the visitor's network. A historical
            // account does not prove the visitor's current network.
            if ($network) $this->stats['networkRules']++;
            if ($id) $ids[$id]=true;
            if ($mail!=='') {
                if (strpbrk($mail,'*%?_')===false) $exact[$mail]=true;
                else $masks[$mail]=true;
            }
        }
        foreach ($this->members as $id=>&$entry) {
            $reason=$entry['reason'];$mail=$entry['email'];
            if (!$reason) foreach ([$entry['username'],$entry['name'],$mail] as $v)
                if (($this->identities[mb_strtolower(trim($v),'UTF-8')]??0)!==$id) {$reason='duplicate';break;}
            if (!$reason && isset($ids[$id])) $reason='ban member';
            if (!$reason && isset($exact[$mail])) $reason='ban email';
            if (!$reason) foreach ($masks as $mask=>$_) if (self::matches((string)$mask,$mail)) {$reason='ban pattern';break;}
            $role=$this->role($id);
            if (!$reason && $role===null) $reason='group';
            $entry['reason']=$reason;
            $this->stats['total']++;
            if ($reason!=='') $this->stats['excluded'][$reason]=1+($this->stats['excluded'][$reason]??0);
            else {
                $entry['sourceRole']=$role;
                $this->stats['roles'][$role]++;
                $this->stats['eligible']++;
            }
        }
        unset($entry);
        $this->identities=$this->rules=$this->groupsByUser=[];
    }
}
