<?php
declare(strict_types=1);
require_once __DIR__.'/SearchIndex.php';

// Build the menu from this request's authorized manifest data. A stored value
// or a bookmarked field name alone never makes an add-on searchable.
function forumSearchFields(): array {
    if (!class_exists(AddonFields::class,false)) return [];
    $fields=[];
    foreach (AddonFields::definitions() as $package=>$specs) {
        foreach ($specs as $key=>$spec) {
            if (in_array($spec['type'],['text','choice'],true)) $fields[$package.':'.$key]=$spec;
        }
    }
    return $fields;
}

function forumSearchFieldMatch(string $key,array $spec,string $phrase,array &$params): string {
    global $db;
    $values=['at:'.$key.':'];
    if ($spec['type']==='choice') {
        // Search the labels readers see. Retired values and internal identifiers
        // must never become alternate ways to find a discussion.
        $matches=[];
        foreach ($spec['items'] as $slug=>$label)
            if (mb_stripos($label,$phrase)!==false) $matches[]=$slug;
        if (!$matches) return '1=0';
        $condition='sf.value IN ('.implode(',',array_fill(0,count($matches),'?')).')';
        array_push($values,...$matches);
    } else {
        $len=isMysql($db)?'CHAR_LENGTH(sf.value)':'length(sf.value)';
        // SQLite binds a positional parameter as text by default. Use the
        // validated integer bound so an old, now oversized value stays hidden.
        $condition=$len.'<='.(int)$spec['max'].' AND instr(lower(sf.value),lower(?))';
        $values[]=$phrase;
    }
    array_push($params,...$values);
    $name=isMysql($db)?'CONCAT(?,t.id)':'(CAST(? AS TEXT) || CAST(t.id AS TEXT))';
    return "EXISTS(SELECT 1 FROM settings sf WHERE sf.name=$name AND $condition)";
}

// Related results are independent of the topic count and pagination. Match
// only published pages and visible, free listings. Never build excerpts from
// raw page markup, which can contain link targets and internal identifiers.
function forumResourceResults(string $phrase): bool {
    global $me;
    $viewer=(int)($me['id']??0);
    $audience="access='public'";
    $params=[];
    if ($viewer) {
        $audience.=" OR access='members' OR (access='groups' AND team IN (SELECT team FROM membership WHERE user=?))";
        $params[]=$viewer;
    }
    array_push($params,$phrase,$phrase);
    $pages=rows("SELECT title,slug FROM site_pages WHERE state='published' AND ($audience)
        AND (instr(lower(title),lower(?)) OR instr(lower(body),lower(?)))
        ORDER BY updated DESC,id DESC LIMIT 5",$params);
    $scope=implode(',',array_map('intval',array_keys(collectionsFor($me))));
    $downloads=[];
    if ($scope!=='') {
        $params=[];
        $match=downloadSearchClause($phrase,$params);
        $downloads=rows("SELECT id,title,version FROM downloads WHERE collection IN ($scope)
            AND hidden=0 AND paid=0 AND $match ORDER BY updated DESC,id DESC LIMIT 6",$params);
    }
    if (!$pages && !$downloads) return false;
    echo '<section class="card list" id="resource-results">';
    foreach ($pages as $row) {
        echo '<a class="line row" href="?p=page&amp;slug='.rawurlencode($row['slug']).'"><span class="tile">'.icon('book').
            '</span><span class="grow"><b>'.esc($row['title']).'</b><br><span class="muted">'.cxHtml('Pages').'</span></span>'.icon('next',16).'</a>';
    }
    foreach (array_slice($downloads,0,5) as $row) {
        echo '<a class="line row" href="?p=downloads&amp;id='.(int)$row['id'].'"><span class="tile">'.icon('layers').
            '</span><span class="grow"><b>'.esc($row['title']).'</b> '.esc($row['version']??'').'<br><span class="muted">'.
            cxHtml('Downloads').'</span></span>'.icon('next',16).'</a>';
    }
    if (count($downloads)>5) echo '<a class="line row" href="?p=downloads&amp;q='.rawurlencode($phrase).'">'.cxHtml('All downloads').' →</a>';
    echo '</section>';
    return true;
}

// The initial scope comes from accessible() on every request. A forum filter
// can only narrow it. Do not use staff-only or hidden content in public search.
function forumSearch(string $scope,int $size=PAGE): array {
    global $me,$boards,$page;
    // The search query picks its own window before pageCount() clamps stale links.
    $offset=($page-1)*$size;
    ensure($me || setting('member_search')!=='1',cxText('Sign in to search this community.'),403);
    $q=param('q');
    $min=postingOption('search_min_chars');
    ensure(mb_strlen($q)<=150 && !preg_match('/[\p{Cc}]/u',$q),cxText('Use a single search phrase of up to 150 characters.'));
    $default=setting('search_area','all');
    $area=param('area',in_array($default,['all','titles','posts'],true)?$default:'all');
    $order=param('sort','latest');
    $when=param('days','0');
    $forum=param('forum','0');
    $author=param('started_by');
    $field=param('topic_field');
    $value=param('field_value');
    $fields=forumSearchFields();
    ensure(($field==='' && $value==='') || (isset($fields[$field]) && $value!==''),
        cxText('Select an available topic field and enter a field value.'));
    ensure(mb_strlen($value)<=150 && !preg_match('/[\p{Cc}]/u',$value),cxText('Use a single search phrase of up to 150 characters.'));
    $areas=['all'=>'Titles, tags and posts','titles'=>'Titles and tags','posts'=>'Post text'];
    $orders=['latest'=>'Latest activity','newest'=>'Newest topics','oldest'=>'Oldest topics'];
    $ranges=[0=>'Any time',1=>'Last 24 hours',7=>'Last 7 days',30=>'Last 30 days',365=>'Last year'];
    $choices=[0=>cxText('All accessible forums')];
    foreach ($boards as $key=>$b)
        if (!in_array($b['kind'],['category','redirect'],true)) $choices[$key]=$b['name'].' (#'.$key.')';
    ensure(isset($areas[$area],$orders[$order],$ranges[$when]),cxText('Choose an available search filter.'));
    ensure(isset($choices[$forum]),cxText('Forum unavailable.'),404);
    ensure(mb_strlen($author)<=40 && !preg_match('/[\p{Cc}]/u',$author),cxText('Use a valid topic starter name.'));
    $filtered=$area!==$default || $order!=='latest' || $when!=='0' || $forum!=='0' || $author!=='' || $field!=='';
    $heading=$q!==''?$q:$value;
    titleBar($heading===''?cxText('Search forums'):cxText('Results for “{query}”',['query'=>$heading]));
    $short=($q!=='' && mb_strlen($q)<$min) || ($value!=='' && mb_strlen($value)<$min);
    $sizeQuery=$size===PAGE?'':'&amp;per_page='.$size;
    $reset=($filtered && $q!==''?'?p=search&amp;q='.rawurlencode($q):'?p=search').$sizeQuery;
    echo '<form action="./" method="get" role="search" aria-label="'.cxHtml('Search forums').'" class="card pad filters topic-search">'.
        '<input type="hidden" name="p" value="search"><div class="query-row"><div class="query-box">'.icon('search',20).
        '<input id="search-phrase" type="search" name="q" value="'.esc($q).'" maxlength="150"'.(!$fields?' required':'').
        ' aria-label="'.cxHtml('Search phrase').'" placeholder="'.cxHtml('Search phrase').'" enterkeyhint="search">'.
        '<button type="button" class="plain" data-clear-query hidden aria-label="'.cxHtml('Clear').' · '.cxHtml('Search phrase').'"><span aria-hidden="true">×</span></button>'.
        '</div><button class="primary">'.cxHtml('Search forums').'</button></div>'.
        '<details'.($heading==='' || $short?' open':'').'><summary>'.cxHtml('Search options').'</summary>'.
        '<div class="query-options"><label>'.cxHtml('Search in').'<select name="area">'.
        options(array_map('cxText',$areas),$area).'</select></label><label>'.cxHtml('Forum').'<select name="forum">'.options($choices,$forum).'</select></label>'.
        '<label>'.cxHtml('Activity').'<select name="days">'.options(array_map('cxText',$ranges),$when).
        '</select></label><label>'.cxHtml('Order').'<select name="sort">'.options(array_map('cxText',$orders),$order).'</select></label>'.
        input('started_by','Topic starter (optional)',$author,'text',40,false).
        '<label>'.cxHtml('Per page').listSizeSelect($size).'</label>';
    if ($fields) {
        $labels=array_map(static fn($spec)=>$spec['label'],$fields);
        $counts=array_count_values($labels);
        foreach ($labels as $key=>$label) if ($counts[$label]>1) $labels[$key].=' ('.$key.')';
        echo '<label>'.cxHtml('Topic field').'<select name="topic_field">'.
            options([''=>cxText('No field filter')]+$labels,$field).'</select></label>'.
            input('field_value','Field value',$value,'search',150,false).
            '<small>'.cxHtml('Choose a field and enter a value to search that field alone or narrow the results of your search phrase.').'</small>';
    }
    echo '</div><div class="tools query-actions"><small class="muted">'.cxHtml('Search for a literal phrase of {min} to 150 characters. Use a full display name for the topic starter.',['min'=>$min]).'</small>'.
        '<a class="btn soft" href="'.$reset.'">'.cxHtml('Clear filters').'</a><button class="soft">'.cxHtml('Apply').'</button></div></details></form>';
    if ($heading==='') return [];
    if ($short) {
        echo '<p class="muted">'.cxHtml('Use at least {min} characters to search.',['min'=>$min]).'</p>';
        return [];
    }
    searchFloodCheck();
    $where="t.hidden=0 AND t.board IN ($scope)";
    $params=[];
    if ($forum!=='0') {$where.=' AND t.board=?';$params[]=(int)$forum;}
    if ($when!=='0') {$where.=' AND t.updated>=?';$params[]=time()-86400*(int)$when;}
    if ($author!=='') {
        $where.=' AND t.author IN (SELECT id FROM users WHERE name=? COLLATE NOCASE)';
        $params[]=$author;
    }
    if ($field!=='') $where.=' AND '.forumSearchFieldMatch($field,$fields[$field],$value,$params);
    $matches=[];
    if ($q!=='' && $area!=='posts') {
        $matches[]="instr(lower(t.title || ' ' || t.tags),lower(?))";
        $params[]=$q;
    }
    if ($q!=='' && $area!=='titles') {
        // Default SQLite LIKE folds ASCII just as lower() does, but avoids a
        // lowercase copy of each post. Escape all pattern syntax so a search
        // remains a literal substring. Keep custom collations on the original path.
        if (($phrase=SearchIndex::phrase($q))!==null) {
            // Read the cutoff and FTS data in one snapshot, independent of the
            // current add-on configuration. A full index skips the older-post scan.
            $matches[]="(t.id IN (SELECT p.topic FROM cx_post_terms f JOIN posts p ON f.rowid=p.id
                WHERE cx_post_terms MATCH ? AND p.hidden=0)
                OR (EXISTS (SELECT 1 FROM settings WHERE name='cx_terms_since') AND EXISTS (
                    SELECT 1 FROM posts p WHERE p.topic=t.id AND p.hidden=0
                    AND p.created<(SELECT CAST(value AS INTEGER) FROM settings WHERE name='cx_terms_since')
                    AND instr(lower(p.body),lower(?)))))";
            $params[]=$phrase;
            $params[]=$q;
        } elseif (!isServerDb($GLOBALS['db']) && !str_contains($q,"\0") &&
            value("SELECT 'a' LIKE 'A' AND 'æ' NOT LIKE 'Æ' AND lower('Æ')='Æ'")) {
            $matches[]="EXISTS(SELECT 1 FROM posts p WHERE p.topic=t.id AND p.hidden=0 AND p.body LIKE ? ESCAPE '!')";
            $params[]='%'.strtr($q,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        } else {
            $matches[]='EXISTS(SELECT 1 FROM posts p WHERE p.topic=t.id AND p.hidden=0 AND instr(lower(p.body),lower(?)))';
            $params[]=$q;
        }
    }
    if ($matches) $where.=' AND ('.implode(' OR ',$matches).')';
    $sort=match($order) {'newest'=>'created DESC,id DESC','oldest'=>'created,id',default=>'updated DESC,id DESC'};
    // Evaluate the potentially expensive post text match once. Retain only
    // the identifiers and sort keys in SQLite while computing the last page.
    if (isServerDb($GLOBALS['db'])) {
        // Window ranks let a request beyond the end resolve to the last page.
        $hits=rows('WITH matching AS (SELECT t.id,t.created,t.updated FROM topics t WHERE '.$where.'),
            numbered AS (SELECT id,count(*) OVER () found,row_number() OVER (ORDER BY '.$sort.') rn FROM matching),
            paged AS (SELECT id,found,rn,LEAST('.(int)$offset.',FLOOR((found-1)/'.$size.')*'.$size.') start_at FROM numbered)
            SELECT id,found FROM paged WHERE rn>start_at AND rn<=start_at+'.$size.' ORDER BY rn',$params);
    } else $hits=rows('WITH matching AS MATERIALIZED (SELECT t.id,t.created,t.updated FROM topics t WHERE '.$where.'),
        totals AS (SELECT count(*) AS found FROM matching)
        SELECT id,found FROM matching CROSS JOIN totals ORDER BY '.$sort.' LIMIT '.$size.'
        OFFSET (SELECT min('.(int)$offset.',max(0,(found-1)/'.$size.')*'.$size.') FROM totals)',$params);
    $count=(int)($hits[0]['found']??0);
    // Only carry validated filters into removal links. Each new search starts on page one.
    $filters=[];
    if ($area!==$default) $filters['area']=cxText($areas[$area]);
    if ($forum!=='0') $filters['forum']=$choices[$forum];
    if ($when!=='0') $filters['days']=cxText($ranges[$when]);
    if ($author!=='') $filters['started_by']=$author;
    if ($field!=='') $filters['topic_field']=$labels[$field].' · '.$value;
    if ($order!=='latest') $filters['sort']=cxText($orders[$order]);
    if ($filters) {
        $params=['area'=>$area,'forum'=>$forum,'days'=>$when,'started_by'=>$author,'topic_field'=>$field,'sort'=>$order];
        echo '<div class="tools query-tags">';
        foreach ($filters as $key=>$label) {
            $keep=['p'=>'search','q'=>$q]+array_intersect_key($params,$filters);
            unset($keep[$key]);
            if ($size!==PAGE) $keep['per_page']=$size;
            if (isset($keep['topic_field'])) $keep['field_value']=$value;
            echo '<a href="?'.esc(http_build_query($keep)).'" aria-label="'.cxHtml('Remove').' · '.esc($label).'">'.
                '<span>'.esc($label).'</span><span aria-hidden="true">×</span></a>';
        }
        if (count($filters)>1) echo '<a class="more" href="'.$reset.'">'.cxHtml('Clear filters').'</a>';
        echo '</div>';
    }
    $resources=$q!=='' && $area==='all' && $forum==='0' && $when==='0' && $author==='' && $field==='' && $order==='latest'
        && ($offset===0 || $count<=$size) && forumResourceResults($q);
    if (!$count) {
        if ($resources) return [];
        echo '<section class="card pad query-empty">'.icon('search',26).'<h2>'.cxHtml('No topics found.').'</h2>'.
            '<p class="muted">'.cxHtml('Try fewer words or check the spelling.').'</p><div class="tools">';
        if ($q!=='' && ($area!=='all' || $forum!=='0' || $when!=='0' || $author!=='' || $field!==''))
            echo '<a class="btn soft" href="?p=search&amp;q='.rawurlencode($q).'&amp;area=all'.$sizeQuery.'">'.cxHtml('Search all forums').'</a>';
        echo '<a class="btn soft" href="#search-phrase">'.cxHtml('Edit search').'</a></div></section>';
        return [];
    }
    $first=min($offset,intdiv($count-1,$size)*$size)+1;
    echo '<div class="tools query-info"><strong>'.($count>$size?number_format($first).'–'.number_format($first+count($hits)-1).' '.cxHtml('of').' ':'').
        cxHtml($count===1?'{count} topic':'{count} topics',['count'=>number_format($count)]).'</strong>'.
        '<span class="muted">'.cxHtml($areas[$area]).' · '.cxHtml($orders[$order]).'</span></div>';
    return [$count,array_column($hits,'id'),$sort];
}
