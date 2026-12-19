<?php
declare(strict_types=1);

// The same visibility rule covers navigation, the catalogue and direct URLs.
// Enrollment never overrides an audience change or an unpublished course.
function courseScope(): string {
    global $admin,$me;
    if ($admin) return '1';
    $uid=(int)($me['id']??0);
    if (!$uid) return "c.status='published' AND c.access='public'";
    return "c.status='published' AND (c.access IN ('public','members') OR
        (c.access='groups' AND EXISTS (SELECT 1 FROM membership WHERE user=$uid AND team=c.team)))";
}

function courseDirectoryVisible(): bool {
    global $admin;
    return $admin || (bool)value('SELECT 1 FROM courses c WHERE '.courseScope().' LIMIT 1');
}

function courseRecord(int $id): array {
    $record=one('SELECT c.* FROM courses c WHERE c.id=? AND '.courseScope(),[$id]);
    ensure($record,'Course not found.',404);
    return $record;
}

function courseEnrolled(int $id): bool {
    global $me;
    return $me && (bool)value('SELECT 1 FROM course_enrollments WHERE course=? AND learner=?',[$id,$me['id']]);
}

function courseOutline(int $id): array {
    global $me;
    return rows('SELECT m.id section,m.title module_title,l.id,l.title,l.version,l.pass_mark,
        (SELECT count(*) FROM course_questions q WHERE q.lesson=l.id AND q.enabled=1) quiz,
        p.attempts,p.score,p.completed FROM course_modules m JOIN course_lessons l ON l.module=m.id
        LEFT JOIN course_progress p ON p.lesson=l.id AND p.version=l.version AND p.learner=?
        WHERE m.course=? AND m.enabled=1 AND l.enabled=1 ORDER BY m.position,m.id,l.position,l.id',
        [$me['id']??0,$id]);
}

function courseNumber(string $key,int $min=0,int $max=2147483647): int {
    $raw=field($key,10);
    ensure(ctype_digit($raw) && (int)$raw>=$min && (int)$raw<=$max,'Choose a valid '.$key.'.');
    return (int)$raw;
}

function courseRevision(array $course): void {
    ensure(field('revision',12,false)===(string)$course['revision'],'This course changed. Reload and try again.',409);
}

// Called inside the standard CSRF-protected write transaction.
function courseAction(string $action,int $id): string {
    global $admin;
    $uid=member();
    if (in_array($action,['course-enroll','course-complete'],true)) {
        $course=courseRecord($id);
        ensure($course['status']==='published','This course is not open.',403);
        courseRevision($course);
        if ($action==='course-enroll') {
            query('INSERT INTO course_enrollments(course,learner,joined) VALUES(?,?,?) ON CONFLICT DO NOTHING',[$id,$uid,time()]);
            $_SESSION['notice']='You are enrolled.';
            return '?p=course&id='.$id;
        }
        ensure(courseEnrolled($id),'Enroll before completing a lesson.',403);
        return courseGrade($id,$uid);
    }
    ensure($admin,'Administrator access required.',403);
    $course=$id?courseRecord($id):null;
    if ($course) courseRevision($course);
    if ($action==='course-save') {
        $title=field('title',150);
        $summary=field('summary',2000,false);
        $access=field('access',12);
        $status=field('status',12);
        ensure(in_array($access,['public','members','groups','admin'],true),'Choose an audience.');
        ensure(in_array($status,['draft','published','archived'],true),'Choose a course status.');
        $team=$access==='groups'?courseNumber('team',1):null;
        if ($team) ensure(value('SELECT 1 FROM teams WHERE id=?',[$team]),'Choose a group.');
        if (!$course) {
            ensure($status==='draft','Create a draft before publishing.');
            $id=add('courses',compact('title','summary','access','team','status')+['author'=>$uid,'created'=>time(),'updated'=>time()]);
        } else {
            if ($status==='published') ensure(courseOutline($id),'Add at least one enabled lesson in an enabled module before publishing.');
            query('UPDATE courses SET title=?,summary=?,access=?,team=?,status=?,updated=?,revision=revision+1 WHERE id=?',
                [$title,$summary,$access,$team,$status,time(),$id]);
        }
        audit($uid,"Saved course #$id ($status, $access)");
        $_SESSION['notice']='Course saved.';
        return '?p=course-admin&id='.$id;
    }
    ensure($course && $course['status']==='draft','Return this course to draft before editing its lessons.',403);
    $position=courseNumber('position',0,9999);
    $enabled=(int)!empty($_POST['enabled']);
    $next='?p=course-admin&id='.$id;
    switch ($action) {
        case 'course-module':
            $module=courseNumber('module');
            $title=field('title',150);
            if ($module) {
                ensure(value('SELECT 1 FROM course_modules WHERE id=? AND course=?',[$module,$id]),'Module not found.',404);
                query('UPDATE course_modules SET title=?,position=?,enabled=? WHERE id=?',[$title,$position,$enabled,$module]);
            } else {
                $module=add('course_modules',compact('title','position','enabled')+['course'=>$id]);
            }
            $next.='#module-'.$module;
            break;
        case 'course-lesson':
            $module=courseNumber('module',1);
            $lesson=courseNumber('lesson');
            $title=field('title',150);
            $body=field('body',50000);
            $pass=courseNumber('pass_mark',1,100);
            ensure(value('SELECT 1 FROM course_modules WHERE id=? AND course=?',[$module,$id]),'Module not found.',404);
            if ($lesson) {
                $prior=courseLessonRecord($id,$lesson);
                $changed=(int)($prior['body']!==$body || $prior['pass_mark']!==$pass);
                query('UPDATE course_lessons SET module=?,title=?,body=?,pass_mark=?,position=?,enabled=?,version=version+? WHERE id=?',
                    [$module,$title,$body,$pass,$position,$enabled,$changed,$lesson]);
            } else {
                $lesson=add('course_lessons',compact('module','title','body','position','enabled')+['pass_mark'=>$pass]);
            }
            $next.='&lesson='.$lesson.'#questions';
            break;
        case 'course-question':
            $lesson=courseNumber('lesson',1);
            courseLessonRecord($id,$lesson);
            $question=courseNumber('question');
            $prompt=field('prompt',500);
            $answers=[];
            for ($i=1;$i<=4;$i++) {
                $answer=field('answer'.$i,240,$i<=2);
                if ($answer==='') continue;
                ensure(count($answers)===$i-1 && !in_array($answer,$answers,true),'Use distinct choices without gaps.');
                $answers[]=$answer;
            }
            $choices=json_encode($answers,JSON_THROW_ON_ERROR);
            $correct=courseNumber('correct',1,count($answers));
            if ($question) {
                $prior=one('SELECT * FROM course_questions WHERE id=? AND lesson=?',[$question,$lesson]);
                ensure($prior,'Question not found.',404);
                query('UPDATE course_questions SET prompt=?,choices=?,correct=?,position=?,enabled=? WHERE id=?',
                    [$prompt,$choices,$correct,$position,$enabled,$question]);
                $changed=$prior['enabled']!==$enabled || ($enabled && ($prior['prompt']!==$prompt ||
                    $prior['choices']!==$choices || $prior['correct']!==$correct));
            } else {
                add('course_questions',compact('lesson','prompt','choices','correct','position','enabled'));
                $changed=$enabled;
            }
            ensure(value('SELECT count(*) FROM course_questions WHERE lesson=? AND enabled=1',[$lesson])<=40,
                'Use up to 40 enabled questions per lesson.');
            if ($changed) query('UPDATE course_lessons SET version=version+1 WHERE id=?',[$lesson]);
            $next.='&lesson='.$lesson.'#questions';
            break;
        default: throw new Problem('Unknown course action.',400);
    }
    query('UPDATE courses SET revision=revision+1,updated=? WHERE id=?',[time(),$id]);
    audit($uid,"$action on course #$id");
    $_SESSION['notice']='Course outline saved.';
    return $next;
}

function courseLessonRecord(int $course,int $lesson): array {
    $row=one('SELECT l.* FROM course_lessons l JOIN course_modules m ON m.id=l.module WHERE m.course=? AND l.id=?',[$course,$lesson]);
    ensure($row,'Lesson not found.',404);
    return $row;
}

function courseGrade(int $id,int $uid): string {
    $lesson=courseNumber('lesson',1);
    $outline=array_column(courseOutline($id),null,'id');
    $item=$outline[$lesson]??null;
    ensure($item,'Lesson not found.',404);
    ensure(!$item['completed'],'This lesson is already complete.',409);
    // The answer key is used only here and on the administrator's edit screen.
    $questions=rows('SELECT id,choices,correct FROM course_questions WHERE lesson=? AND enabled=1',[$lesson]);
    $hits=0;
    foreach ($questions as $q) {
        $choices=json_decode($q['choices'],true,8,JSON_THROW_ON_ERROR);
        $key='q_'.$q['id'];
        ensure(isset($_POST[$key]),'Answer every question before submitting.');
        if (courseNumber($key,1,count($choices))===$q['correct']) $hits++;
    }
    $score=$questions?intdiv(100*$hits,count($questions)):100;
    $completed=$score>=$item['pass_mark']?time():null;
    query('INSERT INTO course_progress(learner,lesson,version,attempts,score,completed,updated) VALUES(?,?,?,1,?,?,?)
        ON CONFLICT(learner,lesson,version) DO UPDATE SET attempts=attempts+1,score=excluded.score,
        completed=excluded.completed,updated=excluded.updated',[$uid,$lesson,$item['version'],$score,$completed,time()]);
    if (!$completed) {
        $_SESSION['notice']="Score $score%. Review the lesson and try again.";
        return '?p=lesson&id='.$lesson;
    }
    $_SESSION['notice']=$questions?"Quiz passed with $score%. Lesson complete.":'Lesson complete.';
    return '?p=course&id='.$id;
}

function courseForm(string $action,?array $course,string $class='stack'): string {
    return form($action,(int)($course['id']??0),$class).
        '<input type="hidden" name="revision" value="'.(int)($course['revision']??0).'">';
}

function coursePage(string $route,int $id): void {
    switch ($route) {
        case 'course-admin': courseAdminPage($id);break;
        case 'course': courseOverview(courseRecord($id));break;
        case 'lesson': courseLessonPage($id);break;
        case 'course-certificate': courseCertificate($id);break;
        case 'courses': courseDirectory();break;
        default: throw new Problem('Course not found.',404);
    }
}

function courseDirectory(): void {
    global $admin,$me,$offset;
    $mine=param('filter')==='mine';
    if ($mine) member();
    $uid=(int)($me['id']??0);
    $where=courseScope().($mine?' AND e.learner IS NOT NULL':'');
    $source=" FROM courses c LEFT JOIN course_enrollments e ON e.course=c.id AND e.learner=$uid WHERE $where";
    $count=(int)value('SELECT count(*)'.$source);
    $pages=pageCount($count,12);
    $items=rows('SELECT c.id,c.title,c.summary,c.status,e.joined,
        (SELECT count(*) FROM course_modules m JOIN course_lessons l ON l.module=m.id
            WHERE m.course=c.id AND m.enabled=1 AND l.enabled=1) lessons'.$source.
        ' ORDER BY c.updated DESC,c.id DESC LIMIT 12 OFFSET ?',[$offset]);
    $actions=$me?'<a class="btn soft" href="?p=courses'.($mine?'':'&amp;filter=mine').'">'.($mine?cxHtml('All courses'):cxHtml('My courses')).'</a>':'';
    if ($admin) $actions.='<a class="btn primary" href="?p=course-admin">'.icon('plus').'New course</a>';
    titleBar($mine?cxText('My courses'):cxText('Courses'),$actions);
    if (!$items) {
        echo '<p class="card pad">'.($mine?cxHtml('You haven’t enrolled in any available courses yet.'):cxHtml('No courses are available yet.')).'</p>';
        return;
    }
    echo '<div class="stack">';
    foreach ($items as $item) {
        $id=(int)$item['id'];
        ?>
        <article class="card pad">
            <div class="row"><?=icon('book',23)?><h2 class="grow"><a href="?p=course&amp;id=<?=$id?>"><?=esc($item['title'])?></a></h2></div>
            <?php if ($item['summary']!==''):?><p><?=nl2br(esc($item['summary']))?></p><?php endif;?>
            <div class="tools postbar">
                <div class="grow"><?=$item['lessons']?> <?=cxHtml($item['lessons']===1?'lesson':'lessons')?>
                    <?php if ($admin):?><span class="badge"><?=ucfirst($item['status'])?></span><?php endif;?>
                    <?php if ($item['joined']):?><span class="badge"><?=cxHtml('Enrolled')?></span><?php endif;?>
                </div>
                <?php if ($admin):?><a class="btn soft" href="?p=course-admin&amp;id=<?=$id?>"><?=cxHtml('Manage')?></a><?php endif;?>
                <a class="btn primary" href="?p=course&amp;id=<?=$id?>"><?=cxHtml('View course')?> <?=icon('next',16)?></a>
            </div>
        </article>
        <?php
    }
    echo '</div>';
    pagination($pages);
}

function courseOverview(array $course): void {
    global $admin,$me;
    $id=(int)$course['id'];
    $enrolled=courseEnrolled($id);
    $lessons=courseOutline($id);
    $done=count(array_filter(array_column($lessons,'completed')));
    $total=count($lessons);
    $actions='<a class="btn soft" href="?p=courses">'.cxHtml('All courses').'</a>';
    if ($admin) $actions.='<a class="btn primary" href="?p=course-admin&amp;id='.$id.'">Manage course</a>';
    titleBar($course['title'],$actions);
    echo '<div class="stack"><section class="card pad">';
    echo '<h2>'.cxHtml('Course overview').'</h2>';
    if ($course['summary']!=='') echo '<p>'.nl2br(esc($course['summary'])).'</p>';
    if ($course['status']!=='published') {
        echo '<p class="notice">'.ucfirst($course['status']).' · Administrator preview. Enrollment and grading are paused.</p>';
    } elseif (!$me) {
        echo '<a class="btn primary" href="?p=login">'.cxHtml('Sign in to enroll').'</a>';
    } elseif (!$enrolled) {
        echo courseForm('course-enroll',$course,'inline').'<button class="primary">'.cxHtml('Enroll in course').'</button></form>';
    } elseif ($total) {
        echo '<div class="tools"><progress value="'.$done.'" max="'.$total.'" aria-label="'.cxHtml('Lesson progress').'"></progress>';
        echo '<span class="grow">'.cxHtml('{done} of {total} lessons complete',['done'=>$done,'total'=>$total]).'</span>';
        if ($done===$total) {
            echo '<a class="btn primary" href="?p=course-certificate&amp;id='.$id.'">'.cxHtml('View certificate').'</a>';
        } else {
            foreach ($lessons as $lesson) if (!$lesson['completed']) {
                echo '<a class="btn primary" href="?p=lesson&amp;id='.$lesson['id'].'">'.($done?cxHtml('Continue learning'):cxHtml('Start learning')).'</a>';
                break;
            }
        }
        echo '</div>';
    }
    echo '</section>';
    $section=null;
    foreach ($lessons as $lesson) {
        if ($section!==$lesson['section']) {
            if ($section!==null) echo '</section>';
            $section=$lesson['section'];
            echo '<section class="card list"><div class="line"><h2>'.esc($lesson['module_title']).'</h2></div>';
        }
        $title=esc($lesson['title']);
        if ($enrolled || $admin) $title='<a class="more" href="?p=lesson&amp;id='.$lesson['id'].'">'.$title.'</a>';
        echo '<div class="line tools"><span class="grow subject">'.$title.'</span>';
        if ($lesson['quiz']) echo '<span class="muted">Quiz · '.$lesson['pass_mark'].'% to pass</span>';
        if ($lesson['completed']) echo '<span class="badge">'.cxHtml('Complete').'</span>';
        elseif ($lesson['attempts']) echo '<span class="badge">'.cxHtml('In progress').'</span>';
        echo '</div>';
    }
    if ($section!==null) echo '</section>';
    echo '</div>';
}

function courseLessonPage(int $id): void {
    global $admin;
    $lesson=one('SELECT l.id,l.title,l.body,l.pass_mark,m.course,m.title module_title FROM course_lessons l
        JOIN course_modules m ON m.id=l.module JOIN courses c ON c.id=m.course
        WHERE l.id=? AND l.enabled=1 AND m.enabled=1 AND '.courseScope(),[$id]);
    ensure($lesson,'Lesson not found.',404);
    $course=courseRecord($lesson['course']);
    $enrolled=courseEnrolled($course['id']);
    ensure($enrolled || $admin,'Enroll to view this lesson.',403);
    $outline=courseOutline($course['id']);
    $index=array_search($id,array_column($outline,'id'),true);
    ensure($index!==false,'Lesson not found.',404);
    $progress=$outline[$index];
    $questions=rows('SELECT id,prompt,choices FROM course_questions WHERE lesson=? AND enabled=1 ORDER BY position,id',[$id]);
    echo '<p><a class="more" href="?p=course&amp;id='.$course['id'].'">'.esc($course['title']).'</a> · '.esc($lesson['module_title']).'</p>';
    titleBar($lesson['title'],'<span class="muted">Lesson '.($index+1).' of '.count($outline).'</span>');
    echo '<div class="stack"><article class="card pad"><div class="body">'.bodyHtml($lesson['body']).'</div></article>';
    echo '<section class="card pad">';
    if ($progress['completed']) {
        echo '<h2>'.cxHtml('Lesson complete').'</h2>';
        if ($questions) echo '<p>Quiz score '.$progress['score'].'% · '.$progress['attempts'].' attempts</p>';
    } elseif (!$enrolled || $course['status']!=='published') {
        echo '<p class="muted">Preview only. Grading is available to enrolled learners on published courses.</p>';
    } else {
        echo courseForm('course-complete',$course).'<input type="hidden" name="lesson" value="'.$id.'">';
        if ($questions) {
            echo '<h2>'.cxHtml('Lesson quiz').'</h2><p>Answer every question. You need '.$lesson['pass_mark'].'% to pass. You can retry the quiz.</p>';
            if ($progress['attempts']) echo '<p class="muted">Last score '.$progress['score'].'% · Attempts '.$progress['attempts'].'</p>';
            foreach ($questions as $i=>$q) {
                $choices=json_decode($q['choices'],true,8,JSON_THROW_ON_ERROR);
                echo '<section><strong id="question-'.$q['id'].'">'.($i+1).'. '.esc($q['prompt']).'</strong><ol>';
                $numbers=[''=>'Select an answer'];
                foreach ($choices as $n=>$choice) {
                    echo '<li>'.esc($choice).'</li>';
                    $numbers[$n+1]='Answer '.($n+1);
                }
                echo '</ol><select aria-labelledby="question-'.$q['id'].'" name="q_'.$q['id'].'" required>'.options($numbers,'').'</select></section>';
            }
        }
        echo '<button class="primary">'.($questions?cxHtml('Submit quiz'):cxHtml('Mark lesson complete')).'</button></form>';
    }
    echo '</section><nav class="tools" aria-label="Course lessons">';
    if ($index>0) echo '<a class="btn soft" href="?p=lesson&amp;id='.$outline[$index-1]['id'].'">'.cxHtml('Previous lesson').'</a>';
    echo '<a class="btn soft" href="?p=course&amp;id='.$course['id'].'">'.cxHtml('Course overview').'</a>';
    if (isset($outline[$index+1])) echo '<a class="btn soft" href="?p=lesson&amp;id='.$outline[$index+1]['id'].'">'.cxHtml('Next lesson').'</a>';
    echo '</nav></div>';
}

function courseCertificate(int $id): void {
    global $me,$site;
    member();
    $course=courseRecord($id);
    ensure($course['status']==='published' && courseEnrolled($id),'Certificate unavailable.',403);
    $dates=array_column(courseOutline($id),'completed');
    ensure($dates && !in_array(null,$dates,true),'Complete all current lessons to view your certificate.',403);
    ?>
    <article class="card pad stack course-certificate">
        <div class="row"><?=icon('book',28)?><strong><?=esc($site)?></strong></div>
        <h1><?=cxHtml('Certificate of completion')?></h1>
        <p>This certifies that</p>
        <h2><?=esc($me['name'])?></h2>
        <p>completed all <?=count($dates)?> required <?=count($dates)===1?'lesson':'lessons'?> in</p>
        <h2><?=esc($course['title'])?></h2>
        <p>Completed on <?=esc(siteDate('F j, Y',max($dates)))?></p>
    </article>
    <p class="course-print-hint">Use your browser’s Print command to print or save a PDF. <a class="more" href="?p=course&amp;id=<?=$id?>"><?=cxHtml('Back to course')?></a></p>
    <?php
}

function courseOrderFields(?array $item): string {
    return '<label>Order (lower numbers first)<input name="position" type="number" min="0" max="9999" required value="'.
        (int)($item['position']??10).'"></label>'.box('enabled','Include in the published course',(bool)($item['enabled']??true));
}

function courseAdminPage(int $id): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $course=$id?courseRecord($id):null;
    $back='?p=course-admin&amp;id='.$id;
    $part=param('part',param('lesson')!==''?'lesson':'');
    if ($part!=='') {
        ensure($course && $course['status']==='draft','Editing is available in draft mode.',403);
        titleBar($course['title'],'<a class="btn soft" href="'.$back.'">Course outline</a>');
        courseCurriculumEditor($course,$part);
        return;
    }
    $actions='<a class="btn soft" href="?p=courses">All courses</a>';
    if ($course) $actions.='<a class="btn soft" href="?p=course&amp;id='.$id.'">View course</a>';
    titleBar($course?'Manage course':'New course',$actions);
    $teams=array_column(rows('SELECT id,name FROM teams ORDER BY name'),'name','id');
    $statuses=['draft'=>'Draft'];
    if ($course) $statuses+=['published'=>'Published','archived'=>'Archived'];
    ?>
    <div class="stack">
        <section class="card pad">
            <h2>Course details</h2>
            <?=courseForm('course-save',$course)?>
            <?=input('title','Course title',$course['title']??'','text',150)?>
            <label>Course summary<textarea name="summary" rows="3" maxlength="2000"><?=esc($course['summary']??'')?></textarea></label>
            <label>Audience<select name="access"><?=options(['members'=>'Members','public'=>'Public outline','groups'=>'One member group','admin'=>'Administrators'],$course['access']??'members')?></select></label>
            <label>Group (only for a group course)<select name="team"><?=options([''=>'Choose a group']+$teams,$course['team']??'')?></select></label>
            <label>Status<select name="status"><?=options($statuses,$course['status']??'draft')?></select></label>
            <p class="muted">All lessons require enrollment. Draft and archived courses are visible only to administrators. Return to draft to edit course material.</p>
            <button class="primary"><?=$id?'Save course':'Create draft'?></button>
            </form>
        </section>
        <?php if ($course):
            $editable=$course['status']==='draft';
            $modules=rows('SELECT * FROM course_modules WHERE course=? ORDER BY position,id',[$id]);
            $lessons=[];
            foreach (rows('SELECT l.id,l.title,l.enabled,l.module,
                (SELECT count(*) FROM course_questions q WHERE q.lesson=l.id AND q.enabled=1) quiz
                FROM course_lessons l JOIN course_modules m ON m.id=l.module WHERE m.course=? ORDER BY l.position,l.id',[$id]) as $row) {
                $lessons[$row['module']][]=$row;
            }
            ?>
            <div class="tools">
                <h2 class="grow">Course outline</h2>
                <span class="muted"><?=(int)value('SELECT count(*) FROM course_enrollments WHERE course=?',[$id])?> enrolled</span>
                <?php if ($editable):?><a class="btn primary" href="<?=$back?>&amp;part=module"><?=icon('plus',16)?>Add module</a><?php endif;?>
            </div>
            <?php if (!$modules):?><div class="notice">Add a module, then add its lessons and optional quizzes.</div><?php endif;?>
            <?php foreach ($modules as $module): $mid=(int)$module['id'];?>
                <section class="card list" id="module-<?=$mid?>">
                    <div class="tools line">
                        <h2 class="grow"><?=esc($module['title'])?><?=$module['enabled']?'':' <span class="badge">Hidden</span>'?></h2>
                        <?php if ($editable):?>
                            <a class="btn soft" href="<?=$back?>&amp;part=module&amp;module=<?=$mid?>">Edit module</a>
                            <a class="btn soft" href="<?=$back?>&amp;part=lesson&amp;module=<?=$mid?>">Add lesson</a>
                        <?php endif;?>
                    </div>
                    <?php foreach ($lessons[$mid]??[] as $lesson):?>
                        <div class="line tools">
                            <strong class="grow"><?=esc($lesson['title'])?><?=$lesson['enabled']?'':' <span class="badge">Hidden</span>'?></strong>
                            <span class="muted"><?=$lesson['quiz']?> quiz questions</span>
                            <?php if ($editable):?><a class="btn soft" href="<?=$back?>&amp;lesson=<?=$lesson['id']?>">Lesson and quiz</a><?php endif;?>
                        </div>
                    <?php endforeach;?>
                </section>
            <?php endforeach;?>
        <?php endif;?>
    </div>
    <?php
}

function courseCurriculumEditor(array $course,string $part): void {
    $id=(int)$course['id'];
    $back='?p=course-admin&amp;id='.$id;
    $module=(int)param('module','0');
    $lesson=(int)param('lesson','0');
    $question=(int)param('question','0');
    $record=$lesson?courseLessonRecord($id,$lesson):null;
    echo '<div class="stack">';
    if ($part==='module') {
        $row=$module?one('SELECT * FROM course_modules WHERE id=? AND course=?',[$module,$id]):null;
        ensure(!$module || $row,'Module not found.',404);
        echo '<section class="card pad"><h2>'.($module?'Edit module':'New module').'</h2>'.courseForm('course-module',$course);
        echo '<input type="hidden" name="module" value="'.$module.'">'.input('title','Module title',$row['title']??'','text',150);
        echo courseOrderFields($row).'<button class="primary">Save module</button></form></section>';
    } elseif ($part==='lesson') {
        $modules=array_column(rows('SELECT id,title FROM course_modules WHERE course=? ORDER BY position,id',[$id]),'title','id');
        $module=$record['module']??$module;
        ensure(isset($modules[$module]),'Module not found.',404);
        ?>
        <section class="card pad">
            <h2><?=$lesson?'Edit lesson':'New lesson'?></h2>
            <?=courseForm('course-lesson',$course)?>
            <input type="hidden" name="lesson" value="<?=$lesson?>">
            <label>Module<select name="module"><?=options($modules,$module)?></select></label>
            <?=input('title','Lesson title',$record['title']??'','text',150)?>
            <?=courseOrderFields($record)?>
            <label>Quiz passing score (%)<input type="number" name="pass_mark" value="<?=(int)($record['pass_mark']??80)?>" min="1" max="100" required></label>
            <p class="muted">Editing the material, passing score or active questions requires learners to complete this lesson again.</p>
            <strong>Lesson content</strong>
            <?php editor('Save lesson',$record['body']??'',false);?>
        </section>
        <section class="card pad" id="questions">
            <h2>Lesson quiz</h2>
            <?php if (!$record):?>
                <p>Save the lesson to add questions.</p>
            <?php else:
                $url=$back.'&amp;part=question&amp;lesson='.$lesson;
                $questions=rows('SELECT id,prompt,enabled FROM course_questions WHERE lesson=? ORDER BY position,id',[$lesson]);?>
                <p class="muted">A lesson without enabled questions can be marked complete by the learner. Save your lesson changes before opening a question.</p>
                <?php foreach ($questions as $q):?>
                    <div class="tools line">
                        <span class="grow"><?=esc($q['prompt'])?><?=$q['enabled']?'':' <span class="badge">Hidden</span>'?></span>
                        <a class="btn soft" href="<?=$url?>&amp;question=<?=$q['id']?>">Edit question</a>
                    </div>
                <?php endforeach;?>
                <a class="btn primary" href="<?=$url?>">Add question</a>
            <?php endif;?>
        </section>
        <?php
    } elseif ($part==='question') {
        ensure($record,'Lesson not found.',404);
        $q=$question?one('SELECT * FROM course_questions WHERE lesson=? AND id=?',[$lesson,$question]):null;
        ensure(!$question || $q,'Question not found.',404);
        $choices=$q?json_decode($q['choices'],true,8,JSON_THROW_ON_ERROR):[];
        ?>
        <section class="card pad">
            <h2><?=esc($record['title'])?> · <?=$question?'Edit question':'New question'?></h2>
            <?=courseForm('course-question',$course)?>
            <input type="hidden" name="question" value="<?=$question?>">
            <input type="hidden" name="lesson" value="<?=$lesson?>">
            <label>Question<textarea name="prompt" maxlength="500" rows="3" required><?=esc($q['prompt']??'')?></textarea></label>
            <?php for ($i=1;$i<=4;$i++) echo input('answer'.$i,'Answer '.$i.($i>2?' (optional)':''),$choices[$i-1]??'','text',240,$i<=2);?>
            <label>Correct answer<select name="correct" required><?=options([''=>'Choose an answer',1=>'Answer 1',2=>'Answer 2',3=>'Answer 3',4=>'Answer 4'],$q['correct']??'')?></select></label>
            <?=courseOrderFields($q)?>
            <p class="muted">Changing an active question resets completion of this lesson for enrolled learners.</p>
            <div class="tools">
                <button class="primary">Save question</button>
                <a class="btn soft" href="<?=$back?>&amp;lesson=<?=$lesson?>#questions">Cancel</a>
            </div>
            </form>
        </section>
        <?php
    } else throw new Problem('Unknown course editor.',404);
    echo '</div>';
}
