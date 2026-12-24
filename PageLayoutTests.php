<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function pageLayoutLinkTests(TestClient $client,bool $eligible): void {
    foreach (['?p=home'=>'home','?p=board&id=1'=>'board','?p=topic&id=1'=>'topic',
        '?p=downloads'=>'downloads','?p=downloads&category=1'=>'download-category',
        '?p=downloads&id=1'=>'download','?p=page&slug=public-guide'=>'page-1'] as $url=>$type) {
        $html=$client->request($url);
        $doc=new DOMDocument();
        check(@$doc->loadHTML($html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING),'parse rendered page '.$type);
        $xpath=new DOMXPath($doc);
        $links=$xpath->query('//a[@data-page-edit]');
        if ($type==='page-1') {
            check(substr_count($html,'src="editor.js?')===(int)$eligible && !str_contains($html,'data-composer'),
                'only eligible page editors preload the script, without exposing the page form');
        }
        if (!$eligible) {
            check($links->length===0,'no page editing control for ordinary visitors on '.$type);
            continue;
        }
        $href='?p=layouts&type='.$type.($type==='page-1'?'&content=1':'');
        check($links->length===1 && $links->item(0)->getAttribute('href')===$href,'edit link targets the current page type '.$type);
        check($xpath->query('//header//*[contains(concat(" ",normalize-space(@class)," ")," userbar ")]'.
            '//details[@class="menu"][.//a[@href="?p=admin"]]//a[@data-page-edit]')->length===1,
            'single editing link shares the account menu with Administration');
    }
}

function pageLayoutSpanishTests(TestClient $session,bool $eligible,bool $unlocked=false): void {
    // TestClient remembers only the first Set-Cookie. Keep both cookies in a
    // separate client so subsequent English assertions use the same session.
    $client=clone $session;
    $client->action('language-pick',['language'=>'es','back[p]'=>'home']);
    check($client->location==='?p=home' && preg_match('/^Set-Cookie: (cx_lang_[a-f0-9]{12}=es);/mi',$client->headers,$match),
        'Spanish selection issues a language cookie and returns to the forum directory');
    $client->cookie=$session->cookie.'; '.$match[1];
    $html=$client->request($client->location);
    check(str_contains($html,'<html lang="es"') && stripos($client->headers,'Content-Language: es')!==false,
        'Spanish page and response after the first language switch');
    $editor='?p=layouts&type=home';
    if (!$eligible) {
        foreach (['data-page-edit','data-page-drawer','data-page-drop','data-layout-sort','Opening editor...'] as $control)
            check(!str_contains($html,$control),'Spanish forum hides editor markup and labels from visitors: '.$control);
        $client->request($editor,null,403);
        return;
    }
    $doc=new DOMDocument();
    // The translated data attributes can push the charset tag beyond the
    // initial bytes inspected by the legacy HTML parser on PHP 8.3.
    check(@$doc->loadHTML('<?xml encoding="UTF-8"?>'.$html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING),'parse Spanish forum directory');
    $xpath=new DOMXPath($doc);
    $link=$xpath->query('//header//details[@class="menu"]//a[@data-page-edit]')->item(0);
    check($link && $link->getAttribute('href')===$editor,'Spanish edit link keeps its internal layout route');
    check($link->getAttribute('data-page-label')==='Directorio de foros' && trim($link->textContent)==='Editar página',
        'Spanish label and page type in the account menu');
    $dialog=$xpath->query('//dialog[@data-page-drawer]')->item(0);
    check($dialog && !$dialog->hasAttribute('open') && $xpath->query('.//*[@class="page-palette" and @hidden]',$dialog)->length===1,
        'drawer and block palette start closed');
    foreach (['data-page-content'=>'Contenido','data-page-layout'=>'Diseño y bloques','data-page-add'=>'Añadir bloque',
        'data-palette-back'=>'Volver al diseño'] as $attr=>$label)
        check(trim($xpath->query('.//button[@'.$attr.']',$dialog)->item(0)?->textContent??'')===$label,'Spanish drawer control '.$attr);
    foreach (['top'=>'Encima del contenido','side'=>'Barra lateral','bottom'=>'Debajo del contenido'] as $slot=>$label)
        check(trim($xpath->query('.//button[@data-page-drop="'.$slot.'"]',$dialog)->item(0)?->textContent??'')===$label,
            'Spanish palette label for '.$slot);
    $labels=json_decode($xpath->query('//*[@data-cx-labels]')->item(0)?->getAttribute('data-cx-labels')??'{}',true,8,JSON_THROW_ON_ERROR);
    foreach (['Opening editor...'=>'Abriendo el editor…','Saving...'=>'Guardando…',
        'Choose a position'=>'Elegir una posición','Sign in and continue editing'=>'Iniciar sesión y seguir editando'] as $key=>$text)
        check(($labels[$key]??null)===$text,'Spanish editor script label '.$key);
    $panel=$client->request($editor);
    if (!$unlocked) {
        check(str_contains($panel,'value="admin-unlock"') && str_contains($panel,'name="layout_type" value="home"'),
            'Spanish editor asks for administrator confirmation before loading layout settings');
        foreach (['value="layout-save"','value="layout-order"','data-layout-sort','name="heading"','value="layout-reset"'] as $field)
            check(!str_contains($panel,$field) && !str_contains($html,$field),'no layout data or forms before unlock: '.$field);
        return;
    }
    check(!str_contains($panel,'class="layout-plan"') && !str_contains($panel,'class="layout-map"'),
        'layout editor skips the redundant block positions diagram');
    foreach (['value="layout-save"','data-layout-sort','Ajustes de la página','Posición de la barra lateral',
        'Ocultar secciones de la página','Introducción al foro','Texto con formato',
        'Guardar diseño','Restablecer diseño'] as $label)
        check(str_contains($panel,$label),'unlocked Spanish layout panel includes '.$label);
}

function pageLayoutContentTests(TestClient $owner,TestClient $writer,TestClient $reader,TestClient $guest): void {
    $edit='?p=layouts&type=page-1&content=1';
    $owner->request('?p=layouts&type=downloads&content=1',null,404);
    $owner->request($edit.'&id=2',null,404);
    $form=$owner->request($edit);
    foreach (['name="title"','name="body"','value="layout-content"','value="page-1"','name="revision"',
        'Public guide','Public page body'] as $field)
        check(str_contains($form,$field),'custom page editor includes '.$field);
    foreach ([$form,$owner->request('?p=page-editor&id=1'),$owner->request('?p=page-editor')] as $editor) {
        $doc=new DOMDocument();
        check(@$doc->loadHTML($editor,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING),'parse custom page editor');
        $xpath=new DOMXPath($doc);
        $box=$xpath->query('//*[@data-composer and @data-context="page"]')->item(0);
        check($box && substr_count($editor,'src="editor.js?')===1,'page editor has one script and a page-specific composer');
        check($xpath->query('.//textarea[@name="body" and @maxlength="250000" and not(@required)]',$box)->length===1 &&
            $xpath->query('.//*[@data-keep or @type="file"]',$box)->length===0 && !$box->hasAttribute('data-save-key'),
            'custom pages allow long text or empty drafts, without attachments or local storage');
        foreach (['write','source','preview'] as $mode)
            check($xpath->query('.//button[@data-mode="'.$mode.'"]',$box)->length===1,'custom page editor supports '.$mode);
        check($xpath->query('ancestor::form//button[@type="submit"]',$box)->length===1 &&
            $xpath->query('ancestor::form//button[@type="submit" and normalize-space(.)="Save page"]',$box)->length===1,
            'custom page form keeps a single publishing control');
    }
    $preview=['context'=>'page','body'=>"# **Heading**\n**Formatted** <em>\n".str_repeat('x',50001)];
    $reader->action('editor-preview',$preview,403);
    $owner->action('editor-preview',['body'=>str_repeat('x',250001)]+$preview,422);
    $rendered=json_decode($owner->action('editor-preview',$preview,200),true,8,JSON_THROW_ON_ERROR);
    check($rendered['html']==="<h2>**Heading**</h2>\n<strong>Formatted</strong> &lt;em&gt;\n".str_repeat('x',50001),
        'page preview uses page headings and escaped content beyond the discussion limit');
    $before=one('SELECT * FROM site_pages WHERE id=1');
    $layout=pageLayoutRead('page-1');
    $save=['type'=>'page-1','id'=>1,'revision'=>$before['revision'],'title'=>'Updated guide & notes','body'=>'Read **updated content**.'];
    $owner->request('',['action'=>'layout-content']+$save,403);
    $owner->action('layout-content',['body'=>'   ']+$save,422);
    $owner->action('layout-content',['id'=>2]+$save,404);
    $owner->action('layout-content',['type'=>'downloads']+$save,404);
    check(one('SELECT * FROM site_pages WHERE id=1')===$before && !value('SELECT COUNT(*) FROM page_versions')
        && value('SELECT title FROM site_pages WHERE id=2')==='Restricted guide','rejected edits have no side effects');
    configure('homepage_page','1');
    $owner->action('layout-content',$save);
    $owner->action('layout-content',['title'=>'Stale title']+$save,409);
    $after=one('SELECT * FROM site_pages WHERE id=1');
    foreach (['slug','state','access','team'] as $key)
        check($after[$key]===$before[$key],'quick editing preserves '.$key);
    check($after['revision']===$before['revision']+1 && $after['title']===$save['title'] && $after['body']===$save['body']
        && setting('homepage_page')==='1' && pageLayoutRead('page-1')===$layout,'content revision is independent of layout and homepage');
    $history=rows('SELECT revision,title,slug,body,author FROM page_versions WHERE page=1');
    check($history===[['revision'=>$after['revision'],'title'=>$save['title'],'slug'=>$before['slug'],'body'=>$save['body'],'author'=>1]],
        'one attributed version for a successful edit');
    foreach (['','?p=page&slug=public-guide'] as $url) {
        $html=$guest->request($url);
        check(!str_contains($html,'src="editor.js?') && substr_count($owner->request($url),'src="editor.js?')===1,
            'only eligible administrators receive the editor script on a custom homepage and its direct URL');
        check(str_contains($html,'Updated guide &amp; notes') && str_contains($html,'<strong>updated content</strong>')
            && str_contains($html,'Public page extra') && !str_contains($html,'Public page body'),
            'the homepage and original URL display the saved page with existing blocks');
    }
    configure('homepage_page','0');
    $id=add('site_pages',['title'=>'Editors only','slug'=>'editors-only','body'=>'Draft instructions','updated'=>1,
        'access'=>'groups','team'=>1,'state'=>'published']);
    $owner->action('layout-content',['id'=>$id,'type'=>'page-'.$id,'revision'=>1,'title'=>'Updated instructions',
        'body'=>'Editorial checklist','access'=>'public','team'=>'','state'=>'draft','slug'=>'new-address']);
    check(one('SELECT access,team,state,slug FROM site_pages WHERE id=?',[$id])===
        ['access'=>'groups','team'=>1,'state'=>'published','slug'=>'editors-only'],'content editing cannot change audience or address');
    $guest->request('?p=page&slug=editors-only',null,404);
    $reader->request('?p=page&slug=editors-only',null,404);
    check(str_contains($writer->request('?p=page&slug=editors-only'),'Editorial checklist'),'authorized group sees revised content');
    $draft=add('site_pages',['title'=>'Working copy','slug'=>'working-copy','body'=>'Notes','updated'=>1,'access'=>'public','state'=>'draft']);
    $owner->action('layout-content',['id'=>$draft,'type'=>'page-'.$draft,'revision'=>1,'title'=>'Working copy','body'=>'']);
    check(one('SELECT state,body FROM site_pages WHERE id=?',[$draft])===['state'=>'draft','body'=>''],'draft body may be cleared');
}

function pageLayoutDonationTests(TestClient $owner,TestClient $guest,TestClient $reader,callable $act): void {
    $editor='?p=layouts&type=downloads';
    $add=$editor.'&add=donations';
    $page='?p=downloads';
    check(!str_contains($owner->request($editor),'add=donations'),'no donation palette item without configured goals');
    $owner->request($add,null,409);
    $fields=['message'=>'Support <events>','currency'=>'USD','target'=>40000,'opening'=>5000,'enabled'=>1];
    $first=add('donation_goals',['title'=>'Equipment & supplies']+$fields);
    $second=add('donation_goals',['title'=>'Meetup costs']+$fields);
    $form=$owner->request($add);
    check(str_contains($form,'name="goal"') && str_contains($form,'Equipment &amp; supplies') &&
        str_contains($form,'Meetup costs'),'block editor offers both donation goals');
    configure('commerce_access','public');
    $block=['kind'=>'donations','placement'=>'side','title'=>'Support <us>','body'=>'Ignore this content',
        'audience'=>'everyone','enabled'=>'on','goal'=>$first];
    foreach (['','0','1.0','1234567890'] as $invalid) $act('block-save',['goal'=>$invalid]+$block,422);
    $preview=$owner->action('layout-block-preview',['id'=>0,'type'=>'downloads','revision'=>pageLayoutRevision('downloads')]+$block,200);
    $html=json_decode($preview,true,8,JSON_THROW_ON_ERROR)['html'];
    foreach (['Support &lt;us&gt;','Equipment &amp; supplies','Support &lt;events&gt;','<progress','goal='.$first.'"'] as $part)
        check(str_contains($html,$part),'donation preview includes '.$part);
    check(!str_contains($html,'Ignore this content') && pageLayoutRead('downloads')['items']===[],'preview ignores free text and never saves');
    $act('block-save',$block);
    check(str_contains($owner->request($editor),'add=donations'),'a second donation goal remains available');
    $act('block-save',['goal'=>$second,'title'=>'Meetup fund','placement'=>'bottom','audience'=>'members']+$block);
    $items=pageLayoutRead('downloads')['items'];
    check(array_column($items,'goal')===[$first,$second] && $items[0]['body']==='','layout stores goal references only');
    $public=$guest->request($page);
    check(str_contains($public,'Equipment &amp; supplies') && !str_contains($public,'Meetup costs'),'block audience restricts published goals');
    check(substr_count($reader->request($page),'class="stack donation-goal"')===2,'members see both published goals');
    configure('commerce_access','members');
    check(!str_contains($guest->request($page),'Support &lt;us&gt;'),'store access hides the entire card for guests');
    query('UPDATE donation_goals SET enabled=0 WHERE id=?',[$first]);
    $admin=$owner->request($page);
    check(!str_contains($admin,'Support &lt;us&gt;') && !str_contains($admin,'data-page-block="1"') &&
        str_contains($admin,'Meetup costs') && str_contains($admin,'data-page-block="2"'),'closing a goal hides its block and marker only');
    $broken=pageLayoutRead('downloads');
    $broken['items'][1]['goal']='bad';
    configure('page_layout_downloads',json_encode($broken,JSON_THROW_ON_ERROR));
    check(pageLayoutRead('downloads')===null && !str_contains($reader->request($page),'Meetup costs'),'invalid goal references fail closed');
    $owner->action('layout-reset',['type'=>'downloads','revision'=>pageLayoutRevision('downloads'),'confirm'=>'on']);
}

function pageLayoutUnlockTests(TestClient $owner,#[SensitiveParameter] string $password): void {
    $edit='?p=layouts&type=page-1&content=1';
    $destination=['destination'=>'layouts','layout_type'=>'page-1','layout_content'=>'1'];
    $locked=$owner->request($edit);
    foreach ($destination as $key=>$value)
        check(str_contains($locked,'name="'.$key.'" value="'.$value.'"'),'administrator prompt preserves '.$key);
    check(!str_contains($locked,'Updated guide') && !str_contains($locked,'updated content'),'locked prompt excludes page contents');
    $owner->action('admin-unlock',['password'=>$password]+$destination);
    check($owner->location===$edit,'successful unlock returns the editor to the selected custom page');
    check(str_contains($owner->request($owner->location),'value="layout-content"'),'redirect opens the content form');
    $owner->action('admin-lock');
    $owner->request($edit);
    $owner->action('admin-unlock',['password'=>$password,'layout_type'=>'https://example.test/']+$destination);
    check($owner->location==='?p=layouts','unknown external layout destinations fall back to the local directory');
}

function pageLayoutMenuTests(TestClient $guest,TestClient $reader,TestClient $writer,TestClient $owner): void {
    require_once __DIR__.'/Content.php';
    configure('navigation','custom');
    configure('custom_more','1');
    configure('imported_navigation','1');
    $visible=['enabled'=>1,'access'=>'public'];
    add('menu_items',['label'=>'Explore links','kind'=>'dropdown','position'=>10]+$visible);
    add('menu_items',['label'=>'Recent projects','kind'=>'activity','position'=>20]+$visible);
    add('menu_items',['label'=>'External handbook','kind'=>'external','target'=>'https://example.test/guide',
        'position'=>30,'parent'=>1,'separate'=>1]+$visible);
    add('menu_items',['label'=>'Team resources','kind'=>'dropdown','position'=>40]+$visible);
    add('menu_items',['label'=>'Editor board','kind'=>'board','target'=>'1','position'=>50,'parent'=>1,
        'access'=>'groups','team'=>1]+$visible);
    add('menu_items',['label'=>'Restricted destination','kind'=>'topic','target'=>'2','position'=>60]+$visible);
    add('menu_items',['label'=>'Disabled shortcut','kind'=>'members','position'=>70,'enabled'=>0]+$visible);
    $read=static fn():array=>array_column(rows('SELECT * FROM menu_items ORDER BY position,id'),null,'id');
    $before=$read();
    $revision=menuOrderRevision($before);
    $order=['main'=>[3,4,1,6],'menu-1'=>[2,7],'menu-4'=>[5]];
    $fields=['id'=>0,'order'=>json_encode($order,JSON_THROW_ON_ERROR),'revision'=>$revision];
    check(str_contains($owner->request('?p=menus'),$revision),'editor sends the menu order revision');
    foreach ([$guest,$reader] as $client) $client->action('menu-order',$fields,403);
    foreach ([
        ['main'=>[3,4,6],'menu-1'=>[2,7,1],'menu-4'=>[5]],
        ['main'=>[3,4,6],'menu-1'=>[2,7],'menu-4'=>[5,1]],
        ['main'=>[3,4,1,6],'menu-1'=>[2,7,5]],
        ['main'=>[3,4,1,6],'menu-1'=>[2,7],'menu-2'=>[5]],
        ['menu-1'=>[2]]+$order,
        ['menu-1'=>[2,7,3]]+$order,
        ['menu-4'=>[99]]+$order,
        ['menu-4'=>['5']]+$order,
    ] as $bad) $owner->action('menu-order',['order'=>json_encode($bad)]+$fields,422);
    check($read()===$before,'invalid moves preserve every menu row, even when a dropdown starts empty');
    $owner->action('menu-order',$fields);
    $after=$read();
    $owner->action('menu-order',$fields,409);
    check($read()===$after && menuOrderRevision($after)!==$revision,'stale menu edits rejected');
    foreach ($order as $slot=>$ids) {
        $parent=$slot==='main'?null:(int)substr($slot,5);
        $children=array_filter($after,static fn($item)=>$item['parent']===$parent);
        check(array_keys($children)===$ids,'saved menu order in '.$slot);
    }
    $moved=array_flip(['position','parent','revision']);
    foreach ($after as $id=>$item)
        check(array_diff_key($item,$moved)===array_diff_key($before[$id],$moved),
            'menu move preserves link target, audience, team and flags');
    check(setting('navigation')==='custom' && setting('custom_more')==='1' && setting('imported_navigation')==='1',
        'menu order does not change navigation mode');
    $html=$guest->request();
    check(str_contains($html,'href="https://example.test/guide" target="_blank" rel="noopener noreferrer">External handbook')
        && str_contains($html,'Recent projects') && !str_contains($html,'Team resources')
        && !str_contains($html,'Disabled shortcut') && !str_contains($html,'Restricted destination'),
        'reordered navigation keeps target checks and hides empty groups');
    check(str_contains($writer->request(),'Editor board') && !str_contains($reader->request(),'Editor board'),
        'reparented group links keep their audience');
    $owner->action('menu-order',['id'=>0,'revision'=>menuOrderRevision($after),
        'order'=>'{"main":[3,4,1,6],"menu-1":[2,7,5],"menu-4":[]}']);
    $final=$read();
    check($final[5]['parent']===1,'a dropdown may be emptied');
    // A public child of a group-only dropdown still inherits the group restriction.
    query("UPDATE menu_items SET access='groups',team=1,revision=revision+1 WHERE id=1");
    $limited=$read();
    $rev=menuOrderRevision($limited);
    foreach (['{"main":[3,4,1,6,2],"menu-1":[7,5],"menu-4":[]}',
        '{"main":[3,4,1,6],"menu-1":[7,5],"menu-4":[2]}'] as $move)
        $owner->action('menu-order',['id'=>0,'revision'=>$rev,'order'=>$move],422);
    check($read()===$limited && !str_contains($guest->request(),'Recent projects') &&
        str_contains($writer->request(),'Recent projects'),'moving a child cannot bypass a restrictive parent');
    $owner->action('menu-order',['revision'=>$rev]+$fields);
    $final=$read();
    check($final[5]['parent']===4 && !str_contains($reader->request(),'Editor board') &&
        str_contains($writer->request(),'Editor board'),'explicit child restriction survives moving out of matching group');
    $owner->action('admin-lock');
    $owner->request('?p=menus');
    $owner->action('menu-order',['revision'=>menuOrderRevision($final)]+$fields,403);
    check($read()===$final,'locking administration immediately revokes menu edits');
}

function pageLayoutOrderTests(TestClient $owner,TestClient $reader,callable $act): void {
    $before=pageLayoutRead('downloads');
    $order=['top'=>[4,2],'side'=>[3],'bottom'=>[1]];
    $fields=['type'=>'downloads','revision'=>$before['revision'],'id'=>0,'order'=>json_encode($order)];
    $reader->action('layout-order',$fields,403);
    foreach (['not JSON','{"top":[4,2],"side":[3]}','{"top":[4,2],"side":[3],"bottom":[4]}',
        '{"top":[4,2],"side":[3],"bottom":[99]}','{"top":[4,2],"side":[3],"bottom":["1"]}',
        '{"top":[4,2],"side":[3],"bottom":[1],"other":[]}'] as $invalid)
        $act('order',['order'=>$invalid]+$fields,422);
    $act('order',$fields);
    $act('order',$fields,409);
    preg_match_all('/<section data-page-block="(\d+)"/',$owner->request('?p=downloads'),$marked);
    check($marked[1]===['4','2','3','1'],'editor follows the saved order without renumbering blocks');
    $items=pageLayoutRead('downloads')['items'];
    $original=array_column($before['items'],null,'id');
    foreach ($order as $slot=>$ids) {
        $selected=array_filter($items,static fn($item)=>$item['placement']===$slot);
        check(array_column($selected,'id')===$ids,'drag order in '.$slot);
        foreach ($selected as $item)
            check($item==array_replace($original[$item['id']],['placement'=>$slot]),'moving keeps all other block fields');
    }
    $act('order',['id'=>0,'order'=>'{"top":[1,4],"side":[2],"bottom":[3]}']);
}

function pageLayoutSidebarTests(TestClient $guest,TestClient $reader,TestClient $owner,callable $act): void {
    $legacy=blockDefaults();
    $text=['kind'=>'text','title'=>'Existing block','enabled'=>true,'audience'=>'everyone'];
    $legacy[]=['id'=>5,'placement'=>'both','body'=>'Original sidebar']+$text;
    $legacy[]=['id'=>6,'placement'=>'bottom','body'=>'Original footer']+$text;
    $original=json_encode($legacy,JSON_THROW_ON_ERROR);
    configure('sidebar_blocks',$original);
    $order=['revision'=>setting('sidebar_revision','1'),'order'=>'{"all":[6,5,4,3,2,1]}','id'=>0];
    $reader->action('block-order',$order,403);
    foreach (['invalid','{"all":[6,5,4,3,2]}','{"all":[6,5,4,3,2,6]}','{"all":[6,5,4,3,2,0]}'] as $bad)
        $owner->action('block-order',['order'=>$bad]+$order,422);
    check(setting('sidebar_blocks')===$original && setting('sidebar_revision','1')===$order['revision'],
        'invalid ordering does not affect the existing sidebar');
    $owner->action('block-order',$order);
    $owner->action('block-order',$order,409);
    check(blockLayout()===array_reverse($legacy),'sidebar reorder preserves saved visibility, positions and content');
    $original=setting('sidebar_blocks');
    configure('intro','Original introduction');
    configure('online_visibility','all');
    $block=['id'=>0,'placement'=>'side','enabled'=>'on','audience'=>'guests','kind'=>'text','title'=>'Custom block'];
    $act('block-save',['type'=>'home','body'=>'Home visitors']+$block);
    $act('block-save',['type'=>'board','body'=>'Board visitors']+$block);
    $act('block-save',['type'=>'home','kind'=>'stats','title'=>'Guest statistics']+$block);
    foreach ([''=>'Home visitors','?p=board&id=1'=>'Board visitors'] as $url=>$notice) {
        $html=$guest->request($url);
        check(substr_count($html,'aria-label="Community sidebar"')===1 && str_contains($html,$notice)
            && str_contains($html,'Original sidebar'),'one combined sidebar on '.$url);
        check(!str_contains($reader->request($url),$notice),'guest block stays hidden from members');
    }
    $home=$guest->request();
    check(str_contains($home,'Guest statistics') && !str_contains($home,'Member Statistics')
        && str_contains($reader->request(),'Member Statistics'),'only visible presets displace existing panels');
    // The public description can still be present in the head as SEO metadata.
    check(str_contains($home,'<p>Original introduction</p>') && str_contains($home,'class="presence card"')
        && str_contains($home,'Original footer'),'original home sections visible');
    $act('save',['type'=>'home','side'=>'left','hidden[0]'=>'intro','hidden[1]'=>'online',
        'hidden[2]'=>'sidebar','hidden[3]'=>'bottom']);
    $home=$guest->request();
    foreach (['Original sidebar','Original footer','<p>Original introduction</p>','class="presence card"'] as $part)
        check(!str_contains($home,$part),'home hides only selected sections: '.$part);
    check(str_contains($home,'Home visitors') && str_contains($home,'page-layout-left')
        && str_contains($home,'Public forum') && str_contains($guest->request('?p=board&id=1'),'Original sidebar'),
        'hiding the home sidebar preserves new blocks, forums and board sidebars');
    $default=setting('default_theme','1');
    configure('default_theme','3');
    $night=$guest->request();
    check(str_contains($night,'class="skyline"') && !str_contains($night,'<p>Original introduction</p>'),
        'hidden introduction in a built-in dark banner');
    add('theme_fields',['theme'=>3,'name'=>'art_banner_key','value'=>'1122334455667788']);
    $banner=$guest->request();
    check(str_contains($banner,'class="spotlight card"') && !str_contains($banner,'<p>Original introduction</p>'),
        'hidden introduction with banner artwork');
    add('theme_fields',['theme'=>3,'name'=>'import_header','value'=>'mast']);
    $mast=$guest->request();
    check(str_contains($mast,'source-title') && !str_contains($mast,'class="source-intro"'),
        'hidden introduction on an imported masthead');
    configure('default_theme',$default);
    $act('save',['type'=>'board','side'=>'left','hidden[0]'=>'sidebar']);
    $board=$guest->request('?p=board&id=1');
    check(str_contains($board,'Board visitors') && str_contains($board,'page-layout-left')
        && !str_contains($board,'Original sidebar'),'board layout can hide its own original sidebar');
    check(!str_contains($reader->request('?p=board&id=1'),'aria-label="Community sidebar"'),'no empty sidebar for members');
    $guest->request('?p=board&id=2',null,404);
    foreach (['home','board'] as $type) $act('reset',['type'=>$type,'confirm'=>'on']);
    check(setting('sidebar_blocks')===$original && str_contains($guest->request(),'Original footer')
        && str_contains($guest->request('?p=board&id=1'),'Original sidebar'),'resets preserve existing blocks');
}

function pageLayoutTests(string $dir): void {
    global $db;
    require_once __DIR__.'/PageLayouts.php';
    $old=$db??null;
    $site=$dir.'/layout-'.bin2hex(random_bytes(8));
    ensure(mkdir($site.'/private',0700,true),'Cannot create layout fixture.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/private','CX_DB_DRIVER'=>'sqlite','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,
        'CX_SECURITY_PROFILE'=>'standard','CX_CHALLENGE_LOGIN'=>null,'CX_CAPTCHA_MODE'=>'off','CX_AUDIT_KEY'=>null] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        configure('title','Page editor fixture');
        $password=bin2hex(random_bytes(20));
        $hash=passwordFor($password);
        foreach (['Owner'=>'admin','Writer'=>'member','Reader'=>'member','Helper'=>'moderator'] as $name=>$role)
            add('users',['name'=>$name,'role'=>$role,'email'=>strtolower($name).'@example.test','password'=>$hash,'joined'=>1]);
        add('teams',['name'=>'Editors']);
        add('membership',['team'=>1,'user'=>2]);
        foreach (['public'=>'Public','admin'=>'Restricted'] as $access=>$name) {
            add('site_pages',['title'=>$name.' guide','slug'=>strtolower($name).'-guide','body'=>$name.' page body',
                'state'=>'published','access'=>$access,'updated'=>1]);
            $board=add('boards',['name'=>$name.' forum','access'=>$access]);
            $topic=add('topics',['board'=>$board,'author'=>1,'title'=>$name.' discussion','created'=>1,'updated'=>1]);
            add('posts',['topic'=>$topic,'author'=>1,'body'=>'Original post','created'=>1]);
            $group=add('collections',['name'=>$name.' category','access'=>$access]);
            add('downloads',['collection'=>$group,'title'=>$name.' toolkit','description'=>'Original details','hits'=>10,
                'author'=>1,'created'=>1,'updated'=>1]);
        }
        // The discovery panel appears only for six or more visible listings.
        for ($n=1;$n<=5;$n++)
            add('downloads',['collection'=>1,'title'=>'Sample '.$n,'description'=>'Public file','created'=>1,'updated'=>1]);
        $types=pageLayoutTypes();
        foreach (['home','board','topic','members','activity','downloads','download'] as $type)
            check(isset($types[$type]) && pageLayoutRead($type)['items']===[],'empty layout for '.$type);

        withServer($site,static function(string $origin) use($password): void {
            $login=static function(string $name) use($origin,$password):TestClient {
                $client=new TestClient($origin,false);
                $client->request('?p=login');
                $client->action('login',['email'=>$name.'@example.test','password'=>$password]);
                $client->request();
                return $client;
            };
            $guest=new TestClient($origin);
            $owner=$login('owner');
            $writer=$login('writer');
            $reader=$login('reader');
            $moderator=$login('helper');
            $page='?p=downloads';
            $editor='?p=layouts&type=downloads';
            $initial=pageLayoutRead('downloads');
            $banner=['heading'=>'Tools & <guides>','intro'=>'Read **these notes** first.','side'=>'left'];
            $post=$banner+['type'=>'downloads','revision'=>'1'];
            check($initial['revision']==='1' && str_contains($guest->request($page),'Public toolkit'),'unmodified catalog');
            $edit='?p=layouts&type=page-1&content=1';
            $draft=['id'=>'0','kind'=>'text','type'=>'downloads','revision'=>'1','title'=>'Public <draft>',
                'placement'=>'side','audience'=>'everyone','body'=>'My **private draft**'];
            $editPost=['type'=>'page-1','id'=>1,'revision'=>1,'title'=>'Unexpected edit','body'=>'Unexpected change'];
            foreach ([$guest,$reader,$moderator] as $visitor) {
                pageLayoutLinkTests($visitor,false);
                pageLayoutSpanishTests($visitor,false);
                $visitor->request($edit,null,403);
                $visitor->action('layout-content',$editPost,403);
                $visitor->request($editor,null,403);
                $visitor->action('layout-save',$post,403);
                $visitor->action('layout-block-preview',$draft,403);
            }
            pageLayoutLinkTests($owner,true);
            pageLayoutSpanishTests($owner,true);
            $owner->action('editor-preview',['context'=>'page','body'=>'Private preview'],403);
            check(str_contains($owner->request($edit),'value="admin-unlock"'),'content editing still requires administrator unlock');
            $owner->action('layout-content',$editPost,403);
            check(str_contains($owner->request($editor),'value="admin-unlock"'),'editing requires administrator unlock');
            $owner->action('layout-save',$post,403);
            $owner->action('layout-block-preview',$draft,403);
            $owner->unlockAdmin($password);
            pageLayoutLinkTests($owner,true);
            pageLayoutSpanishTests($owner,true,true);
            $index=$owner->request('?p=layouts');
            check(str_contains($index,'type=downloads'),'editor links to catalog layout');
            foreach (['?p=layouts&type=unknown',$editor.'&id=8',$editor.'&add=unknown',$editor.'&add=text&id=1'] as $bad)
                $owner->request($bad,null,404);
            $form=$owner->request($editor);
            foreach (['heading','intro','side','revision','type','csrf'] as $field)
                check(str_contains($form,'name="'.$field.'"'),'layout input '.$field);
            $owner->request('',['action'=>'layout-block-preview']+$draft,403);
            $preview=static function(array $changes=[]) use($owner,$draft):string {
                $reply=$owner->action('layout-block-preview',$changes+$draft,200);
                return json_decode($reply,true,8,JSON_THROW_ON_ERROR)['html'];
            };
            $sample=$preview();
            check(str_contains($sample,'<strong>private draft</strong>') && str_contains($sample,'Public &lt;draft&gt;'),
                'unsaved text block uses post formatting and escapes title');
            check(str_contains($preview(['kind'=>'html','body'=>'<p><strong>Bold</strong></p>']),'<strong>Bold</strong>'),
                'unsaved safe HTML uses the same renderer');
            check(str_contains($preview(['title'=>'','body'=>'']),'Block content'),'empty fields get preview placeholders');
            foreach (['activity','events','stats','downloads'] as $kind) {
                $html=$preview(['kind'=>$kind,'body'=>'do not render the text field']);
                check(!str_contains($html,'do not render the text field'),'preset uses live data '.$kind);
            }
            foreach ([['kind'=>'html','body'=>'<script>alert(1)</script>'],['kind'=>'raw'],['placement'=>'elsewhere'],
                ['audience'=>'group-999'],['body'=>str_repeat('x',4001)],['start'=>'2026-02-31']] as $bad)
                $owner->action('layout-block-preview',$bad+$draft,422);
            $owner->action('layout-block-preview',['revision'=>'stale']+$draft,409);
            $owner->action('layout-block-preview',['id'=>'3']+$draft,404);
            $owner->action('layout-block-preview',['type'=>'admin']+$draft,404);
            check(pageLayoutRead('downloads')===$initial && !str_contains($guest->request($page),'private draft'),
                'previewing never persists a draft or changes revision');
            $add=$owner->request($editor.'&add=text');
            foreach (['title','body','placement','audience','enabled','start','end','revision','type','csrf'] as $field)
                check(str_contains($add,'name="'.$field.'"'),'block input '.$field);
            check(str_contains($add,'Editors') && str_contains($add,'group-1'),'group picker');
            $owner->request('',['action'=>'layout-save']+$post,403);
            $owner->action('layout-save',['type'=>'page-404']+$post,404);
            $owner->action('layout-save',['type'=>'admin']+$post,404);
            $owner->action('layout-save',['hidden[0]'=>'sidebar']+$post,422);
            $owner->action('layout-save',['hidden[0]'=>'discovery','hidden[1]'=>'discovery']+$post,422);
            foreach (['side'=>'unsupported','heading'=>str_repeat('a',121),'intro'=>str_repeat('b',2001)] as $key=>$invalid)
                $owner->action('layout-save',[$key=>$invalid]+$post,422);
            check(pageLayoutRead('downloads')===$initial,'rejected saves leave layout intact');
            $owner->action('layout-save',$post);
            $owner->action('layout-save',['heading'=>'Stale']+$post,409);
            $html=$guest->request($page);
            check(str_contains($html,'Tools &amp; &lt;guides&gt;') && str_contains($html,'<strong>these notes</strong>') &&
                str_contains($html,'Public toolkit'),'escaped heading, formatted intro and original listing');
            check(!str_contains($guest->request($page.'&id=1'),'these notes'),'listing and detail layouts are independent');

            $act=static function(string $action,array $fields=[],int $status=303) use($owner):void {
                $type=$fields['type']??'downloads';
                $before=pageLayoutRead($type);
                $owner->action('layout-'.$action,$fields+['type'=>$type,'revision'=>$before['revision']],$status);
                $after=pageLayoutRead($type);
                check($status===303?$after['revision']!==$before['revision']:$before===$after,'revision after '.$action);
            };
            check(str_contains($html,'class="catalog-discovery"'),'default catalog includes discovery');
            $act('save',['hidden[0]'=>'discovery']+$banner);
            $basic=$guest->request($page);
            check(!str_contains($basic,'class="catalog-discovery"') && str_contains($basic,'Public toolkit'),
                'hiding discovery keeps the file listing');
            $act('save',$banner);
            check(str_contains($guest->request($page),'class="catalog-discovery"'),'discovery can be restored');
            $act('save',['type'=>'download-category','heading'=>'Category heading','side'=>'right']);
            check(str_contains($guest->request($page.'&category=1'),'Category heading') &&
                !str_contains($guest->request($page),'Category heading'),'independent download category layout');
            $guest->request($page.'&category=2',null,404);
            $text=['id'=>0,'kind'=>'text','title'=>'Opening notice','body'=>'**First notice** <em>literal</em>',
                'placement'=>'top','audience'=>'everyone','enabled'=>'on','start'=>'','end'=>''];
            foreach ([['placement'=>'unknown'],['audience'=>'group-99'],['kind'=>'unknown'],['body'=>' '],
                ['title'=>str_repeat('t',101)],['body'=>str_repeat('b',4001)],
                ['start'=>'2025-02-29'],['start'=>'2030-01-02','end'=>'2030-01-01'],
                ['kind'=>'html','body'=>'<p class="example">Unsupported attribute</p>']] as $bad)
                $act('block-save',$bad+$text,422);
            $act('block-save',$text);
            $act('block-save',['title'=>'Side notice','placement'=>'side','body'=>'<p><strong>Markup</strong></p>','kind'=>'html']+$text);
            $act('block-save',['title'=>'Closing notice','placement'=>'bottom','body'=>'End of catalog']+$text);
            $act('block-save',['title'=>'Second notice','body'=>'More information']+$text);
            $html=$guest->request($page);
            foreach ([$html,$reader->request($page),$moderator->request($page)] as $ordinary)
                check(!str_contains($ordinary,'data-page-block='),'no editing markers for visitors without editing access');
            $cards=$owner->request($page);
            check(substr_count($cards,'data-page-block=')===4,'one direct editing marker per visible block');
            foreach ([1=>'Opening notice',2=>'Side notice',3=>'Closing notice',4=>'Second notice'] as $id=>$title)
                check(preg_match('/<section [^>]*data-page-block="'.$id.'"[^>]*><h2>'.$title.'<\/h2>/',$cards)===1,
                    'id on the matching outer block card '.$title);
            check(str_contains($html,'<strong>First notice</strong>') && str_contains($html,'&lt;em&gt;literal&lt;/em&gt;') &&
                str_contains($html,'<p><strong>Markup</strong></p>') && str_contains($html,'page-layout-left'),'text, safe HTML and left sidebar');
            $ordered=static function(string $html,array $parts):void {
                $next=0;
                foreach ($parts as $part) {
                    $offset=strpos($html,$part,$next);
                    check($offset!==false,'expected in order: '.$part);
                    $next=$offset+strlen($part);
                }
            };
            $ordered($html,['Opening notice','Second notice','Public toolkit','Closing notice']);
            pageLayoutOrderTests($owner,$reader,$act);
            $act('block-move',['id'=>4,'direction'=>'up']);
            $ordered($guest->request($page),['Second notice','Opening notice','Public toolkit','Closing notice']);
            $act('block-move',['id'=>4,'direction'=>'up'],422);
            $act('block-move',['id'=>4,'direction'=>'down']);
            $ordered($guest->request($page),['Opening notice','Second notice']);
            $act('block-toggle',['id'=>4]);
            check(!str_contains($guest->request($page),'Second notice'),'disabled content disappears');
            check(!str_contains($owner->request($page),'data-page-block="4"'),'no editing marker for disabled content');
            $act('block-toggle',['id'=>4]);
            check(str_contains($guest->request($page),'Second notice'),'re-enabled content reappears');
            $act('block-delete',['id'=>4],422);
            $act('block-delete',['id'=>4,'confirm'=>'on']);
            check(!str_contains($guest->request($page),'Second notice'),'confirmed deletion');
            $act('block-toggle',['id'=>4],404);
            check(str_contains($owner->request($editor.'&id=1'),'Opening notice'),'existing block can be edited');
            $edited=['id'=>1,'title'=>'Editorial bulletin','body'=>'Upcoming changes']+$text;
            $visitors=[$guest,$writer,$reader,$moderator,$owner];
            foreach (['group-1'=>[1],'admin'=>[4],'staff'=>[3,4],'guests'=>[0],'members'=>[1,2,3,4]] as $audience=>$allowed) {
                $act('block-save',['audience'=>$audience]+$edited);
                check(str_contains($owner->request($page),'data-page-block="1"')===in_array(4,$allowed,true),
                    'editing markers respect block audience '.$audience);
                foreach ($visitors as $index=>$visitor)
                    check(str_contains($visitor->request($page),'Upcoming changes')===in_array($index,$allowed,true),
                        'audience '.$audience.' visitor '.$index);
            }
            foreach ([['start'=>'2099-01-01'],['end'=>'2000-01-01']] as $window) {
                $act('block-save',$window+$edited);
                check(!str_contains($guest->request($page),'Editorial bulletin'),'outside the publication window');
                check(!str_contains($owner->request($page),'data-page-block="1"'),'no editing marker outside the publication window');
            }
            $act('block-save',['start'=>gmdate('Y-m-d'),'end'=>gmdate('Y-m-d')]+$edited);
            check(str_contains($guest->request($page),'Editorial bulletin'),'inclusive publication dates');

            foreach (['activity','events','downloads','stats'] as $kind)
                $act('block-save',['type'=>'download','kind'=>$kind,'title'=>'Panel '.$kind,'placement'=>'side','body'=>'']+$text);
            $owner->request('?p=layouts&type=download&add=activity',null,409);
            $act('block-save',['type'=>'download','kind'=>'activity','body'=>'']+$text,422);
            $detail=$guest->request($page.'&id=1');
            $panels=$owner->request($page.'&id=1');
            check(substr_count($panels,'data-page-block=')===4 && !str_contains($detail,'data-page-block='),
                'all four live blocks have editor-only markers');
            foreach (['Panel activity','Panel events','Panel downloads','Panel stats','Original details','Public discussion'] as $part)
                check(str_contains($detail,$part),'live detail layout '.$part);
            check(!str_contains($detail,'Restricted discussion') && !str_contains($detail,'Restricted toolkit'),
                'dynamic blocks respect parent access checks');
            $guest->request($page.'&id=2',null,404);
            $act('reset',[],422);
            $act('reset',['confirm'=>'on']);
            $reset=$guest->request($page);
            check(!str_contains($reset,'Editorial bulletin') && !str_contains($reset,'these notes') && str_contains($reset,'Public toolkit')
                && str_contains($guest->request($page.'&id=1'),'Panel activity'),'reset affects one layout only');
            $act('block-save',['audience'=>'admin']+$text);
            $saved=pageLayoutRead('downloads');
            $saved['items'][0]['audience']='unrecognized';
            configure('page_layout_downloads',json_encode($saved,JSON_THROW_ON_ERROR));
            check(pageLayoutRead('downloads')===null && !str_contains($guest->request($page),'Opening notice'),
                'invalid stored audiences never fall back to public');
            $recovery=$owner->request($editor);
            check(str_contains($recovery,'value="layout-reset"') && !str_contains($recovery,'value="layout-save"'),
                'a damaged layout offers recovery only');
            $owner->action('layout-reset',['type'=>'downloads','revision'=>pageLayoutRevision('downloads'),'confirm'=>'on']);
            check(pageLayoutRead('downloads')['items']===[],'recovery clears unreadable configuration');
            $owner->request('?p=layouts&type=page-1');
            $act('block-save',['type'=>'page-1','body'=>'Public page extra']+$text);
            $act('block-save',['type'=>'page-2','body'=>'Private page extra']+$text);
            $guide=$guest->request('?p=page&slug=public-guide');
            check(str_contains($guide,'Public page extra') && !str_contains($guide,'Private page extra'),
                'custom page layouts are independent');
            $guest->request('?p=page&slug=restricted-guide',null,404);
            configure('homepage_page','1');
            $ordered($guest->request(),['Public page extra','Public page body']);
            configure('homepage_page','0');
            check(setting('sidebar_blocks')==='' && str_contains($guest->request(),'Member Statistics'),'legacy sidebar unchanged');
            // Start the sidebar cases with a new write window for the fixture owner.
            query('DELETE FROM limits WHERE bucket=?',[hash('sha256','write:1')]);
            pageLayoutSidebarTests($guest,$reader,$owner,$act);
            pageLayoutContentTests($owner,$writer,$reader,$guest);
            pageLayoutMenuTests($guest,$reader,$writer,$owner);
            pageLayoutUnlockTests($owner,$password);
            pageLayoutDonationTests($owner,$guest,$reader,$act);
        });
        verifyDatabase();
        echo "Page layout, scheduling, audience, block order and menu order checks passed.\n";
    } finally {
        $db=$old;
        foreach ($restore as $name=>$value) putenv($value===false?$name:$name.'='.$value);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-layouts-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create a temporary page layout fixture.');
    try {
        pageLayoutTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
