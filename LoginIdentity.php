<?php
declare(strict_types=1);
require_once __DIR__.'/AccountActivation.php';

function loginIdentityChoices(): array {
    return ['email'=>'Email address','username'=>'Username','either'=>'Email address or username'];
}

function loginIdentityMode(): string {
    $mode=setting('login_identity','email');
    return isset(loginIdentityChoices()[$mode])?$mode:'email';
}

// Match the unique NOCASE indexes. SQLite ignores ASCII case but distinguishes
// non-ASCII spellings. Broader Unicode folding could merge two distinct names.
function loginIdentityUser(string $input,string $mode): ?array {
    $input=trim($input);
    if ($input==='' || str_contains($input,"\0") || !mb_check_encoding($input,'UTF-8') || mb_strlen($input)>254) return null;
    if ($mode==='email') {
        $user=one('SELECT * FROM users WHERE email=?',[$input]);
    } elseif ($mode==='username' || $mode==='either') {
        // An imported display name can be somebody else's email address.
        // Count both matches before considering passwords or blocked status.
        $matches=rows('SELECT * FROM users WHERE name=? OR email=? LIMIT 2',[$input,$input]);
        if (count($matches)!==1) return null;
        $user=$matches[0];
        if ($mode==='username' && strcasecmp($user['name'],$input)!==0) return null;
    } else return null;
    // A username selects an existing login. It cannot restore an account
    // waiting for email recovery or turn a pending application into a user.
    return $user && usableLoginAddress($user['email'])?$user:null;
}

function validateLoginIdentityMode(string $mode): string {
    ensure(isset(loginIdentityChoices()[$mode]),'Choose a supported sign-in method.');
    $warning='Keep a working sign-in method for every active administrator.';
    $admins=rows("SELECT id,name,email,EXISTS(SELECT 1 FROM two_step WHERE user=u.id) AS mfa
        FROM users u WHERE role='admin' AND blocked=0 AND password IS NOT NULL");
    ensure($admins,$warning);
    $fields=match($mode) {'email'=>['email'],'username'=>['name'],'either'=>['email','name']};
    foreach ($admins as $admin) {
        $allowed=false;
        foreach ($fields as $field) {
            $user=loginIdentityUser((string)$admin[$field],$mode);
            if (($user['id']??null)===$admin['id']) {$allowed=true;break;}
        }
        ensure($allowed && (!Assurance::restricted() || $admin['mfa']),$warning);
    }
    return $mode;
}
