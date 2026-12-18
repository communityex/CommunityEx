<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function galleryImportTests(string $dir): void {
    require_once __DIR__.'/GalleryImport.php';
    global $db,$admin,$me,$staff;
    $old=[$db??null,$admin??false,$me??null,$staff??false];
    $saved=getenv('CX_DATA');
    $base=$dir.'/gallery-import';
    ensure(mkdir($base,0700),'Cannot create Gallery fixture.');
    $base=realpath($base);
    $root=$base.DIRECTORY_SEPARATOR.'images';
    $private=$base.DIRECTORY_SEPARATOR.'private';
    ensure(mkdir($root) && mkdir($root.'/month') && mkdir($private),'Cannot prepare Gallery folders.');
    putenv('CX_DATA='.$private);
    try {
        rejects(fn()=>galleryImportCommand(['3','file',$root]),'Expected gallery-import');
        rejects(fn()=>galleryImportCommand(['4','file',$root,'--force']),'table prefix');
        rejects(fn()=>galleryImportCommand(['4','file',$root,'ibf_','--apply','extra']),'Expected gallery-import');
        if (!galleryGdReady()) {
            rejects(fn()=>galleryImportCommand(['4','file',$root]),'Enable PHP GD');
            echo "Gallery import requires GD. Ran dependency checks only.\n";
            return;
        }
        $image=imagecreatetruecolor(18,24);
        imagefill($image,0,0,imagecolorallocate($image,12,140,90));
        imagepng($image,$root.'/month/test.png');
        imagejpeg($image,$root.'/photo.jpg');
        file_put_contents($root.'/month/test.png','discard-this-source-marker',FILE_APPEND);
        file_put_contents($root.'/fake.png','This is a synthetic text fixture.');
        copy($root.'/photo.jpg',$root.'/wrong.png');
        copy($root.'/photo.jpg',$base.'/outside.jpg');
        $size=filesize($root.'/month/test.png');
        $external=function_exists('symlink') && @symlink($base.'/outside.jpg',$root.'/linked.jpg');
        $before=hash_file('sha256',$root.'/month/test.png');
        foreach (['4','5'] as $version) {
            $db=connect(true,$private.'/test-'.$version.'.sqlite');
            if ((int)value('PRAGMA user_version')<9) $db->exec(file_get_contents(__DIR__.'/Gallery.sql'));
            add('users',['name'=>'Site owner','role'=>'admin','joined'=>1]);
            $prefix=$version==='4'?'ibf_':'';
            $albumTable=$version==='4'?'gallery_albums_main':'gallery_albums';
            $column=$version==='4'?'image_masked_file_name':'image_file_name';
            $sql="INSERT INTO ".$prefix."core_applications (app_directory,app_version) VALUES ('gallery','$version.0.1');\n".
                "INSERT INTO ".$prefix."gallery_categories (category_id,category_name) VALUES (7,'Landscapes');\n".
                "INSERT INTO ".$prefix.$albumTable." (album_id,album_name,album_description,album_hidden) VALUES ".
                "(7,'<b>Pictures</b>','<p>One &amp; two</p><script>skip()</script>',0),(8,'Hidden','',1),(9,'Invalid photos','',0);\n".
                "INSERT INTO ".$prefix."gallery_images (image_id,image_album_id,image_category_id,image_approved,image_media,image_directory,$column,image_caption,image_description,image_file_size,image_date,image_member_id) VALUES\n".
                "(1,7,7,1,0,'month','test.png','<em>Green</em>','<p>Test</p>',$size,12345,1),\n".
                "(2,0,7,1,0,'','photo.jpg','Coast','',0,12346,1),\n".
                "(3,7,7,0,0,'','photo.jpg','draft','',0,0,1),\n".
                "(4,7,7,1,1,'','photo.jpg','video','',0,0,1),\n".
                "(5,7,7,1,0,'','../outside.jpg','escape','',0,0,1),\n".
                "(6,7,7,1,0,'','https://example.invalid/pic.jpg','remote','',0,0,1),\n".
                "(7,7,7,1,0,'','missing.png','missing','',0,0,1),\n".
                "(8,8,7,1,0,'','photo.jpg','hidden','',0,0,1),\n".
                "(9,99,7,1,0,'','photo.jpg','unknown','',0,0,1),\n".
                "(10,9,7,1,0,'','wrong.png','bad type','',0,0,1),\n".
                "(11,7,7,1,0,'','photo.jpg','wrong length','',1,0,1),\n".
                "(12,9,7,1,0,'','fake.png','invalid','',0,0,1),\n".
                "(13,7,7,1,0,'','linked.jpg','linked','',0,0,1),\n".
                "(14,7,7,1,0,'','photo.jpg','scheduled','',0,4102444800,1);\n";
            $backup=$base.'/gallery-'.$version.'.sql'.($version==='5'?'.gz':'');
            file_put_contents($backup,$version==='5'?gzencode($sql):$sql);
            $args=[$version,$backup,$root,$prefix];
            $short=$base.'/incomplete.sql.gz';
            file_put_contents($short,substr(gzencode($sql),0,-5));
            rejects(fn()=>galleryImportCommand([$version,$short,$root,$prefix]),'Truncated Gallery gzip');
            rejects(fn()=>galleryImportCommand([$version,$backup,'relative']),'absolute local');
            rejects(fn()=>galleryImportCommand([$version,$backup,$private]),'separate');
            rejects(fn()=>galleryImportCommand([$version,$backup,__DIR__]),'separate');
            rejects(fn()=>galleryImportCommand([$version,$backup,$root,'wrong_']),'No Gallery image rows');
            rejects(fn()=>galleryImportCommand([$version==='4'?'5':'4',$backup,$root,$prefix]),'version does not match');

            $out=galleryImportCommand($args);
            check($out['status']==='preview only' && $out['sourceImages']===14 && $out['images']===2 && $out['albums']===2,
                'preview groups unfiled images separately from albums with the same source number');
            check(array_sum($out['skipped'])===12 && $out['skipped']['unsafe path or unsupported format']===2 &&
                $out['skipped']['image type mismatch']===2 && $out['skipped']['unapproved, hidden or future']===2,
                'reports missing media, traversal, disguised images and future posts');
            if ($external) check($out['skipped']['linked path']===1,'image symlinks are refused');
            check(!value('SELECT COUNT(*) FROM gallery_albums') && !value('SELECT COUNT(*) FROM gallery_images')
                && !setting('gallery_import_digest'),'preview rolls back all Gallery changes');
            check(!str_contains(json_encode($out),'photo.jpg') && !str_contains(json_encode($out),'Coast'),'report excludes raw filenames and captions');

            $dup=$base.'/duplicate.sql';
            file_put_contents($dup,$sql.$sql);
            rejects(fn()=>galleryImportCommand([$version,$dup,$root,$prefix,'--apply']),'Duplicate Gallery');
            $unknown=$base.'/unknown.sql';
            file_put_contents($unknown,"INSERT INTO gallery_images (image_id,image_name) VALUES (1,'Unsafe');");
            rejects(fn()=>galleryImportCommand([$version,$unknown,$root]),'Unsupported gallery_images');
            $empty=$base.'/empty.sql';
            file_put_contents($empty,"INSERT INTO gallery_images (image_id,image_approved,image_album_id,image_file_name) VALUES (1,0,7,'photo.jpg');");
            rejects(fn()=>galleryImportCommand([$version,$empty,$root,'--apply']),'No verified Gallery images');
            check(!setting('gallery_import_digest') && !value('SELECT COUNT(*) FROM gallery_albums'),'failed imports leave the destination untouched');

            $applied=galleryImportCommand([...$args,'--apply']);
            check($applied['status']==='imported privately' && $applied['images']===2 &&
                value("SELECT COUNT(*) FROM gallery_albums WHERE archived=1 AND access='admin' AND allow_members=0")===2,
                'all staged albums remain private and archived');
            check(value("SELECT description FROM gallery_albums WHERE title='Pictures'")==='One & two','album plain text');
            $photo=one('SELECT * FROM gallery_images WHERE created=12345');
            check($photo['caption']==="Green\nTest" && $photo['author']===null && $photo['width']===18 && $photo['height']===24,
                'verified dimensions and caption, no guessed account mapping');
            check(!str_contains($photo['photo'],'discard-this-source-marker') && !str_contains($photo['thumb'],'discard-this-source-marker') &&
                hash_file('sha256',$root.'/month/test.png')===$before,'re-encoded renditions and unchanged original');
            $admin=$staff=false;$me=null;
            check(galleryAlbumCount()===0 && galleryImageCount()===0,'guest cannot see staged photos');
            $me=['id'=>1];$staff=true;
            check(galleryAlbumCount()===0 && galleryImageCount()===0,'staff cannot see staged photos');
            $admin=true;
            check(galleryAlbumCount()===2 && galleryImageCount()===2,'administrator can review privately');
            $again=galleryImportCommand([...$args,'--apply']);
            check($again['status']==='already imported' && galleryImageCount()===2,'reapplying cannot duplicate the gallery');
            rejects(fn()=>galleryImportCommand([$version,$empty,$root,'--apply']),'already imported');
            check(!value('SELECT count(*) FROM imports') && !value('SELECT count(*) FROM legacy'),'separate from forum imports');
            $db=null;
        }
        echo "Gallery SQL, gzip and private image staging checks passed.\n";
    } finally {
        [$db,$admin,$me,$staff]=$old;
        putenv($saved===false?'CX_DATA':'CX_DATA='.$saved);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-gallery-import-'.bin2hex(random_bytes(12));
    ensure(mkdir($dir,0700),'Cannot create Gallery test folder.');
    try {galleryImportTests($dir);echo "PASS $checks assertions.\n";}
    finally {clearTestDir($dir);}
}
