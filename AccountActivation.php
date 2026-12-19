<?php
declare(strict_types=1);
require_once __DIR__.'/EmailSettings.php';

function activationMailbox(string $address): bool {
    // Restrict mail() to one plain mailbox, including when the sender is configured.
    return strlen($address)<=254 && filter_var($address,FILTER_VALIDATE_EMAIL)
        && !preg_match('/[\x00-\x20\x7f,;<>"]/', $address) && !str_contains($address,'\\');
}
function usableLoginAddress(?string $address): bool {
    return $address!==null && strlen($address)<=254 && filter_var($address,FILTER_VALIDATE_EMAIL)!==false;
}

// Operators verify the person's identity and new mailbox outside the application.
// Correct only unaddressable imports. Never replace an existing login or the source record.
function recoverImportedEmail(int $id,#[SensitiveParameter] string $address): void {
    ensure(PHP_SAPI==='cli','Operator access required.',403);
    ensure(activationMailbox($address),'Set CX_VERIFIED_EMAIL to one verified email address.');
    $address=strtolower($address);
    atomic(function() use ($id,$address) {
        $account=one("SELECT email FROM users WHERE id=? AND role='member' AND blocked=0
            AND EXISTS(SELECT 1 FROM legacy WHERE kind='members' AND local_id=users.id)
            AND NOT EXISTS(SELECT 1 FROM two_step WHERE user=users.id)",[$id]);
        ensure($account && !usableLoginAddress($account['email']),'Choose an unblocked imported member without a usable email address.');
        ensure(!value('SELECT 1 FROM users WHERE email=?',[$address])
            && !value('SELECT 1 FROM registration_requests WHERE email=? COLLATE NOCASE AND expires>?',[$address,time()])
            && !value("SELECT 1 FROM legacy WHERE kind='members' AND local_id<>? AND
                lower(trim(json_extract(original,'$.email'),char(9,10,11,13,32)))=?",[$id,$address]),
            'That address is already associated with another account or pending application.');
        // A password set while the account had no email must never become usable by accident.
        query('UPDATE users SET email=?,password=NULL,version=version+1 WHERE id=?',[$address,$id]);
        query('DELETE FROM activation_requests WHERE user=?',[$id]);
        add('audit',['actor'=>null,'event'=>"Operator assigned verified email to imported account #$id",'created'=>time()]);
    });
}
function operatorPassword(int $id,#[SensitiveParameter] string $password): void {
    ensure(PHP_SAPI==='cli','Operator access required.',403);
    $hash=passwordFor($password);
    atomic(function() use ($id,$hash) {
        $account=one('SELECT email FROM users WHERE id=? AND blocked=0',[$id]);
        ensure($account,'No eligible account. Check its ID and blocked status.');
        ensure(usableLoginAddress($account['email']),'A usable login email is required. Verify missing imported addresses with recover-email ID first.');
        query('UPDATE users SET password=?,version=version+1 WHERE id=?',[$hash,$id]);
        query('DELETE FROM activation_requests WHERE user=?',[$id]);
        add('audit',['actor'=>null,'event'=>"Operator set password for account #$id",'created'=>time()]);
    });
}

function activationReviewGroups(): ?array {
    $raw=trim((string)getenv('CX_ACTIVATION_REVIEW_GROUPS'));
    if ($raw==='') return [];
    $ids=[];
    foreach (explode(',',$raw) as $part) {
        $id=filter_var(trim($part),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$id || !value('SELECT 1 FROM teams WHERE id=?',[$id])) return null;
        $ids[$id]=true;
    }
    return $ids;
}
function importedActivationEnabled(): bool {
    // A queued activation must stay paused if a deployment switches to restricted mode.
    return Assurance::validProfile() && !Assurance::restricted() && getenv('CX_IMPORT_ACTIVATION')==='1'
        && siteMailReady() && activationReviewGroups()!==null;
}
function activationStaffFlags(array $record): bool {
    foreach (['isAdmin','isModerator','isStaff','admin','moderator','staff','g_access_cp'] as $flag)
        if (!empty($record[$flag])) return true;
    return false;
}
// Imported labels can retain separators such as GLOBAL_MODERATORS even
// when an operator has renamed the local group.
function staffGroupLabel(string $name): bool {
    return (bool)preg_match('/\b(?:super[ -]?)?(?:admins?|administrators?|moderators?|staff)\b/iu',str_replace('_',' ',$name));
}
function staffGroupRecord(array $record): bool {
    if (activationStaffFlags($record)) return true;
    foreach (['name','title','group_name','g_title'] as $key)
        if (is_string($record[$key]??null) && staffGroupLabel($record[$key])) return true;
    return false;
}
function activationNeedsReview(int $id,array $member): bool {
    $restricted=activationReviewGroups();
    if ($restricted===null || activationStaffFlags($member)) return true;
    $originalGroups=[];
    $links=$member['secondaryGroups']??[];
    if (!is_array($links)) return true;
    if (isset($member['primaryGroup'])) $links[]=$member['primaryGroup'];
    foreach ($links as $ref) {
        if (is_array($ref)) {
            if (activationStaffFlags($ref)) return true;
            $ref=$ref['id']??null;
        }
        if (is_int($ref) || is_string($ref)) $originalGroups[(string)$ref]=true;
    }
    // Honor both source and current memberships, including a renamed privileged group.
    $groups=query("SELECT t.id,t.name,l.source_id,l.original,m.user FROM teams t
        LEFT JOIN legacy l ON l.kind='groups' AND l.local_id=t.id
        LEFT JOIN membership m ON m.team=t.id AND m.user=?",[$id]);
    foreach ($groups as $g) {
        if (!$g['user'] && ($g['source_id']===null || !isset($originalGroups[$g['source_id']]))) continue;
        if (isset($restricted[$g['id']])) return true;
        $source=json_decode($g['original']??'{}',true,128,JSON_THROW_ON_ERROR);
        if (staffGroupRecord($source) || (is_array($source['original']??null) && staffGroupRecord($source['original']))) return true;
        if (staffGroupLabel($g['name'])) return true;
    }
    return false;
}

// Users with duplicate source addresses can look unique after import because the
// importer clears the later copy. Check the source rows before delivery and again
// inside the transaction that assigns the first password.
function activationRecipient(array $job): ?string {
    if (!$job['user'] || $job['expires']<=time()) return null;
    $email=value("SELECT email FROM users WHERE id=? AND version=? AND blocked=0
        AND role='member' AND password IS NULL AND NOT EXISTS(SELECT 1 FROM two_step WHERE user=users.id)",
        [$job['user'],$job['version']]);
    if (!is_string($email) || !activationMailbox($email)) return null;
    $email=strtolower($email);
    if (!hash_equals($job['address_hash'],hash_hmac('sha256',$email,$job['ticket']))) return null;
    $source=rows("SELECT local_id,original FROM legacy WHERE kind='members' AND
        (local_id=? OR lower(trim(json_extract(original,'$.email'),char(9,10,11,13,32)))=?) LIMIT 2",
        [$job['user'],$email]);
    if (count($source)!==1 || $source[0]['local_id']!==$job['user']) return null;
    $member=json_decode($source[0]['original'],true,128,JSON_THROW_ON_ERROR);
    if (!is_string($member['email']??null) || strtolower(trim($member['email']))!==$email) return null;
    foreach (['banned','validating','spammer'] as $flag) {
        if (!empty($member[$flag])) return null;
    }
    if (activationNeedsReview($job['user'],$member)) return null;
    return $email;
}

function queueActivation(string $email): string {
    $ticket=bin2hex(random_bytes(32));
    $_SESSION['import_activation']=$ticket;
    $next='?p=activate-confirm';
    $email=strtolower(trim($email));
    if (!activationMailbox($email)) return $next;
    try {
        throttle('activation-address:'.$email,3,3600);
    } catch (Problem $e) {
        if ($e->getCode()!==429) throw $e;
        return $next;
    }
    // Both known and unknown addresses get the same redirect and a queued row.
    // The web request never waits on a mail transport or a legacy lookup.
    $key=hash('sha256',$ticket);
    query('DELETE FROM activation_requests WHERE expires<=?',[time()]);
    query('INSERT INTO activation_requests(ticket,user,version,address_hash,expires)
        SELECT ?,u.id,u.version,?,? FROM (SELECT 1) AS request LEFT JOIN users u ON u.email=?',
        [$key,hash_hmac('sha256',$email,$key),time()+900,$email]);
    return $next;
}

// Run from the CLI scheduler. Claim each item in the database, so two
// overlapping workers cannot email the same request. Never hold a lock during mail.
function processActivationMail(?callable $deliver=null,int $limit=50): int {
    global $db;
    ensure(PHP_SAPI==='cli' && importedActivationEnabled(),'Imported account activation is disabled or mail is unavailable.',503);
    $deliver??=static function(string $to,#[SensitiveParameter] string $code): bool {
        return deliverCommunityEmail($to,'Activate your community account',
            "Your account activation code is $code.\r\nEnter it in the browser where you requested it within 15 minutes of your request.\r\nNever share this code. If you did not request it, ignore this message.");
    };
    query('DELETE FROM activation_requests WHERE expires<=?',[time()]);
    $sent=0;
    $failed=false;
    for ($i=0;$i<$limit;$i++) {
        $job=isMysql($db)?atomic(static function(): ?array {
            $row=one('SELECT * FROM activation_requests WHERE queued=1 ORDER BY expires,ticket LIMIT 1 FOR UPDATE');
            if (!$row) return null;
            query('UPDATE activation_requests SET queued=0 WHERE ticket=?',[$row['ticket']]);
            $row['queued']=0;
            return $row;
        }):one('UPDATE activation_requests SET queued=0 WHERE ticket=(
            SELECT ticket FROM activation_requests WHERE queued=1 ORDER BY expires,rowid LIMIT 1
        ) RETURNING *');
        if (!$job) break;
        $address=activationRecipient($job);
        if ($address!==null) {
            $code=sprintf('%010d',random_int(0,9999999999));
            $digest=password_hash($code,PASSWORD_ARGON2ID);
            try {
                $ok=$deliver($address,$code);
            } catch (Throwable) {
                $ok=false;
            }
            if ($ok) {
                query('UPDATE activation_requests SET digest=? WHERE ticket=?',[$digest,$job['ticket']]);
                $sent++;
                continue;
            }
            $failed=true;
        }
        query('DELETE FROM activation_requests WHERE ticket=?',[$job['ticket']]);
    }
    ensure(!$failed,'Account activation mail delivery failed. Check the mail transport.',503);
    return $sent;
}

function confirmImportedActivation(#[SensitiveParameter] string $code,#[SensitiveParameter] string $password): string {
    global $db;
    $error=cxText('Invalid or expired code. Check the code or request a new one.');
    $key=hash('sha256',$_SESSION['import_activation']??'');
    // Count failed guesses even though the final password change uses a transaction.
    $attempt='UPDATE activation_requests SET attempts=attempts+1 WHERE ticket=? AND expires>?
        AND attempts<5 AND digest IS NOT NULL';
    $job=isMysql($db)?atomic(static function() use($attempt,$key): ?array {
        if (!query($attempt,[$key,time()])->rowCount()) return null;
        return one('SELECT * FROM activation_requests WHERE ticket=? FOR UPDATE',[$key]);
    }):one($attempt.' RETURNING *',[$key,time()]);
    if (!$job) {
        password_hash('unavailable',PASSWORD_ARGON2ID);
        throw new Problem($error,403);
    }
    ensure(password_verify($code,$job['digest']),$error,403);
    $hash=passwordFor($password);
    atomic(function() use($key,$job,$hash,$error) {
        $current=one('SELECT * FROM activation_requests WHERE ticket=? AND digest=?',[$key,$job['digest']]);
        ensure($current && activationRecipient($current)!==null,$error,403);
        $id=$current['user'];
        ensure(query("UPDATE users SET password=?,version=version+1 WHERE id=? AND version=?
            AND role='member' AND blocked=0 AND password IS NULL",[$hash,$id,$current['version']])->rowCount()===1,$error,403);
        query('DELETE FROM activation_requests WHERE user=?',[$id]);
        audit($id,'Activated imported account by email');
    });
    sessionFor(null);
    $_SESSION['notice']=cxText('Your account is ready. Sign in with your new password.');
    return '?p=login';
}

function activationAction(string $action): string {
    global $me;
    ensure(!$me && importedActivationEnabled(),cxText('Account activation unavailable.'),404);
    $ip=$_SERVER['REMOTE_ADDR']??'';
    if ($action==='activate') {
        throttle('activation-ip:'.$ip,8,900);
        $email=$_POST['email']??'';
        return queueActivation(is_string($email) && strlen($email)<=254?$email:'');
    }
    ensure($action==='activate-confirm',cxText('Account activation unavailable.'),404);
    throttle('activation-confirm:'.$ip,15,300);
    $code=$_POST['code']??'';
    return confirmImportedActivation(is_string($code) && preg_match('/^[0-9]{10}$/D',$code)?$code:'',secretField('password'));
}

function activationPage(string $route): void {
    global $me;
    ensure(!$me && importedActivationEnabled(),cxText('Account activation unavailable.'),404);
    $confirm=$route==='activate-confirm';
    ensure(!$confirm || isset($_SESSION['import_activation']),cxText('Request an activation code first.'),403);
    echo '<section class="card pad auth"><h1>'.($confirm?cxHtml('Set your password'):cxHtml('Activate your account')).'</h1>';
    if ($confirm) {
        echo '<p>'.cxHtml('If your account is eligible, you’ll receive a code by email. Enter it in this browser within 15 minutes of your request.').'</p>';
        echo form('activate-confirm').'<label>'.cxHtml('10-digit code').'<input name="code" inputmode="numeric" pattern="[0-9]{10}" maxlength="10" autocomplete="one-time-code" required></label>';
        echo '<label>'.cxHtml('New password').'<input name="password" type="password" minlength="15" maxlength="512" autocomplete="new-password" required></label>';
        echo '<small>'.cxHtml('Use a unique passphrase of at least 15 characters.').'</small><button class="primary">'.cxHtml('Set password').'</button></form>';
        echo '<p><a href="?p=activate">'.cxHtml('Request another code').'</a></p>';
    } else {
        echo '<p>'.cxHtml('Already a member before the move? Use the email address on your previous account to request a code.').'</p>';
        echo form('activate').'<label>'.cxHtml('Email address').'<input name="email" type="email" maxlength="254" autocomplete="email" required></label>';
        echo '<button class="primary">'.cxHtml('Request activation code').'</button></form>';
    }
    echo '<p><a href="?p=login">'.cxHtml('Back to sign in').'</a></p></section>';
}
