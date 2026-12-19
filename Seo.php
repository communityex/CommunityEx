<?php
declare(strict_types=1);

require_once __DIR__.'/ReadableUrls.php';
const SEO_SITEMAP_SIZE=2000;

// The configured installation URL is the sole authority for published links.
// Never infer the host from a request or make network calls to validate it.
function seoBase(string $url): string {
    if ($url==='') return '';
    ensure(strlen($url)<=512 && preg_match('~^https://([a-z0-9.-]+)(?::([1-9][0-9]{0,4}))?((?:/[a-z0-9_-][a-z0-9_.-]*)*/?)$~iD',$url,$parts)
        && filter_var($parts[1],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
        && preg_match('/\.[a-z][a-z0-9-]+$/iD',$parts[1])
        && !preg_match('/\.(localhost|local|internal)$/iD',$parts[1])
        && (int)$parts[2]<=65535 && !preg_match('~/index\.php/?$~iD',$parts[3]),
        'Enter the public HTTPS site address, including any installation folder. Omit filenames, credentials, queries and fragments.');
    $port=$parts[2]!=='' && $parts[2]!=='443'?':'.$parts[2]:'';
    $base='https://'.strtolower($parts[1]).$port.rtrim($parts[3],'/').'/';
    ensure(strlen($base)<=512,'Use a shorter site address.');
    return $base;
}

function seoSiteUrl(): string {
    try {return seoBase(setting('seo_url'));}
    catch (Problem) {return '';}
}

function seoLocation(string $base,bool $friendly,string $route,string $key='',int $page=1): string {
    if ($route==='home') return $base;
    if ($route==='forums') return $base.($friendly?'forums/':'?p=home');
    $key=rawurlencode($key);
    if ($friendly) {
        $prefix=match ($route) {'board'=>'forum','topic'=>'topic','page'=>'pages'};
        return $base.$prefix.'/'.ReadableUrls::segment($route,$key).'/'.($page>1?'page/'.$page.'/':'');
    }
    return $base.'?p='.$route.($route==='page'?'&slug=':'&id=').$key.($page>1?'&page='.$page:'');
}

function seoSummary(string $body): string {
    // Use the same text formatting as the visible page. Avoid copying quoted
    // messages, code samples, addresses and URL parameters into snippets.
    $html=bodyHtml(mb_substr($body,0,1800));
    $html=preg_replace('~<(blockquote|pre|code)>.*?</\1>~s',' ',$html);
    $plain=html_entity_decode(strip_tags(str_replace('</li>',' ',$html)),ENT_QUOTES|ENT_HTML5,'UTF-8');
    $plain=preg_replace('~(?:https?://|www\.)\S+|\S+@\S+~iu',' ',$plain);
    $plain=trim(preg_replace('/[\s\p{C}]+/u',' ',$plain));
    return mb_strlen($plain)>160?rtrim(mb_substr($plain,0,159)).'…':$plain;
}

function seoPublicBoards(): array {
    return array_filter(accessible(null),static fn(array $board)=>$board['kind']!=='redirect');
}

function seoFeedLimit(): int {
    $count=(int)setting('rss_count','25');
    return $count>=1 && $count<=100?$count:25;
}

function seoBoardFeedLink(int $id): string {
    if (seoSiteUrl()==='' || Assurance::restricted() || maintenanceActive() || !isset(seoPublicBoards()[$id])) return '';
    return '<a class="btn soft" href="?p=rss&amp;board='.$id.'" type="application/rss+xml" title="Follow public topics in your RSS reader">Forum RSS</a>';
}

// A forum feed is specific to that forum. A category has no topic list
// of its own, so its feed includes public descendants only.
function seoFeedBoards(array $boards,int $id): array {
    $selected=[$id=>$boards[$id]];
    if ($boards[$id]['kind']!=='category') return $selected;
    $children=[];
    foreach ($boards as $key=>$b) $children[(int)$b['parent']][]=$key;
    $stack=[$id];
    while ($stack) {
        $parent=array_pop($stack);
        foreach ($children[$parent]??[] as $child) {
            if (isset($selected[$child])) continue;
            $selected[$child]=$boards[$child];
            $stack[]=$child;
        }
    }
    return $selected;
}

// Both XML endpoints use this fixed predicate. Never reuse the current
// viewer's board list, even for an administrator requesting a feed.
function seoTopicFilter(string $scope,int $now): string {
    return "t.id>0 AND t.hidden=0 AND t.created<=$now AND t.board>0 AND t.board IN ($scope)
        AND EXISTS (SELECT 1 FROM posts p WHERE p.topic=t.id AND p.hidden=0 AND p.created<=$now)";
}

// Staff views can include hidden posts and extra pages. Always find the
// requested page using the same visible rows and ordering as a guest.
function seoPublicDocument(string $route,int $id,int $page,?array $homepage=null): ?array {
    if (Assurance::restricted() || maintenanceActive()) return null;
    if ($route==='homepage' && $homepage) return ['',1,$homepage['body']];
    if ($route==='home') {
        $description=$homepage?'':setting('seo_description');
        return ['',1,$description!==''?$description:setting('intro')];
    }
    if ($route==='page') {
        $row=one("SELECT slug,substr(body,1,1800) body FROM site_pages
            WHERE slug=? AND state='published' AND access='public'",[param('slug')]);
        return $row?[$row['slug'],1,$row['body']]:null;
    }
    if (!in_array($route,['board','topic'],true) || $id<=0) return null;
    $boards=seoPublicBoards();
    if ($route==='board') {
        if (!isset($boards[$id])) return null;
        $board=$boards[$id];
        if ($page>1 && ($board['kind']==='category' ||
            !value('SELECT 1 FROM topics WHERE board=? AND hidden=0 LIMIT 1 OFFSET ?',[$id,($page-1)*PAGE]))) return null;
        return [(string)$id,$page,trim($board['description'])!==''?$board['description']:$board['name']];
    }
    $now=time();
    $topic=one('SELECT board,title FROM topics WHERE id=? AND hidden=0 AND created<=?',[$id,$now]);
    if (!$topic || !isset($boards[$topic['board']])) return null;
    $text=value('SELECT substr(body,1,1800) FROM posts WHERE topic=? AND hidden=0 AND created<=?
        ORDER BY created,id LIMIT 1 OFFSET ?',[$id,$now,($page-1)*postsPerPage()]);
    if ($text===false) return null;
    return [(string)$id,$page,trim($text)!==''?$text:$topic['title']];
}

function seoHead(string $route,int $id,int $page,?array $homepage=null): void {
    $doc=seoPublicDocument($route,$id,$page,$homepage);
    if (!$doc) {
        echo '<meta name="robots" content="noindex, nofollow">';
        return;
    }
    [$key,$number,$body]=$doc;
    // A saved page address remains usable after promotion. Consolidate that
    // alias under the root and give the forum directory its own canonical URL.
    $canonical=$route;
    if ($homepage) {
        if ($route==='home') $canonical='forums';
        if ($route==='homepage' || ($route==='page' && $key===$homepage['slug'])) {
            $canonical='home';
            if (($description=setting('seo_description'))!=='') $body=$description;
        }
    }
    $base=seoSiteUrl();
    if ($base!=='') {
        $address=seoLocation($base,setting('friendly_urls')==='1',$canonical,$key,$number);
        echo '<link rel="canonical" href="'.esc($address).'">';
        if ($route==='board')
            echo '<link rel="alternate" type="application/rss+xml" title="Latest topics in this forum" href="'.esc($base.'?p=rss&board='.$id).'">';
        echo '<link rel="alternate" type="application/rss+xml" title="Latest public topics" href="'.esc($base.'?p=rss').'">';
    }
    if (($base!=='' || in_array($canonical,['home','forums'],true)) && ($summary=seoSummary($body))!=='')
        echo '<meta name="description" content="'.esc($summary).'">';
}

function seoXmlText(string $text): string {
    return htmlspecialchars($text,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE|ENT_DISALLOWED,'UTF-8');
}

function serveSeoRss(): never {
    $base=seoSiteUrl();
    ensure($base!=='' && !Assurance::restricted() && !maintenanceActive(),'Feed unavailable.',404);
    session_write_close();
    $friendly=setting('friendly_urls')==='1';
    $boards=seoPublicBoards();
    $name=setting('rss_title');
    if ($name==='') $name=setting('title','CommunityEx');
    $home=publicHomepage()?seoLocation($base,$friendly,'forums'):$base;
    $self=$base.'?p=rss';
    if (array_key_exists('board',$_GET)) {
        $key=param('board');
        $id=(int)$key;
        ensure($id>0 && (string)$id===$key && isset($boards[$id]),'Feed unavailable.',404);
        $name.=' · '.$boards[$id]['name'];
        $boards=seoFeedBoards($boards,$id);
        $home=seoLocation($base,$friendly,'board',$key);
        $self.='&board='.$key;
    }
    $scope=implode(',',array_map('intval',array_keys($boards)))?:'0';
    $filter=seoTopicFilter($scope,time());
    $topics=rows("SELECT t.id,t.title,t.created FROM topics t WHERE $filter
        ORDER BY t.created DESC,t.id DESC LIMIT ".seoFeedLimit());
    header('Content-Type: application/rss+xml; charset=UTF-8');
    header('X-Robots-Tag: noindex');
    if ($_SERVER['REQUEST_METHOD']==='HEAD') exit;
    echo '<?xml version="1.0" encoding="UTF-8"?>', "\n",
        '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom"><channel>',
        '<title>',seoXmlText($name),'</title><link>',seoXmlText($home),'</link>',
        '<description>Latest public discussions on ',seoXmlText($name),'</description>',
        '<atom:link href="',seoXmlText($self),'" rel="self" type="application/rss+xml"/>';
    foreach ($topics as $topic) {
        $id=(string)$topic['id'];
        // The query URL remains a stable identifier across routing changes.
        echo '<item><title>',seoXmlText($topic['title']),'</title>',
            '<link>',seoXmlText(seoLocation($base,$friendly,'topic',$id)),'</link>',
            '<guid isPermaLink="false">',seoXmlText(seoLocation($base,false,'topic',$id)),'</guid>';
        if ($topic['created']>0) echo '<pubDate>',gmdate(DATE_RSS,$topic['created']),'</pubDate>';
        echo '</item>';
    }
    echo '</channel></rss>';
    exit;
}

function serveSeoSitemap(): never {
    $base=seoSiteUrl();
    ensure($base!=='' && !Assurance::restricted() && !maintenanceActive(),'Sitemap unavailable.',404);
    $part=param('part');
    ensure($part==='' || preg_match('/^[1-9][0-9]{0,4}$/D',$part) && (int)$part<=50000,'Sitemap page not found.',404);
    session_write_close();
    $friendly=setting('friendly_urls')==='1';
    $scope=implode(',',array_map('intval',array_keys(seoPublicBoards())))?:'0';
    $filter=seoTopicFilter($scope,time());
    $front=(int)(publicHomepage()['id']??0);
    // One canonical entry per public document, independent of the requesting
    // account. Only crawlable topics with a visible post are eligible.
    $sql="SELECT 0 kind,0 id,'' slug
        UNION ALL SELECT 1,id,'' FROM boards WHERE id>0 AND id IN ($scope)
        UNION ALL SELECT 2,id,slug FROM site_pages WHERE state='published' AND access='public' AND id<>$front
            AND length(slug) BETWEEN 1 AND 120 AND slug NOT GLOB '*[^a-z0-9-]*'
            AND slug NOT LIKE '-%' AND slug NOT LIKE '%-' AND slug NOT LIKE '%--%'
        UNION ALL SELECT 3,t.id,'' FROM topics t WHERE $filter";
    if ($front) $sql.=" UNION ALL SELECT 4,0,''";
    $parts=$part===''?(int)ceil(value("SELECT count(*) FROM ($sql) AS visible_items")/SEO_SITEMAP_SIZE):0;
    ensure($parts<=50000,'Sitemap index is too large.',503);
    $index=$parts>1;
    if (!$index) {
        $offset=(max(1,(int)$part)-1)*SEO_SITEMAP_SIZE;
        $items=rows($sql.' ORDER BY kind,id LIMIT '.SEO_SITEMAP_SIZE.' OFFSET '.$offset);
        ensure($items,'Sitemap page not found.',404);
    }
    header('Content-Type: application/xml; charset=UTF-8');
    if ($_SERVER['REQUEST_METHOD']==='HEAD') exit;
    $tag=$index?'sitemapindex':'urlset';
    echo '<?xml version="1.0" encoding="UTF-8"?>', "\n", '<'.$tag.' xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
    if ($index) {
        for ($n=1;$n<=$parts;$n++)
            echo '<sitemap><loc>'.esc($base.'?p=sitemap&part='.$n).'</loc></sitemap>';
    } else {
        if ($friendly) ReadableUrls::prime(array_column(array_filter($items,static fn($item)=>$item['kind']===3),'id'));
        foreach ($items as $item) {
            $route=['home','board','page','topic','forums'][$item['kind']];
            $key=$route==='page'?$item['slug']:(string)$item['id'];
            echo '<url><loc>'.esc(seoLocation($base,$friendly,$route,$key)).'</loc></url>';
        }
    }
    echo '</'.$tag.'>';
    exit;
}
