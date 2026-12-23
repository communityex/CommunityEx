<?php
declare(strict_types=1);
require_once __DIR__.'/SiteControls.php';

/**
 * Registration looks up a resolved client address locally. Only an explicit
 * refresh or an enabled scheduler can download the fixed public feeds.
 */
final class SignupNetworks {
    private const AGE=72*3600;
    private const MAX_FEED=2097152;
    private const DENY='signup-deny.txt';
    private const CACHE='signup-drop.json';
    private const LOCK='signup-drop.lock';

    private static function privateFile(string $name,int $limit):string {
        $path=dataDir().'/'.$name;
        clearstatcache(true,$path);
        ensure(!is_link($path) && is_file($path),'List unavailable.');
        $data=@file_get_contents($path,false,null,0,$limit+1);
        ensure(is_string($data) && strlen($data)<=$limit,'List is unreadable or too large.');
        return $data;
    }

    /** Use the same network parser as site-wide blocks. Never treat a bad
     * prefix as a wildcard or accept only a fragment of a broken list. */
    private static function networks(string $text,int $limit,bool $allow=false):array {
        $result=[];
        ensure(mb_check_encoding($text,'UTF-8') && !str_contains($text,"\0"),'Invalid network list.');
        ensure(substr_count($text,"\n")<=max(128,$limit*2),'Too many lines.');
        foreach (explode("\n",$text) as $line) {
            $line=trim($allow?$line:explode('#',$line,2)[0]);
            if ($line==='') continue;
            ensure(count($result)<$limit && strlen($line)<=64,'Too many addresses or an invalid network.');
            [$canonical]=blockNetwork($line);
            $result[]=$canonical;
        }
        return array_values(array_unique($result));
    }

    private static function drop(string $body,int $family,int $time):array {
        ensure(strlen($body)<=self::MAX_FEED && substr_count($body,"\n")<25002,'Feed is too large.');
        $items=[];$meta=null;
        foreach (explode("\n",$body) as $line) {
            if (trim($line)==='') continue;
            ensure($meta===null && strlen($line)<=2048,'Invalid feed structure.');
            $row=json_decode($line,true,8,JSON_THROW_ON_ERROR);
            ensure(is_array($row),'Invalid feed record.');
            if (($row['type']??null)==='metadata') {
                $meta=$row;
                continue;
            }
            $cidr=$row['cidr']??null;
            ensure(is_string($cidr) && strlen($cidr)<=64 && str_contains($cidr,'/'),'Missing feed network.');
            [$network,$bin]=blockNetwork($cidr);
            [$ip,$bits]=explode('/',$cidr,2);
            ensure(strlen($bin)===($family===4?4:16) && inet_pton($ip)===$bin && (int)$bits>=($family===4?12:24),
                'Unexpected network size or family.');
            $items[]=$network;
        }
        ensure($items && is_array($meta) && ($meta['records']??null)===count($items)
            && is_int($meta['timestamp']??null) && $meta['timestamp']>=$time-self::AGE && $meta['timestamp']<=$time+3600
            && is_string($meta['copyright']??null) && $meta['copyright']!==''
            && ($meta['terms']??null)==='https://www.spamhaus.org/drop/terms/','Incomplete or outdated feed.');
        return $items;
    }
    private static function pair(array $cache):array {
        $now=time();
        ensure(is_int($cache['fetched']??null) && $cache['fetched']<=$now+300 && $cache['fetched']>=$now-self::AGE,
            'Cached lists expired.');
        $all=[];
        foreach ([4,6] as $family) {
            $raw=$cache['ipv'.$family]??null;
            ensure(is_string($raw),'Missing list.');
            $all=array_merge($all,self::drop($raw,$family,$now));
        }
        return $all;
    }
    private static function load(string $name):array {
        if ($name==='abuse_local') return [self::networks(self::privateFile(self::DENY,1048576),25000),null];
        $cache=json_decode(self::privateFile(self::CACHE,6*self::MAX_FEED),true,8,JSON_THROW_ON_ERROR);
        ensure(is_array($cache),'Invalid list cache.');
        return [self::pair($cache),$cache['fetched']];
    }
    private static function matched(string $ip,array $ranges):bool {
        foreach ($ranges as $range) if (inBlockedRange($ip,$range)) return true;
        return false;
    }
    public static function reason(string $address):?string {
        if (@inet_pton($address)===false) return null;
        $local=setting('abuse_local')==='on';
        $drop=setting('abuse_drop')==='on';
        if (!$local && !$drop) return null;
        try {
            if (self::matched($address,self::networks(setting('abuse_allow'),64,true))) return null;
        } catch (Problem) { return null; }
        foreach (['abuse_local'=>$local,'abuse_drop'=>$drop] as $name=>$enabled) {
            if (!$enabled) continue;
            try {
                [$ranges]=self::load($name);
                if (self::matched($address,$ranges))
                    return $name==='abuse_local'?'Local registration network list':'DROP registration network list';
            } catch (Problem|JsonException) {
                // Keep the other lists and signup controls in force on failure.
                continue;
            }
        }
        return null;
    }

    private static function download(int $family):string {
        ensure(extension_loaded('curl'),'Enable cURL for list refresh.');
        $url=$family===4?'https://www.spamhaus.org/drop/drop_v4.json':'https://www.spamhaus.org/drop/drop_v6.json';
        $body='';
        $ch=curl_init($url);
        ensure($ch!==false && curl_setopt_array($ch,[
            CURLOPT_PROTOCOLS_STR=>'https',CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>PHP_SAPI==='cli'?20:8,CURLOPT_USERAGENT=>'CommunityEx/'.VERSION.' signup list refresh',
            CURLOPT_HTTPHEADER=>['Accept: application/json, application/x-ndjson'],
            CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body):int{
                if (strlen($body)+strlen($chunk)>self::MAX_FEED) return 0;
                $body.=$chunk;
                return strlen($chunk);
            }
        ]),'Cannot prepare list download.');
        ensure(curl_exec($ch)===true && curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===200,'Could not download the registration network lists.');
        return $body;
    }
    public static function refresh(?callable $fetch=null):array {
        ensure(PHP_SAPI==='cli' || ($fetch===null && class_exists(ScheduledTasks::class,false) && ScheduledTasks::executing('drop')),'Use the command line.',403);
        if (setting('abuse_drop')!=='on' || getenv('CX_TASKS_LOCAL_ONLY')==='1' || file_exists(dataDir().'/tasks-local-only') || is_link(dataDir().'/tasks-local-only')) return ['status'=>'disabled'];
        $path=dataDir().'/'.self::LOCK;
        ensure(!is_link($path) && (!file_exists($path) || is_file($path)),'Invalid list lock.');
        $file=@fopen($path,'c+b');
        ensure($file!==false,'Cannot open list lock.');
        try {
            ensure(flock($file,LOCK_EX|LOCK_NB),'List refresh is already running.');
            $last=trim((string)fread($file,64));
            ensure($last==='' || ctype_digit($last),'Invalid refresh timestamp.');
            $now=time();
            if ((int)$last>$now-3600) return ['status'=>'recent','retry_after'=>(int)$last+3600-$now];
            // Record attempts as well as successes to bound retries during an outage.
            $stamp=(string)$now;
            ensure(ftruncate($file,0) && rewind($file) && fwrite($file,$stamp)===strlen($stamp) && fflush($file),'Cannot record refresh time.');
            $fetch??=self::download(...);
            // Preserve both original feeds with their attribution and timestamps.
            $cache=['fetched'=>$now,'ipv4'=>$fetch(4),'ipv6'=>$fetch(6)];
            try { $all=self::pair($cache); }
            catch (JsonException|Problem) {throw new Problem('The provider returned invalid or outdated lists. Previous cache retained.');}
            $content=json_encode($cache,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            self::publish($content);
            return ['status'=>'updated','networks'=>count($all)];
        } finally {fclose($file);}
    }

    /** A host-managed inbox is separate from the active reader cache. No HTTP here. */
    public static function adopt(): array {
        ensure(class_exists(ScheduledTasks::class,false) && ScheduledTasks::executing('drop'),'Use the scheduler.',403);
        $path=dataDir().'/'.self::LOCK;
        ensure(!is_link($path) && (!file_exists($path) || is_file($path)) && ($fp=@fopen($path,'c+b')),'Cannot open list lock.');
        try {
            ensure(flock($fp,LOCK_EX|LOCK_NB),'List refresh is already running.');
            $content=self::privateFile('signup-drop.incoming',6*self::MAX_FEED);
            $incoming=json_decode($content,true,8,JSON_THROW_ON_ERROR);
            self::pair($incoming);
            $current=null;
            try {
                $current=self::load('abuse_drop')[1];
            } catch (Problem|JsonException) { /* A valid inbox can repair an expired cache. */ }
            if ($current===null || $current<$incoming['fetched']) self::publish($content);
            return ['status'=>'updated'];
        } finally {fclose($fp);}
    }
    private static function publish(string $content): void {
        $tmp=null;
        try {
            $target=dataDir().'/'.self::CACHE;
            ensure(!is_link($target),'Invalid list cache.');
            $tmp=$target.'.'.bin2hex(random_bytes(12)).'.tmp';
            $out=@fopen($tmp,'xb');
            ensure($out!==false,'Cannot create list cache.');
            try {
                ensure(chmod($tmp,0600) && fwrite($out,$content)===strlen($content) && fflush($out) && fsync($out),'Cannot write list cache.');
            } finally {fclose($out);}
            ensure(@rename($tmp,$target),'Cannot replace list cache.');
            $tmp=null;
        } finally {
            if ($tmp!==null && is_file($tmp)) @unlink($tmp);
        }
    }
    public static function save():void {
        global $admin;
        ensure($admin,'Administrator access required.',403);
        if (($_POST['abuse_form']??'')!=='1') return;
        $allow=self::networks(field('abuse_allow',4500,false),64,true);
        configure('abuse_allow',implode("\n",$allow));
        foreach (['abuse_drop','abuse_local'] as $key) configure($key,isset($_POST[$key])?'on':'off');
    }
    public static function fields():void {
        echo '<fieldset><legend>Registration network lists</legend><input type="hidden" name="abuse_form" value="1">';
        echo '<p>Block new accounts on a matching network. Existing accounts and browsing keep their usual access. Checks run locally.</p>';
        foreach (['abuse_drop'=>'Use the IPv4 and IPv6 DROP lists','abuse_local'=>'Use the server’s signup-deny.txt file'] as $key=>$label) {
            $on=setting($key)==='on';
            echo box($key,$label,$on);
            if ($on) {
                try {
                    [$ranges,$when]=self::load($key);
                    echo '<small>'.number_format(count($ranges)).' networks loaded'.($when?' · '.gmdate('Y-m-d H:i',$when).' UTC':'').'</small>';
                } catch (Problem|JsonException) {echo '<p role="alert">This list is missing, invalid or expired. It is not blocking registrations.</p>';}
            }
            if ($key==='abuse_drop') echo '<small>Review the <a href="https://www.spamhaus.org/drop/terms/" rel="noreferrer">Spamhaus Project terms</a> before enabling. Choose cron or visits under <a href="?p=tasks">Scheduled tasks</a>, or run <code>php console.php abuse-refresh</code> daily. Cached lists expire after 72 hours.</small>';
        }
        echo '<label>Exceptions for these two lists<textarea rows="4" name="abuse_allow" maxlength="4500">'.esc(setting('abuse_allow')).'</textarea></label>';
        echo '<small>Enter up to 64 IP addresses or CIDR networks, one per line. Other registration rules and site-wide blocks still apply.</small></fieldset>';
    }
}
