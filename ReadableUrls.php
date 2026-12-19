<?php
declare(strict_types=1);

// A title is decoration, never an identifier or an access decision. Use
// guest-visible titles even on staff screens to keep private names out of
// browser history, server logs, referrers and pasted links.
final class ReadableUrls {
    private static bool $enabled=false;
    private static ?array $boards=null;
    private static array $topics=[];

    public static function start(bool $enabled): void {
        self::$enabled=$enabled;
        self::$boards=null;
        self::$topics=[];
    }

    public static function slug(string $title): string {
        $clean=mb_strtolower(mb_substr($title,0,300),'UTF-8');
        // Stable output across servers with and without the intl extension.
        $clean=strtr($clean,['à'=>'a','á'=>'a','â'=>'a','ã'=>'a','ä'=>'a','å'=>'a','æ'=>'ae',
            'ç'=>'c','è'=>'e','é'=>'e','ê'=>'e','ë'=>'e','ì'=>'i','í'=>'i','î'=>'i','ï'=>'i',
            'ñ'=>'n','ò'=>'o','ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ø'=>'o','œ'=>'oe','ß'=>'ss',
            'ù'=>'u','ú'=>'u','û'=>'u','ü'=>'u','ý'=>'y','ÿ'=>'y','ł'=>'l','’'=>'',"'"=>'']);
        $clean=preg_replace('/\p{M}+/u','',$clean)??'';
        $slug=trim(preg_replace('/[^a-z0-9]+/','-',$clean),'-');
        if (strlen($slug)>76) {
            $slug=substr($slug,0,76);
            $split=strrpos($slug,'-');
            if ($split!==false && $split>=45) $slug=substr($slug,0,$split);
        }
        return rtrim($slug,'-');
    }

    private static function boards(): array {
        return self::$boards??=array_filter(accessible(null),static fn($b)=>$b['kind']!=='redirect');
    }

    // Batch the IDs from generated links so a long topic list never needs a
    // separate title query per row. Missing and inaccessible IDs cache alike.
    public static function prime(array $ids): void {
        if (!self::$enabled) return;
        $pending=[];
        foreach ($ids as $id) {
            $id=(int)$id;
            if ($id<=0 || isset(self::$topics[$id])) continue;
            self::$topics[$id]='';
            $pending[]=$id;
        }
        if (!$pending || !self::boards()) return;
        $scope=implode(',',array_map('intval',array_keys(self::boards())));
        $now=time();
        foreach (array_chunk($pending,400) as $part) {
            $list=implode(',',$part);
            foreach (rows("SELECT t.id,t.title FROM topics t WHERE t.id IN ($list) AND t.board IN ($scope)
                AND t.hidden=0 AND t.created<=? AND EXISTS (SELECT 1 FROM posts p
                WHERE p.topic=t.id AND p.hidden=0 AND p.created<=?)",[$now,$now]) as $row)
                self::$topics[$row['id']]=self::slug($row['title']);
        }
    }
    public static function segment(string $route,string $key): string {
        if (!self::$enabled || !in_array($route,['board','topic'],true)) return $key;
        $id=(int)$key;
        if ($route==='board') $slug=self::slug(self::boards()[$id]['name']??'');
        else {
            self::prime([$id]);
            $slug=self::$topics[$id]??'';
        }
        return $key.($slug!==''?'-'.$slug:'');
    }
}
