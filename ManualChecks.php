<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/Database.php';

function checkCommunityManuals(): int {
    $readme=file_get_contents(__DIR__.'/README.md');
    $files=scandir(__DIR__);
    $links=0;
    ensure(str_contains($readme,'PHP forum software · '.VERSION.'**'),'Update the README version.');
    foreach (['ADMINISTRATOR.md','DEVELOPER.md'] as $name) {
        ensure(in_array($name,$files,true) && str_contains($readme,']('.$name.')'),'Missing manual or README link for '.$name);
        $text=file_get_contents(__DIR__.'/'.$name);
        ensure(preg_match('/\bCommunityEx '.preg_quote(VERSION,'/').'(?![\d.])/u',$text)===1,'Check the version in '.$name);
        ensure(substr_count($text,"\x60\x60\x60")%2===0,'Unclosed code fence in '.$name);
        preg_match_all('~\]\(([^)\s]+)\)~u',$text,$matches);
        foreach ($matches[1] as $link) {
            if (preg_match('~^https?://~i',$link)) continue;
            $target=explode('#',$link,2)[0];
            if ($target==='') continue;
            ensure(in_array($target,$files,true) && is_file(__DIR__.'/'.$target),'Missing reference in '.$name.' to '.$target);
            $links++;
        }
    }
    return $links;
}
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {
    echo 'CommunityEx '.VERSION.' manuals checked, '.checkCommunityManuals()." local links\n";
}
