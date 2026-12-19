<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Courses.php';

function courseTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $site=$dir.'/courses-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true),'Cannot initialize learning fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_CAPTCHA_MODE'=>'off',
        'CX_CHALLENGE_LOGIN'=>null,'CX_UPLOADS'=>null,'CX_DOWNLOADS'=>null,'CX_SCREENSHOTS'=>null,'CX_ATTACHMENT_DIR'=>null] as $key=>$value) {
        $restore[$key]=getenv($key);
        putenv($value===null?$key:$key.'='.$value);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        configure('title','Learning fixture');
        $password=bin2hex(random_bytes(18));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Pupil'=>'member','Reader'=>'member','Helper'=>'moderator'] as $name=>$role) {
            add('users',['name'=>$name,'role'=>$role,'email'=>strtolower($name).'@example.test',
                'password'=>$hash,'joined'=>time()]);
        }
        add('teams',['name'=>'Study group']);
        add('membership',['user'=>2,'team'=>1]);
        withServer($site,static function(string $origin) use ($password): void {
            $login=static function(string $name) use ($origin,$password): TestClient {
                $client=new TestClient($origin);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request('?p=courses');
                return $client;
            };
            $owner=$login('owner');
            $student=$login('pupil');
            $reader=$login('reader');
            $helper=$login('helper');
            $guest=new TestClient($origin);
            $course=['title'=>'Shapes & colors','summary'=>'A <friendly> introduction.','status'=>'draft','access'=>'public'];
            $revision=static fn(): int => (int)value('SELECT revision FROM courses WHERE id=1');
            $save=static function(TestClient $client,string $action,array $params=[],int $expected=303) use ($revision): void {
                $client->action('course-'.$action,$params+['id'=>1,'revision'=>$revision()],$expected);
            };
            $adminPage='?p=course-admin&id=1';
            $details='?p=course&id=1';
            $lessonUrl='?p=lesson&id=1';
            $certificate='?p=course-certificate&id=1';
            foreach ([$guest,$student,$helper] as $client) $client->request('?p=course-admin',null,403);
            $student->action('course-save',$course,403);
            $helper->action('course-save',$course,403);
            $owner->request('',['action'=>'course-save']+$course,403);
            $owner->action('course-save',['status'=>'published']+$course,422);
            $owner->action('course-save',$course);
            check($owner->location===$adminPage && $revision()===1,'Admin creates a private draft');
            check(str_contains($owner->request($adminPage),'Add module'),'Draft editor opens the curriculum');
            $student->request($details,null,404);
            check(!str_contains($guest->request('?p=courses'),'Shapes &amp; colors'),'Draft is absent from guest directory');
            $save($owner,'save',['status'=>'published']+$course,422);
            $save($owner,'save',['access'=>'groups','team'=>999]+$course,422);
            $save($owner,'module',['module'=>0,'title'=>'First steps','position'=>10,'enabled'=>'on']);
            $save($owner,'module',['module'=>0,'title'=>'Private practice','position'=>5]);
            $save($owner,'module',['module'=>1,'revision'=>1,'title'=>'Stale edit','position'=>1],409);
            $editor=$owner->request($adminPage.'&part=lesson&module=1');
            check(str_contains($editor,'data-composer') && !str_contains($editor,'name="attachment[]"'),'Lesson uses the rich editor without attachments');
            $first=['module'=>1,'lesson'=>0,'title'=>'The square','body'=>"## Shapes\n**Four** sides. <diagram>",'position'=>10,'pass_mark'=>80,'enabled'=>'on'];
            $save($owner,'lesson',$first);
            $save($owner,'lesson',['title'=>'The circle','body'=>'A round shape.','position'=>20]+$first);
            $save($owner,'lesson',['module'=>2,'title'=>'Secret material','body'=>'Hidden exercise.']+$first);
            $quiz=['lesson'=>1,'question'=>0,'prompt'=>'How many sides does a square have?',
                'answer1'=>'Three','answer2'=>'Four','correct'=>2,'position'=>10,'enabled'=>'on'];
            $save($owner,'question',['correct'=>3]+$quiz,422);
            $save($owner,'question',['answer2'=>'Three']+$quiz,422);
            $save($owner,'question',$quiz);
            check(str_contains($owner->request($adminPage.'&lesson=1'),'How many sides') &&
                str_contains($owner->request($adminPage.'&part=question&lesson=1&question=1'),'name="correct"'),
                'Administrators can manage quiz questions');
            $save($owner,'question',['lesson'=>2,'question'=>1]+$quiz,404);
            $save($owner,'save',['status'=>'published']+$course);
            $save($owner,'lesson',['lesson'=>1]+$first,403);
            $public=$guest->request($details);
            check(str_contains($public,'A &lt;friendly&gt; introduction.') && str_contains($public,'Sign in to enroll') &&
                !str_contains($public,'Secret material') && !str_contains($public,'How many sides'),'Public outline excludes private material and quiz');
            $guest->request($lessonUrl,null,403);
            $reader->request($lessonUrl,null,403);
            $reader->request($certificate,null,403);
            $save($reader,'complete',['lesson'=>2],403);
            $save($student,'enroll');
            $save($student,'enroll');
            check(value('SELECT count(*) FROM course_enrollments')===1 &&
                str_contains($student->request('?p=courses&filter=mine'),'Shapes &amp; colors') &&
                !str_contains($reader->request('?p=courses&filter=mine'),'Shapes &amp; colors'),'Enrollment is idempotent and private');
            $student->request('?p=lesson&id=3',null,404);
            $save($student,'complete',['lesson'=>3],404);
            $student->request($certificate,null,403);
            $content=$student->request($lessonUrl);
            check(str_contains($content,'<strong>Four</strong>') && str_contains($content,'&lt;diagram&gt;') &&
                str_contains($content,'name="q_1"') && !str_contains($content,'name="correct"') &&
                !str_contains($content,'value="2" selected'),'Safe lesson HTML and no quiz key in learner markup');
            $save($student,'complete',['lesson'=>1],422);
            $save($student,'complete',['lesson'=>1,'q_1'=>7],422);
            $save($student,'complete',['lesson'=>1,'q_1'=>1,'score'=>100]);
            check(value('SELECT score FROM course_progress WHERE learner=2 AND lesson=1')===0 &&
                str_contains($student->request($lessonUrl),'Last score 0%'),'Only the server calculates the score');
            $save($student,'complete',['lesson'=>1,'q_1'=>2]);
            check(value('SELECT attempts FROM course_progress WHERE learner=2 AND lesson=1')===2,'Successful retry records aggregate progress');
            $save($student,'complete',['lesson'=>1,'q_1'=>1],409);
            $student->request($certificate,null,403);
            $save($student,'complete',['lesson'=>2]);
            $award=$student->request($certificate);
            check(str_contains($award,'Certificate of completion') && str_contains($award,'<h2>Pupil</h2>') &&
                str_contains($award,'Shapes &amp; colors'),'Private certificate for all currently required lessons');
            $save($reader,'enroll');
            $reader->request($certificate.'&learner=2',null,403);
            check(str_contains($reader->request($details),'0 of 2 lessons complete'),'Learner records are independent');

            // Access changes apply immediately, even if a learner has already passed.
            $save($owner,'save',['access'=>'groups','team'=>1,'status'=>'published']+$course);
            $reader->request($details,null,404);
            $reader->request($lessonUrl,null,404);
            $student->request($certificate);
            query('DELETE FROM membership WHERE user=2');
            $student->request($certificate,null,404);
            $save($student,'complete',['lesson'=>1],404);
            $save($owner,'save',['status'=>'archived']+$course);
            $student->request($details,null,404);
            $owner->request($details);
            $save($owner,'save',$course);
            $old=$revision();
            $save($owner,'lesson',['lesson'=>1,'body'=>'Revised learning material.']+$first);
            $save($owner,'save',['status'=>'published','access'=>'members']+$course);
            $guest->request($details,null,404);
            $student->request($certificate,null,403);
            check(str_contains($student->request($details),'1 of 2 lessons complete'),'Changed lesson requires a new pass without resetting unrelated progress');
            $save($student,'complete',['lesson'=>1,'q_1'=>2,'revision'=>$old],409);
            $save($student,'complete',['lesson'=>1,'q_1'=>2]);
            $student->request($certificate);
            $save($owner,'save',$course);
            $save($owner,'question',['question'=>1,'answer1'=>'Four','answer2'=>'Three','correct'=>1]+$quiz);
            $save($owner,'save',['status'=>'published']+$course);
            $student->request($certificate,null,403);
            $save($student,'complete',['lesson'=>1,'q_1'=>1]);
            $student->request($certificate);
            $save($owner,'save',['access'=>'admin','status'=>'published']+$course);
            $student->request($details,null,404);
            $helper->request($details,null,404);
            $owner->request($details);
        });
        verifyDatabase();
        echo "Course publishing, enrollment, quiz grading and certificate checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($restore as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-courses-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create course test directory.');
    try {
        courseTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
