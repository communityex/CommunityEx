<?php
declare(strict_types=1);

// Return only active gates, keyed by category. A parent move between two
// otherwise public paths can still change the set of permitted members.
function groupGatePath(int $id): array {
    if (!$id) return [];
    $parents=array_column(rows('SELECT id,parent FROM collections'),'parent','id');
    $gates=[];
    foreach (rows('SELECT collection,team FROM collection_groups ORDER BY collection,team') as $row)
        $gates[$row['collection']][]=$row['team'];
    $path=[];$seen=[];
    while ($id!==null) {
        ensure(array_key_exists($id,$parents) && !isset($seen[$id]),'Check the download category hierarchy.',409);
        $seen[$id]=true;
        if (isset($gates[$id])) $path[$id]=$gates[$id];
        $id=$parents[$id];
    }
    return $path;
}

function groupAccessTeams(): array {
    return array_column(rows('SELECT id,name FROM teams ORDER BY name COLLATE NOCASE,id'),'name','id');
}

function groupAccessState(int $id): array {
    $categories=array_column(rows('SELECT id,parent,name,access FROM collections ORDER BY name COLLATE NOCASE,id'),null,'id');
    ensure($id>0 && isset($categories[$id]),'Download category unavailable.',404);
    $teams=groupAccessTeams();
    $rules=[];$children=[];$path=[];
    foreach (rows('SELECT collection,team FROM collection_groups ORDER BY collection,team') as $row)
        $rules[$row['collection']][]=$row['team'];
    foreach ($categories as $key=>$category) $children[(int)$category['parent']][]=$key;
    for ($key=$id;$key!==null;$key=$categories[$key]['parent']) {
        ensure(isset($categories[$key]) && !isset($path[$key]),'Check the download category hierarchy.',409);
        $path[$key]=$categories[$key]+['teams'=>$rules[$key]??[]];
    }
    $subtree=[];$pending=[$id];$listings=0;
    $counts=array_column(rows('SELECT collection,count(*) n FROM downloads WHERE hidden<>4 GROUP BY collection'),'n','collection');
    while ($pending) {
        $key=array_pop($pending);
        ensure(!isset($subtree[$key]),'Check the download category hierarchy.',409);
        $listings+=$counts[$key]??0;
        $subtree[$key]=[$categories[$key],$rules[$key]??[],$counts[$key]??0];
        foreach ($children[$key]??[] as $child) $pending[]=$child;
    }
    // Approval must match both the inherited restrictions and the affected
    // descendants. Ordinary download counters never invalidate a review.
    $_SESSION['group_access_key']??=bin2hex(random_bytes(32));
    $revision=hash_hmac('sha256',json_encode([$id,$path,$subtree,$teams],JSON_THROW_ON_ERROR),$_SESSION['group_access_key']);
    return compact('categories','teams','path','listings','revision')+
        ['selected'=>$rules[$id]??[],'descendants'=>count($subtree)-1];
}

function groupAudienceChange(array $before,array $after): string {
    if (!$before) return 'Narrow access';
    if (!$after || !array_diff($before,$after)) return 'Widen access';
    return array_diff($after,$before)?'Replace group access':'Narrow access';
}

function groupRuleLabel(array $teams,array $allowed): string {
    $labels=[];
    foreach ($allowed as $id) $labels[]=($teams[$id]??'Unknown group').' (#'.$id.')';
    return $labels?implode(' or ',$labels):'No additional group restriction';
}

function groupAccessAction(string $action,int $id,int $uid): string {
    global $admin,$db;
    ensure($admin && member()===$uid && $db->inTransaction(),'Administrator access required.',403);
    if ($action==='group-add') {
        $name=preg_replace('/\s+/u',' ',field('name',80));
        $name=trim($name);
        ensure($name!=='' && !preg_match('/\p{C}/u',$name),'Enter a visible group name.');
        foreach (groupAccessTeams() as $existing)
            ensure(mb_strtolower(trim($existing))!==mb_strtolower($name),'A group with this name already exists.');
        $team=add('teams',['name'=>$name]);
        audit($uid,"Created member group #$team");
        $_SESSION['notice']='Group created. Assign members in Members.';
        return '?p=group-access';
    }
    ensure($action==='group-access-save','Unknown group operation.',400);
    $back='?p=group-access&id='.$id;
    $step=field('step',10);
    if ($step==='cancel') {
        unset($_SESSION['group_review']);
        return $back;
    }
    $state=groupAccessState($id);
    $revision=$state['revision'];
    if ($step==='review') {
        unset($_SESSION['group_review']);
        ensure(hash_equals($revision,field('revision',64,false)),'The category or groups changed. Reload before editing.',409);
        ensure(field('complete',1,false)==='1','Incomplete form. Reload before saving.');
        $mode=field('mode',12);
        $input=$_POST['teams']??[];
        ensure(is_array($input) && in_array($mode,['selected','inherit'],true),'Choose a group rule.');
        $next=[];
        foreach ($input as $key) {
            ensure(is_string($key) && isset($state['teams'][$key]) && !isset($next[$key]),'Choose valid groups once each.');
            $next[$key]=(int)$key;
        }
        sort($next,SORT_NUMERIC);
        ensure($mode==='selected'?(bool)$next:!$next,'Check at least one group for selected access, or clear every group to inherit.');
        ensure($next!==$state['selected'],'The access rule has not changed.');
        $_SESSION['group_review']=compact('id','uid','next','revision')+['expires'=>time()+600,'token'=>bin2hex(random_bytes(24))];
        return $back.'&review=1#review';
    }
    $review=$_SESSION['group_review']??null;
    ensure($step==='confirm' && $review && $review['uid']===$uid && $review['id']===$id && $review['expires']>time()
        && hash_equals($review['revision'],$revision) && hash_equals($review['token'],field('review',48,false)),
        'The access review expired or changed. Review the category again.',409);
    ensure(field('approved',3,false)==='yes','Confirm the audience change before saving.');
    $next=$review['next'];
    // Never read a replacement audience from the confirmation request.
    query('DELETE FROM collection_groups WHERE collection=?',[$id]);
    foreach ($next as $team) query('INSERT INTO collection_groups(collection,team) VALUES(?,?)',[$id,$team]);
    $change=groupAudienceChange($state['selected'],$next);
    audit($uid,"$change for download category #$id · ".count($state['selected']).' to '.count($next).' groups');
    unset($_SESSION['group_review']);
    $_SESSION['notice']='Download group access saved.';
    return $back;
}

function groupAccessPage(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    titleBar('Group access','<a class="btn soft" href="?p=admin">Administration</a>');
    $first=(int)value('SELECT id FROM collections ORDER BY name COLLATE NOCASE,id LIMIT 1');
    $id=(int)param('id',(string)$first);
    $state=$first?groupAccessState($id):null;
    $teams=$state['teams']??groupAccessTeams();
    echo '<div class="columns admin"><div class="stack"><section class="card pad stack"><h2>Download categories</h2>';
    if (!$state) echo '<p><a href="?p=admin-downloads">Create a download category</a> before assigning groups.</p>';
    else {
        $choices=[];
        foreach ($state['categories'] as $key=>$category)
            $choices[$key]=$category['name'].' (#'.$key.')';
        echo '<form method="get" action="./" class="stack"><input type="hidden" name="p" value="group-access">'.
            '<label>Download category<select name="id">'.options($choices,$id).'</select></label>'.
            '<div><button class="soft">Show access</button></div></form>';
        echo '<h3>Current access from parent to category</h3><ol>';
        foreach (array_reverse($state['path'],true) as $key=>$node) {
            $audience=match($node['access']) {'public'=>'Everyone','members'=>'Signed-in members',default=>'Administrators'};
            echo '<li><strong>'.esc($node['name']).'</strong> · '.$audience.'<br><small>'.
                esc(groupRuleLabel($teams,$node['teams'])).'</small></li>';
        }
        echo '</ol><p>Members must meet every rule above. At each level they can belong to any one of its selected groups. Administrators keep access.</p>'.
            '<small>Category audiences, hidden listings and paid download restrictions still apply. <a href="?p=admin-downloads&amp;filter=categories">Manage categories</a></small></section>';
        $review=$_SESSION['group_review']??null;
        echo '<section class="card pad stack" id="review">';
        if (param('review')==='1') {
            if (!$review || $review['id']!==$id || $review['uid']!==member() || $review['expires']<=time()
                || !hash_equals($review['revision'],$state['revision'])) {
                echo '<p class="notice">The category or review changed. <a href="?p=group-access&amp;id='.$id.'">Review access again</a>.</p>';
            } else {
                $change=groupAudienceChange($state['selected'],$review['next']);
                echo '<h2>'.$change.' for '.esc($state['categories'][$id]['name']).'</h2>'.
                    '<p><strong>Current rule</strong><br>'.esc(groupRuleLabel($teams,$state['selected'])).'</p>'.
                    '<p><strong>Proposed rule</strong><br>'.esc(groupRuleLabel($teams,$review['next'])).'</p>'.
                    '<p class="notice">This affects '.$state['descendants'].' subcategories and '.$state['listings'].' download listings. '.
                    'Existing file links follow the new access rules immediately. Group membership can change over time.</p>'.
                    form('group-access-save',$id).'<input type="hidden" name="step" value="confirm">'.
                    '<input type="hidden" name="review" value="'.$review['token'].'">'.
                    '<label class="check"><input type="checkbox" name="approved" value="yes" required>I reviewed who may gain or lose access, including access to subcategories.</label>'.
                    '<div><button class="primary">'.$change.'</button></div></form>'.
                    form('group-access-save',$id,'inline').'<input type="hidden" name="step" value="cancel"><button class="soft">Cancel</button></form>';
            }
        } elseif (!$teams) echo '<p>Create your first member group to restrict this category.</p>';
        else {
            $selected=$state['selected'];
            echo '<h2>Edit access for '.esc($state['categories'][$id]['name']).'</h2>'.
                form('group-access-save',$id).'<input type="hidden" name="step" value="review">'.
                '<input type="hidden" name="revision" value="'.$state['revision'].'">'.
                '<label>Group requirement<select name="mode">'.options(['inherit'=>'No additional restriction','selected'=>'Require one selected group'],
                    $selected?'selected':'inherit').'</select></label>'.
                '<fieldset class="stack"><legend>Permitted groups</legend>';
            foreach ($teams as $key=>$name)
                echo '<label class="check"><input type="checkbox" name="teams[]" value="'.$key.'"'.
                    (in_array($key,$selected,true)?' checked':'').'>'.esc($name).' (#'.$key.')</label>';
            echo '</fieldset><small>To remove this group requirement, select no additional restriction and clear all checkboxes.</small>'.
                '<input type="hidden" name="complete" value="1"><div><button class="primary">Review changes</button></div></form>';
        }
    }
    echo '</section></div><aside class="stack"><section class="card pad stack"><h2>Member groups</h2>'.
        '<p>'.count($teams).' groups. New groups start with no members or additional permissions.</p>'.
        form('group-add').input('name','New group name','','text',80).'<button class="primary">Create group</button></form>';
    if ($teams) {
        $counts=array_column(rows('SELECT team,count(*) n FROM membership GROUP BY team'),'n','team');
        echo '<details><summary>View groups and membership counts</summary><ul>';
        foreach ($teams as $key=>$name)
            echo '<li><a href="?p=group-limits&amp;id='.$key.'">'.esc($name).' (#'.$key.')</a> · '.number_format($counts[$key]??0).'</li>';
        echo '</ul></details>';
    }
    echo '</section><section class="card pad stack"><h2>Related settings</h2>'.
        '<a href="?p=admin-members">Assign group members</a><a href="?p=admin-forums">Set forum access</a>'.
        '<a href="?p=group-limits">Set group limits</a></section></aside></div>';
}
