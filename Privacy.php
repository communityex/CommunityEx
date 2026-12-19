<?php
declare(strict_types=1);
require_once __DIR__.'/SignupPolicies.php';

const PRIVACY_KINDS=[
    'access'=>'Access my information',
    'export'=>'Request a portable copy',
    'correction'=>'Correct my information',
    'deletion'=>'Request deletion',
    'restriction'=>'Restrict processing',
    'objection'=>'Object to processing',
    'withdrawal'=>'Withdraw consent',
    'limit'=>'Limit use or disclosure of sensitive information'
];
const PRIVACY_STATUS=['open'=>'Received','review'=>'In review','completed'=>'Completed','declined'=>'Declined'];
const PRIVACY_NOTICE=[
    'categories'=>['Information collected','Account and profile details, contributions, messages, uploaded files, activity and security records, and any privacy requests you submit.'],
    'purposes'=>['How the information is used','To provide accounts, discussions and messaging, manage access, handle requests and protect the community from abuse.'],
    'recipients'=>['Who receives information','Content is visible according to its audience. Administrators can access site records. The operator has not listed any additional recipients or service providers.'],
    'retention'=>['How long records are kept','The operator has not supplied a retention schedule. Records can remain in the site database, import history and backups.'],
    'disclosures'=>['Additional disclosures','The operator has not supplied additional site-specific disclosures.']
];

function privacyShowDirectory(int $uid): bool {
    return (bool)value('SELECT 1 FROM users WHERE id=? AND listed=1 AND blocked=0',[$uid]);
}

function privacyStatsSql(string $alias=''): string {
    ensure($alias==='' || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D',$alias),'Invalid statistics table alias.',500);
    $prefix=$alias===''?'':$alias.'.';
    return "({$prefix}listed=1 AND {$prefix}blocked=0 AND {$prefix}public_stats=1)";
}

function privacyShowStats(int $uid): bool {
    return (bool)value('SELECT 1 FROM users WHERE id=? AND '.privacyStatsSql(),[$uid]);
}

// Opt-out is the baseline. No user preference or missing signal can turn
// sale or advertising sharing on. A signal adds no cookie, log or identifier.
function privacyGpc(): bool {
    return ($_SERVER['HTTP_SEC_GPC']??null)==='1';
}

function privacyNoSaleOrSharing(): bool {
    return true;
}

function privacyFooter(): string {
    return '<a href="?p=privacy">'.cxHtml('Privacy & choices').(privacyGpc()?' · GPC honored':'').'</a>';
}

function privacyContactValid(string $contact): bool {
    if ($contact==='' || strlen($contact)>500 || preg_match('/[\x00-\x20\x7f]/',$contact)) return false;
    if (strlen($contact)<=254 && filter_var($contact,FILTER_VALIDATE_EMAIL) && !strpbrk($contact,'?#%&')) return true;
    if (!str_starts_with($contact,'https://') || !filter_var($contact,FILTER_VALIDATE_URL)) return false;
    $url=parse_url($contact);
    return !empty($url['host']) && !isset($url['user']) && !isset($url['pass']) && !isset($url['query']) && !isset($url['fragment']);
}

function privacyContact(): string {
    // Never substitute the administrator, SMTP or private registration email.
    $contact=setting('privacy_contact');
    if ($contact==='') $contact=trim((string)getenv('CX_PRIVACY_CONTACT'));
    return privacyContactValid($contact)?$contact:'';
}

function privacyContactLink(): string {
    $contact=privacyContact();
    if (!$contact) return 'A public privacy contact has not been configured. Use the operator’s published support channel.';
    $email=!str_starts_with($contact,'https://');
    return '<a rel="noreferrer nofollow" href="'.esc(($email?'mailto:':'').$contact).'">'.esc($contact).'</a>';
}

function privacyNoticeBody(): string {
    if (($policy=setting('privacy_policy_body'))!=='') {
        require_once __DIR__.'/Editor.php';
        return '<div class="body feedback-text">'.bodyHtml($policy,paragraphs:true).'</div>';
    }
    $controller=setting('privacy_controller')?:setting('title','Community operator');
    $html='<p><strong>'.esc($controller).'</strong> · '.privacyContactLink().'</p>';
    foreach (PRIVACY_NOTICE as $name=>[$label,$fallback]) {
        $html.='<p><strong>'.esc($label).'</strong><br>'.nl2br(esc(setting('privacy_'.$name,$fallback))).'</p>';
    }
    $stamp=(int)setting('privacy_updated','0');
    if ($stamp) $html.='<small>Notice updated '.gmdate('Y-m-d',$stamp).' UTC</small>';
    return $html;
}

// Also works on a guest sign-in screen that restricts navigation. The full
// notice is readable in place, without credentials or client-side scripts.
function privacyCollectionNotice(): string {
    if (setting('privacy_policy_body')!=='') return '<details><summary>'.cxHtml('Privacy notice at collection').'</summary>'.privacyNoticeBody().'</details>';
    return '<details><summary>'.cxHtml('Privacy notice at collection').'</summary>'.privacyNoticeBody().
        '<p>These forums use a session cookie for sign-in and form security. Optional sign-in checks may contact a verification provider.</p>'.
        '<p>Sale and advertising sharing are off. <a href="?p=privacy">'.cxHtml('Privacy choices and requests').'</a></p></details>';
}

function privacySaveNotice(int $uid): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $revision=setting('privacy_revision','0');
    ensure(field('revision',16)===$revision,'This notice changed. Reload the form.',409);
    if (isset($_POST['policy_body']) && setting('privacy_policy_body')!=='') {
        configure('privacy_policy_body',isset($_POST['standard_notice'])?'':field('policy_body',100000));
        configure('privacy_revision',(string)((int)$revision+1));
        configure('privacy_updated',(string)time());
        audit($uid,'Updated community privacy policy');
        return '?p=privacy-admin';
    }
    $contact=field('contact',500);
    ensure(privacyContactValid($contact),'Enter a public email address or an HTTPS contact page without credentials, query or fragment.');
    $settings=['controller'=>field('controller',180),'contact'=>$contact];
    foreach (PRIVACY_NOTICE as $name=>$_) $settings[$name]=field($name,3000);
    foreach ($settings as $key=>$text) configure('privacy_'.$key,$text);
    configure('privacy_revision',(string)((int)$revision+1));
    configure('privacy_updated',(string)time());
    audit($uid,'Updated public privacy notice');
    $_SESSION['notice']='Privacy notice published.';
    return '?p=privacy-admin';
}

function privacyPreferences(int $uid): string {
    $listed=(int)isset($_POST['listed']);
    $stats=(int)isset($_POST['public_stats']);
    $current=one('SELECT listed,public_stats FROM users WHERE id=?',[$uid]);
    ensure($current && field('previous',2)===$current['listed'].$current['public_stats'],
        'Your visibility settings changed. Reload this page.',409);
    query('UPDATE users SET listed=?,public_stats=? WHERE id=?',[$listed,$stats,$uid]);
    $_SESSION['notice']='Visibility preferences saved.';
    return '?p=privacy#visibility';
}

function privacyNewCase(int $uid): string {
    $kind=field('kind',20);
    ensure(isset(PRIVACY_KINDS[$kind]),'Select a request type.');
    $details=field('details',3000,false);
    ensure(!value("SELECT 1 FROM privacy_cases WHERE user=? AND kind=? AND status IN ('open','review')",[$uid,$kind]),
        'An active request of this type is already listed below.',409);
    throttle('privacy-request:'.$uid,16,86400);
    $now=time();
    $id=add('privacy_cases',['user'=>$uid,'kind'=>$kind,'details'=>$details,'created'=>$now,'updated'=>$now]);
    audit($uid,"Submitted privacy request #$id");
    $_SESSION['notice']="Request #$id was received. Check this page for updates.";
    return '?p=privacy#requests';
}

function privacyAdminCase(int $id): array {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $case=one('SELECT c.*,u.name,u.version,u.blocked FROM privacy_cases c JOIN users u ON u.id=c.user WHERE c.id=?',[$id]);
    ensure($case,'Request not found.',404);
    return $case;
}

function privacyVerified(array $case): bool {
    return $case['verified'] && !$case['blocked'] && $case['verified_version']===$case['version'];
}

function privacyAnonymizationEvent(int $request,int $uid): string {
    return "Applied core account anonymization for privacy request #$request and account #$uid";
}

function privacyAnonymized(array $case): bool {
    // Only the CLI operation writes this marker with a null actor in the same
    // transaction as the account change. It cannot authorize another export.
    return $case['kind']==='deletion' && $case['verified'] && $case['blocked'] &&
        value('SELECT 1 FROM audit WHERE actor IS NULL AND event=? LIMIT 1',[privacyAnonymizationEvent($case['id'],$case['user'])]) &&
        value('SELECT 1 FROM users WHERE id=? AND blocked=1 AND listed=0 AND email IS NULL AND password IS NULL',[$case['user']]);
}

function privacyDecide(int $id,int $uid): string {
    global $me;
    $case=privacyAdminCase($id);
    ensure(field('revision',16)===(string)$case['revision'],'This request changed. Reload to review it.',409);
    $action=field('decision',16);
    $now=time();
    if ($action==='hold' || $action==='release') {
        $hold=(int)($action==='hold');
        ensure($hold!==$case['legal_hold'],'That hold decision is already recorded.',409);
        $reason=field('hold_reason',500);
        if (!$hold) {
            ensure(!empty($me['password']) && password_verify(secretField('current'),$me['password']),'Confirm your current administrator password.',403);
            if (value('SELECT 1 FROM two_step WHERE user=?',[$uid]))
                ensure(verifySecondFactor($uid,secretField('factor')),'Enter a fresh authenticator or recovery code.',403);
        }
        add('privacy_case_holds',['request'=>$id,'actor'=>$uid,'active'=>$hold,'reason'=>$reason,'created'=>$now]);
        query('UPDATE privacy_cases SET legal_hold=?,revision=revision+1,updated=? WHERE id=?',[$hold,$now,$id]);
    } else {
        ensure(in_array($case['status'],['open','review'],true),'This request has been closed.',409);
        ensure(in_array($action,['save','verify','unverify','complete','decline'],true),'Invalid request decision.');
        $due=field('due',10,false);
        ensure($due==='' || (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$due,$date)
            && checkdate((int)$date[2],(int)$date[3],(int)$date[1])),'Enter a valid target date.');
        $notes=field('notes',18000,false);
        $closing=$action==='complete' || $action==='decline';
        $response=field('response',3000,$closing);
        $anonymized=privacyAnonymized($case);
        if ($anonymized) ensure($action!=='unverify' && $action!=='verify','The account has already been anonymized.',409);
        if ($action==='verify') {
            ensure(in_array($_POST['confirmed']??null,['on','1'],true) && !$case['blocked'],'Confirm identity through an independent channel first.');
            ensure(field('account_version',16)===(string)$case['version'],'The account changed. Check the current identity before verifying.',409);
            $case['verified']=1;
            $case['verified_at']=$now;
            $case['verified_by']=$uid;
            $case['verified_version']=$case['version'];
        } elseif (!$anonymized && ($action==='unverify' || !privacyVerified($case))) {
            $case['verified']=0;
            $case['verified_at']=$case['verified_by']=$case['verified_version']=null;
        }
        if ($action==='complete') {
            ensure(privacyVerified($case) || $anonymized,'Verify the requester before completing this case.',409);
            if ($anonymized) ensure(($_POST['residual_reviewed']??'')==='on','Review the remaining records and delivery channel before closing.');
            ensure($case['kind']!=='deletion' || !value('SELECT 1 FROM privacy_cases WHERE user=? AND legal_hold=1',[$case['user']]),
                'This account has a legal hold. Resolve the hold before completing a deletion request.',409);
        }
        $status=match ($action) {'complete'=>'completed','decline'=>'declined',default=>'review'};
        query('UPDATE privacy_cases SET status=?,due=?,notes=?,response=?,verified=?,verified_at=?,verified_by=?,
            verified_version=?,closed=?,revision=revision+1,updated=? WHERE id=?',
            [$status,$due,$notes,$response,$case['verified'],$case['verified_at'],$case['verified_by'],
                $case['verified_version'],$closing?$now:null,$now,$id]);
    }
    // A decision records the operator's work. It never exports, removes or
    // rewrites the subject's account, posts, uploads or source archives.
    audit($uid,"Privacy request #$id · $action");
    $_SESSION['notice']='Request updated.';
    return '?p=privacy-admin&id='.$id;
}

function privacyAction(string $action,int $id,int $uid): string {
    global $db;
    ensure($uid===member() && $db->inTransaction(),'Privacy changes require a signed-in write transaction.',403);
    return match ($action) {
        'privacy-signup'=>SignupPolicies::save($uid),
        'privacy-notice'=>privacySaveNotice($uid),
        'privacy-preferences'=>privacyPreferences($uid),
        'privacy-request'=>privacyNewCase($uid),
        'privacy-case'=>privacyDecide($id,$uid),
        default=>throw new Problem('Unknown privacy action.',404)
    };
}

function privacyTextArea(string $name,string $label,string $value,int $limit=3000,bool $required=false): string {
    return '<label>'.esc($label).'<textarea name="'.$name.'" maxlength="'.$limit.'" rows="4"'.($required?' required':'').'>'.
        esc($value).'</textarea></label>';
}

function privacyCenter(): void {
    global $me,$admin,$offset;
    titleBar('Privacy and your choices',$admin?'<a class="btn soft" href="?p=privacy-admin">Manage requests and notice</a>':'');
    echo '<div class="stack narrow"><section class="card pad stack" id="notice"><h2>Privacy notice</h2>'.privacyNoticeBody().
        (setting('privacy_policy_body')===''?'<p>Session cookies support sign-in and form security. Theme choices may be stored in your browser. Optional sign-in checks may contact a verification provider.</p>':'').'</section>';
    echo SignupPolicies::published();
    echo '<section class="card pad stack"><h2>Do not sell or share my personal information</h2>';
    if (privacyNoSaleOrSharing()) echo '<p>Sale and advertising sharing are off for everyone, including visitors who are signed out. No opt-in switch is offered.</p>';
    echo '<p>'.(privacyGpc()?'Global Privacy Control detected and honored for this request.':'No Global Privacy Control signal was detected on this request. The same protection applies.').
        '</p><small>These settings cover CommunityEx. Ask the operator about separate services, analytics and integrations.</small></section>';
    if (!$me) {
        echo '<section class="card pad stack"><h2>Contact the operator</h2><p>To make a request without an account or if you cannot sign in, contact the operator directly.</p>'.
            '<p>'.privacyContactLink().'</p><p>Ask about access, portability, correction, deletion, restrictions, objections, consent withdrawal or limits on sensitive information. Do not send passwords or identity documents.</p>'.
            '<p><a class="btn soft" href="?p=login">Sign in to manage requests</a></p></section></div>';
        return;
    }
    $uid=member();
    echo '<section class="card pad stack" id="visibility"><h2>Profile visibility</h2>'.form('privacy-preferences').
        '<input type="hidden" name="previous" value="'.$me['listed'].$me['public_stats'].'">'.
        box('listed','Show my profile in the member directory',(bool)$me['listed']).
        box('public_stats','Include my account in public statistics and online lists',(bool)$me['public_stats']).
        '<small>Unlisted accounts stay out of public statistics. These choices do not remove posts, author names or administrator access.</small>'.
        '<div><button class="primary">Save visibility</button></div></form></section>';
    echo '<section class="card pad stack"><h2>Make a privacy request</h2><p>Choose a request type. An administrator will review it and may need to verify your identity separately.</p>'.
        form('privacy-request').'<label>Request type<select name="kind" required><option value="">Choose a request</option>'.options(PRIVACY_KINDS,'').'</select></label>'.
        privacyTextArea('details','Details for the administrator, if needed','').
        '<small>Describe the request briefly. Do not include identity documents, passwords, payment information or verification codes.</small>'.
        '<div><button class="primary">Submit request</button></div></form><p>Prefer another channel? '.privacyContactLink().'</p></section>';
    echo '<section id="requests" class="card pad stack"><h2>Your requests</h2>';
    $total=(int)value('SELECT count(*) FROM privacy_cases WHERE user=?',[$uid]);
    $pages=pageCount($total);
    if (!$total) echo '<p class="muted">No requests yet.</p>';
    foreach (query('SELECT id,kind,status,created,updated,details,closed,response FROM privacy_cases WHERE user=? ORDER BY created DESC,id DESC LIMIT '.PAGE." OFFSET $offset",[$uid]) as $case) {
        echo '<details><summary>#'.$case['id'].' · '.PRIVACY_KINDS[$case['kind']].' · '.PRIVACY_STATUS[$case['status']].'</summary>'.
            '<small>Received '.gmdate('Y-m-d',$case['created']).' · Updated '.gmdate('Y-m-d',$case['updated']).' UTC</small>';
        if ($case['details']!=='') echo '<p>'.nl2br(esc($case['details'])).'</p>';
        if ($case['closed']) echo '<strong>Operator response</strong><p>'.nl2br(esc($case['response'])).'</p>';
        echo '</details>';
    }
    pagination($pages);
    echo '</section></div>';
}

function privacyNoticeEditor(): void {
    $updated=(int)setting('privacy_updated','0');
    echo SignupPolicies::adminLink();
    if (($policy=setting('privacy_policy_body'))!=='') {
        echo '<section id="public-notice" class="card pad stack"><h2>Community privacy policy</h2>'.
            form('privacy-notice').'<input type="hidden" name="revision" value="'.esc(setting('privacy_revision','0')).'">'.
            privacyTextArea('policy_body','Published policy',$policy,100000,true).
            box('standard_notice','Remove this policy and return to the standard notice',false).
            '<button class="primary">Publish notice</button></form></section>';
        return;
    }
    echo '<details id="public-notice" class="card pad"'.(!$updated?' open':'').'><summary>Public privacy notice</summary>'.
        '<p>Provide details for this installation, including hosting, mail, storage, verification and any outside services. The public notice is available before sign-in.</p>'.
        form('privacy-notice').'<input type="hidden" name="revision" value="'.esc(setting('privacy_revision','0')).'">'.
        input('controller','Controller or operator name',setting('privacy_controller')?:setting('title'),'text',180).
        input('contact','Public privacy email or HTTPS contact page',privacyContact(),'text',500);
    foreach (PRIVACY_NOTICE as $key=>[$label,$default])
        echo privacyTextArea($key,$label,setting('privacy_'.$key,$default),3000,true);
    echo '<small>Review the draft text before publication. Include actual retention periods or criteria, third-party recipients, uses, contact routes and any further notices that apply.</small>'.
        '<div><button class="primary">Publish notice</button></div></form></details>';
}

function privacyQueue(): void {
    global $offset;
    $filter=param('filter','active');
    $where=match ($filter) {
        'active'=>"c.status IN ('open','review')",
        'deletion'=>"c.status IN ('open','review') AND c.kind='deletion'",
        'other'=>"c.status IN ('open','review') AND c.kind<>'deletion'",
        'open'=>"c.status='open'",
        'review'=>"c.status='review'",
        'overdue'=>"c.status IN ('open','review') AND c.due<>'' AND c.due<date('now')",
        'held'=>'c.legal_hold=1',
        'closed'=>"c.status IN ('completed','declined')",
        'all'=>'1',
        default=>throw new Problem('Choose a valid queue filter.',400)
    };
    echo '<form class="tools filters" method="get" action="./"><input type="hidden" name="p" value="privacy-admin">'.
        '<label>Show requests<select name="filter">'.options(['active'=>'Active','deletion'=>'Active deletion requests',
            'other'=>'Other active requests','open'=>'Received','review'=>'In review',
            'overdue'=>'Past target date','held'=>'Legal hold','closed'=>'Closed','all'=>'All requests'],$filter).
        '</select></label><button class="soft">Filter</button></form>';
    $total=(int)value("SELECT count(*) FROM privacy_cases c WHERE $where");
    $pages=pageCount($total);
    pagination($pages,'Top');
    echo '<section class="card list">';
    if (!$total) echo '<p class="empty">No matching requests.</p>';
    foreach (query("SELECT c.id,c.kind,c.user,c.status,c.created,c.due,c.legal_hold,c.verified,c.verified_version,u.version,u.blocked,u.name
        FROM privacy_cases c JOIN users u ON u.id=c.user WHERE $where
        ORDER BY c.due='',c.due,c.created,c.id LIMIT ".PAGE." OFFSET $offset") as $case) {
        echo '<article class="row line"><div class="grow"><a class="subject" href="?p=privacy-admin&amp;id='.$case['id'].'">#'.$case['id'].' · '.
            PRIVACY_KINDS[$case['kind']].'</a><div>'.esc($case['name']).' · Received '.gmdate('Y-m-d',$case['created']).' UTC'.
            ($case['due']?' · Target '.esc($case['due']):'').'</div></div><span class="badge">'.PRIVACY_STATUS[$case['status']].'</span>';
        if (privacyVerified($case)) echo '<span class="badge">Verified</span>';
        if ($case['legal_hold']) echo '<span class="badge">Legal hold</span>';
        echo '</article>';
    }
    echo '</section>';
    pagination($pages);
}

function privacyCasePage(int $id): void {
    $case=privacyAdminCase($id);
    $verified=privacyVerified($case);
    $anonymized=privacyAnonymized($case);
    $form=form('privacy-case',$id).'<input type="hidden" name="revision" value="'.$case['revision'].'">';
    titleBar('Request #'.$id,'<a class="btn soft" href="?p=privacy-admin">Back to requests</a>');
    echo '<div class="columns admin"><section class="card pad stack"><h2>'.PRIVACY_KINDS[$case['kind']].'</h2>'.
        '<p><a href="?p=admin-members&amp;id='.$case['user'].'">'.esc($case['name']).' · Account #'.$case['user'].'</a></p>'.
        '<small>'.PRIVACY_STATUS[$case['status']].' · Received '.gmdate('Y-m-d H:i',$case['created']).' UTC · Updated '.gmdate('Y-m-d H:i',$case['updated']).' UTC</small>'.
        '<p>'.nl2br(esc($case['details']?:'No details supplied.')).'</p>';
    if ($verified) echo '<p class="notice">Verified by administrator #'.$case['verified_by'].' on '.gmdate('Y-m-d H:i',$case['verified_at']).' UTC.</p>';
    elseif ($anonymized) echo '<p class="notice">Core account anonymized after verification. Review retained records separately. The requester can no longer sign in to read a response.</p>';
    elseif (!$case['closed']) echo '<p class="notice">Identity verification required before completion or export. Recheck after account changes.</p>';
    if ($case['closed']) {
        echo '<strong>Internal notes</strong><p>'.nl2br(esc($case['notes'])).'</p>'.
            '<strong>Response shared with requester</strong><p>'.nl2br(esc($case['response'])).'</p>';
    } else {
        echo $form.'<input type="hidden" name="account_version" value="'.$case['version'].'">'.
            '<label>Target date in UTC<input type="date" name="due" value="'.esc($case['due']).'"></label>'.
            privacyTextArea('notes','Internal notes',$case['notes'],18000).
            '<small>Record checks and actions, without passwords, identity documents or export contents.</small>'.
            privacyTextArea('response','Response to share when the case is closed',$case['response']).
            '<small>Completion records work performed separately. This form does not delete, correct, restrict or export account data.</small>';
        if ($anonymized) echo box('residual_reviewed','I reviewed retained records and arranged a separate response channel',false);
        elseif (!$verified) echo box('confirmed','I independently verified the requester’s identity',false);
        echo '<div class="tools"><button class="primary" name="decision" value="save">Save review</button>'.
            ($verified || $anonymized?($verified?'<button class="soft" name="decision" value="unverify">Clear verification</button>':'').
                '<button class="soft" name="decision" value="complete">Mark completed</button>':
                '<button class="soft" name="decision" value="verify">Record verification</button>').
            '<button class="soft" name="decision" value="decline">Decline request</button></div></form>';
    }
    echo '</section><aside class="card pad stack"><h2>Legal holds</h2>';
    $holds=(int)value('SELECT count(*) FROM privacy_cases WHERE user=? AND legal_hold=1',[$case['user']]);
    echo '<p>Active holds for this account · '.$holds.'</p><small>A hold blocks deletion completion across related cases. Preserve affected records and backups separately.</small>'.
        $form.privacyTextArea('hold_reason','Internal reason','',500,true);
    if ($case['legal_hold']) {
        echo input('current','Current administrator password','','password',512);
        if (value('SELECT 1 FROM two_step WHERE user=?',[member()]))
            echo '<label>Authenticator or recovery code<input name="factor" type="password" autocomplete="one-time-code" required></label>';
    }
    echo ($case['legal_hold']?'<button class="soft" name="decision" value="release">Release this hold</button>':
            '<button class="soft" name="decision" value="hold">Place a hold</button>').'</form>';
    foreach (query('SELECT * FROM privacy_case_holds WHERE request=? ORDER BY id DESC',[$id]) as $hold) {
        echo '<div><strong>'.($hold['active']?'Placed':'Released').'</strong> · '.gmdate('Y-m-d H:i',$hold['created']).
            ' UTC · Administrator #'.$hold['actor'].'<p>'.nl2br(esc($hold['reason'])).'</p></div>';
    }
    echo '</aside></div>';
}

function privacyAdminPage(int $id): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    if ($id) {privacyCasePage($id);return;}
    titleBar('Privacy requests','<a class="btn soft" href="?p=privacy">View public notice</a>');
    if (!privacyContact()) echo '<p class="notice">Publish a public contact channel so visitors can reach you without signing in.</p>';
    privacyNoticeEditor();
    privacyQueue();
}
