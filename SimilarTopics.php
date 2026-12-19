<?php
declare(strict_types=1);

// Keep the same permission boundary as a topic list. Ranking runs in PHP so
// matching and word boundaries do not depend on the database collation.
function similarTopicTerms(string $title,string $tags): array {
    $clean=static fn(string $s):string=>trim(preg_replace('/[^\p{L}\p{M}\p{N}+#]+/u',' ',
        mb_strtolower($s,'UTF-8'))??'');
    $title=$clean(mb_substr($title,0,180));
    $words=$labels=[];
    foreach (explode(' ',$title) as $word) {
        if (mb_strlen($word)<2 || !preg_match('/\p{L}/u',$word) ||
            in_array($word,['a','an','and','are','can','for','from','have','help','how','in','is','it','my','of',
                'on','or','please','the','this','to','what','why','with','you','your'],true)) continue;
        $words[$word]=true;
    }
    foreach (explode(',',mb_substr($tags,0,150)) as $tag) {
        $label=$clean($tag);
        if (mb_strlen($label)>=2) $labels[$label]=true;
    }
    return [$title,$words,$labels];
}

function similarTopicsFor(int $board,string $title,string $tags='',int $exclude=0): array {
    global $boards,$me;
    // refreshViewer has already applied parent, group and administrator gates.
    if (!isset($boards[$board]) || in_array($boards[$board]['kind'],['category','redirect'],true) ||
        (!$me && setting('member_search')==='1')) return [];
    [$phrase,$words,$labels]=similarTopicTerms($title,$tags);
    if (!$words && !$labels) return [];
    // Use board_activity for a fixed recent window. Project visibility rather
    // than filtering on it so even an empty forum needs at most 120 post probes.
    $rows=rows('SELECT t.id,substr(t.title,1,180) AS title,substr(t.tags,1,150) AS tags,t.updated,
        CASE WHEN EXISTS (SELECT 1 FROM posts p WHERE p.topic=t.id AND p.hidden=0) THEN 1 ELSE 0 END AS published
        FROM topics t WHERE t.board=? AND t.hidden=0 AND t.id<>?
        ORDER BY t.updated DESC,t.id DESC LIMIT 120',[$board,$exclude]);
    $ranked=[];
    foreach ($rows as $row) {
        if (!$row['published']) continue;
        [$candidate,$terms,$tagSet]=similarTopicTerms($row['title'],(string)$row['tags']);
        $exact=$phrase!=='' && $phrase===$candidate;
        $shared=count(array_intersect_key($words,$terms));
        $commonTags=count(array_intersect_key($labels,$tagSet));
        if (!$exact && !$shared && !$commonTags) continue;
        // Exact titles outrank partial matches. A shared tag is stronger than
        // a single shared word. Break equal scores by activity then topic ID.
        $score=($exact?1000:0)+intdiv(100*$shared,max(1,count($words+$terms)))+
            intdiv(150*$commonTags,max(1,count($labels+$tagSet)));
        $ranked[]=['score'=>$score,'id'=>(int)$row['id'],'title'=>$row['title'],'updated'=>(int)$row['updated']];
    }
    usort($ranked,static fn($a,$b)=>$b['score']<=>$a['score'] ?: $b['updated']<=>$a['updated'] ?: $b['id']<=>$a['id']);
    return array_slice($ranked,0,5);
}

function similarTopicsPanel(array $topic): void {
    if ($topic['hidden'] || setting('similar_topics','1')!=='1') return;
    $results=similarTopicsFor((int)$topic['board'],$topic['title'],(string)$topic['tags'],(int)$topic['id']);
    if (!$results) return;
    echo '<section class="card pad stack" data-similar-topics><h2>'.cxHtml('Similar topics').'</h2>';
    foreach ($results as $r)
        echo '<a class="row" href="?p=topic&amp;id='.$r['id'].'"><span class="grow">'.esc($r['title']).
            '</span><small class="muted">'.ago($r['updated']).'</small></a>';
    echo '</section>';
}

function similarTopicsComposer(): void {
    if (setting('similar_topics_compose','1')!=='1') return;
    echo '<div class="stack" data-similar-picker hidden data-empty="'.cxHtml('No similar topics found in this forum.').
        '" data-error="'.cxHtml('Could not check similar topics. Try again later.').
        '" data-busy="'.cxHtml('Checking for similar topics…').
        '" data-prompt="'.cxHtml('Select a forum and enter a topic title.').
        '" data-limit="'.cxHtml('Too many searches. Please wait and try again.').'">'.
        '<div><button type="button" class="soft" aria-controls="similar-results">'.cxHtml('Check for similar topics').'</button></div>'.
        '<div id="similar-results" role="status" aria-live="polite"></div></div>'.
        '<script src="similar-topics.js?v=1" defer></script>';
}

// Forum.php enforces CSRF, session expiry and maintenance before dispatch.
// The explicit button sends only a board, title and optional tags, never drafts.
function similarTopicsEndpoint(): never {
    member();
    ensure(($_SERVER['REQUEST_METHOD']??'')==='POST' && setting('similar_topics_compose','1')==='1',
        'Similar topic checks are disabled.',403);
    $id=field('board',19);
    ensure((string)(int)$id===$id && (int)$id>0,'Choose a forum.');
    board((int)$id,true);
    $title=field('title',180);
    $tags=field('tags',150,false);
    ensure(mb_strlen($title)>=postingOption('search_min_chars') && !preg_match('/\p{Cc}/u',$title.$tags),
        'Enter a valid title and tags.');
    searchFloodCheck();
    $topics=[];
    foreach (similarTopicsFor((int)$id,$title,$tags) as $r)
        $topics[]=['title'=>$r['title'],'id'=>(string)$r['id']];
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: private, no-store');
    echo json_encode(['topics'=>$topics],JSON_HEX_TAG|JSON_THROW_ON_ERROR);
    exit;
}

function similarTopicsSettingsForm(): void {
    echo '<fieldset class="stack"><legend>'.cxHtml('Similar topics').'</legend>'.
        '<input type="hidden" name="similar_topics_present" value="1">'.
        box('similar_topics','Show similar topics below discussions',setting('similar_topics','1')==='1').
        box('similar_topics_compose','Let members check for similar topics while composing',setting('similar_topics_compose','1')==='1').
        '<small>'.cxHtml('Suggestions use recent titles and tags in the same forum. Checking a draft counts as a search.').'</small></fieldset>';
}

function saveSimilarTopicsSettings(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    if (!isset($_POST['similar_topics_present'])) return;
    ensure($_POST['similar_topics_present']==='1','Reload the settings form.');
    foreach (['similar_topics','similar_topics_compose'] as $key) {
        $selected=array_key_exists($key,$_POST);
        ensure(!$selected || in_array($_POST[$key],['on','1'],true),'Choose a similar topic setting.');
        configure($key,$selected?'1':'0');
    }
}
