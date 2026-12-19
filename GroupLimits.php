<?php
declare(strict_types=1);

const GROUP_LIMIT_FIELDS=[
    'upload_mib'=>'Uploads in MiB','downloads'=>'Distinct download listings',
    'topics'=>'New topics','posts'=>'Total posts','conversations'=>'New conversations',
    'messages'=>'Private messages','reports'=>'Reports'
];

// SQLite MIN ignores NULL. Every membership participates, including a
// secondary group. A blank limit inherits and an explicit zero blocks.
function memberGroupLimits(int $uid): array {
    $limits=one('SELECT MIN(g.upload_mib) upload_mib, MIN(g.downloads) downloads,
        MIN(g.topics) topics, MIN(g.posts) posts, MIN(g.conversations) conversations,
        MIN(g.messages) messages, MIN(g.reports) reports FROM membership m
        JOIN group_limits g ON m.team=g.team WHERE m.user=?',[$uid]);
    foreach ($limits as $value) ensure($value===null || (is_int($value) && $value>=0),
        'A group limit needs administrator review.',503);
    return $limits;
}

function groupDailyLimit(int $site,?int $group): ?int {
    // Existing site policies use zero for unlimited. Group forms instead
    // distinguish inheritance (blank) from an intentional block (zero).
    if (!$site) return $group;
    return $group===null?$site:min($group,$site);
}

// Called after the ordinary file ACL, file integrity and range checks,
// immediately before a GET response streams its first byte. A failed or
// interrupted transfer can be retried without taking a second slot.
function reserveGroupDownload(array $file): void {
    global $me;
    $uid=$me['id']??0;
    if (!$uid || !$file['download'] || ($_SERVER['REQUEST_METHOD']??'')!=='GET') return;
    try {
        if (!value('SELECT 1 FROM group_limits WHERE downloads IS NOT NULL LIMIT 1')) return;
        atomic(static function() use($file,$uid,$me) {
            ensure(value('SELECT 1 FROM users WHERE id=? AND version=? AND blocked=0',[$uid,$me['version']]),
                'Sign in again before downloading.',403);
            $limit=memberGroupLimits($uid)['downloads'];
            if ($limit===null) return;
            $listing=$file['download'];
            // Screenshots share the listing ID. Count packages only.
            if (!value("SELECT 1 FROM files f LEFT JOIN media m ON m.file=f.id WHERE f.id=? AND f.download=?
                AND (m.root='downloads' OR (m.file IS NULL AND f.digest IS NOT NULL))",[$file['id'],$listing])) return;
            ensure($limit>0,'Downloads are unavailable for your group.',403);
            $day=intdiv(time(),86400);
            query('DELETE FROM group_download_usage WHERE day<?',[$day]);
            if (value('SELECT 1 FROM group_download_usage WHERE day=? AND member=? AND listing=?',[$day,$uid,$listing])) return;
            ensure(value('SELECT count(*) FROM group_download_usage WHERE day=? AND member=?',[$day,$uid])<$limit,
                'Daily download allowance reached. Try again after midnight UTC.',429);
            add('group_download_usage',['day'=>$day,'member'=>$uid,'listing'=>$listing]);
        });
    } catch (Throwable $error) {
        // downloadRange has already described a binary response. A denial
        // must reach the normal HTML error handler with its own length.
        if (PHP_SAPI!=='cli' && !headers_sent()) {
            foreach (['Accept-Ranges','Content-Length','Content-Range','Content-Disposition'] as $name) header_remove($name);
            header('Content-Type: text/html; charset=utf-8');
        }
        throw $error;
    }
}

function saveGroupLimits(int $id,int $uid): string {
    global $admin,$db,$me;
    ensure($admin && ($me['id']??null)===$uid && $db->inTransaction() &&
        value("SELECT 1 FROM users WHERE id=? AND version=? AND role='admin' AND blocked=0",[$uid,$me['version']]),
        'Administrator access required.',403);
    ensure($id>0 && (string)$id===field('id',18) && value('SELECT 1 FROM teams WHERE id=?',[$id]),'Group not found.',404);
    $revision=(int)value('SELECT revision FROM group_limits WHERE team=?',[$id]);
    ensure(field('group_revision',18)===(string)$revision,'Group limits changed. Reload before saving.',409);
    $fields=['team'=>$id,'revision'=>$revision+1];
    foreach (GROUP_LIMIT_FIELDS as $key=>$label) {
        ensure(array_key_exists($key,$_POST),'Incomplete group limits. Reload before saving.');
        $raw=field($key,7,false);
        $max=$key==='upload_mib'?1000000:10000;
        ensure($raw==='' || (preg_match('/^(0|[1-9][0-9]{0,6})$/D',$raw) && (int)$raw<=$max),
            "Use a whole number from 0 to $max or leave $label blank.");
        $fields[$key]=$raw===''?null:(int)$raw;
    }
    if ($revision) {
        query('UPDATE group_limits SET revision=?,upload_mib=?,downloads=?,topics=?,posts=?,conversations=?,messages=?,reports=?
            WHERE team=?',[$fields['revision'],$fields['upload_mib'],$fields['downloads'],$fields['topics'],$fields['posts'],
                $fields['conversations'],$fields['messages'],$fields['reports'],$id]);
    } else add('group_limits',$fields);
    audit($uid,"Changed daily usage limits for group #$id");
    $_SESSION['notice']='Group limits saved.';
    return '?p=group-limits&id='.$id;
}

function groupLimitsPage(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    titleBar('Group limits','<a class="btn soft" href="?p=admin-members">Members</a>');
    $groups=[];
    foreach (rows('SELECT id,name FROM teams ORDER BY name COLLATE NOCASE,id') as $g)
        $groups[$g['id']]=$g['name'].' (#'.$g['id'].')';
    if (!$groups) {echo '<p class="empty">Create or import a member group to set limits.</p>';return;}
    $id=(int)param('id',(string)array_key_first($groups));
    ensure(isset($groups[$id]),'Group not found.',404);
    $row=one('SELECT * FROM group_limits WHERE team=?',[$id]);
    echo '<div class="stack"><form class="tools" method="get"><input type="hidden" name="p" value="group-limits">'.
        '<label>Member group<select name="id">'.options($groups,$id).'</select></label><button class="soft">View group</button></form>';
    echo '<section class="card pad"><h2>'.esc($groups[$id]).'</h2>'.
        '<p>Allowances are per account and reset at midnight UTC. Leave a field blank to inherit. Enter 0 to block that activity. The strictest group or site limit applies.</p>'.
        '<p>Repeat requests for a download listing share one slot. Guest access follows the catalog audience. Publishing limits exempt moderators and administrators.</p>'.
        form('group-limits-save',$id).'<input type="hidden" name="group_revision" value="'.($row['revision']??0).'">';
    foreach (GROUP_LIMIT_FIELDS as $key=>$label) {
        echo '<label>'.$label.' per day<input name="'.$key.'" type="number" inputmode="numeric" min="0" max="'.
            ($key==='upload_mib'?1000000:10000).'" step="1" placeholder="Inherit" value="'.esc($row[$key]??'').'"></label>';
    }
    echo '<button class="primary">Save group limits</button></form></section>'.ApprovalPolicy::controls('group',$id).'</div>';
}
