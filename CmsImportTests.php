<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function cmsImportFixture(string $site,string $version): void {
    global $db;
    $p=$version==='4'?'sample_':'';
    $long=str_repeat('Wide text ☀ ',23000);
    // Records deliberately precede field definitions. Unrelated columns with
    // similar names, and values from other source databases, must stay out.
    $sql=<<<SQL
        INSERT INTO {$p}core_applications (app_directory,app_version) VALUES ('cms','$version.1');
        INSERT INTO {$p}cms_custom_database_2
            (primary_id_field,member_id,record_saved,record_updated,category_id,record_approved,record_future_date,record_publish_date,
             record_expiry_date,record_static_furl,field_10,field_11,field_12,field_13,field_14,field_2,field_3,record_is_anon)
            VALUES (9,6600,10,20,4,1,0,1,0,'guide','Owner guide','<p>First line</p><script>discard script</script><p>Next line</p>',
                          'More guidance','discard code field','discard private value','discard foreign field','discard unknown field',1),
                   (11,6600,10,20,4,1,0,0,NULL,'guide','Long guide','$long','','','','','',0),
                   (12,6600,10,20,4,0,0,0,0,'hidden','Not approved','discard unapproved','','','','','',0),
                   (13,6600,10,20,4,1,1,0,0,'future','Future','discard future','','','','','',0),
                   (14,6600,10,20,4,1,0,0,1,'expired','Expired','discard expired','','','','','',0),
                   (15,6600,10,20,4,1,0,0,0,'dynamic','Dynamic','{{if false}}discard conditional{{endif}}','','','','','',0);
        INSERT INTO {$p}cms_custom_database_3
            (primary_id_field,record_approved,field_2,field_20,field_21)
            VALUES(9,1,'News','<p>Weekly news</p>','discard noneditable');
        INSERT INTO {$p}cms_databases (database_id,database_field_title,database_field_content,database_use_categories)
            VALUES(2,'field_10','11',1),(3,'name','content_field_20',0);
        INSERT INTO {$p}cms_database_fields (field_id,field_database_id,field_key,field_type,field_position,field_user_editable)
            VALUES (10,2,'title','Text',1,1),(11,2,'article','Editor',2,1),(12,2,'details','Text',3,1),
                (13,2,'widget','Code',4,1),(14,2,'private_key','Text',5,1),
                (2,3,'name','text',1,1),(20,3,'description','editor',2,1),(21,3,'internal','Text',3,0);
        INSERT INTO {$p}core_sys_lang_words (lang_id,word_key,word_default,word_custom)
            VALUES(2,'content_field_12','Other language',NULL),(1,'content_field_12','Detail','Read next'),
                  (1,'another_field_12','discard unrelated',NULL);
        INSERT INTO {$p}core_tags (tag_meta_app,tag_meta_area,tag_meta_id,tag_text)
            VALUES ('cms','records2',9,'Guide'),('cms','records_2',9,'Guide'),('cms','records3',9,'News tag'),
                ('forums','records2',9,'discard forum'),('cms','other',9,'discard unknown');
        SQL;
    $file=$site.'/cms'.$version.($p?'.sql.gz':'.sql');
    file_put_contents($file,$p?gzencode($sql):$sql);
    $args=[$version,$file,$p];
    add('site_pages',['title'=>'Existing guide','slug'=>'guide','body'=>'Keep existing','updated'=>1]);
    $report=cmsImportCommand($args);
    check($report['sourceRecords']===7 && $report['records']===3 && $report['drafts']===4
        && $report['tags']===2 && $report['additionalFields']===1 && $report['omittedValues']===1,
        'preview accounts for approved records, continuations, CMS tags and unsupported content');
    check(value('SELECT count(*) FROM site_pages')===1 && !value('SELECT count(*) FROM page_versions')
        && !value('SELECT count(*) FROM legacy') && !setting('cms_import_digest'),'preview leaves database untouched');
    rejects(fn()=>cmsImportCommand([$version==='4'?'5':'4',$file,$p]),'version mismatch');
    rejects(fn()=>cmsImportCommand([$version,$file,'bad_']),'No CMS database definitions');
    rejects(fn()=>cmsImportCommand([$version,$file,'-']),'table prefix');
    $bad=$site.'/bad.sql.gz';
    file_put_contents($bad,substr(gzencode($sql),0,-3));
    rejects(fn()=>cmsImportCommand([$version,$bad,$p,'--apply']),'Incomplete gzip');
    $bad=$site.'/duplicate.sql';
    file_put_contents($bad,$sql."INSERT INTO {$p}cms_custom_database_2 (primary_id_field,record_approved,field_11) VALUES (9,1,'Duplicate');");
    rejects(fn()=>cmsImportCommand([$version,$bad,$p,'--apply']),'Duplicate CMS record');
    $db->exec("CREATE TEMP TRIGGER cms_test_stop BEFORE INSERT ON page_versions WHEN NEW.page>2
        BEGIN SELECT RAISE(ABORT,'cancel fixture'); END");
    rejects(fn()=>cmsImportCommand([...$args,'--apply']),'cancel fixture');
    $db->exec('DROP TRIGGER cms_test_stop');
    check(value('SELECT count(*) FROM site_pages')===1 && !value('SELECT count(*) FROM legacy'),
        'late failure rolls back drafts, versions and metadata');
    $report=cmsImportCommand([...$args,'--apply']);
    check($report['status']==='imported privately' && !str_contains(json_encode($report),'Owner guide'),'apply reports totals only');
    rejects(fn()=>cmsImportCommand([...$args,'--apply']),'already imported');
    check(value("SELECT body FROM site_pages WHERE slug='guide'")==='Keep existing' &&
        value("SELECT count(*) FROM site_pages WHERE state='draft' AND access='admin' AND team IS NULL")===5,
        'original page protected and imports restricted');
    check(value('SELECT count(*) FROM page_versions WHERE revision=1 AND author IS NULL')===4 &&
        !value('SELECT count(*) FROM menu_items'),'initial revisions recorded without authorship guesses or live menus');
    $first=one("SELECT * FROM site_pages WHERE slug='guide-2'");
    check($first['title']==='Owner guide' && $first['body']==="First line\nNext line\n\n## Read next\nMore guidance",
        'safe prose and localized field labels in source order');
    $metadata=json_decode(value("SELECT original FROM legacy WHERE kind='cms-records' AND source_id='2:9'"),true);
    check($metadata['tags']===['Guide'] && $metadata['category']===4 && count($metadata['fields'])===3
        && !str_contains(json_encode($metadata),'6600'),'metadata scoped by database and excludes source author identity');
    $other=json_decode(value("SELECT original FROM legacy WHERE kind='cms-records' AND source_id='3:9'"),true);
    check($other['tags']===['News tag'] && value("SELECT body FROM site_pages WHERE title='News'")==='Weekly news',
        'numeric record identifiers remain distinct between content databases');
    $combined=implode('',array_column(rows("SELECT body FROM site_pages WHERE title LIKE 'Long guide%' ORDER BY id"),'body'));
    check($combined===trim($long) && value('SELECT max(length(body)) FROM site_pages')<=250000,
        'long Unicode content survives in editable drafts');
    foreach (['site_pages','page_versions','legacy'] as $table)
        check(!str_contains(json_encode(rows("SELECT * FROM $table")),'discard'),"excluded CMS values absent from $table");
    verifyDatabase();
}

function cmsImportTests(string $dir): void {
    global $db;
    require_once __DIR__.'/CmsImport.php';
    $previous=$db??null;
    $site=$dir.'/cms-qa';
    $old=[];
    foreach (['CX_DATA','CX_HTTPS','CX_LOCAL_ONLY','CX_CAPTCHA_MODE','CX_CHALLENGE_LOGIN'] as $key) {
        $old[$key]=getenv($key);
        putenv($key);
    }
    try {
        ensure(mkdir($site.'/private',0700,true),'Cannot create CMS fixture.');
        putenv('CX_DATA='.$site.'/private');
        putenv('CX_LOCAL_ONLY=1');
        putenv('CX_CAPTCHA_MODE=off');
        foreach (['4','5'] as $version) {
            $db=connect(true,$version==='4'?$site.'/earlier.sqlite':null);
            cmsImportFixture($site,$version);
        }
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['admin','moderator','member'] as $role)
            add('users',['name'=>$role,'role'=>$role,'joined'=>1,'email'=>$role.'@example.test','password'=>$hash]);
        withServer($site,static function(string $base) use($password) {
            $url='?p=page&slug=guide-2';
            foreach (['guest','moderator','member','admin'] as $role) {
                $client=new TestClient($base);
                if ($role!=='guest') {
                    $client->request('?p=login');
                    $client->action('login',['email'=>$role.'@example.test','password'=>$password]);
                }
                if ($role==='admin') {
                    $html=$client->request($url);
                    check(str_contains($html,'Administrator preview') && str_contains($html,'More guidance'),
                        'administrator can preview and review the projected content');
                    $client->request('?p=page-editor&id=2');
                } else {
                    $client->request($url,null,404);
                    check(!str_contains($client->request('?p=pages'),'Owner guide'),'private draft remains absent from page directory');
                }
            }
        });
        echo "Private CMS projection, rollback, metadata and audience checks passed.\n";
    } finally {
        $db=$previous;
        foreach ($old as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-cms-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create isolated test folder.');
    try {
        cmsImportTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
