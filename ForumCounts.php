<?php
declare(strict_types=1);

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

    private static function live(array $ids): array {
        if (!$ids) return [];
        $scope=implode(',',array_map('intval',$ids));
        $out=array_fill_keys($ids,['topics'=>0,'posts'=>0]);
        foreach (rows("SELECT t.board,count(*) topics,
            sum((SELECT count(*) FROM posts p WHERE p.topic=t.id AND p.hidden=0)) posts
            FROM topics t WHERE t.hidden=0 AND t.board IN ($scope) GROUP BY t.board") as $row)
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
        $now=time();
        $counts=self::read($public,$revision,$ttl,$now);
        if ($counts===null) {
            $counts=self::live($public);
            $data=json_encode(['revision'=>$revision,'time'=>$now,'counts'=>$counts],JSON_THROW_ON_ERROR);
            $file=self::file();
            $pending=$file.'.pending';
            if (strlen($data)<=262144 && !is_link($file) && !is_link($pending) && ($fp=@fopen($pending,'xb'))) {
                $ok=@chmod($pending,0600) && @fwrite($fp,$data)===strlen($data) && @fflush($fp);
                @fclose($fp);
                if (!$ok || !@rename($pending,$file)) @unlink($pending);
            }
        }
        return $counts+self::live($private);
    }
}
