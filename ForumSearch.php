<?php
declare(strict_types=1);

// The initial scope comes from accessible() on every request. A forum filter
// can only narrow it. Do not use staff-only or hidden content in public search.
function forumSearch(string $scope): array {
    global $me,$boards,$offset;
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
    $areas=['all'=>'Titles, tags and posts','titles'=>'Titles and tags','posts'=>'Post text'];
    $orders=['latest'=>'Latest activity','newest'=>'Newest topics','oldest'=>'Oldest topics'];
    $ranges=[0=>'Any time',1=>'Last 24 hours',7=>'Last 7 days',30=>'Last 30 days',365=>'Last year'];
    $choices=[0=>cxText('All accessible forums')];
    foreach ($boards as $key=>$b)
        if (!in_array($b['kind'],['category','redirect'],true)) $choices[$key]=$b['name'].' (#'.$key.')';
    ensure(isset($areas[$area],$orders[$order],$ranges[$when]),cxText('Choose an available search filter.'));
    ensure(isset($choices[$forum]),cxText('Forum unavailable.'),404);
    ensure(mb_strlen($author)<=40 && !preg_match('/[\p{Cc}]/u',$author),cxText('Use a valid topic starter name.'));
    $filtered=$area!==$default || $order!=='latest' || $when!=='0' || $forum!=='0' || $author!=='';
    titleBar($q===''?cxText('Search forums'):cxText('Results for “{query}”',['query'=>$q]));
    echo '<details class="card pad filters"'.($q==='' || $filtered || mb_strlen($q)<$min?' open':'').'><summary>'.cxHtml('Search options').'</summary>'.
        '<form action="./" method="get" class="stack"><input type="hidden" name="p" value="search">'.
        input('q','Search phrase',$q,'search',150).'<div class="tools"><label class="grow">'.cxHtml('Search in').'<select name="area">'.
        options(array_map('cxText',$areas),$area).'</select></label><label class="grow">'.cxHtml('Forum').'<select name="forum">'.options($choices,$forum).'</select></label></div>'.
        '<div class="tools"><label class="grow">'.cxHtml('Activity').'<select name="days">'.options(array_map('cxText',$ranges),$when).
        '</select></label><label class="grow">'.cxHtml('Order').'<select name="sort">'.options(array_map('cxText',$orders),$order).'</select></label></div>'.
        input('started_by','Topic starter (optional)',$author,'text',40,false).
        '<small>'.cxHtml('Search for a literal phrase of {min} to 150 characters. Use a full display name for the topic starter.',['min'=>$min]).'</small>'.
        '<div class="tools"><button class="primary">'.cxHtml('Search forums').'</button><a class="btn soft" href="?p=search">'.cxHtml('Clear filters').'</a></div></form></details>';
    if ($q==='' || mb_strlen($q)<$min) {
        if ($q!=='') echo '<p class="muted">'.cxHtml('Use at least {min} characters to search.',['min'=>$min]).'</p>';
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
    $matches=[];
    if ($area!=='posts') {
        $matches[]="instr(lower(t.title || ' ' || t.tags),lower(?))";
        $params[]=$q;
    }
    if ($area!=='titles') {
        $matches[]='EXISTS(SELECT 1 FROM posts p WHERE p.topic=t.id AND p.hidden=0 AND instr(lower(p.body),lower(?)))';
        $params[]=$q;
    }
    $where.=' AND ('.implode(' OR ',$matches).')';
    $sort=match($order) {'newest'=>'created DESC,id DESC','oldest'=>'created,id',default=>'updated DESC,id DESC'};
    // Evaluate the potentially expensive post text match once. Retain only
    // the identifiers and sort keys in SQLite while computing the last page.
    if (isServerDb($GLOBALS['db'])) {
        // Window ranks let a request beyond the end resolve to the last page.
        $hits=rows('WITH matching AS (SELECT t.id,t.created,t.updated FROM topics t WHERE '.$where.'),
            numbered AS (SELECT id,count(*) OVER () found,row_number() OVER (ORDER BY '.$sort.') rn FROM matching),
            paged AS (SELECT id,found,rn,LEAST('.(int)$offset.',FLOOR((found-1)/'.PAGE.')*'.PAGE.') start_at FROM numbered)
            SELECT id,found FROM paged WHERE rn>start_at AND rn<=start_at+'.PAGE.' ORDER BY rn',$params);
    } else $hits=rows('WITH matching AS MATERIALIZED (SELECT t.id,t.created,t.updated FROM topics t WHERE '.$where.'),
        totals AS (SELECT count(*) AS found FROM matching)
        SELECT id,found FROM matching CROSS JOIN totals ORDER BY '.$sort.' LIMIT '.PAGE.'
        OFFSET (SELECT min('.(int)$offset.',max(0,(found-1)/'.PAGE.')*'.PAGE.') FROM totals)',$params);
    $count=(int)($hits[0]['found']??0);
    echo '<p class="muted">'.cxHtml($count===1?'{count} topic':'{count} topics',['count'=>number_format($count)]).'</p>';
    return [$count,array_column($hits,'id'),$sort];
}
