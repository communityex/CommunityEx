<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function participationTests(string $dir): void {
    global $db;
    require_once __DIR__.'/Participation.php';
    $prior=$db??null;
    $root=$dir.'/participation';
    ensure(mkdir($root,0700),'Create fixture.');
    $saved=[];
    foreach (['CX_LOCAL_ONLY'=>'1','CX_DATA'=>$root,'CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off','CX_SECURITY_PROFILE'=>null] as $name=>$v) {
        $saved[$name]=getenv($name);
        putenv($v===null?$name:$name.'='.$v);
    }
    try {
        $db=connect(true);
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','First'=>'member','Second'=>'member'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'password'=>$hash,'joined'=>time(),'email'=>strtolower($name).'@example.test']);
        $fid=add('boards',['name'=>'Questions','access'=>'public']);
        $old=['choices'=>json_encode([1=>['question'=>'Historical poll','choice'=>[1=>'Blue',4=>'Green'],'votes'=>[1=>7,4=>11]]])];
        $tid=add('topics',['title'=>'Earlier result','author'=>1,'board'=>$fid,'created'=>1,'updated'=>1,'poll'=>json_encode($old)]);
        add('posts',['topic'=>$tid,'author'=>1,'created'=>1,'body'=>'A question']);
        $report=atomic(fn()=>stagePolls(),true);
        check($report['pending']===1 && $report['votes']===18 && !value('SELECT count(*) FROM topic_polls'),'poll preview and rollback');
        atomic(fn()=>stagePolls());
        check(atomic(fn()=>stagePolls())['existing']===1,'repeated staging keeps original');
        withServer($root,function(string $base) use($password,$fid,$tid) {
            $guest=new TestClient($base);
            $admin=workflowLogin($base,'owner@example.test',$password);
            $first=workflowLogin($base,'first@example.test',$password);
            $second=workflowLogin($base,'second@example.test',$password);
            $view='?p=topic&id='.$tid;
            check(!str_contains($guest->request($view),'Historical poll'),'pending history private');
            $admin->request('?p=polls');
            $first->request('?p=polls',null,403);
            $state=['id'=>$tid,'state'=>'closed','revision'=>1];
            $first->action('poll-state',$state,403);
            $admin->action('poll-state',['state'=>'open']+$state,422);
            $admin->action('poll-state',$state);
            $admin->action('poll-state',$state,409);
            check(str_contains($guest->request($view),'18 selections'),'anonymous totals preserved');
            $first->action('poll-vote',['id'=>$tid,'choices[0]'=>'0'],403);
            $data=['board'=>$fid,'title'=>'Team choice','body'=>'Cast a vote','poll_question'=>'Best color?','poll_choices'=>"Red\nBlue\nGreen"];
            $first->action('create',['poll_choices'=>"Blue\nblue"]+$data,422);
            $first->action('create',$data);
            $new=(int)value('SELECT max(id) FROM topics');
            check(value('SELECT count(*) FROM topics')===2,'invalid poll rolled back');
            $ballot=['id'=>$new,'choices[0]'=>'0'];
            $second->action('poll-vote',['choices[1]'=>'2']+$ballot,422);
            $second->action('poll-vote',['choices[0]'=>'9']+$ballot,422);
            $second->action('poll-vote',$ballot);
            $second->action('poll-vote',$ballot,409);
            check(value('SELECT sum(votes) FROM poll_counts')===1,'one vote per account including retries');
            query("UPDATE boards SET access='admin' WHERE id=?",[$fid]);
            $first->action('poll-vote',$ballot,404);
            $guest->request($view,null,404);
            $date=gmdate('Y-m-d',time()+86400*5);
            $event=['start_date'=>$date,'start_time'=>'11:00','end_time'=>'12:00','timezone'=>'UTC','recurrence'=>'weekly',
                'repeat_every'=>'1','title'=>'Workshop','body'=>'Presentation','access'=>'public','state'=>'published',
                'rsvp_config'=>'1','rsvp'=>'on','capacity'=>'1'];
            $admin->action('event',$event);
            $id=(int)value('SELECT max(id) FROM events');
            $rsvp=['id'=>$id,'date'=>$date,'response'=>'going'];
            $first->action('event-rsvp',$rsvp);
            $second->action('event-rsvp',['response'=>'interested']+$rsvp);
            $second->action('event-rsvp',$rsvp,409);
            check(value("SELECT count(*) FROM event_responses WHERE response='interested'")===1,'capacity rejection retained existing attendance');
            $eventPage='?p=events&id='.$id.'&date='.$date;
            check(!str_contains($guest->request($eventPage),'Attendee list') && str_contains($admin->request($eventPage),'Attendee list'),'RSVP details are private');
            $second->action('event-rsvp',['date'=>gmdate('Y-m-d',strtotime($date.' UTC')+7*86400)]+$rsvp);
            check(value("SELECT count(*) FROM event_responses WHERE response='going'")===2,'capacity is per occurrence');
            $first->action('event-rsvp',['response'=>'cancel']+$rsvp);
            $second->action('event-rsvp',$rsvp);
            $admin->action('event',['id'=>$id,'access'=>'admin','revision'=>1]+$event);
            $first->action('event-rsvp',$rsvp,404);
        });
        verifyDatabase();
    } finally {
        $db=$prior;
        foreach ($saved as $name=>$v) putenv($v===false?$name:$name.'='.$v);
    }
    echo "Poll import, historical privacy, voting, capacity and recurring attendance checks passed.\n";
}
