<?php
declare(strict_types=1);

// Only showcase.php launches this router. Its document root contains static
// demo assets alone. Never fall through to a production entry point.
if (PHP_SAPI!=='cli-server' || getenv('CX_LOCAL_ONLY')!=='1' ||
    ($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1' ||
    ($_SERVER['HTTP_HOST']??'')!=='127.0.0.1:'.($_SERVER['SERVER_PORT']??'') ||
    !preg_match('/^[a-f0-9]{32}$/D',(string)getenv('CX_SHOWCASE')) ||
    basename((string)getenv('CX_DATA'))!=='communityex-demo-'.getenv('CX_SHOWCASE') ||
    !is_file(getenv('CX_DATA').'/community.sqlite') ||
    realpath($_SERVER['DOCUMENT_ROOT']??'')!==realpath(getenv('CX_DATA').'/web')) {
    http_response_code(403);
    exit;
}
header('X-Robots-Tag: noindex, nofollow');
$asset=explode('?',$_SERVER['REQUEST_URI']??'',2)[0];
if (preg_match('~^/[a-zA-Z0-9_-]+\.(?:css|js|svg)$~D',$asset)
    && is_file($_SERVER['DOCUMENT_ROOT'].$asset) && !is_link($_SERVER['DOCUMENT_ROOT'].$asset)) return false;
$_SERVER['SCRIPT_NAME']='/index.php';
unset($_SERVER['PATH_INFO']);
require_once __DIR__.'/DemoShowcase.php';
DemoShowcase::start();
require __DIR__.'/Forum.php';
