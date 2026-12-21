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
    echo '<details class="card pad filters"'.($q==='' || $filtered || mb_strlen($q)<$min?' open':'').'><summary>'.cxHtml('Search options').'</summary>'.
        '<form action="./" method="get" class="stack"><input type="hidden" name="p" value="search">'.
        input('q','Search phrase',$q,'search',150,!$fields).'<div class="tools"><label class="grow">'.cxHtml('Search in').'<select name="area">'.
        options(array_map('cxText',$areas),$area).'</select></label><label class="grow">'.cxHtml('Forum').'<select name="forum">'.options($choices,$forum).'</select></label></div>'.
        '<div class="tools"><label class="grow">'.cxHtml('Activity').'<select name="days">'.options(array_map('cxText',$ranges),$when).
        '</select></label><label class="grow">'.cxHtml('Order').'<select name="sort">'.options(array_map('cxText',$orders),$order).'</select></label></div>'.
        input('started_by','Topic starter (optional)',$author,'text',40,false);
    if ($fields) {
        $labels=array_map(static fn($spec)=>$spec['label'],$fields);
        $counts=array_count_values($labels);
        foreach ($labels as $key=>$label) if ($counts[$label]>1) $labels[$key].=' ('.$key.')';
        echo '<div class="tools"><label class="grow">'.cxHtml('Topic field').'<select name="topic_field">'.
            options([''=>cxText('No field filter')]+$labels,$field).'</select></label>'.
            input('field_value','Field value',$value,'search',150,false).'</div>'.
            '<small>'.cxHtml('Choose a field and enter a value to search that field alone or narrow the results of your search phrase.').'</small>';
    }
    echo '<small>'.cxHtml('Search for a literal phrase of {min} to 150 characters. Use a full display name for the topic starter.',['min'=>$min]).'</small>'.
        '<div class="tools"><button class="primary">'.cxHtml('Search forums').'</button><a class="btn soft" href="?p=search">'.cxHtml('Clear filters').'</a></div></form></details>';
    if ($heading==='') return [];
    if (($q!=='' && mb_strlen($q)<$min) || ($value!=='' && mb_strlen($value)<$min)) {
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
            $matches[]="t.id IN (SELECT p.topic FROM cx_post_terms f JOIN posts p ON f.rowid=p.id
                WHERE cx_post_terms MATCH ? AND p.hidden=0)";
            $params[]=$phrase;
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
