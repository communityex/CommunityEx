<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

require_once __DIR__.'/Privacy.php';

final class PrivacyErasure {
    private const LIFE=600;

    /** Use a dedicated signing key, separate from authentication and audit
     * secrets. A preview can initialize it. Applying must never recreate it. */
    private static function key(string $root,bool $preview): string {
        $path=$root.'/privacy-confirmation.key';
        $error='Private confirmation key unavailable. Check access and run a new preview.';
        ensure(!is_link($path),$error,503);
        if ($preview && !file_exists($path)) {
            $mode=umask(0077);
            try {$stream=@fopen($path,'xb');}
            finally {umask($mode);}
            ensure($stream,$error,503);
            try {
                ensure(@fwrite($stream,random_bytes(32))===32 && @fflush($stream),$error,503);
            } finally {fclose($stream);}
        }
        clearstatcache(true,$path);
        ensure(is_file($path) && !is_link($path) &&
            (PHP_OS_FAMILY==='Windows' || (is_int($mode=@fileperms($path)) && ($mode&0077)===0)),$error,503);
        $key=@file_get_contents($path,false,null,0,33);
        ensure(is_string($key) && strlen($key)===32,$error,503);
        return $key;
    }

    private static function root(): string {
        $root=realpath(dataDir());
        $web=realpath(__DIR__.'/public');
        $server=isServerDb($GLOBALS['db']);
        $path=$server?'':(one('PRAGMA database_list')['file']??'');
        ensure($root && ($server?DatabaseConfig::matches($root):($path!=='' && !is_link($root.'/community.sqlite') &&
            realpath($path)===realpath($root.'/community.sqlite') && is_file($root.'/community.sqlite'))) &&
            (!$web || !str_starts_with(strtolower($root.DIRECTORY_SEPARATOR),strtolower($web.DIRECTORY_SEPARATOR))),
            'Use the configured private database outside the web root.',503);
        return $root;
    }

    private static function eligible(int $caseId): array {
        ensure(in_array(getenv('CX_ERASURE_HOLD'),[false,'','0'],true),'A site retention hold is active.',409);
        $case=one("SELECT c.*,u.version,u.blocked FROM privacy_cases c JOIN users u ON u.id=c.user
            WHERE c.id=? AND c.kind='deletion' AND c.status='review'",[$caseId]);
        ensure($case && privacyVerified($case) && $case['verified_at']>0 && $case['verified_at']<=time(),
            'Select a current, verified deletion request in review.',409);
        $uid=$case['user'];
        ensure($uid>1 && value("SELECT 1 FROM users WHERE id=? AND role='member' AND blocked=0",[$uid]),
            'Owner and staff accounts are excluded.',403);
        ensure($case['verified_by']!==$uid && value("SELECT 1 FROM users WHERE id=? AND role='admin' AND blocked=0",[$case['verified_by']]),
            'Verification by an active administrator is required.',403);
        ensure(!value('SELECT 1 FROM privacy_cases WHERE user=? AND legal_hold=1',[$uid]),
            'An account hold is active. Review every related case before proceeding.',409);
        ensure(!value("SELECT 1 FROM billing_subscriptions WHERE member=? AND mode='live'
            AND state NOT IN ('expired','incomplete_expired','canceled')",[$uid]),
            'Resolve the live subscription with the billing provider before account erasure.',409);
        ensure(!value("SELECT 1 FROM shop_paypal WHERE member=? AND mode='live' AND state IN ('open','capturing','pending','starting','review')",[$uid]),
            'Resolve the open PayPal payment before account erasure.',409);
        return $case;
    }

    private static function report(array $case): array {
        require_once __DIR__.'/Chat.php';
        $uid=$case['user'];
        $kept=[];
        foreach ([
            'posts'=>'posts WHERE author=?','private_messages'=>'messages WHERE author=?',
            'download_listings'=>'downloads WHERE author=?','avatars'=>'files WHERE avatar=? AND digest IS NULL',
            'feedback'=>'feedback WHERE author=?','club_memberships'=>'club_members WHERE user=?',
            'orders'=>'shop_orders WHERE member=?','subscriptions'=>'billing_subscriptions WHERE member=?',
            'imported_history'=>'commerce_history WHERE member=?','privacy_cases'=>'privacy_cases WHERE user=?',
            'imported_account_records'=>"legacy WHERE kind='members' AND local_id=?"
        ] as $item=>$from) $kept[$item]=(int)value("SELECT COUNT(*) FROM $from",[$uid]);
        return [
            'case_id'=>$case['id'],'case_revision'=>$case['revision'],'account_id'=>$uid,'account_version'=>$case['version'],
            'operation'=>'Replace account identity, clear chat data, contact and profile fields, block sign-in and revoke sessions.',
            'chat_reset'=>chatErasureSummary($uid)['counts'],
            'profile_reset'=>[
                'signatures'=>(int)value("SELECT count(*) FROM profile_identity WHERE member=? AND signature<>''",[$uid]),
                'uploaded_avatars'=>(int)value('SELECT count(*) FROM profile_identity WHERE member=? AND avatar_file IS NOT NULL',[$uid])
            ],
            'remove'=>[
                'addon_preferences'=>(int)value('SELECT COUNT(*) FROM settings WHERE name LIKE ?',["am:%:$uid"]),
                'activation_requests'=>(int)value('SELECT count(*) FROM activation_requests WHERE user=?',[$uid]),
                'import_credentials'=>(int)value('SELECT count(*) FROM import_credentials WHERE user=?',[$uid]),
                'authenticators'=>(int)value('SELECT count(*) FROM two_step WHERE user=?',[$uid]),
                'recovery_codes'=>(int)value('SELECT count(*) FROM recovery_codes WHERE user=?',[$uid])
            ],
            'retained_examples_for_review'=>$kept,
            'remaining_work'=>'Review historical content, messages, media, imports, orders, case data, session files, logs, exports, service providers and backups. Respond separately and close the case manually.'
        ];
    }

    private static function fingerprint(string $root,array $case,array $report): string {
        // Include rows that will change, even if a value changed without an
        // account version bump. Raw names, secrets and case text stay local.
        $context=hash_init('sha256');
        hash_update($context,serialize(['communityex-account-erasure-v1',$root,$case,$report]));
        hash_update($context,chatErasureSummary($case['user'])['digest']);
        foreach (query('SELECT name,value FROM settings WHERE name LIKE ? ORDER BY name',['am:%:'.$case['user']]) as $row)
            hash_update($context,serialize($row));
        foreach ([
            'SELECT * FROM users WHERE id=?',
            'SELECT * FROM profile_identity WHERE member=?',
            'SELECT id,digest FROM files WHERE avatar=? ORDER BY id',
            'SELECT * FROM activation_requests WHERE user=? ORDER BY ticket',
            'SELECT * FROM import_credentials WHERE user=?',
            'SELECT * FROM two_step WHERE user=?',
            'SELECT * FROM recovery_codes WHERE user=? ORDER BY digest',
            'SELECT id,revision,legal_hold FROM privacy_cases WHERE user=? ORDER BY id'
        ] as $statement) {
            hash_update($context,$statement);
            foreach (query($statement,[$case['user']]) as $row) hash_update($context,serialize($row));
        }
        return hash_final($context);
    }

    public static function run(int $caseId,bool $apply,#[SensitiveParameter] ?string $token): array {
        ensure(PHP_SAPI==='cli' && $caseId>0,'Use an operator console and a positive case number.',403);
        if ($apply) ensure($token!==null && preg_match('/^([0-9]{10,11})\.([0-9a-f]{32})\.([0-9a-f]{64})$/D',$token),
            'Run a preview and set CX_ERASURE_CONFIRM to its confirmation token.',403);
        // The SQLite write reservation prevents an approval, hold or login change between
        // rechecking the preview and committing the account update.
        return atomic(static function() use ($caseId,$apply,$token): array {
            $root=self::root();
            $case=self::eligible($caseId);
            $report=self::report($case);
            $state=self::fingerprint($root,$case,$report);
            $key=self::key($root,!$apply);
            $now=time();
            if (!$apply) {
                $expires=$now+self::LIFE;
                $challenge=$expires.'.'.bin2hex(random_bytes(16));
                return ['status'=>'preview']+$report+[
                    'expires_utc'=>gmdate('Y-m-d H:i:s',$expires),
                    'confirmation'=>$challenge.'.'.hash_hmac('sha256',$challenge.'.'.$state,$key)
                ];
            }
            [$expires,$nonce,$proof]=explode('.',$token);
            ensure((int)$expires>$now && (int)$expires<=$now+self::LIFE &&
                hash_equals(hash_hmac('sha256',$expires.'.'.$nonce.'.'.$state,$key),$proof),
                'Expired or changed preview. Review a new preview before applying.',409);
            $uid=$case['user'];
            $alias='Former member '.bin2hex(random_bytes(8));
            ensure(query("UPDATE users SET name=?,email=NULL,password=NULL,bio='',listed=0,public_stats=0,
                blocked=1,seen=0,joined=0,last_login=0,reputation=0,version=version+1
                WHERE id=? AND id>1 AND role='member' AND version=? AND blocked=0",
                [$alias,$uid,$case['version']])->rowCount()===1,'The account changed. Run a new preview.',409);
            // The account update also revokes the staged login via revoke_import_password.
            clearProfileIdentity($uid);
            require_once __DIR__.'/SocialLogin.php';
            SocialLogin::forget($uid);
            require_once __DIR__.'/Chat.php';
            chatForget($uid);
            query('DELETE FROM settings WHERE name=?',['blog_intro_'.$uid]);
            query('DELETE FROM settings WHERE name LIKE ?',["am:%:$uid"]);
            query('DELETE FROM settings WHERE name=?',['download_transfer_'.$uid]);
            query('DELETE FROM group_download_usage WHERE member=?',[$uid]);
            query('DELETE FROM download_receipts WHERE reader_id=?',[$uid]);
            foreach (['topics','replies','edits','downloads'] as $kind) query('DELETE FROM settings WHERE name=?',["review_{$kind}_member_$uid"]);
            foreach (['activation_requests','recovery_codes','two_step','download_follows'] as $table)
                query("DELETE FROM $table WHERE user=?",[$uid]);
            ensure(query("UPDATE privacy_cases SET updated=?,revision=revision+1 WHERE id=? AND user=? AND revision=?
                AND verified=1 AND status='review' AND kind='deletion' AND legal_hold=0",
                [$now,$caseId,$uid,$case['revision']])->rowCount()===1,'The request changed. Run a new preview.',409);
            add('audit',['actor'=>null,'event'=>privacyAnonymizationEvent($caseId,$uid),'created'=>$now]);
            if (class_exists('Assurance')) Assurance::event('privacy-erasure',0,$caseId);
            return ['status'=>'core account anonymized','manual_review_required'=>true]+$report;
        },!$apply);
    }
}

function privacyErasure(int $caseId,bool $apply=false,#[SensitiveParameter] ?string $confirmation=null): array {
    return PrivacyErasure::run($caseId,$apply,$confirmation);
}
