<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/SmfGallery.php';
require_once __DIR__.'/DumpReader.php';

function smfGalleryLiteTests(string $root,int $bytes,bool $gd): void {
    // Gallery Lite 10 schema, with no mature column and no user gallery
    // permissions. Include the settings after the records to test ordering.
    $probe=static function(string $variant) use($root,$bytes): array {
        $gallery=new SmfGallery();
        $cat=['id_cat'=>4,'title'=>'Drawings','description'=>'','roworder'=>1,'image'=>'','id_parent'=>0,'redirect'=>''];
        $pic=['id_picture'=>201,'id_member'=>301,'date'=>1690000000,'title'=>'Pencil','description'=>'',
            'views'=>0,'filesize'=>$bytes,'height'=>36,'width'=>64,'filename'=>'10/one.png','thumbfilename'=>'',
            'commenttotal'=>0,'id_cat'=>4,'approved'=>1,'allowcomments'=>1,'keywords'=>'','totalratings'=>0,
            'rating'=>0,'type'=>0,'user_id_cat'=>0,'mediumfilename'=>'','videofile'=>'','orginalfilename'=>'one.png','allowratings'=>1];
        $settings=['smfVersion'=>'2.1.8','gallery_smfversion'=>'2.1beta',
            'integrate_pre_include'=>'$sourcedir/GalleryHooks.php,$sourcedir/DownloadsHooks.php',
            'integrate_actions'=>'gallery_actions,downloads_actions'];
        switch ($variant) {
            case 'missing hook':unset($settings['integrate_actions']);break;
            case 'wrong hook':$settings['integrate_pre_include']='elsewhere/GalleryHooks.php';break;
            case 'wrong version':$settings['smfVersion']='2.0.19';break;
            case 'unknown category':$cat['id_member']=0;break;
            case 'permission':$gallery->reader('ol_gallery_catperm','ol_')(['id_cat'=>4,'id_group'=>-1,'view'=>0]);break;
            case 'incomplete':unset($pic['width']);break;
            case 'extra field':$pic['visibility_override']=1;break;
            case 'private':$pic['approved']=0;break;
            case 'mature':$pic['mature']=1;break;
            case 'ambiguous':$gallery->setting('gallery_smfversion','2.1beta');break;
        }
        $gallery->reader('ol_gallery_pic','ol_')(array_change_key_case($pic,CASE_UPPER));
        $gallery->reader('ol_gallery_cat','ol_')($cat);
        $read=$gallery->reader('ol_settings','ol_');
        foreach ($settings as $variable=>$value) $read(compact('variable','value'));
        $gallery->prepare($root);
        return atomic(fn()=>$gallery->save(false),true);
    };
    $lite=$probe('valid');
    check($lite['photos']===(int)$gd && $lite['unavailable']===(int)!$gd && !$lite['restricted'],
        'SMF Gallery Lite verified install and complete schema');
    foreach (['missing hook','wrong hook','wrong version','unknown category','permission','incomplete',
              'extra field','private','mature','ambiguous'] as $version) {
        $result=$probe($version);
        check(!$result['photos'] && $result['restricted']===1,'SMF Gallery Lite privacy check for '.$version);
    }
}

function smfGalleryTests(string $dir): void {
    global $db,$me,$admin,$staff;
    $old=[$db??null,$me??null,$admin??false,$staff??false];$oldData=getenv('CX_DATA');
    try {
        putenv('CX_DATA='.$dir.'/private');
        $root=$dir.'/forum';
        mkdir($root.'/gallery/10',0700,true);
        $root=realpath($root);
        $db=connect(true,':memory:');
        $author=add('users',['name'=>'Artist','role'=>'member','joined'=>1]);
        add('legacy',['kind'=>'members','source_id'=>'301','local_id'=>$author,'original'=>'{}']);
        $file=$root.'/gallery/10/one.png';
        $gd=galleryGdReady();
        if ($gd) {
            $im=imagecreatetruecolor(64,36);
            imagefill($im,0,0,imagecolorallocate($im,11,22,33));
            imagepng($im,$file);
        }
        file_put_contents($file,'discard-marker',FILE_APPEND);
        $original=file_get_contents($file);
        $n=strlen($original);
        smfGalleryLiteTests($root,$n,$gd);
        $sql=<<<SQL
            INSERT INTO test_gallery_cat (ID_CAT,ID_PARENT,title,description) VALUES
              (1,0,'Drawings &amp; sketches','<b>Art</b>'),(2,0,'Restricted',''),(3,2,'Child',''),(4,4,'Cycle','');
            INSERT INTO test_gallery_usercat (USER_ID_CAT,ID_MEMBER,ID_PARENT,title) VALUES
              (1,301,0,'Personal'),(2,302,0,'Private');
            INSERT INTO test_gallery_pic (ID_PICTURE,ID_MEMBER,ID_CAT,USER_ID_CAT,approved,mature,type,filename,filesize,title,date) VALUES
              (1,301,1,0,1,0,0,'10/one.png',$n,'Picture <b>one</b>',1690000000),
              (2,301,1,0,0,0,0,'10/one.png',$n,'Unapproved',1690000000),
              (3,301,1,0,1,1,0,'10/one.png',$n,'Mature',1690000000),
              (4,301,3,0,1,0,0,'10/one.png',$n,'Child',1690000000),
              (5,301,4,0,1,0,0,'10/one.png',$n,'Cycle',1690000000),
              (6,301,0,1,1,0,0,'10/one.png',$n,'Personal',1690000000),
              (7,302,0,2,1,0,0,'10/one.png',$n,'Private member',1690000000),
              (8,302,0,1,1,0,0,'10/one.png',$n,'Wrong owner',1690000000),
              (9,301,1,0,1,0,1,'10/one.png',$n,'Video',1690000000),
              (10,301,1,0,1,0,0,'../other.png',$n,'Outside',1690000000),
              (11,301,1,0,1,0,0,'https://invalid.example/one.png',$n,'Remote',1690000000),
              (12,301,1,0,1,0,0,'10/one.png',1,'Wrong size',1690000000),
              (13,301,1,0,1,0,0,'10/unavailable.png',$n,'Missing',1690000000);
            INSERT INTO test_gallery_catperm (ID_CAT,id_group,view) VALUES (2,-1,0);
            INSERT INTO test_gallery_usersettings (ID_MEMBER,private,password) VALUES (302,1,'');
            SQL;
        $input=$dir.'/gallery.sql';
        file_put_contents($input,$sql);
        $source=static function() use($input): SmfGallery {
            $g=new SmfGallery();
            (new DumpReader())->read($input,fn(string $t)=>$g->reader($t,'test_'));
            return $g;
        };
        check($source()->reader('other_gallery_pic','test_')===null,'SMF gallery isolates table prefixes');
        rejects(fn()=>$source()->prepare($root.'/gallery/..'),'without traversal');
        rejects(fn()=>$source()->prepare('https://invalid.example/'),'absolute local');
        $noFiles=$source();
        $noFiles->prepare(null);
        $missing=atomic(fn()=>$noFiles->save(false),true);
        check(!$missing['photos'] && $missing['unavailable']===4,'SMF gallery without a local root');
        $g=$source();
        $hash=$g->prepare($root,hash('sha256',$sql));
        $preview=atomic(fn()=>$g->save(false),true);
        check($preview['restricted']===6 && $preview['unsupported']===3 && $preview['sourcePhotos']===13,'SMF approval, permission, loop and path filters');
        check((int)value('SELECT count(*) FROM gallery_images')===0 && (int)value('SELECT count(*) FROM gallery_albums')===0,'SMF preview fully rolls back');
        if (!$gd) {
            check(!$preview['photos'] && $preview['unavailable']===4,'SMF missing GD safely skips images');
            return;
        }
        check($preview['photos']===2 && $preview['unavailable']===2,'SMF gallery real local reads only');
        file_put_contents($file,substr($original,0,-1).'!');
        check($hash!==$source()->prepare($root,hash('sha256',$sql)),'SMF gallery fingerprints original bytes');
        rejects(fn()=>atomic(fn()=>$g->save(true)),'file changed');
        file_put_contents($file,$original);
        $written=atomic(fn()=>$g->save(true));
        check($written['photos']===2 && $written['albums']===2 && !$written['unmappedAuthors'],'SMF category namespace and owner mapping');
        $me=null;$admin=$staff=false;
        check(galleryImageCount()===0 && galleryAlbumCount()===0,'SMF guest cannot read archived albums');
        $me=['id'=>$author];
        check(galleryImageCount()===0 && galleryAlbumCount()===0,'SMF member cannot read archived albums');
        $admin=$staff=true;
        check(galleryImageCount()===2 && galleryAlbumCount()===2,'SMF administrator staged albums');
        $r=one("SELECT * FROM gallery_images WHERE caption='Picture one'");
        check((int)$r['author']===$author && (int)$r['created']===1690000000 && (int)$r['width']===64
            && !str_contains($r['photo'],'discard-marker') && !str_contains($r['thumb'],'discard-marker'),'SMF gallery author, date and stripped image metadata');
        $a=galleryAlbum((int)$r['album']);
        check($a['title']==='Drawings & sketches' && $a['description']==='Art' && (int)$a['archived']===1
            && $a['access']==='admin' && !$a['allow_members'],'SMF gallery text and private defaults');
        $again=atomic(fn()=>$g->save(true));
        check(!$again['albums'] && !$again['photos'] && $again['alreadyImported']===2,'SMF gallery import replay');
    } finally {
        [$db,$me,$admin,$staff]=$old;
        putenv($oldData===false?'CX_DATA':'CX_DATA='.$oldData);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-smf-gallery-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create isolated test folder.');
    try {
        smfGalleryTests($dir);
        echo "PASS $checks SMF gallery checks.\n";
    } finally {clearTestDir($dir);}
}
