<?php
declare(strict_types=1);

/** Bound work before starting a session or touching SQLite. The private file
 * stores fixed-size counters only. Two clients sharing a slot share a budget.
 * Configure the web server to resolve trusted proxies, never trust a client
 * supplied forwarding header from PHP. */
final class Traffic {
    private const SLOTS=8192;
    private const RECORD=16;

    public static function address(string $source): string {
        $bytes=@inet_pton($source);
        if ($bytes===false) return 'unknown';
        if (strlen($bytes)===16) {
            if (substr($bytes,0,12)===str_repeat("\0",10)."\xff\xff") $bytes=substr($bytes,12);
            else $bytes=substr($bytes,0,8).str_repeat("\0",8);
        }
        return inet_ntop($bytes);
    }

    public static function defaults(): array {
        $values=[];
        foreach (['REQUESTS'=>480,'POSTS'=>100,'SESSIONS'=>80,'TOTAL_REQUESTS'=>6000,
                  'TOTAL_POSTS'=>1000,'TOTAL_SESSIONS'=>600] as $name=>$default) {
            $raw=getenv('CX_RPM_'.$name);
            $values[]=$raw!==false && preg_match('/^(0|[1-9][0-9]{0,7})$/D',$raw)?(int)$raw:$default;
        }
        return $values;
    }

    public static function existingSession(string $dir,mixed $id): bool {
        return is_string($id) && preg_match('/^[A-Za-z0-9,-]{16,128}$/D',$id) && is_file($dir.'/sess_'.$id);
    }

    public static function take(string $dir,string $source,bool $post,bool $fresh,array $limits,int $now): int {
        if (!array_sum($limits)) return 200;
        $file=@fopen($dir.'/request-window.bin','c+b');
        if (!$file) return 503;
        try {
            if (!flock($file,LOCK_EX)) return 503;
            $salt=fread($file,32);
            if ($salt==='') {
                $salt=random_bytes(32);
                if (fseek($file,0)!==0 || fwrite($file,$salt)!==32) return 503;
            }
            if (strlen($salt)!==32) return 503;
            $index=1+hexdec(substr(hash_hmac('sha256',self::address($source),$salt),0,6))%self::SLOTS;
            $minute=intdiv($now,60);
            $updates=[];
            foreach ([$index,0] as $tier=>$slot) {
                $offset=32+$slot*self::RECORD;
                if (fseek($file,$offset)!==0) return 503;
                $raw=fread($file,self::RECORD);
                if ($raw===false || ($raw!=='' && strlen($raw)!==self::RECORD)) return 503;
                $seen=$raw===''?[0,0,0,0]:array_values(unpack('N4',$raw));
                if ($seen[0]!==$minute) $seen=[$minute,0,0,0];
                foreach ([1,(int)$post,(int)$fresh] as $k=>$cost) {
                    $limit=$limits[3*$tier+$k];
                    if ($cost && $limit && ++$seen[$k+1]>$limit) return 429;
                }
                $updates[$offset]=pack('N4',...$seen);
            }
            foreach ($updates as $offset=>$record) {
                if (fseek($file,$offset)!==0 || fwrite($file,$record)!==self::RECORD) return 503;
            }
            return fflush($file)?200:503;
        } finally {
            fclose($file);
        }
    }

    public static function admit(string $dir,string $sessions,?array $limits=null,int $bytes=0): void {
        $method=$_SERVER['REQUEST_METHOD']??'';
        if (!in_array($method,['GET','POST','HEAD'],true)) {
            header('Allow: GET, HEAD, POST');
            http_response_code(405);exit('Method not allowed.');
        }
        if ($method==='POST') {
            if ($bytes && (int)($_SERVER['CONTENT_LENGTH']??0)>$bytes) {
                http_response_code(413);exit('Request too large.');
            }
            if (isset($_SERVER['HTTP_SEC_FETCH_SITE']) && !in_array($_SERVER['HTTP_SEC_FETCH_SITE'],['same-origin','none'],true)) {
                http_response_code(403);exit('Please use a form on this site.');
            }
        }
        $fresh=!self::existingSession($sessions,$_COOKIE[session_name()]??null);
        $now=time();
        $status=self::take($dir,$_SERVER['REMOTE_ADDR']??'', $method==='POST',$fresh,$limits??self::defaults(),$now);
        if ($status!==200) {
            header('Retry-After: '.(60-$now%60));
            http_response_code($status);
            exit($status===429?'Too many requests. Please wait a minute.':'Service temporarily unavailable.');
        }
    }
}
