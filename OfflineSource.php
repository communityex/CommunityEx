<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

require_once __DIR__.'/DumpReader.php';

// Hash a local source on either side of staging to reject truncated gzip
// streams or a changed file. Keep SQL data out of the destination engine.
final class OfflineSource {
    public static function read(string $path,callable $stage): string {
        ensure(PHP_SAPI==='cli' && extension_loaded('zlib'),'Use PHP CLI with zlib.',403);
        $file=self::source($path);
        $digest=self::digest($file);
        $stage($file);
        ensure(hash_equals($digest,hash_file('sha256',$file)?:''),'Backup changed during import.');
        return $digest;
    }
    private static function source(string $path): string {
        ensure($path!=='' && !preg_match('~[\x00-\x1f]|://|^[/\\\\]{2}~',$path) && !str_contains(substr($path,2),':')
            && preg_match('/\.sql(?:\.gz)?$/iD',$path) && !is_link($path) && is_file($path),
            'Choose an existing local .sql or .sql.gz file.');
        $file=realpath($path);
        ensure($file && !str_starts_with(nativePathKey($file),nativePathKey(__DIR__.'/public')),
            'Keep backups outside the public directory.');
        $head=@file_get_contents($file,false,null,0,2);
        ensure(is_string($head) && strlen($head)===2 && ($head==="\x1f\x8b")===str_ends_with(strtolower($file),'.gz'),
            'Check the SQL backup format and extension.');
        return $file;
    }

    // A missing gzip trailer may otherwise look like a clean end of SQL.
    private static function digest(string $file): string {
        $fp=@fopen($file,'rb');
        ensure($fp,'Cannot open the SQL backup.');
        $hash=hash_init('sha256');
        $gzip=str_ends_with(strtolower($file),'.gz');
        $stream=null;
        try {
            while (!feof($fp)) {
                $chunk=fread($fp,$gzip?8192:131072);
                ensure($chunk!==false && ($chunk!=='' || feof($fp)),'Short SQL backup read.');
                hash_update($hash,$chunk);
                while ($gzip && $chunk!=='') {
                    $stream??=inflate_init(ZLIB_ENCODING_GZIP);
                    $before=inflate_get_read_len($stream);
                    ensure(@inflate_add($stream,$chunk,ZLIB_SYNC_FLUSH)!==false,'Invalid gzip backup.');
                    $used=inflate_get_read_len($stream)-$before;
                    ensure($used>0,'Invalid gzip data.');
                    if (inflate_get_status($stream)===ZLIB_STREAM_END) $stream=null;
                    $chunk=substr($chunk,$used);
                }
            }
            ensure($stream===null,'Incomplete gzip backup.');
            return hash_final($hash);
        } finally {fclose($fp);}
    }
}
