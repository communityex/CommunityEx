<?php
declare(strict_types=1);
require_once __DIR__.'/PasswordBridge.php';
require_once __DIR__.'/PasswordSource.php';

/** An operator-only second pass. No credentials in portable forum snapshots. */
final class PasswordImport {
    private static function local(string $file): string {
        $path=realpath($file);
        ensure($path && is_file($path) && !is_link($file)
            && !str_starts_with(strtolower($path),strtolower(__DIR__.DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR)),
            'Use a readable private local file outside the web root.');
        // Windows ACL probes can disagree with the process token. Validate
        // access by opening the resolved regular file in read-only mode.
        $handle=@fopen($path,'rb');
        ensure($handle!==false,'Cannot open the private import file for reading.');
        fclose($handle);
        return $path;
    }

    private static function approved(string $file): array {
        $stream=fopen(self::local($file),'rb');
        ensure($stream,'Cannot read approved member IDs.');
        $ids=[];
        try {
            while (($line=fgets($stream,32))!==false) {
                $id=rtrim($line,"\r\n");
                ensure(preg_match('/^[1-9][0-9]{0,18}$/D',$id) && (string)(int)$id===$id && !isset($ids[$id]),
                    'Supply unique positive source member IDs, one per line.');
                $ids[$id]=true;
            }
            ensure(feof($stream) && $ids,'Check the approved member list.');
        } finally {fclose($stream);}
        return $ids;
    }

    private static function source(string $family): array {
        ensure(PHP_SAPI==='cli' && !defined('HOSTED_PATH') && Assurance::validProfile() && !Assurance::restricted(),
            'Imported passwords require an unrestricted self-hosted operator console.');
        ensure(setting('registration','closed')==='closed','Close registration before staging imported logins.');
        if (in_array($family,['invision4','invision5'],true)) {
            $source=one("SELECT completed FROM imports WHERE source='mysql-backup' AND version=?",[(int)substr($family,-1)]);
            $digest=setting('mysql_import_digest');
            $prefix=setting('mysql_import_prefix','!');
            ensure($source && preg_match('/^[a-f0-9]{64}$/D',$digest) && preg_match('/^[A-Za-z0-9_]{0,64}$/D',$prefix),
                'Import a matching Invision SQL backup with backup identity first.');
            $source+=['digest'=>$digest,'prefix'=>$prefix];
        } else {
            ensure(in_array($family,['phpbb','xenforo','mybb','smf'],true),'Unsupported password import family.');
            $source=one('SELECT p.digest,p.prefix,i.completed FROM import_password_sources p
                JOIN imports i ON i.source=p.source WHERE p.source=?',[$family]);
        }
        ensure($source,'Import a matching forum snapshot with backup identity first.');
        ensure($source['completed']<=time() && $source['completed']+604800>time(),'The seven-day migration window is closed.');
        return $source;
    }

    // The reader fingerprints the same stream it parses. Retain only approved
    // credentials and stage nothing until the full input has been authenticated.
    private static function read(string $family,string $file,array $source,array $approved): array {
        $file=self::local($file);
        $counts=$candidates=[];
        try {
            $records=PasswordSource::read(str_starts_with($family,'invision')?'invision':$family,$file,$source['prefix'],$approved);
            foreach ($records as $id=>$record) {
                $address=strtolower(trim($record['email']));
                $counts[$address]=1+($counts[$address]??0);
                if (isset($approved[$id])) $candidates[$id]=$record;
            }
        } catch (Throwable) {
            throw new Problem('Cannot safely identify accounts in this backup. Check the source format and IDs.');
        }
        ensure(hash_equals($source['digest'],$records->getReturn()),'Use the exact original SQL backup for this import.');
        ensure(count($candidates)===count($approved),'An approved source ID is missing from the backup.');
        return [$counts,$candidates];
    }

    private static function log(string $event): void {
        $id=add('audit',['actor'=>null,'event'=>$event,'created'=>time()]);
        Assurance::event('admin-record',0,$id,'ok',Assurance::recordDigest('audit',$id));
    }

    private static function eligible(array $account,string $address): bool {
        $member=json_decode($account['original'],true,128,JSON_THROW_ON_ERROR);
        if (!is_string($member['email']??null) || strtolower(trim($member['email']))!==$address
            || !empty($member['banned']) || !empty($member['validating']) || !empty($member['spammer'])) return false;
        return !activationNeedsReview($account['id'],$member);
    }

    public static function run(string $family,string $backup,string $ids,bool $apply=false): array {
        $source=self::source($family);
        ensure(!$apply || PasswordBridge::enabled(),'Configure a private migration key and supported encryption before applying.');
        $approved=self::approved($ids);
        [$counts,$candidates]=self::read($family,$backup,$source,$approved);
        $expires=$source['completed']+604800;
        // Wrap the old MyBB verifier before any database write. Compute the
        // expensive Argon2id hashes outside the transaction, after matching
        // the original export. A preview needs no cryptographic work.
        foreach ($candidates as $id=>$candidate) {
            if (!isset($candidate['mybbSalt'])) continue;
            ensure($family==='mybb' && $candidate['prefix']==='' &&
                preg_match('/^[a-zA-Z0-9]{8}$/D',$candidate['mybbSalt']) &&
                preg_match('/^[a-f0-9]{32}$/D',$candidate['hash']),'Invalid MyBB credential.');
            $candidates[$id]['hash']=$apply?password_hash($candidate['hash'],PASSWORD_ARGON2ID):null;
        }
        unset($candidate);

        return atomic(static function() use($family,$source,$counts,$candidates,$expires,$apply) {
            ensure(self::source($family)===$source,'The installed source changed. Review the import again.');
            $report=['mode'=>$apply?'apply':'preview','reviewed'=>count($candidates),'eligible'=>0,'staged'=>0,
                'unsupported'=>0,'ineligible'=>0,'expires_utc'=>gmdate('c',$expires)];
            // Count original addresses once. Later duplicate imports can have
            // their local email cleared, hiding a collision in the users table.
            $originals=[];
            foreach (query("SELECT json_extract(original,'$.email') AS address FROM legacy WHERE kind='members'") as $row) {
                if (!is_string($row['address'])) continue;
                $address=strtolower(trim($row['address']));
                $originals[$address]=1+($originals[$address]??0);
            }
            foreach ($candidates as $id=>$record) {
                $hash=$record['hash'];
                if (($apply || !isset($record['mybbSalt'])) &&
                    (!is_string($hash) || !PasswordBridge::supported($hash,$record['prefix']??''))) {
                    $report['unsupported']++;
                    continue;
                }
                $email=strtolower(trim($record['email']));
                $account=one("SELECT u.id,u.version,l.original FROM legacy l JOIN users u ON u.id=l.local_id
                    WHERE l.kind='members' AND l.source_id=? AND u.id>1 AND u.version=1
                    AND u.email=? AND u.blocked=0 AND u.role='member' AND u.password IS NULL
                    AND NOT EXISTS(SELECT 1 FROM two_step WHERE user=u.id)
                    AND NOT EXISTS(SELECT 1 FROM import_credentials WHERE user=u.id)
                    AND NOT EXISTS(SELECT 1 FROM registration_requests WHERE email=? COLLATE NOCASE AND expires>?)",
                    [(string)$id,$email,$email,time()]);
                if (!$account || !activationMailbox($email) || ($counts[$email]??0)!==1 || ($originals[$email]??0)!==1
                    || !self::eligible($account,$email)) {
                    $report['ineligible']++;
                    continue;
                }
                $report['eligible']++;
                if ($apply) {
                    PasswordBridge::stage($account['id'],$account['version'],$email,$hash,$expires,
                        $record['prefix'],$record['mybbSalt']??null);
                    $report['staged']++;
                }
            }
            if ($apply) self::log("Operator staged {$report['staged']} imported logins ($family)");
            return $report;
        },!$apply);
    }

    public static function revoke(bool $apply): int {
        ensure(PHP_SAPI==='cli' && !defined('HOSTED_PATH'),'Operator access required.',403);
        return atomic(static function() use($apply) {
            $count=(int)value('SELECT count(*) FROM import_credentials');
            if ($apply && $count>0) {
                query('DELETE FROM import_credentials');
                self::log("Operator revoked $count imported logins");
            }
            return $count;
        },!$apply);
    }
}
