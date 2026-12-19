<?php
declare(strict_types=1);
require_once __DIR__.'/PasswordBridge.php';

/**
 * Opt-in, private worker only. Process the migration source in memory and bind
 * every sign-in to its imported ID, name, unique email and exact membership.
 * Never export password fields to a snapshot, legacy row, job or report.
 */
final class InvisionAccounts {
    private array $members=[], $emails=[], $pending=[], $failed=[], $filters=[], $admin=[], $moderator=[], $staff=[], $groups=[];
    private static function emptyField(mixed $v): bool {
        return in_array(trim((string)$v),['','0','{}','[]','null','a:0:{}'],true);
    }

    // Older Invision exports may repeat a bcrypt salt separately. Compare
    // the 16 salt bytes, ignoring only unused padding in the final character.
    // The stored hash itself stays intact for PHP's password_verify().
    private static function repeatedSalt(#[SensitiveParameter] string $hash,#[SensitiveParameter] string $salt): bool {
        if ($salt==='') return true;
        if (!preg_match('/^\$2[ay]\$1[0-3]\$[.\/a-zA-Z0-9]{53}$/D',$hash)
            || !preg_match('/^[.\/a-zA-Z0-9]{22}$/D',$salt)) return false;
        $decode=static fn(string $s)=>base64_decode(strtr($s,
            './ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789',
            'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/').'==',true);
        $stored=$decode(substr($hash,7,22));
        $legacy=$decode($salt);
        return is_string($stored) && strlen($stored)===16 && is_string($legacy) && hash_equals($stored,$legacy);
    }

    private function capture(string $table,#[SensitiveParameter] array $r): void {
        if ($table==='core_members') {
            $id=(int)($r['member_id']??0);
            ensure($id>0 && !isset($this->members[$id]),'Ambiguous source account.');
            $mail=strtolower(trim((string)($r['email']??'')));
            $this->emails[$mail]=1+($this->emails[$mail]??0);
            $main=(int)($r['member_group_id']??0);
            $other=trim((string)($r['mgroup_others']??''),', ');
            $teams=[$main];
            if ($other!=='') {
                if (!preg_match('/^[1-9]\d*(?:,[1-9]\d*)*$/D',$other)) $this->pending[$id]=true;
                else $teams=array_merge($teams,array_map('intval',explode(',',$other)));
            }
            foreach (['temp_ban','restrict_post'] as $key) {
                $v=filter_var($r[$key]??null,FILTER_VALIDATE_INT);
                if ($v===false || $v<0 || $v>time()) $this->pending[$id]=true;
            }
            foreach (['members_pass_failed','spam_flag','is_spammer','is_banned','locked','account_locked',
                'force_password_reset','password_expired','security_lock','pending','banned','suspended','disabled'] as $key)
                if (!self::emptyField($r[$key]??null)) $this->pending[$id]=true;
            foreach ($r as $key=>$value)
                if (preg_match('/(?:^|_)(?:mfa|tfa|2fa|two_?factor|two_?step|otp|totp|authenticator)(?:_|$)/iD',$key) &&
                    !self::emptyField($value)) $this->pending[$id]=true;
            if ((int)($r['failed_login_count']??0)>=3 || !self::emptyField($r['failed_logins']??null)) {
                preg_match_all('/\b1[0-9]{9}\b/',(string)($r['failed_logins']??''),$hits);
                if (!$hits[0] || max(array_map('intval',$hits[0]))>time()-86400) $this->pending[$id]=true;
            }
            $hash=(string)($r['members_pass_hash']??'');
            if (!self::repeatedSalt($hash,(string)($r['members_pass_salt']??''))) $hash='';
            if (!PasswordBridge::supported($hash) && !preg_match('/^\$2a\$1[0-3]\$[.\/a-zA-Z0-9]{53}$/D',$hash)) $hash='';
            $this->members[$id]=[$mail,(string)($r['name']??''),array_unique($teams),$hash];
        } elseif ($table==='core_groups') {
            $this->groups[(int)$r['g_id']]=($r['g_view_board']??null)==='1';
        } elseif ($table==='core_banfilters') {
            if (in_array($r['ban_type']??'',['email','name'],true) && trim($r['ban_content']??'')!=='')
                $this->filters[$r['ban_type']][]=strtolower(trim($r['ban_content']));
        } elseif ($table==='core_login_failures') {
            if ((int)($r['login_date']??0)>time()-86400) {
                $id=(int)($r['login_member_id']??0);
                $this->failed[$id]=1+($this->failed[$id]??0);
                if ($this->failed[$id]>=3) $this->pending[$id]=true;
            }
        } elseif (in_array($table,['core_admin_permission_rows','core_moderators'],true)) {
            $admin=$table==='core_admin_permission_rows';
            $type=$r[$admin?'row_id_type':'type']??'';
            $id=(int)($r[$admin?'row_id':'id']??0);
            if (!$id) return;
            if (!in_array($type,['g','group'],true)) {$this->pending[$id]=true;return;}
            $this->staff[$id]=true;
            if (($r[$admin?'row_perm_cache':'perms']??'')==='*') {
                if ($admin) $this->admin[$id]=true;
                else $this->moderator[$id]=true;
            }
        } else $this->pending[(int)($r['member_id']??$r['token_member']??0)]=true;
    }
    private function filtered(string $key,string $text): bool {
        $text=strtolower($text);
        foreach ($this->filters[$key]??[] as $filter) {
            if (str_contains($filter,'*')) {
                if (preg_match('~^'.str_replace('\*','.*',preg_quote($filter,'~')).'$~D',$text)!==0) return true;
            } elseif ($text===$filter) return true;
        }
        return false;
    }

    public static function migrate(string $file,string $prefix,array $options): array {
        global $db;
        ensure(PHP_SAPI==='cli' && $db->inTransaction() && InvisionMigration::joining()===false &&
            !Assurance::restricted() && !defined('HOSTED_PATH') && setting('registration')==='closed' &&
            setting('mysql_import_prefix')===$prefix && !empty($options['logins']),'Invalid sign-in migration context.',403);
        $source=new self();
        $digest=(new DumpReader())->read($file,static function($name,$fields) use($prefix,$source){
            if (!str_starts_with($name,$prefix)) return null;
            $table=substr($name,strlen($prefix));
            if (!in_array($table,['core_members','core_groups','core_validating','core_login_failures','core_login_links',
                'core_members_mfa','core_banfilters','core_admin_permission_rows','core_moderators'],true)) return null;
            return static function(#[SensitiveParameter] $r) use($source,$table){$source->capture($table,$r);};
        });
        ensure(hash_equals(setting('mysql_import_digest'),$digest),'The source changed during login migration.',409);
        $maps=[];$ownerMigrated=false;
        foreach (query("SELECT m.user uid,l.source_id gid FROM membership m JOIN legacy l ON l.kind='groups' AND l.local_id=m.team") as $r)
            $maps[$r['uid']][]=(int)$r['gid'];
        $totals=['members'=>0,'administrators'=>0,'moderators'=>0,'held'=>0,'unsupported'=>0,'installer'=>0];
        $update=$db->prepare('UPDATE users SET password=?,role=?,version=version+1 WHERE id=? AND blocked=0 AND (password IS NULL OR id=1)');
        foreach (query("SELECT l.source_id sid,u.id,u.name,u.email,u.blocked FROM users u JOIN legacy l ON l.local_id=u.id AND l.kind='members'") as $r) {
            $id=(int)$r['sid'];$uid=(int)$r['id'];
            if ($uid===1 && empty($options['source_owner'])) {$totals['installer']++;continue;}
            [$mail,$name,$teams,$hash]=$source->members[$id]??['','',[],''];
            $main=$teams[0]??0;
            $staff=array_intersect_key($source->staff,array_flip($teams));
            $admin=array_intersect_key($source->admin,array_flip($teams));
            $mod=array_intersect_key($source->moderator,array_flip($teams));
            if (!$main || !($source->groups[$main]??false) || isset($source->pending[$id]) || $r['blocked']
                || ($staff && (empty($options['staff']) || (!$admin && !$mod))) || ($uid===1 && !$admin)
                || ($source->emails[$mail]??0)!==1 || !$mail || !filter_var($mail,FILTER_VALIDATE_EMAIL)
                || $r['email']!==$mail || $r['name']!==$name || $source->filtered('name',$name) || $source->filtered('email',$mail)
                || array_diff($teams,$maps[$uid]??[]) || array_diff($maps[$uid]??[],$teams)) {
                $totals['held']++;continue;
            }
            if ($hash==='') {$totals['unsupported']++;continue;}
            $role=$admin?'admin':($mod?'moderator':'member');
            $update->execute([$hash,$role,$uid]);
            ensure($update->rowCount()===1,'Sign-in mapping changed.',409);
            if ($uid===1) $ownerMigrated=true;
            ++$totals[match($role){'admin'=>'administrators','moderator'=>'moderators',default=>'members'}];
        }
        if (!empty($options['source_owner'])) ensure($ownerMigrated &&
            ($totals['administrators']??0)>0,'Source owner cannot be verified. Keep the installer sign-in.',409);
        // An enabled login stops being a names-only legacy record. Restore the
        // directory flag once, only for source groups visible to everyone.
        if (!empty($options['directory']) && importedDirectoryPolicy()==='public'
            && value("SELECT 1 FROM imports WHERE source='mysql-backup'")) {
            $scope=importedDirectoryScope();
            $totals['listed']=query("UPDATE users SET listed=1 WHERE listed=0 AND blocked=0 AND public_stats=1
                AND password IS NOT NULL AND email IS NOT NULL AND instr(name,'@')=0 AND $scope
                AND EXISTS(SELECT 1 FROM legacy WHERE kind='members' AND local_id=users.id)")->rowCount();
        }
        return $totals;
    }
}
