<?php
declare(strict_types=1);
require_once __DIR__.'/ReadableUrls.php';

// The same table handles both directions. The two slots are the directory
// and a single record. Authorization still happens in the normal controller.
final class FriendlyUrls {
    private const ROUTES=[
        'forums'=>['home',null], 'forum'=>[null,'board'], 'topic'=>[null,'topic'],
        'post'=>[null,'jump'], 'members'=>['members','member'], 'pages'=>['pages','page'],
        'downloads'=>['downloads','downloads'], 'events'=>['events','events'],
        'activity'=>['activity',null], 'search'=>['search',null],
        'saved'=>['saved',null], 'following'=>['following',null],'following-downloads'=>['following-downloads',null],
        'inbox'=>['inbox','inbox'], 'alerts'=>['alerts',null],
        'clubs'=>['clubs','club'],'club-topics'=>[null,'club-topic'],'blogs'=>['blogs','blog'],
        'courses'=>['courses','course'],'lessons'=>[null,'lesson'],
        'gallery'=>['gallery',null], 'album'=>[null,'album'], 'photo'=>[null,'photo']
    ];
    private const CATEGORIES=['downloads'=>'download-category','blogs'=>'blog-category'];
    private const PAGED=['board','topic','members','member','downloads','events','activity','search','saved','following','following-downloads','inbox','alerts','gallery','album','photo','clubs','club','club-topic','blogs','blog','courses'];
    private static string $base='/';
    private static bool $enabled=false;
    private static bool $nested=false;

    // Only the actual PHP entry point supplies the mount path. Never derive
    // a redirect authority or a URL prefix from a Host or forwarded header.
    public static function installationPath(array $server): string {
        $script=$server['SCRIPT_NAME']??'';
        ensure(is_string($script) && preg_match('~\A/(?:[a-zA-Z0-9_-][a-zA-Z0-9_.-]*/)*index\.php\z~',$script),'Page not found.',404);
        return substr($script,0,-strlen('index.php'));
    }

    public static function requestPath(array $server): string {
        self::$base=self::installationPath($server);
        $uri=explode('?',$server['REQUEST_URI']??'',2)[0];
        self::$nested=true;
        ensure(str_starts_with($uri,self::$base) && empty($server['PATH_INFO']),'Page not found.',404);
        $path=substr($uri,strlen(self::$base));
        self::$nested=$path!=='' && $path!=='index.php';
        return self::$nested?$path:'';
    }

    private static function key(string $route,string $value): bool {
        if ($route==='page') return strlen($value)<=120 && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/',$value);
        return ctype_digit($value) && (int)$value>0 && (string)(int)$value===$value;
    }

    public static function dispatch(string $path,bool $enabled): void {
        self::$enabled=$enabled;
        if ($path==='') return;
        $probe=$path==='forums/';
        ensure(($enabled || $probe) && in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true),'Page not found.',404);
        $category=false;
        foreach (self::CATEGORIES as $prefix=>$type) {
            if (!str_starts_with($path,$prefix.'/category/')) continue;
            $category=true;
            $path=$prefix.'/'.substr($path,strlen($prefix.'/category/'));
            break;
        }
        ensure(preg_match('~\A([a-z]+(?:-[a-z]+)*)(?:/([a-z0-9-]+))?(?:/page/([1-9][0-9]{0,6}))?/?\z~',$path,$m),'Page not found.',404);
        $key=$m[2]??'';
        ensure(!$category || $key!=='','Page not found.',404);
        $route=self::ROUTES[$m[1]][(int)(!$category && $key!=='')]??null;
        if (($category || in_array($route,['board','topic','downloads','album','photo','blog','club','club-topic'],true)) && strlen($key)<=96 &&
            preg_match('/^([1-9][0-9]{0,18})-[a-z0-9]+(?:-[a-z0-9]+)*$/D',$key,$parts)) $key=$parts[1];
        ensure($route!==null && ($key==='' || self::key($route,$key)),'Page not found.',404);
        // Reject ambiguous destinations instead of letting query parameters
        // override the path. Filters, dates and search text remain in $_GET.
        $reserved=['p','id','slug','page'];
        if ($key!=='' && isset(self::CATEGORIES[$m[1]])) $reserved[]='category';
        ensure(!array_intersect_key($_GET,array_flip($reserved)),'Conflicting route parameters.',400);
        $params=['p'=>$route];
        if ($key!=='') $params[$category?'category':($route==='page'?'slug':'id')]=$key;
        if (isset($m[3])) {
            ensure(in_array($route,self::PAGED,true) && (int)$m[3]<=1000000,'Page not found.',404);
            $params['page']=$m[3];
        }
        $_GET=$params+$_GET;
        if ($probe) header('X-CommunityEx-Routing: ready');
    }

    // Keep unrecognized destinations as normal query URLs, including account
    // recovery, administration, forms, artwork and permission-checked files.
    public static function location(string $target): string {
        ensure(($target==='' || $target[0]==='?') && !preg_match('/[\x00-\x1f\x7f]/',$target),'Invalid destination.',400);
        if (!self::$enabled && !self::$nested) return './'.$target;
        $fallback=self::$base.$target;
        if (!self::$enabled || $target==='') return $fallback;
        [$query,$fragment]=array_pad(explode('#',substr($target,1),2),2,null);
        $parts=[];
        foreach (explode('&',$query) as $pair) {
            [$name,$value]=array_pad(explode('=',$pair,2),2,null);
            if ($value===null || !preg_match('/\A[a-z_]+\z/',$name) || isset($parts[$name])) return $fallback;
            $parts[$name]=$value;
        }
        $route=$parts['p']??'';
        $field=$route==='page'?'slug':'id';
        if (isset($parts[$field==='slug'?'id':'slug'])) return $fallback;
        if (isset($parts['category'])) {
            // An author-filtered blog directory uses id for the writer,
            // unlike a blog entry. Keep it on its existing query address.
            if (isset($parts['id']) && in_array($route,['downloads','blogs','blog'],true)) return $fallback;
            if (isset(self::CATEGORIES[$route]) && self::key('id',$parts['category'])) $field='category';
        }
        $key=$parts[$field]??null;
        $page=$parts['page']??null;
        foreach (self::ROUTES as $prefix=>$variants) {
            if ($variants[(int)($key!==null && $field!=='category')]!==$route) continue;
            $url=self::$base.$prefix.'/';
            if ($key!==null) {
                if (!self::key($route,$key)) return $fallback;
                if ($field==='category') $url.='category/';
                $url.=ReadableUrls::segment($field==='category'?self::CATEGORIES[$route]:$route,$key).'/';
            }
            if ($page!==null) {
                if (!in_array($route,self::PAGED,true) || !self::key('id',$page) || (int)$page>1000000) return $fallback;
                if ($page!=='1') $url.='page/'.$page.'/';
            }
            unset($parts['p'],$parts[$field],$parts['page']);
            $rest=[];
            foreach ($parts as $name=>$value) $rest[]=$name.'='.$value;
            return $url.($rest?'?'.implode('&',$rest):'').($fragment===null?'':'#'.$fragment);
        }
        return $fallback;
    }

    // Bind each link to its own page so opening another tab cannot change
    // where this one lands. The browser never supplies a redirect URL.
    public static function loginReturn(mixed $key): string {
        return is_string($key) && preg_match('/\A[a-f0-9]{24}\z/',$key)
            ?($_SESSION['login_pages'][$key]??''):'';
    }

    private static function loginLinks(string $html): string {
        if (!str_contains($html,' href="?p=login"')) return $html;
        $key=self::rememberLoginPage();
        // Leave explicit reply, new-topic and download prompts intact.
        return $key===''?$html:str_replace(' href="?p=login"',' href="?p=login&amp;return_page='.$key.'"',$html);
    }

    public static function rememberLoginPage(): string {
        if (($_SERVER['REQUEST_METHOD']??'')!=='GET' || !empty($GLOBALS['me']) ||
            session_status()!==PHP_SESSION_ACTIVE || !in_array(http_response_code(),[200,403,404],true)) return '';
        // Dispatch already resolved friendly paths. Keep only details needed
        // to display this page. Never replay transfers, outbound links,
        // authentication, admin commands or arbitrary query parameters.
        $route=$_GET['p']??'';
        $fields=match ($route) {
            'home','pages','privacy','saved','following','following-downloads','alerts','settings',
            'submit-download','cart','polls'=>[],
            'topic','club-topic','course','lesson','course-certificate','product','album','achievements',
            'new','edit','compose','event-edit','club-edit','club-members'=>['id'],
            'chat'=>['id','before','filter'],
            'blog-editor'=>['id','category'],
            'blog','status'=>['id','from'],
            'orders','memberships','subscriptions','club','member'=>['id','filter'],
            'board'=>['id','filter','per_page','period'],
            'downloads'=>['id','category','q','filter','readers','period','sort','per_page'],
            'search'=>['q','area','sort','days','forum','started_by','topic_field','field_value','per_page'],
            'activity'=>['filter','per_page'],
            'gallery','courses','statuses','leaderboard','clubs'=>['filter'],
            'members'=>['q','filter'],
            'blogs','shop'=>['category','q','filter'],
            'events'=>['id','filter','view','month','date'],
            'photo','inbox'=>['id','from'],
            'page','addon'=>['slug'],
            'donate'=>['id','goal'],
            default=>null
        };
        if ($fields===null) return '';
        $params=['p'=>$route];
        foreach ([...$fields,'page'] as $name) {
            $value=$_GET[$name]??null;
            if (!is_string($value) || $value==='' || strlen($value)>1000 ||
                !mb_check_encoding($value,'UTF-8') || mb_strlen($value)>250 || preg_match('/\p{Cc}/u',$value)) continue;
            if ($name==='page' && (!self::key('id',$value) || (int)$value>1000000)) continue;
            if (in_array($name,['id','before','readers','goal'],true) && !self::key('id',$value)) continue;
            if ($name==='slug' && !self::key('page',$value)) continue;
            if ($name==='filter' && in_array($value,['trash','drafts'],true)) continue;
            $params[$name]=$value;
        }
        $key=bin2hex(random_bytes(12));
        $pages=$_SESSION['login_pages']??[];
        $pages[$key]='?'.http_build_query($params,'','&',PHP_QUERY_RFC3986);
        $_SESSION['login_pages']=array_slice($pages,-20,null,true);
        return $key;
    }

    // Process only generated tags in a completed HTML response. Escaped post
    // examples, visible headings, outside links and same-document anchors stay
    // intact. No <base> tag or relaxation of the CSP is needed.
    public static function html(string $html): string {
        $html=self::loginLinks($html);
        if (!self::$enabled && !self::$nested) return $html;
        // Pagination and filters can put the page number before the route.
        // Prime the distinct record IDs in batches, independent of key order.
        if (self::$enabled && preg_match_all('~\shref="\?([^"<>#]+)~',$html,$matches)) {
            $ids=[];
            foreach ($matches[1] as $query) {
                if (!preg_match('~(?:^|&(?:amp;)?)p=(topic|downloads|album|photo|blog|club)(?:&|$)~D',$query,$route)
                    || !preg_match('~(?:^|&(?:amp;)?)id=([1-9][0-9]{0,18})(?:&|$)~D',$query,$id)) continue;
                $ids[$route[1]][$id[1]]=$id[1];
            }
            foreach ($ids as $route=>$keys) ReadableUrls::prime($keys,$route);
        }
        return preg_replace_callback('~<(a|img|script|link|form)\s[^<>]*>~',static function(array $match): string {
            $tag=$match[0];
            $attribute=match($match[1]) {'a','link'=>'href','img','script'=>'src','form'=>'action'};
            if (!preg_match('~\s'.$attribute.'="([^"]*)"~',$tag,$value,PREG_OFFSET_CAPTURE)) {
                // GET search/filter and jump-to-page forms have a hidden p
                // field and must submit at the site root, even on nested paths.
                if ($match[1]==='form') return '<form action="'.self::$base.'"'.substr($tag,5);
                return $tag;
            }
            [$raw,$offset]=$value[1];
            $url=html_entity_decode($raw,ENT_QUOTES|ENT_HTML5,'UTF-8');
            if ($url==='./') $out=self::$base;
            elseif (str_starts_with($url,'?')) $out=self::location($url);
            elseif (preg_match('~\A[a-z-]+\.(?:css|js|svg)(?:\?v=[a-zA-Z0-9_-]+)?\z~',$url)) $out=self::$base.$url;
            else return $tag;
            return substr_replace($tag,esc($out),$offset,strlen($raw));
        },$html)??$html;
    }
}
