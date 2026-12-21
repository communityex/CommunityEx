<?php
declare(strict_types=1);

// Reading a forum uses the existing board and grant tables. Other actions
// have sparse overrides so imported decisions can always be restored.
final class ForumPermissions {
    private const LABELS=['read'=>'Read forum','new'=>'Start topics','reply'=>'Reply',
        'attach'=>'Add files','download'=>'Get files'];
    private const MODES=['inherit'=>'Original rule','public'=>'Everyone','members'=>'Members',
        'groups'=>'Selected groups','admin'=>'Admins only','none'=>'Admins only'];

    public static function state(int $id): array {
        global $admin;
        ensure($admin,'Administrator access required.',403);
        $tree=boardTree();
        ensure(isset($tree[$id]),'Forum not found.',404);
        $board=$tree[$id];
        $teams=array_column(rows('SELECT id,name FROM teams ORDER BY name,id'),'name','id');
        $grants=[];
        foreach (rows('SELECT board,team FROM grants ORDER BY board,team') as $r) $grants[$r['board']][]=(int)$r['team'];
        $source=json_decode(setting('source_board_writes','{}'),true,8,JSON_THROW_ON_ERROR)[$id]??[];
        $all=json_decode(setting('forum_permissions','{}'),true,8,JSON_THROW_ON_ERROR);
        $labels=in_array($board['kind'],['category','redirect'],true)?['read'=>self::LABELS['read']]:self::LABELS;
        $current=['read'=>$board['access']==='groups'?($grants[$id]??[]):$board['access']];
        foreach ($labels as $key=>$_) $current[$key]??=$all[$id][$key]??'inherit';
        $path=[];
        for ($p=$board['parent'];$p!==null;$p=$tree[$p]['parent']) {
            ensure(isset($tree[$p]) && !isset($path[$p]),'Invalid parent hierarchy.',409);
            $path[$p]=$tree[$p]['name'].' · '.self::label($tree[$p]['access']==='groups'?($grants[$p]??[]):$tree[$p]['access'],$teams);
        }
        $revision=hash('sha256',json_encode([$id,$tree,$teams,$grants,$current,$source],JSON_THROW_ON_ERROR));
        return compact('id','board','teams','labels','current','path','source','all','revision');
    }

    private static function label(array|string $rule,array $teams): string {
        if (is_string($rule)) return self::MODES[$rule]??'Unavailable';
        return $rule?implode(', ',array_map(static fn($id)=>($teams[$id]??'Missing group').' (#'.$id.')',$rule)):'Admins only';
    }

    private static function modes(string $key): array {
        $keys=match($key) {
            'read'=>['public','members','groups','admin'],
            'download'=>['inherit','public','members','groups','none'],
            default=>['inherit','members','groups','none']
        };
        return array_intersect_key(self::MODES,array_flip($keys));
    }

    private static function parse(array $state): array {
        $modes=$_POST['access_mode']??null;
        $groups=$_POST['allow']??[];
        ensure(is_array($modes) && is_array($groups) && field('complete',1,false)==='1'
            && !array_diff_key($modes+$groups,$state['labels']),'Incomplete permissions. Reload and try again.');
        $next=[];
        foreach ($state['labels'] as $key=>$label) {
            $mode=$modes[$key]??null;
            ensure(is_string($mode) && isset(self::modes($key)[$mode]),'Invalid permission for '.$label.'.');
            $selected=$groups[$key]??[];
            ensure(is_array($selected) && array_is_list($selected),'Select valid groups.');
            $ids=[];
            foreach ($selected as $team) {
                ensure(is_string($team) && (string)(int)$team===$team && isset($state['teams'][$team]) && !isset($ids[$team]),
                    'Select valid groups.');
                $ids[$team]=(int)$team;
            }
            ensure($mode!=='groups' || $ids,'Choose one or more groups for '.$label.'.');
            sort($ids,SORT_NUMERIC);
            $next[$key]=$mode==='groups'?$ids:$mode;
        }
        return $next;
    }

    private static function review(array $state,int $uid): array {
        $draft=$_SESSION['forum_review']??null;
        ensure($draft && $draft['uid']===$uid && $draft['id']===$state['id'] && $draft['expires']>time()
            && hash_equals($draft['revision'],$state['revision']),'Permissions changed or review expired. Reload this forum.',409);
        return $draft;
    }

    public static function save(int $id,int $uid): string {
        global $admin,$db;
        ensure($admin && member()===$uid && $db->inTransaction(),'Administrator access required.',403);
        $back='?p=admin-forums&id='.$id.'&edit=permissions';
        $step=field('step',10);
        if ($step==='cancel') {
            unset($_SESSION['forum_review']);
            return $back;
        }
        $state=self::state($id);
        if ($step==='review') {
            unset($_SESSION['forum_review']);
            $revision=field('revision',64);
            ensure(hash_equals($state['revision'],$revision),'Permissions changed. Reload this forum.',409);
            $next=self::parse($state);
            ensure($next!==$state['current'],'Permissions have not changed.');
            $subject=field('preview_member',18,false);
            if ($subject!=='') ensure(preg_match('/^[1-9][0-9]*$/D',$subject) && value('SELECT id FROM users WHERE id=?',[$subject]),
                'Enter an existing member number or leave it blank.');
            $subject=(int)$subject;
            $_SESSION['forum_review']=compact('uid','id','revision','next','subject')+['token'=>bin2hex(random_bytes(24)),'expires'=>time()+600];
            return $back.'&review=1';
        }
        $draft=self::review($state,$uid);
        ensure($step==='confirm' && hash_equals($draft['token'],field('token',48,false)),'Invalid review.',409);
        // A confirmation applies exactly the audience the administrator saw.
        // Ignore any replacement checkbox values in the second request.
        $rules=$state['all'];
        $changed=[];
        foreach ($draft['next'] as $key=>$rule) {
            if ($rule===$state['current'][$key]) continue;
            $changed[]=$key;
            if ($key==='read') {
                query('UPDATE boards SET access=? WHERE id=?',[is_array($rule)?'groups':$rule,$id]);
                query('DELETE FROM grants WHERE board=?',[$id]);
                if (is_array($rule)) foreach ($rule as $team) add('grants',['board'=>$id,'team'=>$team]);
            } elseif ($rule==='inherit') unset($rules[$id][$key]);
            else $rules[$id][$key]=$rule;
        }
        if (empty($rules[$id])) unset($rules[$id]);
        configure('forum_permissions',json_encode($rules,JSON_THROW_ON_ERROR));
        audit($uid,"Changed forum #$id permissions (".implode(', ',$changed).')');
        unset($_SESSION['forum_review']);
        $_SESSION['notice']='Forum permissions saved.';
        return $back;
    }

    private static function describe(array $state,string $key,array|string $rule): string {
        if ($rule!=='inherit') return self::label($rule,$state['teams']);
        $default=$state['source'][$key]??($key==='download'?'public':'members');
        return 'Original · '.self::label($default,$state['teams']);
    }

    private static function audience(array $s,string $key,array|string $rule): string {
        $text=esc(self::describe($s,$key,$rule));
        $ids=$rule==='inherit'?($s['source'][$key]??null):$rule;
        if (!is_array($ids) || count($ids)<=3) return $text;
        return '<details><summary>'.($rule==='inherit'?'Original · ':'').count($ids).' groups</summary>'.$text.'</details>';
    }

    // Only substitute the proposed read audience on this board. The analyzer
    // supplies current account restrictions, parent access and memberships.
    private static function preview(array $s,array|string $rule,int $subject): void {
        require_once __DIR__.'/PermissionAnalyzer.php';
        $board=$s['board'];
        $board['access']=is_array($rule)?'groups':$rule;
        $grants=is_array($rule)?[$s['id']=>$rule]:[];
        echo '<h3>Reading access</h3><div class="forum-comparison">';
        foreach ($subject?[0,$subject]:[0] as $uid) {
            $a=PermissionAnalyzer::inspect($uid,$s['id']);
            $parent=$board['parent'];
            $why=match(true) {
                (bool)$a['stop']=>'Account or site restrictions apply',
                $parent!==null && !isset($a['forums'][$parent])=>'A parent forum blocks access',
                !canSee($board,$a['user'],array_keys($a['groups']),$grants)=>'Outside the proposed audience',
                default=>''
            };
            $who=$uid?esc($a['account']['name']).' #'.$uid:'Guest';
            echo '<div><b>'.$who.'</b><div><small>Now</small>'.($a['canRead']?'Can read':'No access').'</div>'.
                '<div><small>After applying</small><strong>'.($why?'No access':'Can read').'</strong>'.
                ($why?'<small>'.$why.'</small>':'').'</div></div>';
        }
        echo '</div><small>Based on current memberships without admin privileges. Posting and file permissions are separate.</small>';
    }

    public static function page(int $id): void {
        $s=self::state($id);
        $teams=$s['teams'];
        $review=param('review')==='1';
        $draft=$review || param('revise')==='1'?self::review($s,member()):null;
        $editing=$draft['next']??$s['current'];
        titleBar('Permissions · '.$s['board']['name'],'<a class="btn soft" href="?p=admin-forums">All forums</a>'.
            '<a class="btn soft" href="?p=permission-analyzer&amp;board='.$id.'">Check member access</a>');
        echo '<section class="card pad stack forum-permission-editor"><h2>'.($review?'Review changes':'Forum access').'</h2>';
        if ($s['path']) {
            echo '<div class="forum-parents"><b>Parent access</b><small>Readers must qualify at every level. This forum cannot override a parent restriction.</small><ol>';
            foreach (array_reverse($s['path']) as $label) echo '<li>'.esc($label).'</li>';
            echo '</ol></div>';
        }
        echo '<small>Reading rules also affect subforums. Posting limits, file quotas and approval rules still apply.</small>';
        if ($s['board']['readonly']) echo '<b>Staff posting only is on. Change it in <a href="?p=admin-forums&amp;id='.$id.'">forum settings</a> to let members post.</b>';
        echo form('forum-permissions',$id);
        if ($review) {
            $count=0;
            foreach ($editing as $key=>$rule) if ($rule!==$s['current'][$key]) $count++;
            echo '<h3>'.$count.($count===1?' proposed change':' proposed changes').'</h3><div class="forum-comparison">';
            foreach ($s['labels'] as $key=>$label) {
                $from=$s['current'][$key];
                $to=$editing[$key];
                if ($from===$to) continue;
                echo '<div><b>'.esc($label).'</b><div><small>Now</small>'.self::audience($s,$key,$from).'</div>'.
                    '<div><small>After applying</small>'.self::audience($s,$key,$to).'</div></div>';
            }
            echo '</div>';
            self::preview($s,$editing['read'],$draft['subject']??0);
            echo '<input type="hidden" name="token" value="'.esc($draft['token']).'">'.
                '<div class="row"><button name="step" value="confirm" class="primary">Apply permissions</button>'.
                '<a class="btn soft" href="?p=admin-forums&amp;id='.$id.'&amp;edit=permissions&amp;revise=1">Keep editing</a>'.
                '<button name="step" value="cancel" class="soft">Cancel</button></div></form></section>';
            return;
        }
        echo '<input type="hidden" name="revision" value="'.$s['revision'].'"><div class="forum-rules">';
        foreach ($s['labels'] as $key=>$label) {
            $rule=$editing[$key];
            echo '<label>'.$label.'<select name="access_mode['.$key.']">'.options(self::modes($key),is_array($rule)?'groups':$rule).'</select>';
            if ($key!=='read') echo '<small>'.esc(self::describe($s,$key,'inherit')).'</small>';
            echo '</label>';
        }
        echo '</div>';
        if ($teams) {
            echo '<h3>Member groups</h3><small>Checkboxes apply only to actions set to “Selected groups”. A member can qualify through any of their groups.</small>'.
                '<div class="forum-filter" hidden><label>Find groups<input type="search" placeholder="Name or #number" autocomplete="off" aria-controls="forum-rows"></label>'.
                '<label><input type="checkbox" aria-controls="forum-rows"> Checked only</label><button type="button" class="soft">Clear filters</button>'.
                '<small role="status"></small></div>'.
                (count($s['labels'])>1?'<small class="forum-scroll-tip">Scroll sideways for reply and file permissions →</small>':'').
                '<div class="forum-grants" tabindex="0" role="region" aria-label="Group permissions"><table><thead><tr><th scope="col">Group</th>';
            foreach ($s['labels'] as $key=>$label) echo '<th scope="col">'.$label.'<small data-rule-count="'.$key.'"></small></th>';
            echo '</tr></thead><tbody id="forum-rows">';
            foreach ($teams as $team=>$name) {
                echo '<tr><th scope="row">'.esc($name).' <small>#'.$team.'</small></th>';
                foreach ($s['labels'] as $key=>$label) {
                    $rule=$editing[$key];
                    $checked=is_array($rule) && in_array($team,$rule,true);
                    echo '<td><label><input type="checkbox" aria-label="'.esc($name.' · '.$label).'" name="allow['.$key.'][]" value="'.$team.'"'.($checked?' checked':'').'></label></td>';
                }
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        } else echo '<a href="?p=group-access">Create a member group</a>';
        echo '<label class="forum-subject">Preview member number (optional)<input type="text" inputmode="numeric" pattern="[1-9][0-9]*" maxlength="18" name="preview_member" value="'.($draft['subject']??0?:'').'">'.
            '<small>Review who can read this forum as a guest and as this member before applying changes.</small></label>'.
            '<input type="hidden" name="complete" value="1"><div class="row"><button name="step" value="review" class="primary">Review changes</button>'.
            '<a class="btn soft" href="?p=admin-forums&amp;id='.$id.'">Edit forum</a></div></form></section>';
    }
}
