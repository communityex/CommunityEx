<?php
declare(strict_types=1);

// Only called for pages already resolved as guest-visible by seoPublicDocument.
// The crawler receives the same markup as a human visitor. No network lookups.
final class StructuredSeo {
    public const MODES=['off'=>'Off','site'=>'Site name and breadcrumbs','discussion'=>'Also include public discussions and display names'];
    public const SNIPPETS=['default'=>'Search engine default','short'=>'Up to 160 characters','full'=>'Full text and large image previews','none'=>'No text or video snippets'];

    private static function clean(string $text): bool {
        return trim($text)!=='' && !preg_match('~@|(?:https?://|www\.)|(?:password|secret|token|api[_ -]?key)\s*[=:]~iu',$text);
    }

    private static function contribution(array $row,int $now): ?array {
        if (!$row['listed'] || $row['blocked'] || !$row['created'] || $row['created']>$now
            || $row['created']<0 || $row['edited']>$now || !self::clean((string)$row['name'])) return null;
        // Skip unsuitable contributions in full instead of inventing a synopsis.
        if (mb_strlen($row['body'])>8000 || !self::clean($row['body'])) return null;
        $html=bodyHtml($row['body']);
        if (preg_match('~<(?:blockquote|pre|code|img|a)\b~',$html)) return null;
        $text=html_entity_decode(strip_tags(str_replace(['</li>','<br>'], ' ', $html)),ENT_QUOTES|ENT_HTML5,'UTF-8');
        $text=trim(preg_replace('/[\s\p{C}]+/u',' ',$text));
        if (!self::clean($text)) return null;
        $item=['author'=>['@type'=>'Person','name'=>$row['name']],
            'datePublished'=>gmdate('c',$row['created']),'text'=>$text];
        if ($row['edited']>$row['created']) $item['dateModified']=gmdate('c',$row['edited']);
        return $item;
    }

    private static function discussion(int $id,int $board,string $address,string $title): ?array {
        // If the original was withdrawn, the first visible reply is not the
        // original. Use the thread index for each visibility partition.
        $now=time();
        $rows=rows('SELECT p.id,substr(p.body,1,8001) body,p.created,p.edited,u.name,u.listed,u.blocked
            FROM posts p JOIN topics t ON t.id=p.topic LEFT JOIN users u ON u.id=p.author
            WHERE p.topic=? AND p.hidden=0 AND t.board=? AND t.hidden=0 AND t.created<=?
            ORDER BY p.created,p.id LIMIT '.min(10,postsPerPage()),[$id,$board,$now]);
        if (!$rows) return null;
        $first=array_shift($rows);
        if (value('SELECT 1 FROM posts WHERE topic=? AND hidden<>0 AND (created,id)<(?,?) LIMIT 1',
            [$id,$first['created'],$first['id']])) return null;
        $post=self::contribution($first,$now);
        if (!$post) return null;
        $post+=['@type'=>'DiscussionForumPosting','url'=>$address,'mainEntityOfPage'=>$address,'headline'=>$title];
        $remaining=12000-mb_strlen($post['text']);
        foreach ($rows as $row) {
            $reply=self::contribution($row,$now);
            if (!$reply) continue;
            $remaining-=mb_strlen($reply['text']);
            if ($remaining<0) break;
            $post['comment'][]=['@type'=>'Comment','url'=>$address.'#post-'.$row['id']]+$reply;
        }
        return $post;
    }

    public static function render(string $base,string $address,string $route,int $id,int $page,array $doc,bool $custom,string $snippets): void {
        $mode=setting('seo_structured','off');
        if (!in_array($mode,['site','discussion'],true) || !SocialLinks::publicSite()) return;
        $graph=[];
        if ($route==='home') {
            $name=setting('title','CommunityEx');
            if (!self::clean($name)) return;
            $graph[]=['@type'=>'WebSite','url'=>$base,'name'=>$name,'inLanguage'=>cxLocale()];
        } elseif (in_array($route,['board','topic'],true)) {
            [$boards,$board,$title]=$doc[3];
            if (!self::clean($title)) return;
            $friendly=setting('friendly_urls')==='1';
            $crumbs=[[cxText('Home'),$base]];
            if ($custom) $crumbs[]=[cxText('Forums'),seoLocation($base,$friendly,'forums')];
            $chain=[];
            for ($cur=$board;$cur;$cur=(int)$boards[$cur]['parent']) {
                if (!isset($boards[$cur]) || isset($chain[$cur]) || !self::clean($boards[$cur]['name'])) return;
                $chain[$cur]=[$boards[$cur]['name'],$route==='board' && $cur===$id
                    ?$address:seoLocation($base,$friendly,'board',(string)$cur)];
            }
            $crumbs=array_merge($crumbs,array_reverse($chain));
            if ($route==='topic') $crumbs[]=[$title,$address];
            $items=[];
            foreach ($crumbs as [$name,$url]) $items[]=['@type'=>'ListItem','position'=>count($items)+1,'name'=>$name,'item'=>$url];
            $graph[]=['@type'=>'BreadcrumbList','itemListElement'=>$items];
            if ($route==='topic' && $page===1 && $mode==='discussion' && in_array($snippets,['default','full'],true)) {
                $post=self::discussion($id,$board,$address,$title);
                if ($post) $graph[]=$post;
            }
        }
        if (!$graph) return;
        echo '<script type="application/ld+json">'.json_encode(['@context'=>'https://schema.org','@graph'=>$graph],
            JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE).'</script>';
    }
}
