<?php
declare(strict_types=1);

// These per-action budgets are separate from the coarse request ceilings in
// Traffic and daily group allowances. All apply across browser sessions.
const FLOOD_RULES=[
    'search-guest'=>['Guest searches per network',12,60,240],
    'search-member'=>['Searches per signed-in member',30,60,600],
    'publish'=>['Publishing attempts per member',15,60,300],
    'login-ip'=>['Sign-in attempts per network',20,600,200],
    'login-email'=>['Sign-in attempts per account identifier',12,600,100],
];
const POSTING_OPTIONS=[
    'search_min_chars'=>['Minimum search length',1,1,20],
    'title_min_chars'=>['Minimum topic title length',1,1,180],
    'post_min_chars'=>['Minimum visible post characters',1,1,50000],
    'post_max_chars'=>['Maximum post length including formatting',50000,1,50000],
    'post_delay'=>['Minimum seconds between forum submissions',0,0,600],
];

function postingNumber(string $name,int $fallback,int $min,int $max): int {
    $v=setting($name,(string)$fallback);
    if (!preg_match('/^(?:0|[1-9][0-9]{0,5})$/D',$v)) return $fallback;
    return (int)$v>=$min && (int)$v<=$max?(int)$v:$fallback;
}
function postingOption(string $key): int {
    [, $fallback,$min,$max]=POSTING_OPTIONS[$key];
    return postingNumber($key,$fallback,$min,$max);
}
function floodRule(string $name): array {
    [,$hits,$window,$ceil]=FLOOD_RULES[$name];
    return [postingNumber('flood_'.$name.'_hits',$hits,1,$ceil),
        postingNumber('flood_'.$name.'_seconds',$window,1,3600)];
}
function applyFloodRule(string $name,string $subject): void {
    [,$max,$period]=FLOOD_RULES[$name];
    throttle($name.':'.$subject,$max,$period);
}
function throttle(string $key,int $max,int $period): void {
    global $db;
    $name=explode(':',$key,2)[0];
    if (isset(FLOOD_RULES[$name])) {
        // Apply the same policy to other module writers, including import jobs.
        [$max,$period]=floodRule($name);
        // Keep the active pre-upgrade login counters until they expire.
        if ($name==='login-ip') $key='account:'.substr($key,9);
        if ($period!==FLOOD_RULES[$name][2]) $key.=':window:'.$period;
    }
    $now=time();
    $bucket=hash('sha256',$key);
    $hit=isMysql($db)?MysqlWrites::countLimit($bucket,$now,$now+$period):
        one('INSERT INTO limits(bucket,hits,expires) VALUES(?,1,?)
            ON CONFLICT(bucket) DO UPDATE SET hits=CASE WHEN expires<=? THEN 1 ELSE hits+1 END,
            expires=CASE WHEN expires<=? THEN excluded.expires ELSE expires END RETURNING hits,expires',
            [$bucket,$now+$period,$now,$now]);
    if (random_int(1,100)===1) query('DELETE FROM limits WHERE expires<?',[$now]);
    if ($hit['hits']>$max) {
        $wait=max(1,(int)$hit['expires']-$now);
        if (PHP_SAPI!=='cli' && !headers_sent()) header('Retry-After: '.$wait);
        throw new Problem(cxText($wait===1?'Too many attempts. Try again in {count} second.':'Too many attempts. Try again in {count} seconds.',['count'=>$wait]),429);
    }
}

function searchFloodCheck(): void {
    global $me;
    if ($me) applyFloodRule('search-member',(string)$me['id']);
    else applyFloodRule('search-guest',Traffic::address($_SERVER['REMOTE_ADDR']??''));
}
function postInterval(string $action,int $uid): void {
    if (!in_array($action,['create','reply','edit'],true)) return;
    $delay=postingOption('post_delay');
    if ($delay) throttle('post-delay:'.$uid.':'.$delay,1,$delay);
}

function postingSettings(): array {
    $spec=POSTING_OPTIONS;
    foreach (FLOOD_RULES as $name=>[$label,$count,$window,$max]) {
        $spec['flood_'.$name.'_hits']=[$label,$count,1,$max];
        $spec['flood_'.$name.'_seconds']=['Window in seconds',$window,1,3600];
    }
    return $spec;
}
function postingInput(string $key,array $spec): string {
    [$label,$default,$min,$max]=$spec[$key];
    $value=postingNumber($key,$default,$min,$max);
    return '<label class="grow">'.cxHtml($label).'<input type="number" name="'.$key.'" min="'.$min.'" max="'.$max.
        '" step="1" value="'.$value.'" inputmode="numeric" required></label>';
}
function postingControlsPage(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    titleBar(cxText('Search, posting & flood control'));
    $spec=postingSettings();
    echo '<section class="card pad">'.form('posting-controls').'<h2>'.cxHtml('Search and posts').'</h2>';
    echo '<label>'.cxHtml('Default search area').'<select name="search_area">'.options(array_map('cxText',['all'=>'Titles, tags and posts','titles'=>'Titles and tags','posts'=>'Post text']),setting('search_area','all')).'</select></label>';
    echo box('member_search','Require sign-in to search',setting('member_search')==='1');
    require_once __DIR__.'/SimilarTopics.php';
    similarTopicsSettingsForm();
    foreach (POSTING_OPTIONS as $key=>$_) echo postingInput($key,$spec);
    echo '<small>'.cxHtml('Post lengths apply to new topics, replies and edits. Zero disables the optional delay. Private messages keep their separate length limit.').'</small>';
    echo '<h2>'.cxHtml('Flood control').'</h2><p>'.cxHtml('Set the number of attempts and the window for each activity. A new window starts with the first attempt. Network limits can affect several people sharing an address.').'</p>';
    foreach (FLOOD_RULES as $name=>$_) {
        echo '<div class="tools">'.postingInput('flood_'.$name.'_hits',$spec).postingInput('flood_'.$name.'_seconds',$spec).'</div>';
    }
    echo '<small>'.cxHtml('Daily allowances and overall traffic limits also apply. Publishing includes messages, edits and scheduled imports. Login limits count successful and failed attempts.').'</small>';
    echo '<button class="primary">'.cxHtml('Save controls').'</button></form></section>';
}
function savePostingControls(int $uid): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $settings=[];
    foreach (postingSettings() as $key=>[$label,$default,$min,$max]) {
        $v=field($key,6);
        ensure(preg_match('/^(?:0|[1-9][0-9]{0,5})$/D',$v) && (int)$v>=$min && (int)$v<=$max,
            $label.' must be between '.$min.' and '.$max.'.');
        $settings[$key]=$v;
    }
    ensure((int)$settings['post_min_chars']<=(int)$settings['post_max_chars'],'Minimum post length cannot exceed maximum post length.');
    $settings['search_area']=field('search_area',10);
    ensure(in_array($settings['search_area'],['all','titles','posts'],true),'Choose a search area.');
    $settings['member_search']=isset($_POST['member_search'])?'1':'0';
    foreach ($settings as $key=>$value) configure($key,$value);
    require_once __DIR__.'/SimilarTopics.php';
    saveSimilarTopicsSettings();
    audit($uid,'Updated search, posting and flood controls');
    $_SESSION['notice']='Search and posting controls saved.';
    return '?p=posting-controls';
}
