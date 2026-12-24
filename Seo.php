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
        $prefix=match ($route) {
            'board'=>'forum','topic'=>'topic','page'=>'pages','downloads'=>'downloads','download-category'=>'downloads/category',
            'album'=>'album','photo'=>'photo','blog'=>'blogs','blog-category'=>'blogs/category','club'=>'clubs','club-topic'=>'club-topics'
        };
        return $base.$prefix.'/'.ReadableUrls::segment($route,$key).'/'.($page>1?'page/'.$page.'/':'');
    }
    $field=match($route) {'page'=>'slug','download-category','blog-category'=>'category',default=>'id'};
    $target=match($route) {'download-category'=>'downloads','blog-category'=>'blogs',default=>$route};
    return $base.'?p='.$target.'&'.$field.'='.$key.($page>1?'&page='.$page:'');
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
    // Share only the guest tree used for URL slugs. Never reuse a member's
    // permissions for links, metadata or feeds.
    if (PHP_SAPI!=='cli' && ($_SERVER['REQUEST_METHOD']??'')==='GET' && class_exists(ReadableUrls::class))
        return ReadableUrls::boards();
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
        return [(string)$id,$page,trim($board['description'])!==''?$board['description']:$board['name'],[$boards,$id,$board['name']]];
    }
    $now=time();
    $topic=one('SELECT board,title FROM topics WHERE id=? AND hidden=0 AND created<=?',[$id,$now]);
    if (!$topic || !isset($boards[$topic['board']])) return null;
    // Skip older rows on the public index without reading their post bodies.
    $text=value('SELECT substr(body,1,1800) FROM posts WHERE id=(
        SELECT id FROM posts WHERE topic=? AND hidden=0 AND created<=?
        ORDER BY created,id LIMIT 1 OFFSET ?)',[$id,$now,($page-1)*postsPerPage()]);
    if ($text===false) return null;
    return [(string)$id,$page,trim($text)!==''?$text:$topic['title'],[$boards,(int)$topic['board'],$topic['title']]];
}

function seoSnippetDirective(string $snippets): string {
    return match($snippets) {
        'default'=>'','full'=>'max-snippet:-1, max-image-preview:large',
        'short'=>'max-snippet:160',default=>'nosnippet'
    };
}

function seoHead(string $route,int $id,int $page,?array $homepage=null,string $title=''): string {
    $doc=seoPublicDocument($route,$id,$page,$homepage);
    if (!$doc) {
        echo '<meta name="robots" content="noindex, nofollow">';
        return $route==='blog'?SocialLinks::blog($id):'';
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
    $snippets=setting('seo_snippets','default');
    $directive=seoSnippetDirective($snippets);
    if ($directive!=='') echo '<meta name="robots" content="'.$directive.'">';
    $base=seoSiteUrl();
    if ($base!=='') {
        $address=seoLocation($base,setting('friendly_urls')==='1',$canonical,$key,$number);
        if (setting('seo_structured','off')!=='off') {
            require_once __DIR__.'/StructuredSeo.php';
            StructuredSeo::render($base,$address,$canonical,$id,$number,$doc,(bool)$homepage,$snippets);
        }
        echo '<link rel="canonical" href="'.esc($address).'">';
        if ($route==='board')
            echo '<link rel="alternate" type="application/rss+xml" title="Latest topics in this forum" href="'.esc($base.'?p=rss&board='.$id).'">';
        echo '<link rel="alternate" type="application/rss+xml" title="Latest public topics" href="'.esc($base.'?p=rss').'">';
    }
    $summary=$directive!=='nosnippet' && ($base!=='' || in_array($canonical,['home','forums'],true))?seoSummary($body):'';
    if ($summary!=='') echo '<meta name="description" content="'.esc($summary).'">';
    return SocialLinks::display($route,$address??'',$title,$summary);
}

// Render plain links only. Reading a discussion must never load a social SDK,
// a tracking pixel, a provider frame or a provider's network resources.
final class SocialLinks {
    private const PROFILES=[
        'facebook'=>['Facebook',['facebook.com']],
        'instagram'=>['Instagram',['instagram.com']],
        'youtube'=>['YouTube',['youtube.com']],
        'linkedin'=>['LinkedIn',['linkedin.com']],
        'x'=>['X',['x.com','twitter.com']],
        'bluesky'=>['Bluesky',['bsky.app']],
        'discord'=>['Discord',['discord.gg','discord.com']],
        'reddit'=>['Reddit',['reddit.com']],
        'github'=>['GitHub',['github.com']],
        'custom'=>['Other HTTPS profile',[]],
    ];
    private const SHARE=[
        'facebook'=>['Facebook','https://www.facebook.com/sharer/sharer.php?u='],
        'linkedin'=>['LinkedIn','https://www.linkedin.com/sharing/share-offsite/?url='],
        'bluesky'=>['Bluesky','https://bsky.app/intent/compose?text='],
        'reddit'=>['Reddit','https://www.reddit.com/submit?url='],
        'x'=>['X','https://twitter.com/intent/tweet?url='],
        'whatsapp'=>['WhatsApp','https://wa.me/?text='],
        'telegram'=>['Telegram','https://t.me/share/url?url='],
    ];

    private static function validate(array $data): array {
        $profiles=$data['profiles']??[];
        $share=$data['share']??[];
        $label=$data['label']??'';
        $cards=$data['cards']??false;
        $image=$data['image']??'';
        ensure(is_array($profiles) && !array_diff_key($profiles,self::PROFILES)
            && is_array($share) && array_is_list($share) && count($share)<=count(self::SHARE)
            && is_bool($cards),'Check the selected social options.');
        foreach ($share as $provider)
            ensure(is_string($provider) && isset(self::SHARE[$provider]),'Choose an available sharing service.');
        ensure(count(array_unique($share))===count($share),'Choose each sharing service once.');
        foreach ($profiles as $key=>$url) {
            [$name,$hosts]=self::PROFILES[$key];
            ensure(is_string($url) && strlen($url)<=512
                && preg_match('~^https://([a-z0-9.-]+)((?:/[@a-z0-9_-][@a-z0-9_.-]*)*/?)$~iD',$url,$m)
                && filter_var($m[1],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
                && preg_match('/\.[a-z][a-z0-9-]+$/iD',$m[1])
                && !preg_match('/\.(localhost|local|internal)$/iD',$m[1])
                && (!$hosts || in_array(preg_replace('/^www\./','',strtolower($m[1])),$hosts,true)),
                'Enter the public HTTPS profile address for '.$name.' without credentials, parameters or fragments.');
        }
        ensure(is_string($label) && mb_strlen($label)<=40 && !preg_match('/[<>\p{C}]/u',$label)
            && isset($profiles['custom'])===($label!==''),'Provide both the custom profile name and URL or leave both blank.');
        // Use a static, site-relative public file. Never copy a member upload
        // or a signed media URL into a preview card.
        ensure(is_string($image) && strlen($image)<=240 && ($image==='' ||
            preg_match('~^(?:[a-z0-9_-]+/)*[a-z0-9_-][a-z0-9_.-]*\.(?:png|jpe?g|webp)$~iD',$image)),
            'Choose a relative public image path such as images/share.jpg.');
        return compact('profiles','label','share','cards','image');
    }

    public static function fromForm(): string {
        $profiles=[];
        foreach (self::PROFILES as $key=>$_) {
            $url=field('profile_'.$key,512,false);
            if ($url!=='') $profiles[$key]=$url;
        }
        $data=self::validate(['profiles'=>$profiles,'label'=>field('social_label',40,false),
            'share'=>$_POST['social_share']??[],'cards'=>isset($_POST['social_cards']),
            'image'=>field('social_image',240,false)]);
        return json_encode($data,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    }

    private static function load(): array {
        $data=json_decode(setting('social_links'),true,6);
        if (is_array($data)) {
            try {return self::validate($data);}
            catch (Problem) {} // A malformed import cannot choose a link target.
        }
        return self::validate([]);
    }

    public static function settings(): void {
        $data=self::load();
        ?><section class="card pad stack" id="social">
        <h2><?=cxHtml('Social links and sharing')?></h2>
        <input type="hidden" name="social_form" value="1">
        <p><?=cxHtml('Choose where readers can share a public link. Leave every service unchecked to hide sharing buttons.')?></p>
        <div class="tools"><?php foreach (self::SHARE as $key=>[$name]):?>
            <label class="check"><input type="checkbox" name="social_share[]" value="<?=$key?>"<?=in_array($key,$data['share'],true)?' checked':''?>><?=esc($name)?></label>
        <?php endforeach;?></div>
        <?=box('social_cards','Add rich link previews with Open Graph and social card metadata',$data['cards'])?>
        <?=input('social_image','Optional preview image path',$data['image'],'text',240,false)?>
        <small><?=cxHtml('Use a public JPG, PNG or WebP file relative to the public site address, for example images/share.jpg. Leave blank for text previews.')?></small>
        <small><?=cxHtml('Sharing and rich previews require a public HTTPS site address. They stay off on local-only installations, password-protected previews and private pages. Providers may cache public previews.')?></small>
        <details class="stack"><summary><?=cxHtml('Community profile links')?></summary>
            <small><?=cxHtml('Add your public HTTPS profiles to the footer. Omit tracking parameters. Leave unused profiles blank.')?></small>
            <?php foreach (self::PROFILES as $key=>[$name]) echo input('profile_'.$key,$name,$data['profiles'][$key]??'','url',512,false);?>
            <?=input('social_label','Other profile name',$data['label'],'text',40,false)?>
        </details>
        </section><?php
    }

    public static function publicSite(): bool {
        return !defined('HOSTED_GAME') && getenv('CX_LOCAL_ONLY')!=='1' && !getenv('REMOTE_USER')
            && empty($_SERVER['REMOTE_USER']) && empty($_SERVER['AUTH_TYPE']) && !isset($_SERVER['PHP_AUTH_USER'])
            && empty($_SERVER['HTTP_AUTHORIZATION']) && empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])
            && ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off') || getenv('CX_HTTPS')==='1');
    }

    // Return the matching footer with the head tags so both use precisely the
    // same guest visibility decision and address, even for staff views.
    public static function display(string $route,string $address,string $title,string $summary): string {
        $data=self::load();
        $links='';
        if ($data['profiles']) {
            $links='<div class="tools"><strong>'.cxHtml('Follow us').'</strong>';
            foreach ($data['profiles'] as $key=>$url) {
                $name=$key==='custom'?$data['label']:self::PROFILES[$key][0];
                $links.='<a class="btn soft" target="_blank" rel="me noopener noreferrer" href="'.esc($url).'">'.esc($name).'</a>';
            }
            $links.='</div>';
        }
        if ($address!=='' && self::publicSite()) {
            if ($data['cards']) {
                $site=setting('title','CommunityEx');
                $meta=['og:site_name'=>$site,'og:title'=>$title?:$site,'og:url'=>$address,
                    'og:type'=>in_array($route,['topic','blog'],true)?'article':'website'];
                if ($summary!=='') $meta['og:description']=$summary;
                if ($data['image']!=='') $meta['og:image']=seoSiteUrl().$data['image'];
                foreach ($meta as $name=>$value)
                    echo '<meta property="'.$name.'" content="'.esc($value).'">';
                echo '<meta name="twitter:card" content="'.(isset($meta['og:image'])?'summary_large_image':'summary').'">';
                // Reuse exactly the guest-safe Open Graph values. No author,
                // request URL, attachment or account data is added to cards.
                foreach (['title','description','image'] as $key) if (isset($meta['og:'.$key]))
                    echo '<meta name="twitter:'.$key.'" content="'.esc($meta['og:'.$key]).'">';
            }
            if ($data['share']) {
                $links.='<div class="tools"><strong>'.cxHtml('Share this page').'</strong>';
                foreach ($data['share'] as $provider) {
                    [$label,$prefix]=self::SHARE[$provider];
                    $links.='<a class="btn soft" target="_blank" rel="noopener noreferrer nofollow" href="'.
                        esc($prefix.rawurlencode($address)).'">'.esc($label).'</a>';
                }
                $links.='</div>';
            }
        }
        return $links===''?'':'<aside class="card pad stack" aria-label="'.cxHtml('Social links').'">'.$links.'</aside>';
    }

    // Blog readers can see different comments and revisions. Share only the
    // published entry on page one, with no imported text or reader state.
    public static function blog(int $id): string {
        if ($id<=0 || Assurance::restricted() || maintenanceActive() || setting('blogs_access')!=='public') return '';
        $entry=one("SELECT e.title,substr(e.body,1,1800) body FROM blog_entries e JOIN blog_categories c ON c.id=e.category
            WHERE e.id=? AND e.state='published' AND e.source_id IS NULL AND e.published<=? AND c.access='public'",[$id,time()]);
        if (!$entry) return '';
        $base=seoSiteUrl();
        $address=$base===''?'':seoLocation($base,setting('friendly_urls')==='1','blog',(string)$id);
        $snippets=seoSnippetDirective(setting('seo_snippets','default'));
        return self::display('blog',$address,$entry['title'],$snippets==='nosnippet'?'':seoSummary($entry['body']));
    }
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
