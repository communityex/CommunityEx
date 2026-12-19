<?php
declare(strict_types=1);
require_once __DIR__.'/AdminMembers.php';
require_once __DIR__.'/AccountActivation.php';

const PROMOTION_BATCH=60;
const PROMOTION_MAX_RULES=8;
const PROMOTION_MINIMUMS=[
    'days'=>['Account age in days',36500],
    'posts'=>['Published forum posts',1000000],
    'reputation'=>['Reputation points',10000000]
];

function promotionRules(): array {
    $rules=json_decode(setting('promotion_rules','{}'),true,5);
    ensure(is_array($rules) && count($rules)<=PROMOTION_MAX_RULES,'Review the stored promotion rules.',503);
    foreach ($rules as $team=>$r) {
        ensure(is_int($team) && $team>0 && is_array($r) && $team===($r['team']??null)
            && is_bool($r['enabled']??null) && is_bool($r['reverse']??null)
            && is_string($r['owner']??null) && preg_match('/^[0-9a-f]{32}$/D',$r['owner'])
            && is_string($r['revision']??null) && preg_match('/^[0-9a-f]{32}$/D',$r['revision']),
            'Invalid promotion configuration.',503);
        foreach (PROMOTION_MINIMUMS as $key=>[$label,$max])
            ensure(is_int($r[$key]??null) && $r[$key]>=0 && $r[$key]<=$max,'Review the promotion criteria.',503);
        ensure($r['days'] || $r['posts'] || $r['reputation'],'A promotion needs a threshold.',503);
    }
    return $rules;
}

function promotionTeam(int $team): string {
    $name=value('SELECT name FROM teams WHERE id=?',[$team]);
    ensure(is_string($name) && trim($name)!=='','Choose an existing group.',404);
    $protected=activationReviewGroups();
    ensure($protected!==null && !isset($protected[$team])
        && !staffGroupLabel($name),
        'This group requires manual review.',403);
    foreach (rows("SELECT original FROM legacy WHERE kind='groups' AND local_id=?",[$team]) as $row) {
        $source=json_decode($row['original'],true,128);
        ensure(is_array($source) && !staffGroupRecord($source) && (!isset($source['original'])
            || (is_array($source['original']) && !staffGroupRecord($source['original']))),
            'This imported group requires manual review.',403);
    }
    return $name;
}

// A manual decision on an active or paused rule takes precedence, including
// revocation. A later rule for a retired team receives a new owner token.
function promotionManualChange(int $uid,int $team): void {
    global $db;
    ensure($db->inTransaction(),'Use the membership transaction.',500);
    $r=promotionRules()[$team]??null;
    if ($r) configure("promotion_grant_{$team}_$uid",'manual-'.$r['owner']);
}

function promotionBatch(array $r,int $cursor): array {
    $team=$r['team'];
    $name=promotionTeam($team);
    $limit=PROMOTION_BATCH+1;
    $users=rows("SELECT u.id,u.version,u.joined,u.reputation,m.user AS existing_user,m.main
        FROM users u LEFT JOIN membership m ON m.user=u.id AND m.team=?
        WHERE u.id>? AND u.id<>1 AND u.role='member' AND u.blocked=0
        AND u.password IS NOT NULL AND u.password<>'' ORDER BY u.id LIMIT $limit",[$team,$cursor]);
    $more=count($users)>PROMOTION_BATCH;
    if ($more) array_pop($users);
    $changes=[];
    $cutoff=time()-86400*$r['days'];
    foreach ($users as $user) {
        $uid=(int)$user['id'];
        $present=$user['existing_user']!==null;
        $owner=setting("promotion_grant_{$team}_$uid");
        if ($present && (!$r['reverse'] || $user['main']!==0 || $owner!==$r['owner'])) continue;
        if (!$present && $owner==='manual-'.$r['owner']) continue;
        $eligible=(!$r['days'] || ($user['joined']>0 && $user['joined']<=$cutoff))
            && (!$r['reputation'] || $user['reputation']>=$r['reputation']);
        if ($eligible && $r['posts']) {
            // Stop at the threshold. Hidden posts and hidden topics never qualify.
            $offset=$r['posts']-1;
            $eligible=(bool)value("SELECT 1 FROM posts p JOIN topics t ON t.id=p.topic
                WHERE p.author=? AND p.hidden=0 AND t.hidden=0 LIMIT 1 OFFSET $offset",[$uid]);
        }
        if ($present!==$eligible) $changes[$uid]=['grant'=>$eligible,'version'=>$user['version']];
    }
    return ['name'=>$name,'checked'=>count($users),'next'=>$more?(int)end($users)['id']:0,'changes'=>$changes];
}

function promotionAudit(int $actor,string $event): void {
    if ($actor) {audit($actor,$event);return;}
    $id=add('audit',['actor'=>null,'event'=>'Scheduled promotions · '.$event,'created'=>time()]);
    Assurance::event('admin-record',0,$id,'ok',Assurance::recordDigest('audit',$id));
}

// Use the same write lock as account management. Recheck each role and the
// grant marker before removing a membership, then revoke all existing sessions.
function processPromotionRule(array $r,int $actor): array {
    global $db;
    ensure($db->inTransaction() && $r['enabled'],'Enable this rule first.',409);
    $team=$r['team'];
    $key='promotion_cursor_'.$team;
    $batch=promotionBatch($r,(int)setting($key,'0'));
    $summary=['checked'=>$batch['checked'],'added'=>0,'removed'=>0,'cycleComplete'=>$batch['next']===0];
    foreach ($batch['changes'] as $uid=>$change) {
        $tag="promotion_grant_{$team}_$uid";
        if ($change['grant']) {
            add('membership',['user'=>$uid,'team'=>$team,'main'=>0]);
            configure($tag,$r['owner']);
            ++$summary['added'];
            $event="Added account #$uid to group #$team by promotion";
        } else {
            ensure($r['reverse'] && setting($tag)===$r['owner'] &&
                query('DELETE FROM membership WHERE user=? AND team=? AND main=0',[$uid,$team])->rowCount(),
                'Group membership changed. Review this rule.',409);
            query('DELETE FROM settings WHERE name=?',[$tag]);
            ++$summary['removed'];
            $event="Reversed promotion for account #$uid in group #$team";
        }
        ensure(query("UPDATE users SET version=version+1 WHERE id=? AND version=? AND id<>1 AND role='member' AND blocked=0",
            [$uid,$change['version']])->rowCount(),'Account changed during promotion.',409);
        query('DELETE FROM activation_requests WHERE user=?',[$uid]);
        promotionAudit($actor,$event);
    }
    configure($key,(string)$batch['next']);
    configure('promotion_result_'.$team,json_encode($summary+['time'=>time()],JSON_THROW_ON_ERROR));
    return $summary;
}

function runPromotions(): array {
    ensure(PHP_SAPI==='cli','Operator access required.',403);
    return atomic(static function() {
        $summary=['rules'=>0,'checked'=>0,'added'=>0,'removed'=>0,'cyclesCompleted'=>0];
        foreach (promotionRules() as $r) {
            if (!$r['enabled']) continue;
            $counts=processPromotionRule($r,0);
            ++$summary['rules'];
            foreach (['checked','added','removed'] as $key) $summary[$key]+=$counts[$key];
            $summary['cyclesCompleted']+=(int)$counts['cycleComplete'];
        }
        return $summary;
    });
}

function promotionAction(string $action,int $id,int $uid): string {
    global $db;
    ensure(memberAdminActor()===$uid && $db->inTransaction() && ($_SERVER['REQUEST_METHOD']??'')==='POST'
        && is_string($_SESSION['csrf']??null) && is_string($_POST['csrf']??null)
        && hash_equals($_SESSION['csrf'],$_POST['csrf']),'Reload the administrator form.',403);
    $rules=promotionRules();
    $back='?p=promotions';
    if ($action==='promotion-preview') {
        $team=filter_var(field('team',16),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        ensure($team && ($id===0 || $id===$team),'Select a group.');
        $prior=$rules[$team]??null;
        ensure($prior || count($rules)<PROMOTION_MAX_RULES,'Retire a rule before creating another.');
        ensure(($prior['revision']??'')===field('revision',32,false),'Rule changed. Reload before editing.',409);
        $rule=['team'=>$team,'owner'=>$prior['owner']??bin2hex(random_bytes(16)),
            'revision'=>bin2hex(random_bytes(16)),'enabled'=>true,'reverse'=>field('reverse',1,false)==='1'];
        foreach (PROMOTION_MINIMUMS as $key=>[$label,$max]) {
            $n=field($key,10);
            ensure(preg_match('/^(0|[1-9][0-9]*)$/D',$n) && (int)$n<=$max,"Choose a whole number from 0 to $max for $label.");
            $rule[$key]=(int)$n;
        }
        ensure($rule['days'] || $rule['posts'] || $rule['reputation'],'Enter at least one positive threshold.');
        $batch=promotionBatch($rule,0);
        $_SESSION['promotion_preview']=compact('uid','rule','batch')+
            ['version'=>$_SESSION['version'],'previous'=>$prior['revision']??null,'expires'=>time()+600,'token'=>bin2hex(random_bytes(24))];
        return $back.'&review=1#review';
    }
    $r=$rules[$id]??null;
    if ($action==='promotion-enable') {
        $p=$_SESSION['promotion_preview']??null;
        ensure($p && $p['uid']===$uid && ($p['version']??null)===$_SESSION['version']
            && $p['expires']>time() && $id===$p['rule']['team']
            && hash_equals($p['token'],field('token',48)) && field('confirm',1)==='1'
            && $p['previous']===($r['revision']??null) && ($r || count($rules)<PROMOTION_MAX_RULES)
            && $p['batch']===promotionBatch($p['rule'],0),'The preview has changed or expired. Preview again.',409);
        $rules[$id]=$p['rule'];
        unset($_SESSION['promotion_preview']);
        $event="Enabled promotions for group #$id with ".$rules[$id]['days'].' days, '.$rules[$id]['posts'].
            ' published posts and '.$rules[$id]['reputation'].' reputation points'.($rules[$id]['reverse']?' with reversal':'');
    } else {
        ensure($r && hash_equals($r['revision'],field('revision',32)),'Rule changed. Reload before continuing.',409);
        if ($action==='promotion-run') {
            $summary=processPromotionRule($r,$uid);
            $_SESSION['notice']='Checked '.$summary['checked'].' members. Added '.$summary['added'].' and removed '.$summary['removed'].'.';
            return $back;
        }
        if ($action==='promotion-pause') {
            ensure($r['enabled'],'Rule already paused.',409);
            $rules[$id]['enabled']=false;
            $rules[$id]['revision']=bin2hex(random_bytes(16));
            $event="Paused promotions for group #$id";
        } elseif ($action==='promotion-retire') {
            ensure(!$r['enabled'] && field('confirm',1)==='1','Pause before retiring this rule.',409);
            unset($rules[$id]);
            $event="Retired promotions for group #$id and kept current memberships";
        } else throw new Problem('Unknown promotion action.',400);
    }
    configure('promotion_rules',json_encode($rules,JSON_THROW_ON_ERROR));
    query('DELETE FROM settings WHERE name IN (?,?)',['promotion_cursor_'.$id,'promotion_result_'.$id]);
    promotionAudit($uid,$event);
    $_SESSION['notice']=$event.'.';
    return $back;
}

function promotionEditor(int $team,array $choices,array $r=[]): void {
    echo form('promotion-preview',$team);
    if (!$team) echo '<label>Target group<select name="team" required><option value="">Choose a group</option>'.
        options($choices,'').'</select></label>';
    else echo '<input type="hidden" name="team" value="'.$team.'"><input type="hidden" name="revision" value="'.esc($r['revision']).'">';
    echo '<div class="row">';
    foreach (PROMOTION_MINIMUMS as $key=>[$label,$max])
        echo '<label>'.$label.'<input type="number" required name="'.$key.'" min="0" max="'.$max.'" value="'.($r[$key]??0).'"></label>';
    echo '</div><label class="check"><input type="checkbox" name="reverse" value="1"'.(!empty($r['reverse'])?' checked':'').
        '>Remove this rule’s grants when a member no longer qualifies</label>'.
        '<div><button class="primary">Preview rule</button></div></form>';
}

function promotionsPage(): void {
    $uid=memberAdminActor();
    $rules=promotionRules();
    $teams=array_column(rows('SELECT id,name FROM teams ORDER BY name,id'),'name','id');
    titleBar('Group promotions','<a class="btn soft" href="?p=admin-members">Manage members</a>');
    echo '<div class="stack"><section class="card pad stack"><h2>Automatic secondary memberships</h2>'.
        '<p>All positive thresholds must be met. Set unused thresholds to zero. Only active members with a password qualify.</p>'.
        '<p><strong>Group membership can open private forums, downloads and other restricted areas.</strong> Check group access and limits before enabling a rule. Changes sign affected members out.</p>'.
        '<p>Each run checks up to '.PROMOTION_BATCH.' accounts per rule. Use Run next batch or schedule <code>php console.php promotions</code>.</p></section>';
    $p=$_SESSION['promotion_preview']??null;
    if (isset($_GET['review']) && $p && $p['uid']===$uid
        && ($p['version']??null)===$_SESSION['version'] && $p['expires']>time()) {
        $r=$p['rule'];
        $batch=$p['batch'];
        $grants=count(array_filter(array_column($batch['changes'],'grant')));
        echo '<section id="review" class="card pad stack"><h2>Review '.esc($batch['name']).'</h2><p>'.
            $r['days'].' days · '.$r['posts'].' published posts · '.$r['reputation'].' reputation points · '.
            ($r['reverse']?'Reverse grants on loss of eligibility':'Keep grants on loss of eligibility').'</p>'.
            '<p>First batch of '.$batch['checked'].' accounts. Would add '.$grants.' and remove '.(count($batch['changes'])-$grants).
            '. Later batches and future runs may affect other accounts.</p>';
        if ($batch['changes']) {
            echo '<details><summary>Review affected accounts in this batch</summary><ul>';
            foreach ($batch['changes'] as $id=>$change)
                echo '<li>'.($change['grant']?'Add':'Remove').' <a href="?p=admin-members&amp;id='.$id.'">Account #'.$id.'</a></li>';
            echo '</ul></details>';
        }
        echo form('promotion-enable',$r['team']).'<input type="hidden" name="token" value="'.esc($p['token']).'">'.
            '<label class="check"><input required type="checkbox" name="confirm" value="1">I reviewed the target group’s private access and limits.</label>'.
            '<div class="row"><button class="primary">Enable for future runs</button><a href="?p=promotions">Cancel</a></div></form></section>';
    }
    foreach ($rules as $team=>$r) {
        $last=json_decode(setting('promotion_result_'.$team,'{}'),true);
        $hidden='<input type="hidden" name="revision" value="'.esc($r['revision']).'">';
        echo '<section class="card pad stack"><h2>'.esc($teams[$team]??'Missing group').' · '.($r['enabled']?'Enabled':'Paused').'</h2>'.
            '<p>'.$r['days'].' days · '.$r['posts'].' published posts · '.$r['reputation'].' reputation points · '.
            ($r['reverse']?'Reversals on':'Reversals off').'</p>';
        if (isset($last['time'])) echo '<small>Last run '.gmdate('Y-m-d H:i',(int)$last['time']).' UTC · Checked '.(int)$last['checked'].
            ' · Added '.(int)$last['added'].' · Removed '.(int)$last['removed'].' · '.($last['cycleComplete']?'Cycle complete':'More accounts remain').'</small>';
        echo '<details><summary>'.($r['enabled']?'Edit criteria':'Review to resume').'</summary>';
        promotionEditor($team,[],$r);
        echo '</details>';
        if ($r['enabled']) echo '<div class="row">'.form('promotion-run',$team,'inline').$hidden.
            '<button class="primary">Run next batch</button></form>'.form('promotion-pause',$team,'inline').$hidden.
            '<button class="soft">Pause rule</button></form></div>';
        else echo form('promotion-retire',$team).$hidden.
            '<label class="check"><input required type="checkbox" name="confirm" value="1">Keep current memberships and retire this rule permanently.</label>'.
            '<div><button class="soft">Retire rule</button></div></form>';
        echo '</section>';
    }
    echo '<section class="card pad stack"><h2>New rule</h2>';
    $available=array_diff_key($teams,$rules);
    if (count($rules)>=PROMOTION_MAX_RULES) echo '<p>Retire a paused rule to make room for another.</p>';
    elseif (!$available) echo '<a href="?p=group-access">Create a group first</a>';
    else promotionEditor(0,$available);
    echo '</section></div>';
}
