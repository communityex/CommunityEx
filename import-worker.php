<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
umask(0077);
if (function_exists('set_time_limit')) @set_time_limit(0);
ini_set('display_errors','0');
if (count($argv)!==2 || !in_array($argv[1],['--once','--watch'],true)) {
    fwrite(STDERR,"Usage: php import-worker.php --once | --watch\n");
    exit(2);
}
require_once __DIR__.'/Database.php';
require_once __DIR__.'/UpgradeEngine.php';
require_once __DIR__.'/Media.php';
require_once __DIR__.'/AdminImports.php';
try {
    ImportJobs::worker($argv[1]==='--watch');
} catch (Throwable $e) {
    fwrite(STDERR,($e instanceof Problem?$e->getMessage():'Check the private import queue and PHP configuration.')."\n");
    exit(1);
}
