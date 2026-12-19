<?php
declare(strict_types=1);

// Published historical polls are read-only results. The original ballots,
// names and voter history are never included in the public presentation.
function stagePolls(): array {
    global $db;
    ensure($db->inTransaction(),'Use a poll import transaction.',500);
    $report=['pending'=>0,'questions'=>0,'choices'=>0,'votes'=>0,'invalid'=>0,'existing'=>0];
    foreach (query('SELECT id,poll FROM topics WHERE poll IS NOT NULL') as $row) {
        $id=$row['id'];
        if (value('SELECT 1 FROM topic_polls WHERE topic=?',[$id])) {$report['existing']++;continue;}
        try {
            $p=json_decode($row['poll'],true,32,JSON_THROW_ON_ERROR);
            $raw=$p['choices']??null;
            $items=is_string($raw)?json_decode($raw,true,32,JSON_THROW_ON_ERROR):$raw;
            ensure(is_array($items) && count($items)>0 && count($items)<=100,'Invalid poll.');
            $questions=[];$total=$options=0;
            foreach ($items as $q) {
                ensure(is_array($q) && is_string($q['question']??'') && is_array($q['choice']??null)
                    && count($q['choice'])<=500 && count($q['choice'])>0 && is_array($q['votes']??[])
                    && !array_diff_key($q['votes']??[],$q['choice']),'Invalid poll options.');
                $question=plain($q['question']??'');
                if ($question==='') $question=plain(is_string($p['poll_question']??null)?$p['poll_question']:'');
                ensure(mb_strlen($question)<=2000,'Question too long.');
                $choices=[];
                foreach ($q['choice'] as $key=>$text) {
                    $n=filter_var($q['votes'][$key]??0,FILTER_VALIDATE_INT);
                    ensure(is_string($text) && mb_strlen($text)<=3000 && $n!==false && $n>=0 && $n<=2147483647,'Invalid poll choice.');
                    $choices[]=['text'=>plain($text)?:'Unnamed option','votes'=>$n];
                    $total+=$n;
                    $options++;
                }
                $questions[]=['title'=>$question?:'Poll','multi'=>!empty($q['multi']),'choices'=>$choices];
            }
        } catch (Problem|JsonException) {$report['invalid']++;continue;}
        add('topic_polls',['topic'=>$id,'questions'=>json_encode($questions,JSON_THROW_ON_ERROR),'imported'=>1,'state'=>'pending']);
        $report['pending']++;
        $report['questions']+=count($questions);
        $report['votes']+=$total;
        $report['choices']+=$options;
    }
    return $report;
}

function pollEditor(): void {
    if (setting('allow_polls','1')!=='1') return;
    echo '<details><summary>Add a poll</summary><div class="stack">'.
        input('poll_question','Question','','text',180,false).
        '<label>Choices, one per line<textarea name="poll_choices" maxlength="2500" rows="4"></textarea></label>'.
        '<small>Enter 2 to 12 different choices. Only totals will be displayed.</small>'.
        box('poll_multi','Allow multiple selections',false).'</div></details>';
}

function createPoll(int $id): void {
    $title=field('poll_question',180,false);
    $lines=field('poll_choices',2500,false);
    if ($lines==='' && $title==='') return;
    ensure(setting('allow_polls','1')==='1','Poll creation is disabled.',403);
    $choices=[];$seen=[];
    foreach (preg_split('/\R/u',$lines) as $text) {
        $text=trim($text);
        if ($text==='') continue;
        $key=mb_strtolower($text);
        ensure(!isset($seen[$key]) && mb_strlen($text)<=180,'Use distinct choices up to 180 characters.');
        $seen[$key]=true;
        $choices[]=compact('text')+['votes'=>0];
    }
    ensure($title!=='' && count($choices)>=2 && count($choices)<=12,'Enter a poll question and 2 to 12 choices.');
    $questions=[compact('title','choices')+['multi'=>isset($_POST['poll_multi'])]];
    add('topic_polls',['topic'=>$id,'questions'=>json_encode($questions,JSON_THROW_ON_ERROR),'state'=>'open']);
}

function pollAction(string $action,int $id): string {
    global $admin,$staff;
    $uid=member();
    if ($action==='poll-setting') {
        ensure($admin,'Administrator access required.',403);
        configure('allow_polls',isset($_POST['allow_polls'])?'1':'0');
        audit($uid,'Changed poll creation permission');
        return '?p=polls';
    }
    $voting=$action==='poll-vote';
    $topic=topic($id,$voting);
    $poll=one('SELECT * FROM topic_polls WHERE topic=?',[$id]);
    ensure($poll,'Poll unavailable.',404);
    if ($voting) {
        ensure(!$topic['locked'] && !$topic['hidden'] && !$poll['imported'] && $poll['state']==='open','Voting is closed.',403);
        $q=json_decode($poll['questions'],true,16,JSON_THROW_ON_ERROR)[0];
        $choices=$_POST['choices']??null;
        ensure(is_array($choices) && $choices && count($choices)<=($q['multi']?count($q['choices']):1),'Choose an answer.');
        ensure(query('INSERT OR IGNORE INTO poll_ballots(topic,user) VALUES(?,?)',[$id,$uid])->rowCount(),'Your vote has already been recorded.',409);
        $seen=[];
        foreach ($choices as $i) {
            ensure(is_string($i) && (string)(int)$i===$i && isset($q['choices'][$i]) && !isset($seen[$i]),'Choose a listed option.');
            $seen[$i]=true;
            query('INSERT INTO poll_counts(topic,choice,votes) VALUES(?,?,1) ON CONFLICT(topic,choice) DO UPDATE SET votes=votes+1',[$id,(int)$i]);
        }
        $_SESSION['notice']='Your vote was counted.';
    } else {
        ensure($action==='poll-state' && ($poll['imported']?$admin:$staff),'Moderator access required.',403);
        $next=field('state',10);
        ensure(in_array($next,$poll['imported']?['hidden','closed']:['open','closed','hidden'],true),'Choose a poll status.');
        ensure(query('UPDATE topic_polls SET state=?, revision=revision+1 WHERE topic=? AND revision=?',[$next,$id,(int)field('revision',10)])->rowCount(),'Poll changed. Reload and try again.',409);
        audit($uid,"Set poll #$id to $next");
    }
    return '?p=topic&id='.$id.'#poll';
}

function pollPanel(array $topic,bool $write): void {
    global $me,$admin,$staff;
    $id=$topic['id'];
    $p=one('SELECT * FROM topic_polls WHERE topic=?',[$id]);
    if (!$p) return;
    $manage=$p['imported']?$admin:$staff;
    if (!$manage && in_array($p['state'],['pending','hidden'],true)) return;
    $counts=$p['imported']?[]:array_column(rows('SELECT * FROM poll_counts WHERE topic=?',[$id]),'votes','choice');
    $voted=$me && value('SELECT 1 FROM poll_ballots WHERE topic=? AND user=?',[$id,$me['id']]);
    $canVote=$write && !$topic['locked'] && !$topic['hidden'] && !$voted && $p['state']==='open';
    echo '<section id="poll" class="card pad"><h2>'.($p['imported']?'Imported results':'Poll').' <span class="badge">'.esc(ucfirst($p['state'])).'</span></h2>';
    if ($canVote) echo form('poll-vote',$id);
    foreach (json_decode($p['questions'],true,16,JSON_THROW_ON_ERROR) as $q) {
        $total=$p['imported']?array_sum(array_column($q['choices'],'votes')):array_sum($counts);
        echo '<fieldset class="poll"><legend>'.esc($q['title']).'</legend>';
        foreach ($q['choices'] as $i=>$choice) {
            $n=$p['imported']?$choice['votes']:($counts[$i]??0);
            $type=$q['multi']?'checkbox':'radio';
            echo '<label class="check">'.($canVote?'<input type="'.$type.'" name="choices[]" value="'.$i.'">':'').esc($choice['text']).
                ' · '.number_format($n).'</label><progress value="'.$n.'" max="'.max($total,1).'" aria-label="Share of selections for '.esc($choice['text']).'"></progress>';
        }
        echo '<small>'.number_format($total).' selections'.($q['multi']?' · Multiple choices allowed':'').'</small></fieldset>';
    }
    if ($canVote) echo '<button class="primary">Vote</button></form>';
    if ($voted) echo '<p class="muted">You voted in this poll.</p>';
    if ($manage) {
        $choices=['closed'=>$p['imported']?'Publish historical results':'Close voting','hidden'=>'Hide poll'];
        if (!$p['imported']) $choices['open']='Open voting';
        echo form('poll-state',$id,'row').'<input type="hidden" name="revision" value="'.$p['revision'].'"><select aria-label="Poll visibility" name="state" required>'.
            options([''=>'Select action']+$choices,'').'</select><button class="soft">Update poll</button></form>';
    }
    echo '</section>';
}

function pollsPage(): void {
    global $admin,$offset;
    ensure($admin,'Administrator access required.',403);
    titleBar('Polls');
    echo '<section class="card pad">'.form('poll-setting').box('allow_polls','Allow polls in new topics',setting('allow_polls','1')==='1').
        '<button class="soft">Save poll settings</button></form><p>Review a topic to publish its historical results or manage voting.</p>';
    $all=value('SELECT count(*) FROM topic_polls');
    foreach (rows("SELECT t.id,t.title,p.state FROM topic_polls p JOIN topics t ON p.topic=t.id ORDER BY (p.state='pending') DESC,t.id DESC LIMIT ".PAGE." OFFSET $offset") as $row)
        echo '<a class="line row" href="?p=topic&amp;id='.$row['id'].'#poll"><b class="grow">'.esc($row['title']).'</b><span class="badge">'.esc($row['state']).'</span></a>';
    if (!$all) echo '<p>No polls yet.</p>';
    echo '</section>';
    pagination((int)ceil($all/PAGE));
}

function saveAttendance(int $id): void {
    if (!isset($_POST['rsvp_config'])) return;
    $capacity=field('capacity',6,false);
    ensure(preg_match('/^[0-9]{0,6}$/D',$capacity),'Enter a valid attendance limit.');
    $limit=(int)$capacity;
    ensure(!$limit || !value("SELECT 1 FROM event_responses WHERE event=? AND response='going' GROUP BY occurrence HAVING count(*)>CAST(? AS INTEGER)",[$id,$limit])
        ,'The capacity cannot be lower than the number of attendees.');
    query('INSERT INTO event_registration(event,capacity,enabled) VALUES(?,?,?) ON CONFLICT(event) DO UPDATE SET capacity=excluded.capacity,enabled=excluded.enabled',
        [$id,$limit,(int)isset($_POST['rsvp'])]);
}

function attendanceSettings(int $id): void {
    $options=one('SELECT * FROM event_registration WHERE event=?',[$id]);
    echo '<section class="card pad stack"><h2>Attendance</h2><input type="hidden" name="rsvp_config" value="1">'.
        box('rsvp','Accept member RSVPs',!empty($options['enabled'])).
        input('capacity','Capacity per occurrence',(string)($options['capacity']??0),'number',6,false).
        '<small>Zero means unlimited. Only administrators see who is attending. Rescheduling leaves previous responses on the original date.</small></section>';
}

function attendEvent(int $id): string {
    $event=eventRecord($id);
    $uid=member();
    $date=field('date',10);
    ensure(!$event['hidden'] && eventMoment($date,'12:00',new DateTimeZone('UTC')),'Event unavailable.',404);
    $occurrence=null;
    foreach (eventSlots($event,$date,$date) as $slot) if ($slot['start']->format('Y-m-d')===$date) {$occurrence=$slot;break;}
    $rule=one('SELECT * FROM event_registration WHERE event=? AND enabled=1',[$id]);
    ensure($rule && $occurrence && $occurrence['end']->getTimestamp()>time(),'Registration has closed.',403);
    $stamp=$occurrence['start']->getTimestamp();
    $response=field('response',12);
    ensure(in_array($response,['cancel','going','interested'],true),'Choose an attendance option.');
    query('DELETE FROM event_responses WHERE event=? AND occurrence=? AND member=?',[$id,$stamp,$uid]);
    if ($response!=='cancel') {
        if ($response==='going' && $rule['capacity']) {
            $count=value("SELECT count(*) FROM event_responses WHERE event=? AND occurrence=? AND response='going'",[$id,$stamp]);
            ensure($count<$rule['capacity'],'All places have been reserved.',409);
        }
        add('event_responses',['event'=>$id,'occurrence'=>$stamp,'member'=>$uid,'response'=>$response,'updated'=>time()]);
    }
    $_SESSION['notice']='Attendance updated.';
    return '?p=events&id='.$id.'&date='.$date.'#attendance';
}

function attendancePanel(array $event): void {
    global $admin,$me;
    $id=$event['id'];
    $rule=one('SELECT * FROM event_registration WHERE event=? AND enabled=1',[$id]);
    if (!$rule || $event['hidden']) return;
    $stamp=$event['start']->getTimestamp();
    $n=value("SELECT count(*) FROM event_responses WHERE event=? AND occurrence=? AND response='going'",[$id,$stamp]);
    echo '<section id="attendance" class="card pad"><h2>Attendance</h2><p>'.number_format($n).' going'.
        ($rule['capacity']?' · '.number_format(max(0,$rule['capacity']-$n)).' places left':'').'</p>';
    if ($me && $event['end']->getTimestamp()>time()) {
        $current=value('SELECT response FROM event_responses WHERE event=? AND occurrence=? AND member=?',[$id,$stamp,$me['id']]);
        echo form('event-rsvp',$id,'row').'<input type="hidden" name="date" value="'.$event['start']->format('Y-m-d').'">'.
            '<select name="response" aria-label="Your attendance">'.options(['going'=>'Going','interested'=>'Interested','cancel'=>'Not attending'],$current?:'cancel').
            '</select><button class="primary">Update RSVP</button></form><small>Only administrators can see your name here.</small>';
    }
    if ($admin) {
        $page=min(100000,max(1,(int)param('attendees','1')));
        $start=($page-1)*50;
        $rows=rows('SELECT u.id,u.name,r.response FROM event_responses r JOIN users u ON u.id=r.member WHERE r.event=? AND r.occurrence=? ORDER BY r.updated,r.member LIMIT 51 OFFSET '.$start,[$id,$stamp]);
        echo '<details><summary>Attendee list</summary>';
        foreach (array_slice($rows,0,50) as $record) echo '<p>'.profileName((int)$record['id'],$record['name']).' · '.esc($record['response']).'</p>';
        echo '</details>';
        $url='?p=events&amp;id='.$id.'&amp;date='.$event['start']->format('Y-m-d').'&amp;attendees=';
        if ($page>1) echo '<a href="'.$url.($page-1).'#attendance">Previous attendees</a> ';
        if (count($rows)>50) echo '<a href="'.$url.($page+1).'#attendance">Next attendees</a>';
    }
    echo '</section>';
}
