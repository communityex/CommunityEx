<?php
declare(strict_types=1);

/** Read owner-authored prose and navigation data from a SQL projection.
 * No template engine, plug-in callback or external request is involved.
 */
final class ContentProjection {
    public static function id(mixed $v): int {
        if (!is_int($v) && !is_string($v)) return 0;
        return filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
    }
    public static function json(mixed $v): array {
        if (is_array($v)) return $v;
        if (!is_string($v)) return [];
        $data=json_decode($v,true,48,JSON_BIGINT_AS_STRING);
        return is_array($data)?$data:[];
    }
    public static function prose(mixed $html): string {
        if (!is_string($html) || trim($html)==='') return '';
        $html=preg_replace('~<(script|style|iframe|object|template)\b[^>]*>.*?(?:</\1\s*>|\z)~is','',$html)??'';
        // Omit a dynamic block entirely. Removing just the condition could
        // disclose text that was only meant to appear behind that condition.
        $markers='~<\?|\{\{|\{%|\{\$|\{(?:template|expression|block|insert|include|lang|setting|url|resource|file|advertisement|plugin)\b~i';
        if (preg_match($markers,html_entity_decode($html,ENT_QUOTES|ENT_HTML5,'UTF-8'))) return '';
        $text=plain($html);
        $text=preg_replace('/[ \t]*\R[ \t]*/u',"\n",$text)??'';
        return trim(preg_replace('/\n{3,}/',"\n\n",$text)??'');
    }
    public static function widgets(array $rows): Generator {
        foreach (['type','key','widget_key'] as $field) {
            $type=$rows[$field]??null;
            if (is_string($type) && in_array(strtolower($type),['php','javascript','script','template','code','css'],true)) return;
        }
        foreach ($rows as $key=>$value) {
            if (is_array($value)) yield from self::widgets($value);
            elseif ($key==='content' && ($text=self::prose($value))!=='') yield $text;
        }
    }
    public static function slug(array $page,string $title,int $id): string {
        foreach ([$page['page_seo_name']??'',$page['page_full_path']??'',$title] as $candidate) {
            if (!is_string($candidate) || trim($candidate)==='') continue;
            $leaf=basename(rtrim(explode('?',$candidate,2)[0],'/'));
            $leaf=preg_replace('/\.(?:html?|php)$/iD','',$leaf);
            $slug=trim(substr(preg_replace('/[^a-z0-9]+/','-',strtolower($leaf)),0,80),'-');
            if ($slug!=='') return $slug;
        }
        return "page-$id";
    }
    private static function customDestination(array $config): array {
        $unknown=['unmapped',''];
        $raw=$config['menu_custom_item_url']??null;
        if (!is_string($raw)) return $unknown;
        $url=trim(html_entity_decode($raw,ENT_QUOTES|ENT_HTML5,'UTF-8'));
        if ($url==='' || strlen($url)>2048 || preg_match('~[\x00-\x20\x7f\\\\]~',$url) || str_starts_with($url,'//')) return $unknown;
        $parts=parse_url($url);
        if (!$parts || isset($parts['user']) || isset($parts['pass'])) return $unknown;
        if (isset($parts['scheme']) || isset($parts['host'])) {
            if (strtolower($parts['scheme']??'')!=='https' || !filter_var($url,FILTER_VALIDATE_URL)) return $unknown;
            if (preg_match('/(?:^|[?&#])(?:csrf(?:key)?|api[_-]?key|password|token|access_token|secret|signature|session(?:id)?)=/i',rawurldecode($url))) return $unknown;
            if (!filter_var($config['internal']??false,FILTER_VALIDATE_BOOL)) return ['external',$url];
        }
        // Only identifiers are carried across. Never replay actions or copy
        // the source controller URL and its extra parameters to the new site.
        $query=$parts['query']??$url;
        if (!str_contains($query,'=')) return $unknown;
        $args=[];
        foreach (explode('&',$query) as $pair) {
            [$key,$value]=array_pad(explode('=',$pair,2),2,'');
            $key=strtolower(urldecode($key));
            if (isset($args[$key])) return $unknown;
            $args[$key]=strtolower(urldecode($value));
        }
        if (isset($args['do'])) return $unknown;
        $path=($args['app']??'').'/'.($args['module']??'').'/'.($args['controller']??'');
        $id=self::id($args['id']??null);
        $cat=self::id($args['cat']??null);
        return match ($path) {
            'forums/forums/index','forums/forums/forums'=>['forums',''],
            'forums/forums/forum'=>$id?['board',(string)$id]:$unknown,
            'forums/forums/topic'=>$id?['topic',(string)$id]:$unknown,
            'downloads/downloads/browse'=>$id?['category',(string)$id]:['downloads',''],
            'downloads/downloads/view'=>$id?['download',(string)$id]:$unknown,
            'nexus/store/store'=>['store',$cat?(string)$cat:''],
            'core/discover/discover'=>['activity',''],
            'core/search/search'=>['search',''],
            'core/online/online'=>['online',''],
            'core/members/members'=>['members',''],
            'core/messaging/messenger'=>['inbox',''],
            'core/system/settings'=>['settings',''],
            default=>$unknown
        };
    }
    public static function destination(string $app,string $extension,array $config): array {
        $key=strtolower($app.'/'.$extension);
        if ($key==='core/customitem') return self::customDestination($config);
        if ($key==='cms/pages') {
            $id=self::id($config['menu_content_page']??null);
            return $id?['page',(string)$id]:['pages',''];
        }
        if ($key==='core/youractivitystreamsitem') {
            $value=$config['menu_stream_id']??null;
            if (in_array($value,['unread','following','mine'],true)) return [$value,''];
            return ['streams',self::id($value)?(string)$value:''];
        }
        $kind=match ($key) {
            'core/menu'=>'dropdown','forums/forums'=>'forums','downloads/downloads'=>'downloads',
            'core/allactivity'=>'activity','core/youractivitystreams'=>'streams','core/unreadcontent'=>'unread',
            'core/followedcontent'=>'following','core/members'=>'members','core/onlineusers'=>'online',
            'core/search'=>'search','core/staffdirectory'=>'staff','core/clubs'=>'clubs','core/leaderboard'=>'leaderboard',
            'blog/blogs','blog/blog'=>'blogs','courses/courses'=>'courses','gallery/gallery'=>'gallery',
            'calendar/calendar'=>'calendar','nexus/store'=>'store','nexus/subscriptions'=>'subscriptions',
            'nexus/gifts'=>'gifts','nexus/purchases'=>'purchases','nexus/support'=>'support',
            default=>'unmapped'
        };
        return [$kind,''];
    }
}

function projectSitePages(iterable $pages,iterable $areas): Generator {
    $blocks=[];$slugs=[];
    foreach ($areas as $area) {
        $id=ContentProjection::id($area['area_page_id']??null);
        if (!$id) continue;
        foreach (ContentProjection::widgets(ContentProjection::json($area['area_widgets']??null)) as $text)
            $blocks[$id][]=$text;
    }
    foreach ($pages as $page) {
        $id=ContentProjection::id($page['page_id']??null);
        if (!$id) continue;
        $title=ContentProjection::prose($page['page_title']??null)?:ContentProjection::prose($page['page_name']??null)?:"Page $id";
        $type=strtolower((string)($page['page_type']??'unknown'));
        if (!preg_match('/^[a-z0-9_-]{1,32}$/D',$type)) $type='unknown';
        $body='';
        if (in_array($type,['html','text','wysiwyg','editor','builder'],true)) {
            $parts=$blocks[$id]??[];
            $text=ContentProjection::prose($page['page_content']??null);
            if ($text!=='' && !in_array($text,$parts,true)) array_unshift($parts,$text);
            $body=implode("\n\n",$parts);
        }
        $slug=ContentProjection::slug($page,$title,$id);
        while (isset($slugs[$slug])) $slug.='-'.$id;
        $slugs[$slug]=true;
        yield ['id'=>$id,'title'=>$title,'slug'=>$slug,'body'=>$body,'sourceType'=>$type,
            'rootPage'=>in_array($page['page_folder_id']??null,['0',0],true) && ($page['page_has_error']??null)==='0'];
    }
}

function projectMenuItems(iterable $menu,array $words,array $pageTitles): Generator {
    foreach ($menu as $row) {
        $id=ContentProjection::id($row['id']??null);
        if (!$id) continue;
        $config=ContentProjection::json($row['config']??null);
        [$kind,$target]=ContentProjection::destination((string)($row['app']??''),(string)($row['extension']??''),$config);
        $label=trim($words['menu_item_'.$id]??'');
        // Category numbers are chosen by each community. The label disambiguates
        // a donation link from an ordinary store link with the same category ID.
        if ($kind==='store' && preg_match('/^(?:donate|donations?|contribute|support us|spenden|donar|faire un don|dona|doneren|doar)$/iuD',$label)) $kind='donate';
        if ($label==='' && $kind==='page') $label=trim($pageTitles[$target]??'');
        if ($label==='') $label=match ($kind) {
            'dropdown'=>"Menu $id",'unmapped','external'=>"Link $id",'page'=>"Page $target",
            'online'=>"Who's online",'staff'=>'Staff directory','streams'=>'Activity streams',default=>ucfirst($kind)
        };
        $permissions=$row['permissions']??null;
        $container=$kind==='dropdown' && !ContentProjection::id($row['parent']??null)
            && array_key_exists('permissions',$row) && $permissions===null;
        $audience=match(true) {
            in_array($permissions,['*','all','["*"]'],true)=>'*',
            is_string($permissions) && strlen($permissions)<=2000 &&
                preg_match('/^,?[1-9]\d*(?:,[1-9]\d*)*,?$/D',$permissions)===1=>$permissions,
            default=>null
        };
        yield ['id'=>$id,'label'=>$label,'parent'=>ContentProjection::id($row['parent']??null),
            'position'=>(int)($row['position']??0),'kind'=>$kind,'target'=>$target,
            'audience'=>$audience,'container'=>$container,
            'newTab'=>filter_var($config['menu_custom_item_target_blank']??false,FILTER_VALIDATE_BOOL),
            'restricted'=>!in_array($permissions,['*','all','["*"]'],true)];
    }
}
