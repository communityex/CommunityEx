<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function adminDownloadsTests(string $dir): void {
    global $db;
    $previous=$db??null;
    $site=$dir.'/admin-downloads';
    $old=[];
    foreach (['CX_DATA','CX_HTTPS','CX_LOCAL_ONLY','CX_DOWNLOADS','CX_SCREENSHOTS','CX_UPLOADS','CX_ATTACHMENT_DIR','CX_CAPTCHA_MODE','CX_CHALLENGE_LOGIN'] as $key) {
        $old[$key]=getenv($key);
        putenv($key);
    }
    try {
        ensure(mkdir($site.'/private',0700,true) && mkdir($site.'/library/releases',0700,true),'Cannot create download fixtures.');
        putenv('CX_DATA='.$site.'/private');
        putenv('CX_LOCAL_ONLY=1');
        putenv('CX_CAPTCHA_MODE=off');
        putenv('CX_DOWNLOADS='.$site.'/library');
        $db=connect(true);
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['admin','moderator','member'] as $role)
            add('users',['name'=>$role,'role'=>$role,'joined'=>1,'email'=>$role.'@example.test','password'=>$hash]);
        $original="Synthetic project release notes.\n";
        $file=$site.'/library/releases/notes.txt';
        file_put_contents($file,$original);
        file_put_contents($site.'/library/incorrect.zip',$original);
        file_put_contents($site.'/library/copy.txt',$original);
        file_put_contents($site.'/library/paid.txt','Private paid fixture');
        file_put_contents($site.'/library/void.txt','');
        withServer($site,static function(string $base) use($password,$site,$file,$original) {
            $login=static function(string $role,bool $unlock=true) use($base,$password): TestClient {
                $user=new TestClient($base,$unlock);
                $user->request('?p=login');
                $user->action('login',['email'=>$role.'@example.test','password'=>$password]);
                $user->request('?p=settings');
                return $user;
            };
            $admin=$login('admin');
            $mod=$login('moderator');
            $member=$login('member');
            $guest=new TestClient($base);
            $guest->request('?p=login');
            $page='?p=admin-downloads';
            $category='manage-download-category';
            $listing='manage-download-listing';
            $parent=['name'=>'Team files','access'=>'members','parent'=>0];
            $child=['name'=>'Reference','parent'=>1,'access'=>'members'];
            $sample=['title'=>'Project <notes>','collection'=>2,'visibility'=>'hidden','description'=>'Release guide','version'=>'2.4'];
            $revision=static function(string $path) use($admin): string {
                $html=$admin->request($path);
                check((bool)preg_match('/name="revision" value="([0-9a-f]{64})"/',$html,$m),'editor revision is present');
                return $m[1];
            };
            foreach ([$guest,$mod,$member] as $other) {
                $other->request($page,null,403);
                $other->action($category,$parent,403);
                $other->action($listing,$sample+['relative_path'=>'releases/notes.txt'],403);
            }
            $admin->request('',['action'=>$category,'csrf'=>$member->csrf]+$parent,403);
            check(!value('SELECT count(*) FROM collections'),'access checks protect categories');
            check(str_contains($admin->request($page.'&edit=listing'),'Create a category first'),'empty collection guidance');
            $admin->action($category,$parent);
            $admin->action($category,['access'=>'public']+$child,422);
            $admin->action($category,['name'=>'No parent','parent'=>99,'access'=>'admin'],422);
            $admin->action($category,$child);
            $admin->action($category,['name'=>'Public releases','parent'=>0,'access'=>'public']);
            $catEdit=$page.'&id=1&edit=category';
            $editToken=$revision($catEdit);
            foreach ([1,2] as $id) $admin->action($category,['id'=>1,'revision'=>$editToken,'parent'=>$id]+$parent,422);
            $admin->action($category,['id'=>1,'revision'=>$editToken,'access'=>'public']+$parent,422);
            check(value('SELECT access FROM collections WHERE id=1')==='members' && !value('SELECT parent FROM collections WHERE id=1'),'cycles and unconfirmed grants refused');
            check(str_contains($admin->request($page.'&filter=categories&q=Reference'),'Team files / Reference'),'search includes inherited category path');
            $admin->action($listing,['visibility'=>'listed']+$sample,422);
            $admin->action($listing,['collection'=>42]+$sample,422);
            foreach (['../file.txt','/notes.txt','releases/../notes.txt','https://example.test/file.zip','missing.zip','incorrect.zip','void.txt'] as $bad)
                $admin->action($listing,['relative_path'=>$bad]+$sample,422);
            if (PHP_OS_FAMILY!=='Windows' && function_exists('symlink') && @symlink($file,$site.'/library/shortcut.txt'))
                $admin->action($listing,['relative_path'=>'shortcut.txt']+$sample,422);
            check(!value('SELECT count(*) FROM downloads') && !value('SELECT count(*) FROM files'),'invalid packages and metadata leave no listings');

            $published=['visibility'=>'listed']+$sample;
            $admin->action($listing,['relative_path'=>'releases/notes.txt']+$published);
            $id=(int)value('SELECT id FROM downloads');
            $edit=$page.'&id='.$id;
            $view='?p=downloads&id='.$id;
            $link=one('SELECT m.*,f.bytes,f.name FROM files f JOIN media m ON m.file=f.id WHERE f.download=?',[$id]);
            check($link['name']==='notes.txt' && $link['sha256']===hash('sha256',$original) && $link['state']==='verified'
                && $link['bytes']===strlen($original) && $link['expected']===$link['bytes'],'linked file identity, size and checksum');
            $url='?p=file&id='.$link['file'];
            $guest->request($view,null,404);
            $guest->request($url,null,404);
            check(str_contains($member->request($view),'Project &lt;notes&gt;'),'member listing escapes its title');
            check($member->request($url)===$original && $member->request($url,null,206,'0-3')==='Synt','authorized full and range package reads');
            $admin->action($listing,['relative_path'=>'copy.txt']+$published,422);
            $admin->action($listing,['relative_path'=>'releases/notes.txt']+$published,422);
            check(value('SELECT count(*) FROM downloads')===1,'duplicate packages roll back new listings');
            file_put_contents($file,str_repeat('x',strlen($original)));
            $member->request($url,null,404);
            $member->request($url,null,404,'1-3');
            file_put_contents($file,$original);
            $key=$revision($edit);
            $member->request($url);
            $move=['id'=>$id,'revision'=>$key,'collection'=>3,'version'=>'3.0','description'=>'Revised body']+$published;
            $admin->action($listing,$move,422);
            $admin->action($listing,['reviewed'=>'on']+$move);
            check(str_contains($guest->request($view),'Revised body') && $guest->request($url)===$original,'confirmed wider category applied to listing and file');
            $admin->action($listing,['reviewed'=>'on']+$move,409);
            $admin->action($listing,['id'=>$id,'revision'=>$revision($edit)]+$sample);
            $guest->request($url,null,404);
            $member->request($view,null,404);
            $member->request($url,null,404);
            check(value('SELECT hits FROM downloads WHERE id=?',[$id])===3,'editing preserves full download counter');

            // Simulate a previously imported paid package. Neither visibility
            // changes nor a second listing can make this file publicly reachable.
            $paid=add('downloads',['collection'=>3,'title'=>'Paid guide','created'=>100,'updated'=>100,'description'=>'Private','paid'=>1]);
            $paidFile=add('files',['download'=>$paid,'name'=>'paid.txt','bytes'=>20]);
            add('media',['file'=>$paidFile,'root'=>'downloads','relative_path'=>'paid.txt','expected'=>20,'state'=>'present']);
            $paidEdit=['id'=>$paid,'revision'=>$revision($page.'&id='.$paid),'collection'=>3]+$sample;
            $admin->action($listing,['visibility'=>'listed']+$paidEdit,422);
            $admin->action($listing,['paid'=>'0']+$paidEdit,422);
            $admin->action($listing,['relative_path'=>'paid.txt','collection'=>3]+$published,422);
            $admin->action($listing,['title'=>'Paid guide']+$paidEdit);
            foreach ([$guest,$member,$mod] as $actor) {
                $actor->request('?p=downloads&id='.$paid,null,404);
                $actor->request('?p=file&id='.$paidFile,null,404);
            }
            check(value('SELECT paid FROM downloads WHERE id=?',[$paid])===1,'paid restriction survives edits');
            check(str_contains($admin->request($page.'&filter=paid'),'Paid guide'),'paid queue');
            $admin->action($listing,['title'=>'Draft guide']+$sample);
            check(str_contains($admin->request($page.'&filter=unlinked'),'Draft guide'),'unlinked filter finds drafts');
            for ($i=1;$i<=PAGE+1;$i++)
                add('downloads',['title'=>"Manual $i",'collection'=>2,'description'=>'Test','created'=>$i,'updated'=>$i,'hidden'=>1]);
            $filter=$page.'&category=2&filter=hidden&q=Manual';
            $first=$admin->request($filter);
            $last=$admin->request($filter.'&page=2');
            check(str_contains($first,'rel="next"') && str_contains($first,'filter=hidden') && str_contains($first,'q=Manual'),'search and filter preserved by numbered pager');
            check(str_contains($last,'Manual 1</b>') && str_contains($last,'rel="prev"') && !str_contains($last,'Paid guide'),'second filtered page');

            // A migrated package may be visible in a category even when its
            // source download rights have not yet been granted to members.
            add('legacy',['kind'=>'downloads','source_id'=>'710','local_id'=>$id,'original'=>'{}']);
            configure('imported_catalog_2','listings');
            $admin->action($listing,['id'=>$id,'revision'=>$revision($edit)]+$published);
            query('UPDATE downloads SET updated=1 WHERE id=?',[$id]);
            query("UPDATE downloads SET hidden=0,updated=updated+30 WHERE title LIKE 'Manual %'");
            $catalog='?p=downloads&category=2';
            $featured=$catalog.'&filter=featured';
            $state='manage-download-state';
            $change=static fn(string $op):array=>['id'=>$id,'revision'=>$revision($edit),'operation'=>$op];
            $pin=$change('pin');
            foreach ([$guest,$member,$mod,$login('admin',false)] as $other) $other->action($state,$pin,403);
            $admin->request('',['action'=>$state,'csrf'=>$member->csrf]+$pin,403);
            $admin->action($state,['operation'=>'pin','id'=>$paid,'revision'=>$revision($page.'&id='.$paid)],409);
            check(!str_contains($member->request($catalog),'Project &lt;notes&gt;'),'old listing initially beyond the first page');
            $admin->action($state,$pin);
            $admin->action($state,$pin,409);
            $admin->action($state,$change('feature'));
            $first=$member->request($catalog);
            check(str_contains($first,'Project &lt;notes&gt;') && strpos($first,'Project &lt;notes&gt;')<strpos($first,'Manual ')
                && str_contains($first,'>Pinned</span>') && str_contains($first,'>Featured</span>'),'pinned listings sort before pagination and both badges appear');
            $only=$member->request($featured.'&q=Project');
            check(str_contains($only,'Project &lt;notes&gt;') && !str_contains($only,'Manual '),'featured filter narrows an authorized search');
            check(!str_contains($guest->request('?p=downloads&filter=featured'),'Project &lt;notes&gt;'),'promotion does not widen the category audience');
            check(str_contains($admin->request($page.'&filter=pinned'),'Project &lt;notes&gt;')
                && str_contains($admin->request($page.'&filter=featured'),'Project &lt;notes&gt;'),'administrative placement filters');
            $member->request($url,null,404);
            $admin->action($state,$change('unfeature'));
            $admin->action($state,$change('unpin'));
            check(!str_contains($member->request($featured),'Project &lt;notes&gt;') && !str_contains($member->request($catalog),'Project &lt;notes&gt;'),'placement removable');
            $admin->action($state,$change('hide'));
            $member->request($view,null,404);
            $admin->action($listing,['id'=>$id,'revision'=>$revision($edit)]+$published);
            $delete=$change('delete')+['reason'=>'Retire old guide'];
            $admin->action($state,$delete,422);
            $admin->action($state,['confirmed'=>'on']+$delete);
            check(value('SELECT hidden FROM downloads WHERE id=?',[$id])===4 && str_contains($admin->request($page.'&filter=trash'),'Project &lt;notes&gt;')
                && !str_contains($admin->request($page.'&q=Project'),'Project &lt;notes&gt;'),'trash isolated from the active catalogue');
            foreach ([$admin,$member] as $actor) {
                $actor->request($view,null,404);
                $actor->request($url,null,404);
                $actor->request($url,null,404,'0-2');
                $actor->request('?p=preview&id='.$link['file'],null,404);
            }
            $admin->action($listing,['id'=>$id,'revision'=>$revision($edit)]+$published,409);
            $admin->action($state,$change('restore'));
            $member->request($view,null,404);
            $admin->action($listing,['id'=>$id,'revision'=>$revision($edit)]+$published);
            $admin->action($state,['confirmed'=>'on']+$delete,409);
            check(str_contains($member->request($view),'Project &lt;notes&gt;') && $admin->request($url)===$original
                && value("SELECT local_id FROM legacy WHERE kind='downloads' AND source_id='710'")===$id
                && value("SELECT count(*) FROM audit WHERE event LIKE '%Retire old guide%'")===1,'restore preserves original file, mapping and audited deletion');
            $member->request($url,null,404);
            check(file_get_contents($file)===$original && !str_contains(json_encode(rows('SELECT * FROM audit')),'releases/notes.txt'),'original unchanged and paths absent from audit');
        });
        verifyDatabase();
        echo "Download management and private package checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($old as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $folder=dirname(__DIR__).'/.download-tests-'.bin2hex(random_bytes(12));
    ensure(mkdir($folder,0700),'Cannot create isolated download test site.');
    try {
        adminDownloadsTests($folder);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($folder);}
}
