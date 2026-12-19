<?php
declare(strict_types=1);

/** The operator sets the policy outside the database. A site administrator
 * cannot relax the policy from a form or by changing a forum setting. */
final class Assurance {
    public static function restricted(): bool {
        return getenv('CX_SECURITY_PROFILE')==='restricted';
    }
    public static function validProfile(): bool {
        return in_array(getenv('CX_SECURITY_PROFILE'),[false,'','standard','restricted'],true);
    }
    public static function validKey(): bool {
        $key=(string)getenv('CX_AUDIT_KEY');
        return (bool)preg_match('/^[0-9a-f]{64}$/iD',$key) && strlen(count_chars(hex2bin($key),3))>=12;
    }
    private static function mac(array $fields): string {
        ensure(self::validKey(),'Audit key unavailable.',503);
        return hash_hmac('sha256',json_encode(array_values($fields),JSON_THROW_ON_ERROR),hex2bin(getenv('CX_AUDIT_KEY')));
    }
    public static function idle(): int {
        return self::restricted()?900:7200;
    }
    public static function expired(array $session,int $now): bool {
        if (!isset($session['uid'])) return false;
        $start=$session['started']??0;
        return ($session['touched']??0)<=$now-self::idle() || $start<=$now-(self::restricted()?28800:86400)
            || (self::restricted() && ($session['verified_mfa']??0)!==$session['uid']);
    }
    public static function startup(bool $secure): void {
        if (!self::validProfile()) {
            self::clearSession();
            throw new Problem('Invalid deployment profile.',503);
        }
        if (!self::restricted()) return;
        if (!$secure || !self::validKey()) {
            self::clearSession();
            throw new Problem('Restricted deployment is unavailable.',503);
        }
        header('Strict-Transport-Security: max-age=31536000');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        header('Referrer-Policy: no-referrer');
    }

    public static function gate(string $route,bool $write): void {
        global $me;
        if (!self::restricted()) return;
        if (!$me) {
            if (!$write && $route==='home') redirectTo('?p=login');
            ensure(in_array($route,$write?['login','second','language-pick']:['login','second','privacy'],true),'Sign in to continue.',403);
        } else {
            ensure(($_SESSION['verified_mfa']??0)===$me['id'] && value('SELECT 1 FROM two_step WHERE user=?',[$me['id']]),
                'Two-step sign-in required.',403);
        }
        if (!$write) {
            ensure(!in_array($route,['register','activate','activate-confirm','confirm','imports'],true),'Unavailable in restricted mode.',403);
            return;
        }
        ensure(!str_starts_with($route,'import-') && !in_array($route,['register','activate','activate-confirm','confirm','two-step-disable','import-preview','import-apply','theme-inspect','theme-import','test-email','approve-signup','gallery-upload'],true)
            && !($route==='settings' && isset($_POST['open'])),'Unavailable in restricted mode.',403);
        // The appearance form sends selected files and pasted artwork as
        // ordinary data URL fields. Blank fields keep the current artwork.
        if ($route==='appearance') foreach (['logo','banner'] as $slot)
            ensure(($_POST[$slot]??'')==='','Uploads are paused in restricted mode.',403);
        foreach ($_FILES as $file) ensure(($file['error']??null)===UPLOAD_ERR_NO_FILE,'Uploads are paused in restricted mode.',403);
    }

    private static function clearSession(): void {
        // Authentication and MFA can set session fields before their audit
        // event is written. A failed seal must not leave that session usable.
        if (session_status()===PHP_SESSION_ACTIVE) $_SESSION=[];
    }

    /** Only successful, recognized actions are recorded by name. Failed
     * requests use fixed categories so a query or form cannot inject log data. */
    public static function event(string $event,int $actor=0,int $reference=0,string $result='ok',string $digest=''): void {
        try {
            if (!self::restricted() && (string)getenv('CX_AUDIT_KEY')==='' && setting('sealed_log')!=='1') return;
            ensure(self::validKey(),'Audit key unavailable.',503);
            self::append($event,$actor,$reference,$result,$digest);
        } catch (Throwable $failure) {
            self::clearSession();
            if ($failure instanceof Problem) throw $failure;
            throw new Problem('Unable to record the security event.',503,$failure);
        }
    }

    private static function append(string $event,int $actor,int $reference,string $result,string $digest): void {
        global $db;
        ensure(preg_match('/^[a-z][a-z0-9-]{0,50}$/D',$event) && in_array($result,['ok','denied','error'],true)
            && ($digest==='' || preg_match('/^[a-f0-9]{64}$/D',$digest)),'Invalid security event.',500);
        $write=static function() use ($event,$actor,$reference,$result,$digest): void {
            $last=one('SELECT * FROM security_events ORDER BY seq DESC LIMIT 1');
            if ($last) {
                $seal=array_pop($last);
                ensure(hash_equals($seal,self::mac($last)),'Audit continuity check failed.',503);
            } else {
                ensure(setting('sealed_log')!=='1','Missing audit history.',503);
                $seal=bin2hex(random_bytes(32));
                configure('sealed_log','1');
            }
            $record=['seq'=>($last['seq']??0)+1,'at'=>time(),'actor'=>$actor,'event'=>$event,
                'result'=>$result,'reference'=>$reference,'digest'=>$digest,'prior'=>$seal];
            $record['seal']=self::mac($record);
            add('security_events',$record);
        };
        if ($db->inTransaction()) $write(); else atomic($write);
    }

    public static function captureEdit(array $post,int $uid): void {
        if (!self::restricted() && getenv('CX_POST_HISTORY')!=='1') return;
        $reason=field('edit_reason',240,self::restricted());
        $id=add('post_revisions',['post'=>$post['id'],'editor'=>$uid,'previous'=>$post['body'],'changed'=>time(),'reason'=>$reason]);
        self::event('post-revision',$uid,$id,'ok',self::recordDigest('post_revisions',$id));
    }

    public static function recordDigest(string $table,int $id): string {
        ensure(in_array($table,['post_revisions','audit'],true),'Invalid record type.',500);
        $row=one("SELECT * FROM $table WHERE id=?",[$id]);
        ensure($row,'Missing evidence record.',503);
        return hash('sha256',json_encode(array_values($row),JSON_THROW_ON_ERROR));
    }

    public static function verify(string $anchor=''): array {
        ensure(self::validKey(),'Provide CX_AUDIT_KEY privately.');
        ensure($anchor==='' || preg_match('/^[1-9]\d*:[a-f0-9]{64}$/D',$anchor),'Supply an earlier sequence and seal.');
        $n=0;$prior='';$matched=$anchor==='';
        foreach (query('SELECT * FROM security_events ORDER BY seq') as $row) {
            $seal=array_pop($row);
            ensure($row['seq']===++$n && ($n===1 || hash_equals($prior,$row['prior'])) && hash_equals($seal,self::mac($row)),
                'Audit verification failed at sequence '.$n.'.',503);
            $table=match ($row['event']) {'admin-record'=>'audit','post-revision'=>'post_revisions',default=>null};
            if ($table) ensure(hash_equals($row['digest'],self::recordDigest($table,$row['reference'])),'Linked record changed at sequence '.$n.'.',503);
            if (hash_equals($n.':'.$seal,$anchor)) $matched=true;
            $prior=$seal;
        }
        ensure($matched && ($n || setting('sealed_log')!=='1'),'Earlier audit checkpoint is missing.',503);
        return ['verified_events'=>$n,'checkpoint'=>$n?$n.':'.$prior:null,'prior_checkpoint_checked'=>$anchor!==''];
    }

    public static function checks(): array {
        $dir=realpath(dataDir());
        $public=realpath(__DIR__.'/public');
        $outside=$dir && $public && !str_starts_with(strtolower($dir.DIRECTORY_SEPARATOR),strtolower($public.DIRECTORY_SEPARATOR));
        $active="SELECT COUNT(*) FROM users u WHERE blocked=0 AND password IS NOT NULL";
        $missing=(int)value($active.' AND NOT EXISTS(SELECT 1 FROM two_step WHERE user=u.id)');
        $admins=value($active." AND role='admin' AND EXISTS(SELECT 1 FROM two_step WHERE user=u.id)");
        $notice=setting('privacy_controller')!=='' && privacyContact()!=='';
        foreach (PRIVACY_NOTICE as $name=>[$label,$default])
            if (in_array(setting('privacy_'.$name),['',$default],true)) $notice=false;
        return [
            'Restricted profile selected'=>self::restricted(),
            'Sealing key configured'=>self::validKey(),
            'Audit chain initialized'=>(bool)value('SELECT 1 FROM security_events LIMIT 1'),
            'At least one administrator enrolled in two-step sign-in'=>$admins>0 && is_file(dataDir().'/two-step.key'),
            'All active accounts enrolled in two-step sign-in'=>$missing===0,
            'Public registration closed'=>setting('registration')==='closed',
            'Operator privacy notice customized'=>$notice,
            'Traffic limits active'=>min(Traffic::defaults())>0,
            'Content screening active'=>setting('spam','on')==='on',
            'Data outside public directory'=>(bool)$outside,
            'Backup-based browser imports unavailable'=>self::restricted(),
            'Browser file uploads unavailable'=>self::restricted(),
            'Database foreign key checks enabled'=>isServerDb($GLOBALS['db'])?(!isMysql($GLOBALS['db']) || (bool)value('SELECT @@SESSION.foreign_key_checks')):(bool)value('PRAGMA foreign_keys'),
        ];
    }
}

function assurancePage(): void {
    global $admin,$offset;
    ensure($admin,'Administrator access required.',403);
    titleBar('Security review');
    require_once __DIR__.'/PhpSafety.php';
    PhpSafety::panel();
    echo '<section class="card pad"><h2>Restricted deployment checks</h2><p>These checks support operational review. Certification and regulatory validation require a separate assessment.</p>';
    foreach (Assurance::checks() as $label=>$pass) echo '<div class="row stat"><span class="grow">'.esc($label).'</span><span class="badge">'.($pass?'Ready':'Review').'</span></div>';
    echo '<p>Run <code>php console.php security-check</code> and verify the audit chain against an independent checkpoint from the server.</p></section>';
    echo '<section class="card pad"><h2>Sealed events</h2>';
    $list=rows('SELECT seq,at,actor,event,result,reference FROM security_events ORDER BY seq DESC LIMIT '.PAGE.' OFFSET '.$offset);
    if (!$list) echo '<p>No sealed events recorded. The operator controls this feature.</p>';
    foreach ($list as $e) echo '<div class="admin-event">#'.$e['seq'].' · '.esc($e['event']).' · '.esc($e['result']).
        '<br><small>'.gmdate('Y-m-d H:i:s',$e['at']).' UTC · Actor #'.$e['actor'].' · Record #'.$e['reference'].'</small></div>';
    echo '</section>';
    pagination((int)ceil(value('SELECT count(*) FROM security_events')/PAGE));
}
