<?php
declare(strict_types=1);

// Only two integer counts can be reused. Neither the panel's HTML nor the
// newest member's identity goes through this cache.
final class GuestMemberStats {
    public const DURATIONS=[0=>'Off',30=>'30 seconds',60=>'1 minute',300=>'5 minutes',900=>'15 minutes'];

    public static function policy(): array {
        $raw=setting('guest_stats_cache');
        if (!preg_match('/^([a-f0-9]{32}):([0-9]{1,3})$/D',$raw,$parts) || !isset(self::DURATIONS[$parts[2]]))
            return ['off',0];
        return [$parts[1],(int)$parts[2]];
    }

    private static function path(): string {
        return dataDir().'/guest-member-stats.json';
    }

    public static function read(string $revision,int $ttl,int $now): ?array {
        if (!$ttl || $revision==='off') return null;
        $file=self::path();
        if (is_link($file) || !is_file($file)) return null;
        $text=@file_get_contents($file,false,null,0,257);
        if ($text===false || strlen($text)>256) return null;
        $record=json_decode($text,true,3);
        if (!is_array($record) || ($record['revision']??null)!==$revision ||
            !is_int($record['saved']??null) || $record['saved']>$now || $record['saved']<=$now-$ttl ||
            !is_int($record['total']??null) || !is_int($record['active']??null) ||
            $record['active']<0 || $record['active']>$record['total']) return null;
        return ['total'=>$record['total'],'active'=>$record['active'],'saved'=>$record['saved']];
    }

    private static function publish(array $result,string $revision,int $now): void {
        $file=self::path();
        $temp=$file.'.pending';
        if (is_link($file) || is_link($temp)) return;
        // A single exclusive scratch file bounds storage. A competing request
        // can return its freshly calculated counts without waiting for a lock.
        $handle=@fopen($temp,'xb');
        if (!$handle) return;
        $json=json_encode(['revision'=>$revision,'saved'=>$now,'total'=>$result['total'],'active'=>$result['active']]);
        $ok=@chmod($temp,0600) && @fwrite($handle,$json)===strlen($json) && @fflush($handle);
        @fclose($handle);
        if (!$ok || !@rename($temp,$file)) @unlink($temp);
    }

    public static function counts(): array {
        global $me;
        $now=time();
        $eligible=!$me && !Assurance::restricted() && setting('maintenance')!=='1' &&
            ($_SERVER['REQUEST_METHOD']??'')==='GET';
        [$revision,$ttl]=$eligible?self::policy():['off',0];
        if ($ttl && ($cached=self::read($revision,$ttl,$now))!==null)
            return ['total'=>$cached['total'],'active'=>$cached['active']];
        $active=visibleActivityScope($now,true);
        $result=one("SELECT COUNT(*) total,COUNT(CASE WHEN $active THEN 1 END) active
            FROM users WHERE listed=1 AND blocked=0 AND public_stats=1");
        if ($ttl) self::publish($result,$revision,$now);
        return $result;
    }

    public static function reset(int $ttl): void {
        // Rotate the revision even if deletion fails or a concurrent reader
        // finishes writing just after the purge. Old data cannot be reused.
        configure('guest_stats_cache',bin2hex(random_bytes(16)).':'.$ttl);
        $file=self::path();
        if (!is_link($file) && is_file($file)) @unlink($file);
        $temp=$file.'.pending';
        if (!is_link($temp) && is_file($temp) && @filemtime($temp)<time()-120) @unlink($temp);
    }
}

function siteCacheAction(string $action,int $uid): string {
    global $admin,$db;
    ensure($admin && $uid===member() && $db->inTransaction(),'Administrator access required.',403);
    [$revision,$ttl]=GuestMemberStats::policy();
    if ($action==='site-cache-save') {
        ensure($revision===field('revision',32),'Cache settings changed. Reload before saving.',409);
        $choice=field('seconds',3);
        ensure(isset(GuestMemberStats::DURATIONS[$choice]),'Choose a cache duration.');
        $ttl=(int)$choice;
        ensure(!$ttl || !Assurance::restricted(),'Caching is disabled in restricted mode.',403);
        $event=$ttl?"Set guest statistics cache to $ttl seconds":'Disabled guest statistics cache';
    } else {
        ensure($action==='site-cache-purge','Unknown cache operation.',400);
        $event='Purged guest statistics cache';
    }
    GuestMemberStats::reset($ttl);
    audit($uid,$event);
    $_SESSION['notice']=$event.'.';
    return '?p=site-cache';
}

function siteCachePage(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    [$revision,$ttl]=GuestMemberStats::policy();
    $cached=GuestMemberStats::read($revision,$ttl,time());
    titleBar(cxText('Caching'));
    echo '<div class="stack"><section class="card pad stack"><h2>'.cxHtml('Guest member statistics').'</h2>'.
        '<p>'.cxHtml('Reuse the public member total and active count on guest visits. Counts can lag behind changes until the selected interval ends. The newest member and all signed-in views stay live.').'</p>';
    if (Assurance::restricted() || setting('maintenance')==='1')
        echo '<p class="notice">'.cxHtml('Statistics caching is paused during maintenance and in restricted mode.').'</p>';
    echo form('site-cache-save').'<input type="hidden" name="revision" value="'.esc($revision).'">'.
        '<label>'.cxHtml('Refresh interval').'<select name="seconds">'.options(array_map('cxText',GuestMemberStats::DURATIONS),$ttl).'</select></label>'.
        '<button class="primary">'.cxHtml('Save cache settings').'</button></form></section>'.
        '<section class="card pad stack"><h2>'.cxHtml('Clear cached counts').'</h2><p>'.
        ($cached?cxHtml('Last calculated {time} UTC.',['time'=>gmdate('Y-m-d H:i:s',$cached['saved'])]):cxHtml('No current counts are cached.')).
        ' '.cxHtml('Clearing keeps your interval. The next eligible visit recalculates both counts.').'</p>'.
        form('site-cache-purge').'<button class="soft">'.cxHtml('Clear statistics cache').'</button></form></section></div>';
}
