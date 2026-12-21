<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/ThemePalette.php';
function themeTests(string $dir): void {
    global $db;
    $pw=bin2hex(random_bytes(16));
    putenv('CX_PASSWORD='.$pw);
    putenv('CX_DATA='.$dir.'/themes');
    child(['install','owner@example.test','Owner','Theme tests']);
    $db=connect();
    add('users',['name'=>'Reader','email'=>'reader@example.test','joined'=>time(),'password'=>passwordFor($pw)]);
    withServer($dir,function($base) use($pw) {
        $guest=new TestClient($base);
        $owner=new TestClient($base);
        $member=new TestClient($base);
        foreach (['owner','reader'] as $identity) {
            $client=$identity==='owner'?$owner:$member;
            $client->request('?p=login');
            $client->action('login',['email'=>$identity.'@example.test','password'=>$pw]);
            $client->request();
        }
        $original=$guest->request();
        check(str_contains($original,'data-layout="classic"') && str_contains($original,'theme-picker'),'visitor theme selector');
        $guest->action('theme-pick',['choice'=>3]);
        check(str_contains($guest->request(),'data-layout="midnight"'),'visitor selection');
        $guest->action('theme-pick',['choice'=>0]);
        $guest->request('?p=appearance',null,403);
        $member->action('theme-copy',['id'=>1,'revision'=>1,'theme_name'=>'Private'],403);
        check(str_contains($owner->request('?p=appearance'),'Theme library'),'theme library');
        $art='data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><circle r="5"/></svg>');
        $settings=['id'=>1,'revision'=>1,'theme_name'=>'Main','layout'=>'midnight','eyebrow'=>'Existing','logo'=>$art,'support'=>'Help & support'];
        $owner->action('appearance',$settings+['support_page_url'=>'javascript:alert(1)'],422);
        $owner->action('appearance',$settings+['support_page_url'=>'https://example.test/help']);
        check(str_contains($guest->request(),'<a href="https://example.test/help" target="_blank" rel="noopener noreferrer"><span aria-hidden="true">♥</span> Help &amp; support</a>'),'theme support heading is a safe complete link');
        $owner->action('theme-copy',['id'=>1,'revision'=>2,'theme_name'=>'My Copy']);
        $id=value('SELECT max(id) FROM themes');
        check(!value('SELECT enabled FROM themes WHERE id=?',[$id]),'new copy starts private');
        check(value("SELECT value FROM theme_fields WHERE theme=? AND name='art_logo'",[$id])===$art,'copy includes artwork');
        $guest->request('?p=art&slot=logo&theme='.$id,null,404);
        $member->request('?p=theme-css&id='.$id,null,404);
        $member->action('theme-pick',['choice'=>$id],422);
        $guest->action('theme-pick',['choice'=>$id],422);
        $patch=['id'=>$id,'revision'=>1,'theme_name'=>'Coast','layout'=>'midnight','eyebrow'=>'Ocean testing','palette_enabled'=>1];
        $colors=palettePresets()['Harbor'];
        $owner->action('appearance',$patch+['palette[light][base]'=>'invalid'],422);
        check(value('SELECT name FROM themes WHERE id=?',[$id])==='My Copy','invalid changes rolled back');
        foreach (['light','dark'] as $mode) foreach ($colors[$mode] as $key=>$value) $patch["palette[$mode][$key]"]=$value;
        $owner->action('appearance',$patch);
        $owner->action('appearance',$patch,409);
        $preview=$owner->request('?p=home&preview_theme='.$id);
        check(str_contains($preview,'Ocean testing') && str_contains($preview,'Previewing Coast'),'admin preview');
        check(str_contains($preview,'theme-preview-notice') && str_contains($preview,'Edit theme') && str_contains($preview,'Exit preview'),'responsive preview notice includes both controls');
        check(!str_contains($owner->request(),'Ocean testing'),'preview isolated from browsing');
        check(!str_contains($guest->request('?p=home&preview_theme='.$id),'Ocean testing'),'private preview remains private');
        check(setting('eyebrow')==='Existing' && setting('art_logo')===$art,'original unchanged');
        $owner->action('theme-toggle',['id'=>$id,'revision'=>2]);
        check(str_contains($guest->request(),'Coast'),'published choice available');
        $member->action('theme-pick',['choice'=>$id]);
        check(str_contains($member->request(),'Ocean testing'),'member sees selected appearance');
        check(value('SELECT theme FROM theme_choices WHERE user=2')===$id,'member selection persisted');
        check(str_contains($member->request('?p=theme-css&id='.$id),'--paper') && str_contains($member->headers,'text/css'),'stylesheet served');
        $owner->action('theme-toggle',['id'=>$id,'revision'=>3]);
        check(!value('SELECT count(*) FROM theme_choices') && str_contains($member->request(),'Existing'),'withdrawn themes fall back to default');
        $owner->action('theme-default',['id'=>$id,'revision'=>4]);
        check(str_contains($guest->request(),'Ocean testing') && setting('default_theme')===(string)$id,'change site default');
        $owner->action('theme-toggle',['id'=>$id,'revision'=>5],422);
        $owner->action('theme-default',['id'=>1,'revision'=>2]);
        check(str_contains($guest->request(),'Existing') && setting('art_logo')===$art,'restore original');
    });
    $db=null;
    echo "Theme management workflows passed.\n";
}
