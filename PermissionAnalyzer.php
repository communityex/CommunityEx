<?php
declare(strict_types=1);
require_once __DIR__.'/AdminMembers.php';
require_once __DIR__.'/PublishingLimits.php';
require_once __DIR__.'/ApprovalPolicy.php';
require_once __DIR__.'/StorageBudgets.php';
require_once __DIR__.'/UploadTypes.php';

// All calculations take an explicit subject. Never swap the viewer, resolve a
// session grant, call a charging function or try a write on the member's behalf.
final class PermissionAnalyzer {
    private const REVIEW=['topics'=>'New topics','replies'=>'Replies','edits'=>'Post edits','downloads'=>'Download submissions'];

    private static function memberships(int $uid): array {
        $groups=[];
        foreach (rows('SELECT m.team,m.main,t.name FROM membership m JOIN teams t ON t.id=m.team
            WHERE m.user=? ORDER BY m.main DESC,t.id',[$uid]) as $row) {
            $id=$row['team'];
            $daily=one('SELECT * FROM group_limits WHERE team=?',[$id]);
            $rules=decodeGroupQuotas(setting('group_quota_'.$id,'{}'));
            if ($daily) {
                $rules+=decodePostLimits(setting('group_attachment_'.$id,'{}'));
                $rules+=array_filter(array_intersect_key($daily,GROUP_LIMIT_FIELDS),static fn($n)=>$n!==null);
            }
            $source=value("SELECT source_id FROM legacy WHERE kind='groups' AND local_id=?",[$id]);
            $groups[$id]=$row+['rules'=>$rules,'source'=>is_string($source) && ctype_digit($source)?$source:null];
        }
        return $groups;
    }

    private static function approvals(int $uid,array $groups,bool $admin): array {
        $out=[];
        foreach (self::REVIEW as $kind=>$label) {
            if ($admin && $kind!=='downloads') {
                $out[$label]='Publish immediately · administrator exemption';
                continue;
            }
            $hold=ApprovalPolicy::required($kind,$uid);
            $reason='site default';
            if (setting("review_{$kind}_member_$uid")!=='') $reason='member override';
            else {
                $sources=[];
                foreach ($groups as $id=>$team) {
                    $v=value('SELECT value FROM settings WHERE name=?',["review_{$kind}_group_$id"]);
                    if ($v!==false && ($v!=='0')===$hold) $sources[]='#'.$id;
                }
                if ($sources) $reason='group '.implode(', ',$sources);
            }
            $out[$label]=($hold?'Administrator approval':'Publish immediately').' · '.$reason;
        }
        return $out;
    }

    private static function publishing(int $uid,bool $new,bool $staff,int $now,array $groups): array {
        $daily=memberGroupLimits($uid);
        $out=[];
        foreach (PUBLISHING_LIMITS as $kind=>[$label]) {
            $site=publishingLimitValue($kind,$new);
            $cap=groupDailyLimit($site,$daily[$kind]);
            $source=$site && $site===$cap?['site']:[];
            foreach ($groups as $key=>$group) {
                if (isset($group['rules'][$kind]) && $group['rules'][$kind]===$cap) $source[]='group #'.$key;
            }
            if ($new && in_array($kind,['conversations','messages'],true) && setting('daily_new_pm_off')==='1') {
                $cap=0;
                $source=['first-week messaging block'];
            }
            $used=(int)value('SELECT hits FROM limits WHERE bucket=? AND expires>?',[hash('sha256',"daily-publish:$uid:$kind"),$now]);
            $out[$kind]=['label'=>$label,'cap'=>$staff?null:$cap,'used'=>$used,'source'=>implode(', ',$source),
                'open'=>$staff || $cap===null || $used<$cap];
        }
        return $out;
    }

    private static function transfers(int $uid,int $now): array {
        $rules=groupQuotasFor($uid);
        $starts=quotaPeriodStarts($now);
        $daily=memberGroupLimits($uid)['downloads'];
        $minimum=$rules['download_min_posts']??0;
        $published=(int)value('SELECT count(*) FROM posts p JOIN topics t ON t.id=p.topic
            WHERE p.author=? AND p.hidden=0 AND t.hidden=0',[$uid]);
        $open=$published>=$minimum;
        $usage=['Published posts'=>"$published · minimum $minimum"];
        $data=json_decode(setting('download_transfer_'.$uid,'{}'),true,4);
        $metered=isset($rules['download_day_kib']) || isset($rules['download_week_kib']) || isset($rules['download_month_kib']);
        foreach ($starts as $period=>$start) {
            $cap=$period==='day'?$daily:($rules['downloads_'.$period.'ly']??null);
            if ($cap!==null) {
                $used=(int)value('SELECT count(DISTINCT listing) FROM group_download_usage WHERE member=? AND day BETWEEN ? AND ?',
                    [$uid,$start,$starts['day']]);
                $usage['Listings this '.$period]="$used of $cap";
                if ($used>=$cap) $open=false;
            }
            if (!$metered) continue;
            $counter=$data[$period]??[$start,0];
            ensure(is_array($data) && is_array($counter) && is_int($counter[0]??null) && is_int($counter[1]??null) &&
                $counter[1]>=0,'Review download transfer accounting.',503);
            if (!isset($rules['download_'.$period.'_kib'])) continue;
            $limit=$rules['download_'.$period.'_kib']*1024;
            $used=$counter[0]===$start?$counter[1]:0;
            $usage['Transfer this '.$period]=postUploadSize($used).' of '.postUploadSize($limit);
            if ($used>=$limit) $open=false;
        }
        return compact('usage','open');
    }

    private static function path(int $id,array $tree,bool $category,array $groups,?array $user): array {
        $out=[];
        while ($id) {
            if (isset($out[$id]) || !isset($tree[$id])) {
                $out[]='Denied · missing parent or cycle';
                break;
            }
            $node=$tree[$id];
            $allowed=array_column(rows($category?'SELECT team FROM collection_groups WHERE collection=? ORDER BY team':
                'SELECT team FROM grants WHERE board=? ORDER BY team',[$id]),'team');
            $gate=$category?(bool)$allowed:$node['access']==='groups';
            $matches=array_intersect($allowed,array_keys($groups));
            $admin=($user['role']??'')==='admin';
            $pass=canSee($node,$user,array_keys($groups),$category?[]:[$id=>$allowed]) && ($admin || !$gate || $matches);
            $reason=$node['access'];
            if ($gate) $reason.=' · requires '.($allowed?'#'.implode(' or #',$allowed):'a missing grant').
                ($matches?' · matched #'.implode(', #',$matches):' · no match');
            if ($admin) $reason.=' · administrator bypass';
            $out[$id]=($pass?'Pass':'Denied').' · '.$node['name']." (#$id) · ".$reason;
            $id=(int)$node['parent'];
        }
        return array_reverse($out);
    }

    public static function inspect(int $uid,int $board=0,int $collection=0,bool $elevated=false): array {
        memberAdminActor();
        $account=$uid?one('SELECT id,name,role,blocked,joined,listed,password IS NOT NULL AS has_password
            FROM users WHERE id=?',[$uid]):null;
        ensure(!$uid || $account,'Member not found.',404);
        ensure(!$elevated || (($account['role']??'')==='admin' && $account['has_password']),'Choose an eligible administrator.',400);
        $user=$account;
        if (($user['role']??'')==='admin' && !$elevated) $user['role']='member';
        $staff=in_array($user['role']??'',['admin','moderator'],true);
        $now=time();
        $new=$uid && $account['joined']>$now-7*86400;
        $stop=[];
        if ($account && $account['blocked']) $stop[]='Account blocked';
        if (setting('maintenance')==='1' && !$elevated) $stop[]='Maintenance mode';
        if (Assurance::restricted() && (!$uid || !value('SELECT 1 FROM two_step WHERE user=?',[$uid])))
            $stop[]='Restricted mode requires two-step sign-in';
        $groups=$uid?self::memberships($uid):[];
        $approvals=$uid?self::approvals($uid,$groups,$elevated):[];
        $publishing=$uid?self::publishing($uid,$new,$staff,$now,$groups):[];
        $transfer=$uid?self::transfers($uid,$now):null;
        $uploads=$uid?postUploadLimits($uid):null;
        $boards=boardTree();
        $categories=array_column(rows('SELECT * FROM collections ORDER BY name,id'),null,'id');
        ensure(!$board || isset($boards[$board]),'Forum not found.',404);
        ensure(!$collection || isset($categories[$collection]),'Category not found.',404);
        // The runtime audience functions are authoritative. The path is a
        // separate explanation and must never grant access to an item.
        $forums=$stop?[]:accessible($user);
        $downloads=$stop?[]:collectionsFor($user);
        $forumPath=self::path($board,$boards,false,$groups,$user);
        $categoryPath=self::path($collection,$categories,true,$groups,$user);
        $canRead=isset($forums[$board]);
        $canBrowse=isset($downloads[$collection]);
        $write=$uid && $canRead && !in_array($boards[$board]['kind'],['category','redirect'],true) &&
            (!$boards[$board]['readonly'] || $staff);
        $reply=$write && ($forums[$board]['can_reply']??true) && $publishing['posts']['open'];
        $topic=$write && ($forums[$board]['can_start']??true) && $publishing['posts']['open'] && $publishing['topics']['open'];
        $files=$canRead && ($forums[$board]['can_download']??true);
        $newDownload=$canBrowse && (!$uid || $transfer['open']);
        $upload=$uid && !$stop && !Assurance::restricted() && ini_get('file_uploads') && postFormats() &&
            $uploads['daily']!==0;
        $attach=$upload && ($reply || $topic) && ($forums[$board]['can_attach']??true) &&
            $uploads['count']>0 && $uploads['retained']!==0;
        $submit=$canBrowse && $upload && !defined('HOSTED_GAME') && setting('member_packages','0')==='1';
        return compact('account','user','staff','new','stop','groups','approvals','publishing','transfer','uploads',
            'boards','categories','forums','downloads','forumPath','categoryPath','canRead','canBrowse',
            'write','reply','topic','newDownload','attach','files','submit');
    }
}

function permissionAnalyzerPage(int $id): void {
    memberAdminActor();
    $choice=static function(string $key): int {
        $value=param($key,'0');
        ensure((int)$value>=0 && (string)(int)$value===$value,'Choose a valid item.',400);
        return (int)$value;
    };
    ensure($id===$choice('id') && in_array(param('elevated','0'),['0','1'],true),'Invalid selection.',400);
    $board=$choice('board');
    $collection=$choice('collection');
    $elevated=param('elevated','0')==='1';
    $s=PermissionAnalyzer::inspect($id,$board,$collection,$elevated);
    $a=$s['account'];
    $subject=$id?$a['name'].' (#'.$id.')':'Guest';
    $picker=static function(array $all,array $visible): array {
        $labels=[0=>'Choose to inspect'];
        foreach ($all as $key=>$node) $labels[$key]=$node['name'].' (#'.$key.') · '.(isset($visible[$key])?'Visible':'Denied');
        return $labels;
    };
    titleBar('Permission analyzer','<a class="btn soft" href="?p=admin-members">Find a member</a>');
    echo '<div class="stack"><section class="card pad stack"><h2>'.esc($subject).'</h2>'.
        '<form method="get" class="stack"><input type="hidden" name="p" value="permission-analyzer">'.
        '<label>Member ID · 0 for guest<input type="number" name="id" min="0" required list="permission-users" value="'.$id.'"></label>'.
        '<datalist id="permission-users"><option value="0">Guest</option>';
    foreach (rows('SELECT id,name FROM users ORDER BY id DESC LIMIT 40') as $member)
        echo '<option value="'.$member['id'].'">'.esc($member['name']).'</option>';
    echo '</datalist><label>Forum<select name="board">'.options($picker($s['boards'],$s['forums']),$board).'</select></label>'.
        '<label>Download category<select name="collection">'.options($picker($s['categories'],$s['downloads']),$collection).'</select></label>';
    if (($a['role']??'')==='admin' && $a['has_password'])
        echo '<label class="check"><input type="checkbox" name="elevated" value="1"'.($elevated?' checked':'').'> Assume successful separate administrator sign-in</label>';
    echo '<button class="primary">Check permissions</button></form><p>Read-only estimate for a guest or an authenticated account. '.
        'No member session is opened. Sign-in, network rules, request throttles, spam checks and individual item restrictions still apply.</p></section>';
    $section=static function(string $heading,array $items,string $note=''): void {
        echo '<section class="card pad stack"><h2>'.esc($heading).'</h2>';
        foreach ($items as $name=>$text) echo '<div>'.(is_int($name)?'':'<strong>'.esc($name).'</strong> · ').esc($text).'</div>';
        if ($note!=='') echo '<small>'.esc($note).'</small>';
        echo '</section>';
    };
    $status=$id?['Account role'=>ADMIN_MEMBER_ROLES[$a['role']],'Effective role'=>ADMIN_MEMBER_ROLES[$s['user']['role']],
        'Publishing policy'=>$s['staff']?'Staff exemption':($s['new']?'First seven days':'Established member'),
        'Directory'=>$a['listed']?'Listed':'Unlisted']:['Effective role'=>'Guest'];
    if ($id && !$a['has_password']) $status[]='No local password. Access below assumes the member can authenticate by an available method.';
    if ($s['stop']) $status['Access denied']=implode(' · ',$s['stop']);
    $section('Account and session',$status);
    $gate=static fn(bool $open)=>$open?'Pass':'Denied';
    if ($board) {
        $node=$s['boards'][$board];
        $section('Forum policy',array_merge($s['forumPath'],['Forum type'=>$node['kind'].($node['readonly']?' · read only':''),
            'View forum'=>$gate($s['canRead']),
            'New topic'=>$gate($s['topic']),'Reply in an open topic'=>$gate($s['reply']),
            'Attach to a post'=>$gate($s['attach']),'Read attached files'=>$gate($s['files'])]),
            'Categories and redirects cannot receive posts. Read-only forums require staff access. A new topic also consumes a post. Hidden, locked, archived and pending topics have additional rules.');
    }
    if ($collection) {
        $section('Download policy',array_merge($s['categoryPath'],['Browse category'=>$gate($s['canBrowse']),
            'New listing quota and audience'=>$gate($s['newDownload']),'Submit a free download'=>$gate($s['submit'])]),
            'Individual files must be available. Paid and hidden files have separate restrictions. A repeat transfer can reuse a listing slot but still consumes bytes.');
    }
    if (!$id) {echo '</div>';return;}
    echo '<section class="card pad stack"><h2>Group rules</h2>';
    if (!$s['groups']) echo '<p>No memberships. Site defaults apply.</p>';
    foreach ($s['groups'] as $key=>$team) {
        $rules=[];
        foreach ($team['rules'] as $field=>$amount)
            $rules[]=(GROUP_LIMIT_FIELDS[$field]??POST_ATTACHMENT_FIELDS[$field][0]??GROUP_QUOTA_FIELDS[$field][0]).' · '.$amount;
        echo '<div><a href="?p=group-limits&amp;id='.$key.'">'.esc($team['name']).' (#'.$key.')</a> · '.
            ($team['main']?'Primary':'Secondary').($team['source']?' · imported #'.esc($team['source']):'').
            '<p>'.esc($rules?implode(' / ',$rules):'No explicit quotas').'</p></div>';
    }
    echo '<small>The lowest cap wins across all memberships. The highest post minimum wins. A zero group cap blocks the action.</small></section>';
    $section('Publishing approvals',$s['approvals'],'Applies to eligible submissions only. Member choices override group rules. A group requiring approval wins a group conflict.');
    $limits=[];
    foreach ($s['publishing'] as $row)
        $limits[$row['label']]=$s['staff']?'Staff exemption':($row['cap']===null?'No cap':
            $row['used'].' of '.$row['cap'].' used · '.$row['source']);
    $section('Daily publishing limits',$limits,'Resets at midnight UTC. New conversations also use a message.');
    $section('Download usage',$s['transfer']['usage'],'Only configured limits are shown. UTC weeks start Monday, months on the first.');
    $u=$s['uploads'];
    $section('Attachment limits',['Files per post'=>$u['count'],'Per file'=>postUploadSize($u['bytes']),
        'Request budget'=>$u['total']===PHP_INT_MAX?'No cap':postUploadSize($u['total']),
        'Daily remaining'=>$u['daily']===null?'No cap':postUploadSize($u['daily']),
        'Retained storage remaining'=>$u['retained']===null?'No cap':postUploadSize($u['retained'])],
        'Includes current PHP limits. File format, validation, storage capacity and web server restrictions can still prevent an upload.');
    echo '</div>';
}
