<?php
declare(strict_types=1);
require_once __DIR__.'/DumpReader.php';
require_once __DIR__.'/PasswordBridge.php';

/**
 * Separate, memory-only pass over an operator-approved SQL dump. No credential
 * fields enter the portable snapshot, legacy records or import diagnostics.
 * A candidate still requires the operator's ID allowlist, cost checks and
 * reconciliation against the actual imported member before it can be used.
 */
final class PasswordSource {
    private const MEMBERS=[
        'invision'=>['core_members','member_id','email','members_pass_hash'],
        'phpbb'=>['users','user_id','user_email','user_password'],
        'smf'=>['members','id_member','email_address','passwd'],
        'mybb'=>['users','uid','email','password'],
        'xenforo'=>['user','user_id','email',null],
    ];
    private const RELATED=[
        'invision'=>['core_validating','core_admin_permission_rows','core_moderators','core_login_links','core_members_mfa'],
        'phpbb'=>['groups','user_group','banlist','acl_users'],
        'smf'=>['ban_items','moderators','moderator_groups','permissions','membergroups'],
        'mybb'=>['banned','awaitingactivation','moderators','usergroups','adminoptions'],
        'xenforo'=>['user_authenticate','user_ban','admin','moderator','user_tfa','user_external_auth','user_connected_account'],
    ];
    private const RESERVED=[
        'invision'=>[1,2,4,5,6],
        'phpbb'=>[1,4,5,6], 'smf'=>[1,2,3], 'mybb'=>[1,3,4,5,6,7], 'xenforo'=>[1,3,4],
    ];
    private array $members=[];
    private array $hashes=[];
    private array $prefixes=[];
    private array $mybbSalts=[];
    private array $excluded=[];
    private array $excludedGroups=[];
    private array $extraGroups=[];
    private array $excludedEmails=[];
    private bool $unknownBan=false;

    private function __construct(private readonly string $family,private readonly string $prefix,
                                 private readonly ?array $approved) {
        $this->excludedGroups=array_fill_keys(self::RESERVED[$family],true);
    }

    private function selected(int $id): bool {
        return $this->approved===null || ($this->approved[$id]??false)===true;
    }

    /**
     * @param array<int,true>|null $approved Source IDs approved for credential retention.
     * @return Generator<int,array{email:string,hash:?string,prefix:string,mybbSalt?:string}>
     */
    public static function read(string $family,string $path,?string $prefix=null,?array $approved=null): Generator {
        ensure(isset(self::MEMBERS[$family]),'Choose invision, phpbb, xenforo, smf or mybb.');
        $prefix??=match($family){'invision'=>'','xenforo'=>'xf_',default=>$family.'_'};
        ensure(preg_match('/^[A-Za-z0-9_]{0,64}$/D',$prefix),'Invalid password source prefix.');
        ensure(!preg_match('~^[A-Za-z][A-Za-z0-9+.-]*://~',$path) && is_file($path),'Use a local SQL backup.');
        $source=new self($family,$prefix,$approved);
        try {
            $digest=(new DumpReader())->read($path,$source->prepare(...));
        } catch (Throwable) {
            // Do not chain parser exceptions or attach source rows to errors.
            throw new Problem('Invalid password source. Check the dump for malformed rows or duplicate IDs.');
        }
        ensure($source->members,'No source accounts found. Check the forum and prefix.');
        // A later table can disqualify an earlier account. Yield only after
        // checking the whole dump, including bans and group memberships.
        foreach ($source->members as $id=>[$email,$groups]) {
            $eligible=$source->selected($id) && !$source->unknownBan &&
                !isset($source->excluded[$id]) && !isset($source->excludedEmails[$email]);
            foreach (array_merge($groups,$source->extraGroups[$id]??[]) as $group) {
                if (isset($source->excludedGroups[$group])) $eligible=false;
            }
            $hash=$eligible?($source->hashes[$id]??null):null;
            $record=['email'=>$email,'hash'=>$hash,'prefix'=>$hash!==null?($source->prefixes[$id]??''):''];
            if ($hash!==null && isset($source->mybbSalts[$id])) $record['mybbSalt']=$source->mybbSalts[$id];
            yield $id=>$record;
        }
        return $digest;
    }

    private function prepare(string $table,array $fields): ?Closure {
        if (!str_starts_with($table,$this->prefix)) return null;
        $name=substr($table,strlen($this->prefix));
        $people=self::MEMBERS[$this->family][0];
        if ($name!==$people && !in_array($name,self::RELATED[$this->family],true)) return null;
        ensure(count(array_unique(array_map('strtolower',$fields)))===count($fields),'Ambiguous columns.');
        return function(#[SensitiveParameter] array $row) use($name,$people): void {
            if ($name===$people) $this->member($row);
            else $this->related($name,$row);
        };
    }

    private static function id(?string $raw): int {
        ensure($raw!==null && (int)$raw>0 && (string)(int)$raw===$raw,'Invalid ID.');
        return (int)$raw;
    }

    // Use the same algorithm and resource limits as account activation.
    private static function native(#[SensitiveParameter] ?string $value): ?string {
        return $value!==null && PasswordBridge::supported($value)?$value:null;
    }

    private static function xfHash(#[SensitiveParameter] array $r): ?string {
        if (!in_array($r['scheme_class']??null,['XF:Core','XenForo_Authentication_Core'],true)) return null;
        $data=$r['data']??'';
        if (strlen($data)>256 || self::restricted($r)) return null;
        // Only an exact one-field string envelope is accepted. Never interpret
        // objects, references, extra keys or instructions in exported data.
        if (preg_match('~^a:1:\{s:4:"hash";s:([1-9][0-9]{0,2}):"([^"]+)";\}$~D',$data,$m)) {
            return strlen($m[2])===(int)$m[1]?self::native($m[2]):null;
        }
        if (preg_match('~^\{\s*"hash"\s*:\s*"([^"]+)"\s*\}$~D',$data,$m)) {
            return self::native(str_replace('\/','/',$m[1]));
        }
        return self::native($data);
    }

    private static function restricted(#[SensitiveParameter] array $row): bool {
        foreach ($row as $field=>$value) {
            if ($value===null || $value==='') continue;
            if (str_contains(strtolower($field),'salt')) return true;
            if ($value==='0') continue;
            if (in_array(strtolower($field),[
                'is_admin','is_super_admin','is_moderator','is_staff','is_banned','is_locked','blocked',
                'banned','locked','suspended','disabled','pending','security_lock','suspendposting',
                'account_locked','user_locked','is_pending','lockout_until','lockout_time',
                'force_password_reset','password_reset','must_change_password','password_expired',
                'user_pass_convert','user_newpasswd','user_inactive_reason','user_inactive_time',
                'validation_code','passwd_flood','openid_uri','auth_provider','password_algorithm',
                'password_scheme','password_type','passwordconvert','passwordconverttype',
                'user_password_type','user_pass_type','pass_convert','password_convert','pepper',
            ],true)) return true;
            if (preg_match('/(?:^|_)(?:mfa|tfa|2fa|two_?factor|two_?step|totp|otp|authenticator)(?:_|$)/iD',$field)) return true;
        }
        return false;
    }

    private function member(#[SensitiveParameter] array $r): void {
        [, $identity,$address,$password]=self::MEMBERS[$this->family];
        $id=self::id($r[$identity]??null);
        ensure(!isset($this->members[$id]),'Duplicate member ID.');
        $email=strtolower(trim($r[$address]??''));
        $this->members[$id]=[$email,[]];
        // Preserve every identity for duplicate checks, even outside the allowlist.
        if (!$this->selected($id)) return;
        // phpBB uses this for form tokens. It is unrelated to password verification.
        if ($this->family==='phpbb') unset($r['user_form_salt']);
        // Only the stock MyBB 1.8 pair qualifies. Keep rejecting additional
        // salts, alternate schemes, lockouts and plug-in conversion markers.
        $mybbSalt=null;
        if ($this->family==='mybb' && preg_match('/^[a-zA-Z0-9]{8}$/D',$r['salt']??'')
            && preg_match('/^[a-f0-9]{32}$/D',$r['password']??'')) {
            $mybbSalt=$r['salt'];
            unset($r['salt']);
        }
        if ($this->family==='smf') {
            // SMF 2.1 uses the lowercased login name, never the public display
            // name, before the password. password_salt belongs to its cookies.
            $login=$r['member_name']??'';
            unset($r['password_salt']);
            if (!preg_match('/^[\x20-\x7e]{1,56}$/D',$login) || trim($login)==='' ||
                !str_starts_with($r['passwd']??'','$2y$')) {
                $this->excluded[$id]=true;
                return;
            }
            // Reserve room for a 15-character passphrase below bcrypt's
            // 72-byte boundary. Non-ASCII case folding needs verified recovery.
            $this->prefixes[$id]=strtolower($login);
        }
        if ($this->family==='invision') {
            // Empty provider lists can be serialized as JSON. Never import a
            // second factor, a recovery secret, a pending reset or a lockout.
            foreach (['mfa_details','failed_logins'] as $key) {
                if (in_array($r[$key]??null,['[]','{}'],true)) unset($r[$key]);
            }
        }
        [$valid,$primary,$other]=match($this->family) {
            'invision'=>[($r['temp_ban']??null)==='0' && ($r['restrict_post']??null)==='0'
                && empty($r['failed_logins']) && empty($r['failed_login_count']) && empty($r['members_pass_salt'])
                && empty($r['members_pass_failed']) && empty($r['spam_flag'])
                && empty($r['is_spammer']),
                $r['member_group_id']??null,$r['mgroup_others']??''],
            'phpbb'=>[$id!==1 && ($r['user_type']??null)==='0',$r['group_id']??null,''],
            'smf'=>[($r['is_activated']??null)==='1',$r['id_group']??null,
                ($r['additional_groups']??'').','.($r['id_post_group']??'')],
            'mybb'=>[($r['salt']??'')==='' && empty($r['loginattempts']) && empty($r['failedlogin']),
                $r['usergroup']??null,$r['additionalgroups']??''],
            'xenforo'=>[($r['user_state']??null)==='valid' && ($r['is_banned']??null)==='0',
                $r['user_group_id']??null,$r['secondary_group_ids']??''],
        };
        if (!$valid || $primary===null || (int)$primary<0 || (string)(int)$primary!==$primary ||
            ($primary==='0' && $this->family!=='smf') ||
            !filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>254 || self::restricted($r)) {
            $this->excluded[$id]=true;
            return;
        }
        $this->members[$id][1][]=(int)$primary;
        foreach (explode(',',$other) as $group) {
            $group=trim($group);
            if ($group==='' || $group==='0') continue;
            if ((int)$group<1 || (string)(int)$group!==$group) {
                $this->excluded[$id]=true;
                return;
            }
            $this->members[$id][1][]=(int)$group;
        }
        if ($mybbSalt!==null) {
            $this->hashes[$id]=$r['password'];
            $this->mybbSalts[$id]=$mybbSalt;
        } elseif ($password!==null) {
            $hash=$r[$password]??'';
            $this->hashes[$id]=PasswordBridge::supported($hash,$this->prefixes[$id]??'')?$hash:null;
        }
    }

    private function related(string $table,#[SensitiveParameter] array $r): void {
        if ($this->family==='invision') {
            if ($table==='core_admin_permission_rows' || $table==='core_moderators') {
                $kind=$table==='core_moderators'?($r['type']??null):($r['row_id_type']??null);
                $id=self::id($table==='core_moderators'?($r['id']??null):($r['row_id']??null));
                if ($kind==='g' || $kind==='group') $this->excludedGroups[$id]=true;
                elseif ($kind==='m' || $kind==='member') $this->excluded[$id]=true;
                else $this->unknownBan=true;
            } else {
                $this->excluded[self::id($r['member_id']??$r['token_member']??null)]=true;
            }
            return;
        }
        // A global options row cannot identify any positive member ID.
        if ($table==='adminoptions' && ($r['uid']??null)==='0') return;
        // MyBB encodes administrator group grants as negative group IDs.
        if ($table==='adminoptions' && str_starts_with($r['uid']??'','-')) {
            $this->excludedGroups[self::id(substr($r['uid'],1))]=true;
            return;
        }
        if ($table==='user_authenticate') {
            $id=self::id($r['user_id']??null);
            ensure(!array_key_exists($id,$this->hashes),'Duplicate authentication ID.');
            // XenForo authentication rows can arrive before the member table.
            // A null marker still detects duplicate IDs without retaining a hash.
            $this->hashes[$id]=$this->selected($id)?self::xfHash($r):null;
            return;
        }
        if ($table==='ban_items' || $table==='banlist') {
            $raw=$r[$table==='banlist'?'ban_userid':'id_member']??'0';
            if ($raw!=='0' && $raw!=='') $this->excluded[self::id($raw)]=true;
            $email=strtolower(trim($r[$table==='banlist'?'ban_email':'email_address']??''));
            if ($email!=='') {
                if (strpbrk($email,'*%?')===false && filter_var($email,FILTER_VALIDATE_EMAIL)) $this->excludedEmails[$email]=true;
                else $this->unknownBan=true;
            }
            return;
        }
        if ($table==='user_group') {
            $id=self::id($r['user_id']??null);
            $group=self::id($r['group_id']??null);
            if (!empty($r['group_leader']) || !empty($r['user_pending'])) $this->excluded[$id]=true;
            $this->extraGroups[$id][]=$group;
            return;
        }
        if (in_array($table,['groups','membergroups','usergroups'],true)) {
            $name=$r['group_name']??$r['title']??'';
            $id=$r['group_id']??$r['id_group']??$r['gid']??null;
            if (preg_match('/admin|moderator|staff|banned|suspended|^bots$|^guests$/i',$name) ||
                !empty($r['isbannedgroup']) || !empty($r['cancp']) || !empty($r['canmodcp']) || !empty($r['issupermod'])) {
                $this->excludedGroups[self::id($id)]=true;
            }
            return;
        }
        if ($table==='permissions') {
            if (($r['add_deny']??'1')==='1' && in_array($r['permission']??'', ['admin_forum','moderate_forum','manage_membergroups'],true)) {
                $group=$r['id_group']??null;
                if ($group!==null && (int)$group>=0) $this->excludedGroups[(int)$group]=true;
            }
            return;
        }
        if ($table==='moderator_groups' || ($table==='moderators' && !empty($r['isgroup']))) {
            $this->excludedGroups[self::id($r['id_group']??$r['id']??null)]=true;
            return;
        }
        $key=match ($this->family) {
            'smf'=>'id_member','mybb'=>$table==='moderators'?'id':'uid', default=>'user_id',
        };
        $this->excluded[self::id($r[$key]??null)]=true;
    }
}
