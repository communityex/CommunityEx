<?php
declare(strict_types=1);

function contentProjectionTests(string $dir): void {
    $pages=[
        ['page_id'=>1,'page_name'=>'Visitor guide','page_type'=>'builder','page_seo_name'=>'Guide'],
        ['page_id'=>2,'page_title'=>'Help &amp; FAQ','page_type'=>'html','page_full_path'=>'support/guide.html',
            'page_content'=>'<p>First</p><p>Second</p><style>omit-marker</style><script>omit-marker</script>'],
        ['page_id'=>3,'page_name'=>'Placeholder','page_type'=>'template','page_content'=>'omit-marker'],
        ['page_id'=>4,'page_type'=>'builder','page_name'=>'東京'],
        ['page_id'=>5,'page_type'=>'html','page_name'=>'Dynamic','page_content'=>'{{if condition}}omit-marker{{endif}}'],
        ['page_id'=>0,'page_name'=>'omit-marker']
    ];
    $areas=[
        ['area_page_id'=>1,'area_widgets'=>json_encode([
            ['nested'=>['content'=>'<p>Welcome &amp; thanks</p>','other'=>'omit-marker']],
            ['type'=>'template','content'=>'omit-marker'],
            ['content'=>'{expression="omit-marker"}'],
            ['content'=>['nested'=>['content'=>'<strong>Next</strong>']]],
        ],JSON_THROW_ON_ERROR)],
        ['area_page_id'=>1,'area_widgets'=>'[{"content":"Last"}]'],
        ['area_page_id'=>3,'area_widgets'=>'[{"content":"omit-marker"}]'],
        ['area_page_id'=>4,'area_widgets'=>'invalid JSON'],
        ['area_page_id'=>99,'area_widgets'=>'[{"content":"omit-marker"}]']
    ];
    $projected=array_column(iterator_to_array(projectSitePages($pages,$areas)),null,'id');
    check(count($projected)===5 && !str_contains(json_encode($projected),'omit-marker'),'exclude unsupported page content');
    check($projected[1]['body']==="Welcome & thanks\n\nNext\n\nLast",'nested text widgets and area ordering');
    check($projected[2]['title']==='Help & FAQ' && $projected[2]['body']==="First\nSecond",'page paragraphs');
    check($projected[1]['slug']==='guide' && $projected[2]['slug']==='guide-2' && $projected[4]['slug']==='page-4','simple unique slugs');
    check($projected[3]['body']==='' && $projected[4]['body']==='' && $projected[5]['body']==='','dynamic or unreadable pages retained for review');

    $cases=[
        ['core','Menu',[],'dropdown',''],
        ['cms','Pages',['menu_content_page'=>2],'page','2'],
        ['core','AllActivity',[],'activity',''],
        ['core','YourActivityStreams',[],'streams',''],
        ['core','YourActivityStreamsItem',['menu_stream_id'=>14],'streams','14'],
        ['core','YourActivityStreamsItem',['menu_stream_id'=>'unread'],'unread',''],
        ['core','OnlineUsers',[],'online',''],
        ['core','StaffDirectory',[],'staff',''],
        ['core','Clubs',[],'clubs',''],
        ['core','Leaderboard',[],'leaderboard',''],
        ['forums','Forums',[],'forums',''],
        ['calendar','Calendar',[],'calendar',''],
        ['nexus','Gifts',[],'gifts',''],
        ['nexus','Subscriptions',[],'subscriptions',''],
        ['thirdparty','Menu',[],'unmapped','']
    ];
    foreach ($cases as [$app,$ext,$config,$kind,$target]) {
        $raw=['id'=>12,'app'=>$app,'extension'=>$ext,'config'=>json_encode($config),'parent'=>9,'position'=>8,'permissions'=>',3,'];
        $result=iterator_to_array(projectMenuItems([$raw],[],[2=>'Information']))[0];
        check($result['kind']===$kind && $result['target']===$target && $result['label']!=='',"menu $app $ext");
        check($result['parent']===9 && $result['position']===8 && $result['restricted'],"menu nesting $app $ext");
        if ($kind==='page') check($result['label']==='Information','page title fallback');
    }
    $links=[
        ['app=downloads&module=downloads&controller=browse&id=8','category','8'],
        ['index.php?app=downloads&amp;module=downloads&amp;controller=browse','downloads',''],
        ['?app=downloads&module=downloads&controller=view&id=17','download','17'],
        ['/index.php?app=forums&module=forums&controller=topic&id=19&tracking=omit-marker','topic','19'],
        ['app=forums&module=forums&controller=forum&id=43','board','43'],
        ['app=nexus&module=store&controller=store&cat=4','store','4'],
        ['https://example.org/guide','external','https://example.org/guide'],
        ['http://example.org/guide','unmapped',''],
        ['https://user:password@example.org','unmapped',''],
        ['https://example.org/?token=omit-marker','unmapped',''],
        ['//example.org/path','unmapped',''],
        ['javascript:omit-marker','unmapped',''],
        ['app=forums&module=forums&controller=topic&id=12&do=omit-marker','unmapped',''],
        ['app=forums&module=forums&controller=topic&id=12&id=18','unmapped',''],
        ['app=forums&module=forums&controller=topic&id=17x','unmapped','']
    ];
    foreach ($links as $n=>[$url,$kind,$target]) {
        $config=['menu_custom_item_url'=>$url,'menu_custom_item_target_blank'=>'1','unused'=>'omit-marker'];
        $raw=['id'=>20,'app'=>'core','extension'=>'CustomItem','config'=>json_encode($config),'permissions'=>'*'];
        $result=iterator_to_array(projectMenuItems([$raw],['menu_item_20'=>'Guide'],[]))[0];
        check($result['kind']===$kind && $result['target']===$target && !str_contains(json_encode($result),'omit-marker'),"custom destination $n");
        check($result['newTab'] && !$result['restricted'] && $result['label']==='Guide',"custom menu options $n");
    }
    foreach ([4,27] as $category) {
        $row=['id'=>8,'app'=>'core','extension'=>'CustomItem','permissions'=>'*','config'=>json_encode([
            'menu_custom_item_url'=>'app=nexus&module=store&controller=store&cat='.$category])];
        $item=iterator_to_array(projectMenuItems([$row],['menu_item_8'=>'Donate'],[]))[0];
        check($item['kind']==='donate' && $item['target']===(string)$category && $item['audience']==='*',
            'Donation links follow the label and preserve the selected store category');
    }
    $language=getenv('CX_LANGUAGE_ID');
    putenv('CX_LANGUAGE_ID=1');
    try {
        foreach ([4,5] as $version) {
            $sql=sqlFixture($version,'content_').<<<'SQL'
INSERT INTO content_cms_pages (page_id,page_name,page_type,page_seo_name,page_content,unrelated) VALUES (5,'Help','builder','help',NULL,'omit-marker'),(6,'Overview','html','overview','<p>Intro</p>','omit-marker');
INSERT INTO content_cms_page_widget_areas (area_page_id,area_widgets) VALUES (5,'[{"options":{"content":"<p>Nested</p>","other":"omit-marker"}}]');
INSERT INTO content_core_menu (id,app,extension,config,position,parent,permissions,is_menu_child) VALUES (3,'core','Menu','{}',4,0,'*',0),(4,'cms','Pages','{"menu_content_page":5}',1,3,',7,',1),(7,'other','Unsupported','{"private":"omit-marker"}',2,3,NULL,1);
INSERT INTO content_core_sys_lang_words (lang_id,word_key,word_default,word_custom) VALUES (1,'menu_item_3','Main','<b>Resources</b>'),(2,'menu_item_3','omit-marker',NULL),(1,'unknown','omit-marker',NULL);
INSERT INTO content_core_sys_lang_words (lang_id,word_key,word_default,word_custom) VALUES
(1,'reaction_title_1','Like','<b>Me gusta</b>'),(2,'reaction_title_1','Wrong language',NULL),
(1,'reaction_1','Old label',NULL),(1,'reaction_title_2','Gracias','<span>&nbsp;</span>'),
(1,'reaction_title_3','','  '),(1,'reaction_3','Haha',NULL),(1,'core_reaction_4','Confused',NULL);
INSERT INTO content_core_reactions (reaction_id,reaction_title) VALUES
(1,NULL),(2,'Other'),(3,NULL),(4,NULL),(5,'<b>Sad</b>'),(6,'  ');
INSERT INTO content_core_reputation_index (id,app,type,type_id,member_id,reaction,rep_date) VALUES
(1,'forums','pid',80,15,1,101),(2,'forums','pid',82,12,2,102),(3,'forums','pid',80,12,3,103),
(4,'forums','pid',82,15,4,104),(5,'forums','pid',80,12,5,105),(6,'forums','pid',82,15,6,106);
SQL;
            $dest="$dir/content-$version";
            file_put_contents("$dest.sql",$sql);
            $inventory=(new Backup())->convert((string)$version,"$dest.sql",$dest,'content_');
            $manifest=json_decode(file_get_contents("$dest/manifest.json"),true,32,JSON_THROW_ON_ERROR);
            check(array_slice(array_keys($manifest['files']),-3)===['sitePages','menuItems','history'],"$version content order");
            $items=iterator_to_array(readLines("$dest/menuItems.jsonl"),false);
            $site=iterator_to_array(readLines("$dest/sitePages.jsonl"),false);
            $labels=array_column(iterator_to_array(readLines("$dest/reactions.jsonl"),false),'title');
            check($labels===['Me gusta','Gracias','Haha','Confused','Sad','Reaction 6'],"$version localized reaction titles and fallbacks");
            check($site[0]['body']==='Nested' && $site[1]['body']==='Intro',"$version SQL page text");
            check($items[0]['label']==='Resources' && $items[1]['label']==='Help',"$version language override and page fallback");
            check($items[2]['kind']==='unmapped' && $items[2]['restricted'],"$version unknown destination stays restricted");
            check(!str_contains(json_encode([$site,$items]),'omit-marker'),"$version excludes unrelated configuration");
            check($inventory['review']['menu items requiring a destination']===1,"$version menu review count");
        }
    } finally {
        putenv($language===false?'CX_LANGUAGE_ID':'CX_LANGUAGE_ID='.$language);
    }
    echo "Pages and navigation checks passed.\n";
}
