<?php
declare(strict_types=1);

/**
 * Reuse only operator-supplied illustrations. A forum post can never cause
 * a network request, a local path lookup of its own choosing or a redirect.
 */
final class LinkedImages {
    private const LIMIT=4194304;
    // The scheme is part of the lookup key, including HTTP on older forums.
    // Neither scheme is fetched by the server or used as an inline image URL.
    private const PATTERN='~https?://[a-z0-9.-]+/[a-z0-9_./%-]{1,1024}\.(?:gif|png|jpe?g|webp)(?![?&#a-z0-9._/%-])~i';
    private static function folder(): string {return dataDir().'/linked-images';}
    private static function file(string $key): string {return self::folder().'/'.$key.'.bin';}
    private static function image(string $bytes): ?array {
        $info=@getimagesizefromstring($bytes);
        if (!$info || !in_array($info['mime']??'',['image/gif','image/jpeg','image/png','image/webp'],true)
            || $info[0]<1 || $info[1]<1 || $info[0]>4096 || $info[1]>4096 || $info[0]*$info[1]>8000000)return null;
        return $info;
    }
    // This command is only for trusted public artwork reviewed by the operator.
    // It is deliberately unavailable to the web uploader or any import hook.
    public static function approve(string $url,string $source,string $expected): void {
        ensure(PHP_SAPI==='cli' && strlen($url)<=1300 && preg_match(self::PATTERN,$url,$m) && $m[0]===$url
            && filter_var($url,FILTER_VALIDATE_URL) && !str_contains($source,'://') && !is_link($source)
            && is_file($source) && filesize($source)<=self::LIMIT,'Use an exact HTTP or HTTPS image URL and a reviewed local raster file.');
        $bytes=file_get_contents($source,false,null,0,self::LIMIT+1);
        $img=$bytes?self::image($bytes):null;
        ensure($img && strlen($bytes)<=self::LIMIT && hash_equals($expected,hash('sha256',$bytes))
            && postImageType($url)===$img['mime'],'Image verification failed.');
        $folder=self::folder();
        ensure(!is_link($folder) && (is_dir($folder)||mkdir($folder,0700)),'Private artwork directory unavailable.');
        $file=self::file(hash('sha256',$url));
        $h=@fopen($file,'xb');
        ensure($h!==false,'A local image already exists for this URL.');
        try {ensure(fwrite($h,$bytes)===strlen($bytes),'Could not store artwork.');} finally {fclose($h);}
    }
    // Only explicitly confirmed losses get a placeholder. An unreviewed URL
    // remains a normal link, and a restored local image always takes priority.
    private static function unavailable(string $key): bool {
        static $missing=[];
        $list=self::folder().'/unavailable.txt';
        if (!isset($missing[$list])) {
            $missing[$list]=[];
            if (!is_link($list) && is_file($list) && filesize($list)<=1048576) {
                $raw=@file_get_contents($list,false,null,0,1048577);
                if (is_string($raw) && strlen($raw)<=1048576) {
                    preg_match_all('/^[a-f0-9]{64}(?=\r?$)/m',$raw,$m);
                    $missing[$list]=array_fill_keys($m[0],true);
                }
            }
        }
        return isset($missing[$list][$key]);
    }
    public static function render(string $html,int $pid): string {
        if (!$pid || !str_contains($html,'http') || !is_dir(self::folder()) || is_link(self::folder()))return $html;
        $remaining=32;
        // Only the editor's literal auto-links. Leave code, labels and prose alone.
        return preg_replace_callback('~(?:Link: )?<a href="(https?://[a-zA-Z0-9./_%-]{1,1300})" rel="ugc nofollow noreferrer">\1</a>~',
            static function(array $m)use($pid,&$remaining){
                if (!preg_match(self::PATTERN,$m[1],$match) || $match[0]!==$m[1])return $m[0];
                if ($remaining--<=0)return $m[0];
                $key=hash('sha256',$m[1]);
                if(!is_file(self::file($key)) || is_link(self::file($key))) {
                    return self::unavailable($key)
                        ? '<span class="muted image-unavailable">Image unavailable · '.esc(basename($m[1])).'</span>'
                        : $m[0];
                }
                $src='?p=preview&amp;id='.$pid.'&amp;illustration='.$key;
                $alt=esc(str_replace(['-','_'],' ',pathinfo($m[1],PATHINFO_FILENAME)));
                return '<a class="linked-illustration" href="'.$src.'"><img src="'.$src.'" loading="lazy" decoding="async" alt="'.$alt.'"></a>';
            },$html)??$html;
    }
    public static function serve(int $pid): never {
        global $boards;
        $error='Picture unavailable.';
        $key=param('illustration');
        ensure(preg_match('/^[a-f0-9]{64}$/D',$key),$error,404);
        $p=one('SELECT p.body,t.board FROM posts p JOIN topics t ON p.topic=t.id WHERE p.id=? AND p.hidden=0 AND t.hidden=0 AND t.archived=0',[$pid]);
        ensure($p && isset($boards[$p['board']]),$error,404);
        preg_match_all(self::PATTERN,$p['body'],$matches);
        $ok=false;
        foreach($matches[0] as $url)if(hash_equals($key,hash('sha256',$url))){$ok=true;break;}
        $file=self::file($key);
        ensure($ok && !is_link(self::folder()) && !is_link($file) && is_file($file) && filesize($file)<=self::LIMIT,$error,404);
        session_write_close();
        $bytes=file_get_contents($file,false,null,0,self::LIMIT+1);
        $image=$bytes?self::image($bytes):null;
        ensure($image && strlen($bytes)<=self::LIMIT,$error,404);
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('X-Content-Type-Options: nosniff');
        header('Cross-Origin-Resource-Policy: same-origin');
        header('Cache-Control: private, no-store');
        header('Content-Type: '.$image['mime']);
        header('Content-Length: '.strlen($bytes));
        header('Content-Disposition: inline');
        ob_end_clean();echo $bytes;exit;
    }
}
