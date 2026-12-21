<?php
declare(strict_types=1);
require_once __DIR__.'/ForumCounts.php';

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
        if (!$ttl) return self::live($now);
        $counts=CountRefresh::get(self::path(),
            static fn()=>self::read($revision,$ttl,time()),
            static fn()=>self::live(time()),
            static fn(array $result)=>self::publish($result,$revision,time()));
        return ['total'=>$counts['total'],'active'=>$counts['active']];
    }

    private static function live(int $now): array {
        $active=visibleActivityScope($now,true);
        // A separate range count lets the activity index skip inactive users.
        return one("SELECT COUNT(*) total,(SELECT COUNT(*) FROM users WHERE $active) active
            FROM users WHERE listed=1 AND blocked=0 AND public_stats=1");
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
    if ($action==='forum-cache-save') {
        ensure(ForumCounts::policy()[0]===field('revision',32),'Cache settings changed. Reload before saving.',409);
        $choice=field('seconds',3);
        ensure(isset(GuestMemberStats::DURATIONS[$choice]),'Choose a cache duration.');
        ensure(!(int)$choice || !Assurance::restricted(),'Caching is disabled in restricted mode.',403);
        ForumCounts::reset((int)$choice);
        $event=(int)$choice?"Set public forum counts cache to $choice seconds":'Disabled public forum counts cache';
    } elseif ($action==='site-cache-save') {
        ensure($revision===field('revision',32),'Cache settings changed. Reload before saving.',409);
        $choice=field('seconds',3);
        ensure(isset(GuestMemberStats::DURATIONS[$choice]),'Choose a cache duration.');
        $ttl=(int)$choice;
        ensure(!$ttl || !Assurance::restricted(),'Caching is disabled in restricted mode.',403);
        $event=$ttl?"Set guest statistics cache to $ttl seconds":'Disabled guest statistics cache';
    } else {
        ensure($action==='site-cache-purge','Unknown cache operation.',400);
        ForumCounts::reset(ForumCounts::policy()[1]);
        $event='Purged guest statistics cache and public forum counts';
    }
    if ($action!=='forum-cache-save') GuestMemberStats::reset($ttl);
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
    $loaded=extension_loaded('Zend OPcache');
    $enabled=$loaded && function_exists('ini_get') && filter_var(ini_get('opcache.enable'),FILTER_VALIDATE_BOOLEAN);
    $opStatus=$enabled?'Enabled in web PHP':($loaded?'Check opcache.enable in web PHP':'Extension not loaded');
    echo '<section class="card pad stack"><h2>PHP OPcache</h2><p>'.cxHtml($opStatus).'</p>'.
        '<p>'.cxHtml('OPcache reuses compiled PHP scripts across requests. Ask your host to enable it once for web PHP and keep timestamp validation on. No page content or login sessions are shared by this setting.').'</p>'.
        '<details><summary>'.cxHtml('Performance checks for existing sites').'</summary><p>'.
        cxHtml('Run the following command from the installation directory to check the member activity and download indexes. It makes no changes.').
        '</p><code>php console.php performance-indexes</code><p>'.cxHtml('See CACHING.md for backup, installation and verification steps.').'</p></details></section>';
    echo '<div class="stack"><section class="card pad stack"><h2>'.cxHtml('Guest member statistics').'</h2>'.
        '<p>'.cxHtml('Reuse the public member total and active count on guest visits. Counts can lag behind changes until the selected interval ends. The newest member and all signed-in views stay live.').'</p>';
    if (Assurance::restricted() || setting('maintenance')==='1')
        echo '<p class="notice">'.cxHtml('Statistics caching is paused during maintenance and in restricted mode.').'</p>';
    echo form('site-cache-save').'<input type="hidden" name="revision" value="'.esc($revision).'">'.
        '<label>'.cxHtml('Refresh interval').'<select name="seconds">'.options(array_map('cxText',GuestMemberStats::DURATIONS),$ttl).'</select></label>'.
        '<button class="primary">'.cxHtml('Save cache settings').'</button></form></section>';
    [$forumRevision,$forumTtl]=ForumCounts::policy();
    echo '<section class="card pad stack"><h2>'.cxHtml('Public forum counts').'</h2>'.
        '<p>'.cxHtml('Reuse topic and post totals on the forum index for guests and members. Permissions, private forums and latest posts are always checked live. Background changes can take up to the chosen interval to appear.').'</p>'.
        form('forum-cache-save').'<input type="hidden" name="revision" value="'.esc($forumRevision).'">'.
        '<label>'.cxHtml('Refresh interval').'<select name="seconds">'.options(array_map('cxText',GuestMemberStats::DURATIONS),$forumTtl).'</select></label>'.
        '<button class="primary">'.cxHtml('Save forum cache settings').'</button></form></section>';
    echo '<section class="card pad stack"><h2>'.cxHtml('Clear cached counts').'</h2><p>'.
        ($cached?cxHtml('Last calculated {time} UTC.',['time'=>gmdate('Y-m-d H:i:s',$cached['saved'])]):cxHtml('No current counts are cached.')).
        ' '.cxHtml('Clearing keeps both intervals. The next eligible visit recalculates the counts.').'</p>'.
        form('site-cache-purge').'<button class="soft">'.cxHtml('Clear statistics cache').'</button></form></section></div>';
}
