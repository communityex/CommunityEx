<?php
declare(strict_types=1);

// Router for the built-in loopback server. Start from the project root with
// php -S 127.0.0.1:8080 -t public router.php. Never expose the project root.
if (PHP_SAPI!=='cli-server') {http_response_code(404);exit;}
$path=explode('?',$_SERVER['REQUEST_URI']??'',2)[0];
if (preg_match('~^/+attachments(?:/|$)~i',str_replace(chr(92),'/',rawurldecode($path)))) {http_response_code(404);exit;}
$assets=['import.js','theme.css','app.js','editor.js','editor.css','panels.css','theme-studio.css','theme-studio.js','admin.css','gallery.css','gallery.js','chat.css','chat.js',
    'similar-topics.js','voice-notes.js','turn-relay.js','voice-calls.js','addons.css','landscape.svg','mark.svg'];
if (str_starts_with($path,'/') && in_array(substr($path,1),$assets,true)) {
    $file=__DIR__.'/public'.$path;
    if (is_file($file) && !is_link($file)) return false;
    http_response_code(404);exit;
}
$_SERVER['SCRIPT_NAME']='/index.php';
unset($_SERVER['PATH_INFO']);
require __DIR__.'/public/index.php';
