<?php
declare(strict_types=1);

const ADMIN_MEMBER_ROLES=['member'=>'Member','moderator'=>'Moderator','admin'=>'Administrator'];
const ADMIN_MEMBER_STATES=['blocked'=>'Blocked','timed'=>'Timed bans','unblocked'=>'Unblocked','pending'=>'No password','unlisted'=>'Unlisted'];
const BAN_UNITS=['minutes'=>60,'hours'=>3600,'days'=>86400,'weeks'=>604800];

function memberAdminActor(): int {
    global $admin;
    $actor=(int)($_SESSION['uid']??0);
    ensure($admin && $actor>0 && value("SELECT 1 FROM users WHERE id=? AND role='admin' AND blocked=0 AND version=?",
        [$actor,$_SESSION['version']??0]),'Administrator access required.',403);
    return $actor;
}

// Keep email searches out of URLs, browser history, referrers and access logs.
// A short-lived handle lets the standard pager and several tabs work together.
function memberAdminSearch(): string {
    $q=field('q',254,false);
    $role=field('role',12,false);
    $status=field('status',12,false);
    ensure(($role==='' || isset(ADMIN_MEMBER_ROLES[$role])) && ($status==='' || isset(ADMIN_MEMBER_STATES[$status])),
        'Choose a valid account filter.');
    if ($q==='' && $role==='' && $status==='') return '?p=admin-members';
    $key=bin2hex(random_bytes(16));
    $prior=array_filter($_SESSION['member_searches']??[],static fn($s)=>$s['expires']>time());
    $_SESSION['member_searches']=[$key=>compact('q','role','status')+['expires'=>time()+900]]+array_slice($prior,0,5,true);
    return '?p=admin-members&filter='.$key;
}

function memberAdminProtected(array $user,int $actor): bool {
    // ID 1 is the original owner on every installation.
    return $user['id']===1 || $user['id']===$actor || $user['role']==='admin';
}

function manageMember(string $action,int $id,int $uid): string {
    global $db;
    ensure(memberAdminActor()===$uid && ($_SERVER['REQUEST_METHOD']??'')==='POST'
        && is_string($_SESSION['csrf']??null) && is_string($_POST['csrf']??null)
        && hash_equals($_SESSION['csrf'],$_POST['csrf']),'Form expired. Reload and try again.',403);
    ensure($db->inTransaction(),'Use the account transaction.',500);
    if ($action==='manage-member-search') return memberAdminSearch();
    ensure($id>0 && (string)$id===field('id',16),'Choose a member.');
    $u=one('SELECT id,role,blocked,version,(SELECT expires FROM timed_bans WHERE user=users.id) AS ban_until FROM users WHERE id=?',[$id]);
    ensure($u,'Member not found.',404);
    ensure(!memberAdminProtected($u,$uid),'This account is protected.',403);
    ensure(field('member_version',20)===(string)$u['version'],'Account changed. Reload before continuing.',409);
    $role=$u['role'];$blocked=null;
    switch ($action) {
        case 'manage-member-role':
            $role=field('role',12);
            ensure(in_array($role,['member','moderator'],true),'Choose Member or Moderator.');
            ensure($role!==$u['role'],'That role is already assigned.',409);
            $event="Changed account #$id from ".$u['role']." to $role";
            break;
        case 'manage-member-block':
            $choice=field('blocked',1);
            ensure($choice==='0' || $choice==='1','Choose whether to block this account.');
            $blocked=(int)$choice;
            ensure($blocked!==$u['blocked'] || ($blocked && $u['ban_until']),'This access status is already set.',409);
            $event=($blocked && $u['ban_until']?'Made block permanent for':($blocked?'Blocked':'Unblocked'))." account #$id";
            break;
        case 'manage-member-ban':
            ensure(!$u['blocked'] || $u['ban_until'],'A permanent block cannot be replaced by a timer.',409);
            $unit=field('unit',8);
            $duration=field('duration',6);
            ensure(isset(BAN_UNITS[$unit]) && preg_match('/^[1-9][0-9]{0,5}$/D',$duration),'Choose a positive whole duration and a unit.');
            $seconds=(int)$duration*BAN_UNITS[$unit];
            ensure($seconds<=31536000,'The maximum timed ban is 365 days.');
            $issued=time();
            $expires=$issued+$seconds;
            $blocked=1;
            $event=($u['ban_until']?'Rescheduled':'Issued')." timed ban for account #$id until ".gmdate('Y-m-d H:i:s',$expires).' UTC';
            break;
        case 'manage-member-sessions':
            $event="Revoked sessions for account #$id";
            break;
        case 'manage-member-grant':
        case 'manage-member-revoke':
            $team=filter_var(field('team',16),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            ensure($team && value('SELECT 1 FROM teams WHERE id=?',[$team]),'Choose an existing group.');
            if ($action==='manage-member-grant') {
                ensure(query('INSERT OR IGNORE INTO membership(user,team,main) VALUES(?,?,0)',[$id,$team])->rowCount(),
                    'This membership already exists.',409);
                $event="Added account #$id to group #$team";
            } else {
                ensure(query('DELETE FROM membership WHERE user=? AND team=?',[$id,$team])->rowCount(),
                    'This membership no longer exists.',409);
                $event="Removed account #$id from group #$team";
            }
            require_once __DIR__.'/Promotions.php';
            promotionManualChange((int)$id,(int)$team);
            break;
        default: throw new Problem('Unknown member action.',400);
    }
    // Only explicit access decisions write blocked. Editing roles, groups or
    // sessions must not accidentally cancel an existing automatic expiry.
    $fields=$blocked===null?'role=?':'blocked=?';
    ensure(query("UPDATE users SET $fields,version=version+1
        WHERE id=? AND version=? AND role IN ('member','moderator') AND id<>1 AND id<>?",
        [$blocked??$role,$id,$u['version'],$uid])->rowCount(),'Account changed. Reload before continuing.',409);
    // Server triggers only see value changes. An explicit re-ban also
    // replaces a timer when the blocked flag was already set.
    if ($blocked!==null) query('DELETE FROM timed_bans WHERE user=?',[$id]);
    if ($action==='manage-member-ban') add('timed_bans',['user'=>$id,'issued'=>$issued,'expires'=>$expires]);
    query('DELETE FROM activation_requests WHERE user=?',[$id]);
    audit($uid,$event);
    $_SESSION['notice']=$event.'. Existing sessions and pending activation codes were revoked.';
    $filter=field('filter',32,false);
    $page=max(1,min(1000000,(int)field('page',7,false)));
    $return=isset($_SESSION['member_searches'][$filter])?'&filter='.$filter:'';
    return '?p=admin-members&id='.$id.$return.($page>1?'&page='.$page:'');
}

function memberAdminStatus(array $u): string {
    if ($u['blocked'] && !empty($u['ban_until'])) return 'Timed ban';
    if ($u['blocked']) return 'Blocked';
    if (!usableLoginAddress($u['email'])) return 'Missing email';
    return $u['has_password']?'Active':'No password';
}

function memberAdminPage(int $id): void {
    global $page,$offset;
    $actor=memberAdminActor();
    $filter=param('filter');
    $state=$_SESSION['member_searches'][$filter]??null;
    if ($filter!=='' && (!$state || $state['expires']<=time())) {
        unset($_SESSION['member_searches'][$filter]);
        $state=null;$filter='';
        echo '<p class="notice">'.cxHtml('This search expired. Start a new search to filter the directory.').'</p>';
    }
    $suffix=$filter!==''?'&amp;filter='.esc($filter):'';
    if ($id) {
        memberAdminDetail($id,$actor,$filter,$suffix.($page>1?'&amp;page='.$page:''));
        return;
    }

    $q=$state['q']??'';$role=$state['role']??'';$status=$state['status']??'';
    $where=['1'];$args=[];
    if (preg_match('/^#?([1-9][0-9]{0,17})$/D',$q,$m)) {
        $where[]='u.id=?';$args[]=$m[1];
    } elseif ($q!=='') {
        $where[]='(instr(lower(u.name),lower(?)) OR instr(lower(u.email),lower(?)))';
        array_push($args,$q,$q);
    }
    if ($role!=='') {$where[]='u.role=?';$args[]=$role;}
    $where[]=match($status) {
        'timed'=>'u.blocked=1 AND EXISTS(SELECT 1 FROM timed_bans WHERE user=u.id)',
        'blocked'=>'u.blocked=1','unblocked'=>'u.blocked=0','pending'=>'u.password IS NULL','unlisted'=>'u.listed=0',default=>'1'
    };
    $sql=' FROM users u WHERE '.implode(' AND ',$where);
    $total=(int)value('SELECT COUNT(*)'.$sql,$args);
    $pages=pageCount($total);
    $items=rows('SELECT u.id,u.name,u.email,u.role,u.blocked,u.listed,u.password IS NOT NULL AS has_password,
        (SELECT expires FROM timed_bans WHERE user=u.id) AS ban_until'.
        $sql.' ORDER BY u.name COLLATE NOCASE,u.id LIMIT '.PAGE.' OFFSET '.$offset,$args);
    titleBar(cxText('Manage members'),'<a class="btn soft" href="?p=guard">'.cxHtml('Registration requests').'</a>');
    profilePolicyControls();
    echo '<section class="card pad"><h2>'.cxHtml('Find accounts').'</h2>'.form('manage-member-search').
        '<label>'.cxHtml('Display name, email or account ID').'<input name="q" type="search" value="'.esc($q).'" autocomplete="off" maxlength="254"></label>'.
        '<div class="tools"><label>'.cxHtml('Role').'<select name="role">'.options(array_map('cxText',[''=>'All roles']+ADMIN_MEMBER_ROLES),$role).'</select></label>'.
        '<label>'.cxHtml('Status').'<select name="status">'.options(array_map('cxText',[''=>'All statuses']+ADMIN_MEMBER_STATES),$status).'</select></label>'.
        '<button class="primary">'.cxHtml('Search').'</button><a class="btn soft" href="?p=admin-members">'.cxHtml('Clear').'</a></div></form></section>';
    echo '<p class="muted">'.cxHtml($total===1?'{count} account':'{count} accounts',['count'=>number_format($total)]);
    if ($total) echo ' · '.cxHtml('Showing {range}',['range'=>number_format($offset+1).'–'.number_format($offset+count($items))]);
    echo '</p>';
    pagination($pages,'Top');
    echo '<section class="card list" aria-label="'.cxHtml('Accounts').'">';
    if (!$items) echo '<p class="empty">'.cxHtml('No accounts match this search. Try a different name, role or status.').'</p>';
    foreach ($items as $u) {
        $href='?p=admin-members&amp;id='.$u['id'].$suffix.($page>1?'&amp;page='.$page:'');
        echo '<div class="line row admin-member-row">'.avatar($u['name'],$u['id']).
            '<div class="grow"><b>'.profileName((int)$u['id'],$u['name']).'</b> <span class="muted">#'.$u['id'].'</span>'.
            '<div class="muted">'.esc($u['email']?:cxText('No email address')).'</div>'.
            '<small>'.cxHtml(ADMIN_MEMBER_ROLES[$u['role']]).(!$u['listed']?' · '.cxHtml('Unlisted'):'').'</small></div>'.
            '<span class="badge">'.cxHtml(memberAdminStatus($u)).'</span><a class="more" href="'.$href.'">'.cxHtml('Manage account').icon('next',16).'</a></div>';
    }
    echo '</section>';
    pagination($pages);
}

function memberAdminDetail(int $id,int $actor,string $filter,string $suffix): void {
    global $page;
    $u=one("SELECT id,name,email,joined,seen,listed,role,blocked,version,password IS NOT NULL AS has_password,
        (SELECT expires FROM timed_bans WHERE user=users.id) AS ban_until,
        EXISTS(SELECT 1 FROM two_step WHERE user=users.id) AS enrolled,
        EXISTS(SELECT 1 FROM legacy WHERE kind='members' AND local_id=users.id) AS imported
        FROM users WHERE id=?",[$id]);
    ensure($u,'Member not found.',404);
    $protected=memberAdminProtected($u,$actor);
    $groups=rows('SELECT t.id,t.name,m.main FROM teams t JOIN membership m ON t.id=m.team WHERE m.user=? ORDER BY t.name COLLATE NOCASE,t.id',[$id]);
    $form=static fn(string $action,string $style='stack')=>form('manage-member-'.$action,$id,$style).
        '<input type="hidden" name="member_version" value="'.$u['version'].'">'.
        '<input type="hidden" name="filter" value="'.esc($filter).'"><input type="hidden" name="page" value="'.$page.'">';
    titleBar($u['name'],'<a class="btn soft" href="?p=permission-analyzer&amp;id='.$id.'">'.cxHtml('Permission analyzer').'</a>'.'<a class="btn soft" href="?p=admin-members'.$suffix.'">'.cxHtml('Back to members').'</a>'.
        '<a class="btn soft" href="?p=member&amp;id='.$id.'">'.cxHtml('View profile').'</a>');
    echo '<div class="columns admin"><div class="stack"><section class="card pad"><h2>'.cxHtml('Account #{id}',['id'=>$id]).'</h2>'.
        '<p>'.avatar($u['name'],$id).' <b>'.profileName((int)$u['id'],$u['name']).'</b> <span class="badge">'.cxHtml(memberAdminStatus($u)).'</span></p>'.
        '<p>'.esc($u['email']?:cxText('No email address')).'</p>';
    foreach (['Role'=>cxText(ADMIN_MEMBER_ROLES[$u['role']]),'Source'=>cxText($u['imported']?'Imported':'Local'),
        'Directory'=>cxText($u['listed']?'Listed':'Unlisted'),'Two-step sign-in'=>cxText($u['enrolled']?'Enabled':'Off'),
        'Joined'=>$u['joined']?siteDate('j M Y',$u['joined']):cxText('Unknown'),
        'Last seen'=>$u['seen']?siteDate('j M Y H:i',$u['seen']):cxText('No activity recorded')] as $label=>$value) {
        echo '<div class="row stat"><span>'.cxHtml($label).'</span><b>'.esc($value).'</b></div>';
    }
    if ($u['ban_until']) echo '<p class="notice">'.cxHtml('Timed ban ends').' <time datetime="'.gmdate('c',$u['ban_until']).'">'.
        esc(siteDate('j M Y, H:i:s T',$u['ban_until'])).'</time>. '.cxHtml('A new sign-in will be required.').'</p>';
    if (!usableLoginAddress($u['email'])) echo '<p class="notice">'.cxHtml('A server operator must verify the missing login email before this account can sign in.').'</p>';
    elseif (!$u['has_password'] && getenv('CX_PASSWORD_IMPORT_KEY') && !defined('HOSTED_PATH') && !Assurance::restricted())
        echo '<p class="notice">This member needs verified activation unless an approved password migration is available.</p>';
    elseif (!$u['has_password']) echo '<p class="notice">'.cxHtml('This account still needs a password before it can sign in.').'</p>';
    if (!$protected) profileModerationControls($u);
    echo '</section><section class="card pad"><h2>'.cxHtml('Group memberships').'</h2>'.
        '<p class="muted">'.cxHtml('Groups can grant access to private forums and pages. Check the audience before changing a membership.').'</p>';
    if (!$groups) echo '<p>'.cxHtml('No groups assigned.').'</p>';
    foreach ($groups as $team) {
        echo '<div class="row stat"><span class="grow">'.esc($team['name']).' #'.$team['id'].($team['main']?' · '.cxHtml('Primary'):'').'</span>';
        if (!$protected) echo $form('revoke','inline').'<input type="hidden" name="team" value="'.$team['id'].'">'.
            '<button class="soft" aria-label="'.cxHtml('Remove from {name}',['name'=>$team['name']]).'">'.cxHtml('Remove').'</button></form>';
        echo '</div>';
    }
    if (!$protected) {
        $choices=[];
        foreach (query('SELECT id,name FROM teams WHERE NOT EXISTS(SELECT 1 FROM membership WHERE user=? AND team=teams.id) ORDER BY name COLLATE NOCASE,id',[$id]) as $team)
            $choices[$team['id']]=$team['name'].' #'.$team['id'];
        if ($choices) echo '<hr>'.$form('grant').'<label>'.cxHtml('Add to group').'<select name="team" required>'.options([''=>cxText('Select a group')]+$choices,'').'</select></label>'.
            '<button class="soft">'.cxHtml('Add membership').'</button></form>';
    }
    echo '</section></div><aside class="stack">';
    if (!$protected) echo ApprovalPolicy::controls('member',$id);
    if ($protected) {
        echo '<section class="card pad"><h2>'.cxHtml('Protected account').'</h2><p>'.cxHtml('You can review this account here. The owner, administrators and your own account cannot be changed on this screen.').'</p></section>';
    } else {
        echo '<section class="card pad stack"><h2>'.cxHtml('Account access').'</h2>'.
            '<p class="muted">'.cxHtml('Every role, block or group change signs this member out on all devices and cancels pending activation codes.').'</p>'.
            $form('role').'<label>'.cxHtml('Role').'<select name="role">'.options(array_map('cxText',['member'=>'Member','moderator'=>'Moderator']),$u['role']).'</select></label>'.
            '<small>'.cxHtml('Moderators can review reports and manage discussions.').'</small><button class="soft">'.cxHtml('Save role').'</button></form>'.
            '<hr>'.$form('block').'<input type="hidden" name="blocked" value="'.($u['blocked']?'0':'1').'">'.
            '<small>'.cxHtml($u['blocked']?'Allow sign-in again if credentials are active.':'Block sign-in indefinitely while keeping existing posts.').'</small>'.
            '<button class="soft">'.cxHtml($u['blocked']?'Unblock account':'Block account').'</button></form></section>';
        if (!$u['blocked'] || $u['ban_until']) {
            echo '<section class="card pad stack"><h2>'.cxHtml('Timed ban').'</h2>'.
                '<p class="muted">'.cxHtml('Prevent sign-in for up to 365 days. The duration starts when you save. Existing posts stay visible.').'</p>'.
                $form('ban').'<label>'.cxHtml('Duration').'<input type="number" name="duration" min="1" max="525600" step="1" value="1" required></label>'.
                '<label>'.cxHtml('Unit').'<select name="unit">'.options(array_map(static fn($unit)=>cxText(ucfirst($unit)),array_combine(array_keys(BAN_UNITS),array_keys(BAN_UNITS))),'days').'</select></label>'.
                '<button class="soft">'.cxHtml($u['ban_until']?'Replace ban duration':'Apply timed ban').'</button></form>';
            if ($u['ban_until']) echo '<hr>'.$form('block').'<input type="hidden" name="blocked" value="1">'.
                '<small>'.cxHtml('Cancel the timer and keep this account blocked until manually unblocked.').'</small><button class="soft">'.cxHtml('Make block permanent').'</button></form>';
            echo '</section>';
        }
        echo '<section class="card pad stack"><h2>'.cxHtml('Sessions').'</h2><p>'.cxHtml('Require a fresh sign-in on every device. The password and two-step settings stay unchanged.').'</p>'.
            $form('sessions').'<button class="soft">'.cxHtml('Revoke all sessions').'</button></form></section>';
    }
    echo '</aside></div>';
}
