<?php
declare(strict_types=1);

// Coalesce concurrent misses without sharing rendered pages. A worker that
// cannot obtain the lock promptly computes its own totals and never publishes.
final class CountRefresh {
    public static function get(string $file,callable $read,callable $compute,callable $publish): array {
        global $db;
        if ($db->inTransaction()) return $compute();
        $saved=$read();
        if ($saved!==null) return $saved;
        $path=$file.'.refresh';
        if (is_link($path) || (file_exists($path) && !is_file($path))) return $compute();
        $lock=@fopen($path,'c+b');
        if (!$lock) return $compute();
        try {
            $until=hrtime(true)+300000000;
            $delay=2000;
            while (!flock($lock,LOCK_EX|LOCK_NB,$busy)) {
                if (!$busy || hrtime(true)>=$until) return $compute();
                usleep($delay);
                $delay=min(16000,$delay*2);
                clearstatcache(true,$file);
                $saved=$read();
                if ($saved!==null) return $saved;
            }
            // Another worker may have completed before we acquired the lock.
            clearstatcache(true,$file);
            $saved=$read();
            if ($saved!==null) return $saved;
            $result=$compute();
            $publish($result);
            return $result;
        } finally {
            fclose($lock);
        }
    }
}

// The index can reuse public integers. Resolve permissions, private counts,
// titles, authors and latest-post links again on every request.
final class ForumCounts {
    public static function policy(): array {
        if (!preg_match('/^([a-f0-9]{32}):([0-9]{1,3})$/D',setting('forum_counts_cache'),$m)
            || !isset(GuestMemberStats::DURATIONS[$m[2]])) return ['off',0];
        return [$m[1],(int)$m[2]];
    }

    private static function file(): string {return dataDir().'/forum-counts.json';}

    public static function reset(int $ttl): void {
        configure('forum_counts_cache',bin2hex(random_bytes(16)).':'.$ttl);
        $file=self::file();
        if (!is_link($file) && is_file($file)) @unlink($file);
        $pending=$file.'.pending';
        if (!is_link($pending) && is_file($pending) && @filemtime($pending)<time()-120) @unlink($pending);
    }

    public static function invalidate(): void {
        [, $ttl]=self::policy();
        if ($ttl) self::reset($ttl);
    }

    // On a broad directory, scanning topics in ID order keeps nearby post
    // lookups together. Let SQLite seek by board for narrow or private scopes.
    public static function wideSqliteScope(int $count): bool {
        global $db;
        return $count>5 && !isServerDb($db) && $count*2>=(int)value('SELECT count(*) FROM boards');
    }

    private static function live(array $ids): array {
        if (!$ids) return [];
        $scope=implode(',',array_map('intval',$ids));
        $out=array_fill_keys($ids,['topics'=>0,'posts'=>0]);
        $visible="t.hidden=0 AND t.board IN ($scope)";
        $posts='(SELECT count(*) FROM posts p WHERE p.topic=t.id AND p.hidden=0)';
        // LIMIT -1 keeps SQLite from flattening the inner scan back into a
        // per-board walk. Group only after obtaining each visible post count.
        $sql=self::wideSqliteScope(count($ids))
            ?"SELECT board,count(*) topics,sum(n) posts FROM
                (SELECT t.board,$posts n FROM topics t NOT INDEXED WHERE $visible LIMIT -1) counted GROUP BY board"
            :"SELECT t.board,count(*) topics,sum($posts) posts FROM topics t WHERE $visible GROUP BY t.board";
        foreach (rows($sql) as $row)
            $out[$row['board']]=['topics'=>(int)$row['topics'],'posts'=>(int)$row['posts']];
        return $out;
    }

    private static function read(array $ids,string $revision,int $ttl,int $now): ?array {
        $file=self::file();
        if (is_link($file) || !is_file($file)) return null;
        $raw=@file_get_contents($file,false,null,0,262145);
        if (!$raw || strlen($raw)>262144) return null;
        $entry=json_decode($raw,true,6);
        if (($entry['revision']??null)!==$revision || !is_int($entry['time']??null)
            || $entry['time']>$now || $entry['time']<=$now-$ttl || !is_array($entry['counts']??null)
            || array_keys($entry['counts'])!==$ids) return null;
        foreach ($entry['counts'] as $item)
            if (!is_array($item) || array_keys($item)!==['topics','posts'] ||
                !is_int($item['topics']) || $item['topics']<0 || !is_int($item['posts']) || $item['posts']<0) return null;
        return $entry['counts'];
    }

    public static function forRows(array $ids,bool $home): array {
        global $boards,$staff;
        if (!$home || $staff || ($_SERVER['REQUEST_METHOD']??'')!=='GET'
            || Assurance::restricted() || maintenanceActive()) return self::live($ids);
        [$revision,$ttl]=self::policy();
        if (!$ttl) return self::live($ids);
        $public=[];$private=[];
        // The directory lists only top-level boards and their direct children.
        foreach ($ids as $id) {
            $b=$boards[$id];
            $parent=$b['parent']===null?null:($boards[$b['parent']]??null);
            if ($b['access']==='public' && ($b['parent']===null ||
                ($parent && $parent['access']==='public' && $parent['parent']===null))) $public[]=$id;
            else $private[]=$id;
        }
        if (!$public || count($public)>4096) return self::live($ids);
        $counts=CountRefresh::get(self::file(),
            static fn()=>self::read($public,$revision,$ttl,time()),
            static fn()=>self::live($public),
            static fn(array $counts)=>self::publish($counts,$revision));
        return $counts+self::live($private);
    }

    private static function publish(array $counts,string $revision): void {
        $now=time();
        $data=json_encode(['revision'=>$revision,'time'=>$now,'counts'=>$counts],JSON_THROW_ON_ERROR);
        $file=self::file();
        $pending=$file.'.pending';
        if (strlen($data)<=262144 && !is_link($file) && !is_link($pending) && ($fp=@fopen($pending,'xb'))) {
            $ok=@chmod($pending,0600) && @fwrite($fp,$data)===strlen($data) && @fflush($fp);
            @fclose($fp);
            if (!$ok || !@rename($pending,$file)) @unlink($pending);
        }
    }
}
