<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function downloadApprovalsTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $site=$dir.'/download-approvals';
    $old=[];
    foreach (['CX_DATA','CX_DB_DRIVER','CX_HTTPS','CX_LOCAL_ONLY','CX_DOWNLOADS','CX_SCREENSHOTS','CX_UPLOADS','CX_ATTACHMENT_DIR','CX_CAPTCHA_MODE','CX_CHALLENGE_LOGIN'] as $key) {
        $old[$key]=getenv($key);
        putenv($key);
    }
    try {
        ensure(mkdir($site.'/private',0700,true) && mkdir($site.'/library',0700),'Cannot create approval fixtures.');
        putenv('CX_DATA='.$site.'/private');
        putenv('CX_DB_DRIVER=sqlite');
        putenv('CX_LOCAL_ONLY=1');
        putenv('CX_CAPTCHA_MODE=off');
        putenv('CX_DOWNLOADS='.$site.'/library');
        $db=connect(true);
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['admin','moderator','member'] as $role)
            add('users',['name'=>$role,'role'=>$role,'joined'=>1,'email'=>$role.'@example.test','password'=>$hash]);
        $file=$site.'/library/guide.txt';
        $bytes="Synthetic release guide.\n";
        file_put_contents($file,$bytes);
        file_put_contents($site.'/library/updated.txt',"Synthetic release update.\n");
        file_put_contents($site.'/upload.txt',"Synthetic member submission.\n");
        withServer($site,static function(string $base) use ($password,$file,$site,$bytes) {
            $login=static function(string $role,bool $unlock=true) use ($base,$password): TestClient {
                $user=new TestClient($base,$unlock);
                $user->request('?p=login');
                $user->action('login',['email'=>$role.'@example.test','password'=>$password]);
                $user->request('?p=settings');
                return $user;
            };
            $admin=$login('admin');
            $locked=$login('admin',false);
            $mod=$login('moderator');
            $member=$login('member');
            $guest=new TestClient($base);
            $guest->request('?p=login');
            $queue='?p=approvals';
            $listing='manage-download-listing';
            $approve='approve-download';
            $decline='decline-download';
            $review=static function(int $id) use ($admin,$queue): array {
                $html=$admin->request($queue);
                check(str_contains($html,'id="pending-downloads"') && (bool)preg_match(
                    '/name="action" value="approve-download"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="revision" value="([0-9a-f]{64})"/',$html,$m),
                    'pending download has an approval revision');
                return ['id'=>$id,'revision'=>$m[1]];
            };
            $editor=static function(int $id) use ($admin): array {
                $html=$admin->request('?p=admin-downloads&id='.$id);
                check((bool)preg_match('/name="revision" value="([0-9a-f]{64})"/',$html,$m),'editor has a revision');
                return ['id'=>$id,'revision'=>$m[1]];
            };
            $status=static fn(int $id):int=>(int)value('SELECT hidden FROM downloads WHERE id=?',[$id]);
            $admin->action('manage-download-category',['name'=>'Resources','access'=>'public']);
            $p=['title'=>'Guide <sample>','version'=>'1','description'=>'Notes & details','collection'=>1,'visibility'=>'listed'];
            $admin->action($listing,['relative_path'=>'guide.txt']+$p);
            $id=(int)value('SELECT id FROM downloads');
            $fileUrl='?p=file&id='.value('SELECT id FROM files');
            $view='?p=downloads&id='.$id;
            check($status($id)===0 && $guest->request($fileUrl)===$bytes,'publication remains immediate by default');
            $member->action('download-follow',['id'=>$id]);
            configure('review_downloads','1');
            $admin->action($listing,['visibility'=>'hidden','title'=>'Draft']+$p);
            check(value('SELECT hidden FROM downloads WHERE title=?',['Draft'])===1,'draft is not queued');

            $changed=['version'=>'2']+$p;
            $admin->action($listing,$editor($id)+$changed);
            check($status($id)===2 && !value('SELECT count(*) FROM download_changes'),'editor holds publication and notifications');
            check(str_contains($admin->request('?p=admin-downloads&filter=pending'),'Guide &lt;sample&gt;'),'pending filter');
            $html=$admin->request($queue);
            check(str_contains($html,'Guide &lt;sample&gt;') && str_contains($html,'Notes &amp; details')
                && !str_contains($html,$file),'queue escapes listing details and omits local paths');
            $decision=$review($id);
            foreach ([$guest,$member,$mod] as $other) {
                $other->request($view,null,404);
                $other->request($fileUrl,null,404);
                $other->request($queue,null,403);
            }
            foreach ([$member,$mod,$locked] as $other) {
                $other->action($approve,$decision,403);
                $other->action($decline,$decision,403);
            }
            $admin->request('',['action'=>$approve,'csrf'=>$member->csrf]+$decision,403);
            $admin->action($approve,['relative_path'=>'guide.txt']+$decision,403);
            $admin->action($approve,['id'=>$id],409);
            check($status($id)===2,'unauthorized or invalid requests cannot publish a listing');

            $admin->action('manage-download-state',$editor($id)+['operation'=>'delete','confirmed'=>'on','reason'=>'Remove pending file']);
            $admin->action($approve,$decision,409);
            $admin->action('manage-download-state',$editor($id)+['operation'=>'restore']);
            check($status($id)===1,'restoring a pending listing leaves it hidden');
            configure('review_downloads','0');
            $admin->action($listing,$editor($id)+$changed);
            check($status($id)===2,'trash and restore cannot bypass the pending review');
            configure('review_downloads','1');

            $before=$editor($id);
            $admin->action($listing,$before+$changed);
            $admin->action($listing,$before+$changed,409);
            $admin->action($approve,$decision,409);
            $admin->action($decline,$decision,409);
            $decision=$review($id);
            file_put_contents($file,str_repeat('X',strlen($bytes)));
            $admin->action($approve,$decision,409);
            file_put_contents($file,$bytes);
            query("UPDATE collections SET access='members' WHERE id=1");
            $admin->action($approve,$decision,409);
            query('UPDATE downloads SET paid=1 WHERE id=?',[$id]);
            $admin->action($approve,$review($id),409);
            query('UPDATE downloads SET paid=0 WHERE id=?',[$id]);
            $decision=$review($id);
            $admin->action($decline,$decision);
            check($status($id)===1 && !value('SELECT count(*) FROM download_changes'),'decline hides changes without alerts');
            $member->request($fileUrl,null,404);
            configure('review_downloads','0');
            $admin->action($listing,$editor($id)+['description'=>'Revised description']+$changed);
            check($status($id)===2,'resubmission cannot bypass unfinished review after a setting change');
            $admin->action($approve,$decision,409);
            $decision=$review($id);
            $admin->action($approve,$decision);
            $admin->action($approve,$decision,409);
            $admin->action($decline,$decision,409);
            $flags=one('SELECT revision,version_edit,details_edit,package_edit FROM download_changes WHERE download=?',[$id]);
            check($status($id)===0 && array_values($flags)===[1,1,1,0] && setting('download_review_'.$id)==='',
                'approval publishes accumulated flags exactly once');
            $guest->request($view,null,404);
            check($member->request($fileUrl)===$bytes,'approved listing respects updated audience');
            configure('review_downloads','1');
            $admin->action($listing,['title'=>'Another package','relative_path'=>'updated.txt']+$p);
            $new=(int)value('SELECT id FROM downloads WHERE title=?',['Another package']);
            check($status($new)===2,'new managed listing also queued');
            $admin->action($approve,$review($new));
            check($status($new)===0,'verified new managed listing approved');

            // Exercise a real multipart request as a member and use an administrator
            // to test changes in the original submitter's permissions before approval.
            configure('member_packages','1');
            $member->action('submit-download',['title'=>'Member resources','collection'=>1,'version'=>'1',
                'body'=>'Synthetic release notes for a community tutorial.','package'=>new CURLFile($site.'/upload.txt','text/plain','notes.txt')]);
            $upload=(int)value('SELECT id FROM downloads WHERE title=?',['Member resources']);
            $object=one('SELECT id,digest FROM files WHERE download=?',[$upload]);
            check($upload>0 && $object && $status($upload)===2,'member upload is pending');
            $member->request('?p=file&id='.$object['id'],null,404);
            $decision=$review($upload);
            query("UPDATE users SET blocked=1 WHERE role='member'");
            $admin->action($approve,$decision,403);
            query("UPDATE users SET blocked=0 WHERE role='member'");
            query("UPDATE collections SET access='admin' WHERE id=1");
            $admin->action($approve,$review($upload),403);
            query("UPDATE collections SET access='members' WHERE id=1");
            configure('attachment_types','pdf');
            $admin->action($approve,$decision,409);
            configure('attachment_types','txt');
            $content=value('SELECT content FROM chunks WHERE digest=?',[$object['digest']]);
            query('UPDATE chunks SET content=? WHERE digest=?',['Invalid',$object['digest']]);
            $admin->action($approve,$decision,409);
            query('UPDATE chunks SET content=? WHERE digest=?',[$content,$object['digest']]);
            $admin->action($approve,$decision);
            check($status($upload)===0 && $member->request('?p=file&id='.$object['id'])===$content,'member file published only after successful verification');
        });
        echo "Download approval, visibility, package verification and revision checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($old as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $folder=dirname(__DIR__).'/.download-approvals-'.bin2hex(random_bytes(12));
    ensure(mkdir($folder,0700),'Cannot create isolated download approval test site.');
    try {
        downloadApprovalsTests($folder);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($folder);}
}
