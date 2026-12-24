<?php
declare(strict_types=1);

// A title is decoration, never an identifier or an access decision. Use
// guest-visible titles even on staff screens to keep private names out of
// browser history, server logs, referrers and pasted links.
final class ReadableUrls {
    private static bool $enabled=false;
    private static ?array $boards=null;
    private static ?array $collections=null;
    private static ?array $blogCategories=null;
    private static ?bool $publicBlogs=null;
    private static array $segments=[];

    public static function start(bool $enabled): void {
        self::$enabled=$enabled;
        self::$boards=null;
        self::$collections=self::$blogCategories=null;
        self::$publicBlogs=null;
        self::$segments=[];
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

    public static function boards(): array {
        return self::$boards??=array_filter(accessible(null),static fn($b)=>$b['kind']!=='redirect');
    }

    private static function collections(): array {
        // The full guest tree includes inherited restrictions and group gates.
        return self::$collections??=collectionsFor(null);
    }

    private static function publicBlogs(): bool {
        return self::$publicBlogs??=setting('blogs_access')==='public';
    }

    // Batch titles by route. Missing and inaccessible IDs cache alike. Never
    // call viewer-dependent scopes here, even on a signed-in staff page.
    public static function prime(array $ids,string $route='topic'): void {
        if (!self::$enabled || !in_array($route,['topic','downloads','album','photo','blog','club'],true)) return;
        $pending=[];
        foreach ($ids as $id) {
            $id=(int)$id;
            if ($id<=0 || isset(self::$segments[$route][$id])) continue;
            self::$segments[$route][$id]='';
            $pending[]=$id;
        }
        if (!$pending || ($route==='blog' && !self::publicBlogs())) return;
        if ($route==='topic' || $route==='downloads') {
            $visible=$route==='topic'?self::boards():self::collections();
            if (!$visible) return;
            $scope=implode(',',array_map('intval',array_keys($visible)));
        }
        // SQLite can otherwise scan every published record through a
        // chronological index. Each target here has an INTEGER PRIMARY KEY.
        global $db;
        $byId=isServerDb($db)?'':' NOT INDEXED';
        $album="a.archived=0 AND a.access='public'";
        $now=time();
        foreach (array_chunk($pending,400) as $part) {
            $list=implode(',',$part);
            $sql=match($route) {
                'topic'=>"SELECT t.id,t.title FROM topics t$byId WHERE t.id IN ($list) AND t.board IN ($scope)
                    AND t.hidden=0 AND t.created<=$now AND EXISTS (SELECT 1 FROM posts p
                    WHERE p.topic=t.id AND p.hidden=0 AND p.created<=$now)",
                'downloads'=>"SELECT id,title FROM downloads$byId WHERE id IN ($list) AND collection IN ($scope)
                    AND hidden=0 AND paid=0",
                'album'=>"SELECT a.id,a.title FROM gallery_albums a$byId WHERE a.id IN ($list) AND $album",
                'photo'=>"SELECT i.id,COALESCE(NULLIF(i.caption,''),a.title) AS title FROM gallery_images i$byId
                    JOIN gallery_albums a ON a.id=i.album WHERE i.id IN ($list) AND $album
                    AND i.state='published' AND i.created<=$now",
                'blog'=>"SELECT e.id,e.title FROM blog_entries e$byId JOIN blog_categories c ON c.id=e.category
                    WHERE e.id IN ($list) AND c.access='public' AND e.state='published' AND e.published<=$now",
                // Only the directory listing is public. A club discussion
                // always requires membership, even when anyone can join.
                'club'=>"SELECT id,name AS title FROM clubs$byId WHERE id IN ($list) AND archived=0 AND mode IN ('open','approval')"
            };
            foreach (rows($sql) as $row) self::$segments[$route][$row['id']]=self::slug($row['title']);
        }
    }
    public static function segment(string $route,string $key): string {
        if (!self::$enabled) return $key;
        $id=(int)$key;
        if ($route==='board') $slug=self::slug(self::boards()[$id]['name']??'');
        elseif ($route==='download-category') $slug=self::slug(self::collections()[$id]['name']??'');
        elseif ($route==='blog-category') {
            self::$blogCategories??=self::publicBlogs()
                ?array_column(rows("SELECT id,name FROM blog_categories WHERE access='public'"),'name','id'):[];
            $slug=self::slug(self::$blogCategories[$id]??'');
        } else {
            if (!isset(self::$segments[$route][$id])) self::prime([$id],$route);
            $slug=self::$segments[$route][$id]??'';
        }
        return $key.($slug!==''?'-'.$slug:'');
    }
}
