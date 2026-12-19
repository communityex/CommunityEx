<?php
declare(strict_types=1);

const ACHIEVEMENT_METRICS=['posts'=>'Public posts','answers'=>'Accepted answers','likes'=>'Reactions received','points'=>'Points'];
const ACHIEVEMENT_WEIGHTS=['posts'=>1,'answers'=>5,'likes'=>2];

function achievementDirectoryVisible(): bool {
    global $admin;
    return $admin || setting('achievement_enabled','1')==='1';
}

function achievementWeights(): array {
    $result=[];
    foreach (ACHIEVEMENT_WEIGHTS as $key=>$default) {
        $result[$key]=max(0,min(100,(int)setting('achievement_'.$key,(string)$default)));
    }
    return $result;
}

// Even administrators see the same public score. Using the guest board tree
// excludes members-only ancestors as well as directly restricted forums.
function achievementLocalPreview(): bool {
    // A restored database cannot opt a hosted site into a local rehearsal.
    return getenv('CX_LOCAL_ONLY')==='1' && setting('achievement_import_preview')==='1';
}
function achievementSources(int $member=0,int $since=0,bool $preview=false): string {
    $boards=implode(',',array_map('intval',array_keys(accessible(null))))?:'0';
    $audience='u.listed=1';
    if ($preview && !$member && achievementLocalPreview()) {
        $audience="(u.listed=1 OR (u.password IS NULL AND EXISTS
            (SELECT 1 FROM legacy l WHERE l.kind='members' AND l.local_id=u.id)))";
    }
    return " FROM posts p JOIN topics t ON t.id=p.topic JOIN users u ON u.id=p.author
        WHERE $audience AND u.blocked=0 AND u.public_stats=1 AND t.board IN ($boards) AND t.hidden=0 AND t.archived=0
        AND p.hidden=0 AND p.created>=$since".($member?' AND p.author='.$member:'');
}

function achievementScores(string $sources): string {
    $weights=achievementWeights();
    // Server engines can return SUM as decimal text. Keep the integer counts
    // shared by profile badges, progress and the leaderboard numeric.
    return "WITH activity AS (
        SELECT p.author AS id,u.name,MAX(u.listed) AS listed,count(*) AS posts,
        CAST(sum(CASE WHEN t.answer=p.id THEN 1 ELSE 0 END) AS INTEGER) AS answers,
        CAST(sum((SELECT count(*) FROM reactions r JOIN users viewer ON viewer.id=r.user
            WHERE r.post=p.id AND r.user<>p.author AND viewer.blocked=0 AND viewer.listed=1 AND viewer.public_stats=1)) AS INTEGER) AS likes
        $sources GROUP BY p.author,u.name
    ), scores AS (
        SELECT *,posts*{$weights['posts']}+answers*{$weights['answers']}+likes*{$weights['likes']} AS points FROM activity
    )";
}

function achievementMember(int $id): ?array {
    $user=one('SELECT id,name FROM users WHERE id=? AND listed=1 AND blocked=0 AND public_stats=1',[$id]);
    if (!$user) return null;
    return one(achievementScores(achievementSources($id)).' SELECT * FROM scores') ??
        $user+['posts'=>0,'answers'=>0,'likes'=>0,'points'=>0];
}

function achievementRanks(): array {
    return rows('SELECT title,points FROM achievement_ranks WHERE enabled=1 ORDER BY points');
}

function achievementLevel(array $ranks,int $points): array {
    $title='Member';
    foreach ($ranks as $rank) {
        if ($rank['points']>$points) return [$title,$rank];
        $title=$rank['title'];
    }
    return [$title,null];
}

function achievementBadges(array $user): array {
    $badges=[];
    foreach (rows("SELECT b.title,b.description,b.metric,b.target,a.issued FROM achievement_badges b
        LEFT JOIN achievement_awards a ON a.badge=b.id AND a.recipient=?
        WHERE b.enabled=1 AND (b.metric<>'manual' OR a.recipient IS NOT NULL) ORDER BY b.id",[$user['id']]) as $badge) {
        if ($badge['metric']==='manual' || $user[$badge['metric']]>=$badge['target']) $badges[]=$badge;
    }
    return $badges;
}

// Compact profile summary. Never use stored reputation, member history,
// private messages, restricted contributions or imported achievement totals.
function achievementProfile(int $id): void {
    if (setting('achievement_enabled','1')!=='1' || !($user=achievementMember($id))) return;
    [$rank]=achievementLevel(achievementRanks(),$user['points']);
    $count=count(achievementBadges($user));
    echo '<div class="tools"><span class="badge">'.esc($rank).'</span><span>'.number_format($user['points']).' points</span>';
    echo '<a class="more" href="?p=achievements&amp;id='.$id.'">Achievements ('.$count.')</a></div>';
}

function achievementInt(string $key,int $min,int $max): int {
    $value=field($key,12);
    ensure(ctype_digit($value) && (int)$value>=$min && (int)$value<=$max,'Choose a valid '.$key.'.');
    return (int)$value;
}

function achievementAction(string $action,int $id): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $actor=member();
    $enabled=(int)!empty($_POST['enabled']);
    if ($action==='achievement-settings') {
        ensure(field('revision',12,false)===setting('achievement_revision','1'),'Settings changed. Reload and try again.',409);
        foreach (ACHIEVEMENT_WEIGHTS as $key=>$default) configure('achievement_'.$key,(string)achievementInt($key,0,100));
        configure('achievement_enabled',(string)$enabled);
        configure('achievement_history',empty($_POST['history'])?'0':'1');
        if (getenv('CX_LOCAL_ONLY')==='1') configure('achievement_import_preview',empty($_POST['import_preview'])?'0':'1');
        configure('achievement_revision',(string)((int)setting('achievement_revision','1')+1));
        $target='';
    } elseif (in_array($action,['achievement-rank','achievement-badge','achievement-award','achievement-revoke'],true)) {
        $isRank=$action==='achievement-rank';
        $table=$isRank?'achievement_ranks':'achievement_badges';
        $record=$id?one("SELECT * FROM $table WHERE id=?",[$id]):null;
        if ($id) {
            ensure($record,'Achievement not found.',404);
            ensure(field('revision',12,false)===(string)$record['revision'],'Achievement changed. Reload and try again.',409);
        }
        if (in_array($action,['achievement-award','achievement-revoke'],true)) {
            ensure($record && $record['metric']==='manual','Select a manual badge.');
            $recipient=achievementInt('recipient',1,2147483647);
            if ($action==='achievement-award') {
                ensure($record['enabled'],'Enable this badge before awarding it.');
                ensure(value('SELECT 1 FROM users WHERE id=? AND blocked=0 AND listed=1 AND public_stats=1',[$recipient]),'Choose an active member with public statistics.');
                ensure(query('INSERT INTO achievement_awards(badge,recipient,issued,actor) VALUES(?,?,?,?) ON CONFLICT DO NOTHING',
                    [$id,$recipient,time(),$actor])->rowCount()===1,'This badge is already awarded.',409);
            } else {
                ensure(query('DELETE FROM achievement_awards WHERE badge=? AND recipient=?',[$id,$recipient])->rowCount()===1,
                    'No active award for that member.',409);
            }
            audit($actor,"$action badge #$id member #$recipient");
            $_SESSION['notice']=$action==='achievement-award'?'Badge awarded.':'Badge revoked.';
            return '?p=achievement-admin&badge='.$id.'#award';
        }
        $title=field('title',100);
        if ($isRank) {
            $points=achievementInt('points',0,2147483647);
            ensure(!$enabled || !value('SELECT 1 FROM achievement_ranks WHERE enabled=1 AND points=? AND id<>?',[$points,$id]),
                'Another enabled rank already uses this threshold.');
            if (!$id) $id=add($table,compact('title','points','enabled'));
            else query('UPDATE achievement_ranks SET title=?,points=?,enabled=?,revision=revision+1 WHERE id=?',[$title,$points,$enabled,$id]);
            $target='&rank='.$id.'#edit-rank';
        } else {
            $description=field('description',500,false);
            $metric=field('metric',12);
            ensure($metric==='manual' || isset(ACHIEVEMENT_METRICS[$metric]),'Choose a badge rule.');
            $required=$metric==='manual'?1:achievementInt('target',1,2147483647);
            if ($record && $record['metric']!==$metric) {
                ensure(!$record['source_id'] && !value('SELECT 1 FROM achievement_awards WHERE badge=?',[$id]),
                    'Keep the existing rule for imported or awarded badges. Create a new badge instead.');
            }
            if (!$id) $id=add($table,compact('title','description','metric','enabled')+['target'=>$required]);
            else query('UPDATE achievement_badges SET title=?,description=?,metric=?,target=?,enabled=?,revision=revision+1 WHERE id=?',
                [$title,$description,$metric,$required,$enabled,$id]);
            $target='&badge='.$id.'#edit-badge';
        }
    } else throw new Problem('Unknown achievement action.',400);
    audit($actor,"$action #$id");
    $_SESSION['notice']='Achievement settings saved.';
    return '?p=achievement-admin'.$target;
}

function achievementPage(string $route,int $id=0): void {
    global $admin,$me;
    if ($route==='achievement-admin') {
        ensure($admin,'Administrator access required.',403);
        achievementAdminPage();
        return;
    }
    ensure(achievementDirectoryVisible(),'Achievements unavailable.',404);
    if ($route==='leaderboard') {
        achievementLeaderboard();
        return;
    }
    $id=$id?:member();
    $own=$id===($me['id']??null);
    $user=achievementMember($id);
    ensure($user || $own,'Profile unavailable.',404);
    titleBar($own?cxText('My achievements'):$user['name'].' · '.cxText('Achievements'),'<a class="btn soft" href="?p=leaderboard">'.cxHtml('Leaderboard').'</a>');
    echo '<div class="stack">';
    if (!$user) {
        echo '<p class="notice">Your privacy settings exclude you from public scoring.</p>';
    } else {
        [$rank,$next]=achievementLevel(achievementRanks(),$user['points']);
        echo '<section class="card pad"><h2>'.esc($rank).'</h2>';
        echo '<div class="tools"><strong>'.number_format($user['points']).' '.cxHtml('points').'</strong>';
        if ($next) {
            echo '<progress aria-label="Progress toward next rank" max="'.$next['points'].'" value="'.$user['points'].'"></progress>';
            echo '<span>'.number_format($next['points']-$user['points']).' points to '.esc($next['title']).'</span>';
        }
        echo '</div><p class="muted">'.number_format($user['posts']).' public posts · '.number_format($user['answers']).
            ' accepted answers · '.number_format($user['likes']).' reactions received</p></section>';
        $badges=achievementBadges($user);
        echo '<section class="card list"><div class="line"><h2>'.cxHtml('Badges').' <span class="badge">'.count($badges).'</span></h2></div>';
        if (!$badges) echo '<div class="line muted">'.cxHtml('No badges earned yet.').'</div>';
        foreach ($badges as $badge) {
            echo '<div class="row line"><span class="tile">'.icon('heart',22).'</span><div class="grow"><strong>'.esc($badge['title']).'</strong>';
            if ($badge['description']!=='') echo '<div>'.esc($badge['description']).'</div>';
            if ($badge['issued']) echo '<span class="muted">Awarded '.ago((int)$badge['issued']).'</span>';
            echo '</div></div>';
        }
        echo '</section>';
    }
    if ($own && setting('achievement_history','0')==='1') {
        $points=value('SELECT points FROM achievement_legacy_points WHERE recipient=?',[$id]);
        $history=rows('SELECT DISTINCT b.title FROM achievement_legacy_awards a JOIN achievement_badges b ON b.id=a.badge
            WHERE a.recipient=? AND b.enabled=1 ORDER BY b.title',[$id]);
        if ($points!==false || $history) {
            echo '<section class="card pad"><h2>Private imported history</h2><p>Only you can see this history. It does not count toward public scores.</p>';
            if ($points!==false) echo '<p>'.number_format($points).' imported points</p>';
            foreach ($history as $badge) echo '<span class="badge">'.esc($badge['title']).'</span>';
            echo '</section>';
        }
    }
    echo '</div>';
}

function achievementLeaderboard(): void {
    global $admin,$me,$offset;
    $period=param('filter','all');
    $periods=['all'=>cxHtml('All time'),'30'=>cxHtml('Last {days} days',['days'=>30]),'7'=>cxHtml('Last {days} days',['days'=>7])];
    ensure(isset($periods[$period]),'Unknown scoring period.',400);
    $actions=$me?'<a class="btn soft" href="?p=achievements">'.cxHtml('My achievements').'</a>':'';
    if ($admin) $actions.='<a class="btn primary" href="?p=achievement-admin">Manage achievements</a>';
    titleBar(cxText('Leaderboard'),$actions);
    $preview=achievementLocalPreview();
    if ($preview) echo '<p class="notice">Local preview includes imported display names from public posts. Private profiles and historical points stay hidden.</p>';
    $sources=achievementSources(0,$period==='all'?0:time()-(int)$period*86400,$preview);
    $total=(int)value('SELECT count(DISTINCT p.author)'.$sources);
    $pages=pageCount($total,25);
    $leaders=rows(achievementScores($sources).' SELECT *,rank() OVER (ORDER BY points DESC) place
        FROM scores ORDER BY points DESC,name COLLATE NOCASE,id LIMIT 25 OFFSET ?',[$offset]);
    $ranks=achievementRanks();
    $weights=achievementWeights();
    echo '<nav class="tools" aria-label="'.cxHtml('Scoring period').'">';
    foreach ($periods as $key=>$label) {
        $on=$period===(string)$key;
        echo '<a class="btn '.($on?'primary':'soft').'" href="?p=leaderboard&amp;filter='.$key.'"'.($on?' aria-current="page"':'').'>'.$label.'</a>';
    }
    echo '</nav><p>Public posts earn '.$weights['posts'].' points each, plus '.$weights['answers'].' per accepted answer and '.
        $weights['likes'].' per reaction received. Periods use the date of the post.</p>';
    echo '<section class="card list">';
    if (!$leaders) echo '<p class="line">'.cxHtml('No public contributions in this period.').'</p>';
    foreach ($leaders as $user) {
        $id=(int)$user['id'];
        echo '<div class="line tools"><strong>#'.number_format($user['place']).'</strong>';
        if ($user['listed']) echo avatar($user['name'],$id).'<div class="grow"><strong class="subject">'.profileName($id,$user['name']).'</strong> <a class="more" href="?p=achievements&amp;id='.$id.'">'.cxHtml('Achievements').'</a>';
        else echo '<div class="grow"><strong>'.esc($user['name']).'</strong>';
        if ($period==='all') echo '<span class="badge">'.esc(achievementLevel($ranks,$user['points'])[0]).'</span>';
        echo '<div class="muted">'.number_format($user['posts']).' posts · '.number_format($user['answers']).' answers · '.
            number_format($user['likes']).' reactions</div></div><strong>'.number_format($user['points']).' '.cxHtml('points').'</strong></div>';
    }
    echo '</section>';
    pagination($pages);
}

function achievementAdminPage(): void {
    $rankId=(int)param('rank','0');
    $badgeId=(int)param('badge','0');
    $rank=$rankId?one('SELECT * FROM achievement_ranks WHERE id=?',[$rankId]):null;
    $badge=$badgeId?one('SELECT * FROM achievement_badges WHERE id=?',[$badgeId]):null;
    ensure((!$rankId || $rank) && (!$badgeId || $badge),'Achievement unavailable.',404);
    $weights=achievementWeights();
    titleBar('Manage achievements','<a class="btn soft" href="?p=leaderboard">Leaderboard</a>');
    if (value('SELECT 1 FROM achievement_legacy_points LIMIT 1')) {
        echo '<details class="card pad"><summary>Imported leaderboard · administrators only</summary>';
        echo '<p>Top 25 imported point totals, including historical activity. These scores are separate from the current leaderboard.</p><ol>';
        foreach (rows('SELECT u.id,u.name,h.points FROM achievement_legacy_points h JOIN users u ON u.id=h.recipient
            WHERE h.points>0 AND u.blocked=0 ORDER BY h.points DESC,h.recipient LIMIT 25') as $row)
            echo '<li>'.profileName((int)$row['id'],$row['name']).' · '.number_format($row['points']).' points</li>';
        echo '</ol></details>';
    }
    ?>
    <div class="stack">
        <section class="card pad">
            <h2>Scoring</h2>
            <?=form('achievement-settings')?>
            <input type="hidden" name="revision" value="<?=(int)setting('achievement_revision','1')?>">
            <?=box('enabled','Show achievements and leaderboard',setting('achievement_enabled','1')==='1')?>
            <?=box('history','Let each member view their own imported points and approved badge history',setting('achievement_history','0')==='1')?>
              <?php if (getenv('CX_LOCAL_ONLY')==='1') echo box('import_preview','Local preview only · include unclaimed imported names from public posts without linking profiles',achievementLocalPreview());?>
            <div class="tools">
                <?php foreach ($weights as $key=>$weight):?>
                    <label class="grow"><?=ACHIEVEMENT_METRICS[$key]?> · points each<input type="number" min="0" max="100" name="<?=$key?>" required value="<?=$weight?>"></label>
                <?php endforeach;?>
            </div>
            <p class="muted">Changes apply to existing activity. Only public posts from listed, active members contribute to scores. Imported points are private.</p>
            <button class="primary">Save scoring</button>
            </form>
        </section>
        <section class="card list">
            <div class="line tools"><h2 class="grow">Ranks</h2><a class="btn soft" href="?p=achievement-admin#edit-rank">New rank</a></div>
            <?php foreach (rows('SELECT * FROM achievement_ranks ORDER BY points,id') as $r):?>
                <a class="line tools" href="?p=achievement-admin&amp;rank=<?=$r['id']?>#edit-rank">
                    <strong class="grow"><?=esc($r['title'])?></strong>
                    <?php if ($r['source_id']):?><span class="muted">Imported</span><?php endif;?>
                    <span><?=number_format($r['points'])?> points</span><span class="badge"><?=$r['enabled']?'Enabled':'Hidden'?></span><?=icon('next',16)?>
                </a>
            <?php endforeach;?>
        </section>
        <section class="card pad" id="edit-rank">
            <h2><?=$rank?'Edit rank':'New rank'?></h2>
            <?=form('achievement-rank',$rankId)?>
            <input type="hidden" name="revision" value="<?=(int)($rank['revision']??0)?>">
            <?=input('title','Rank title',$rank['title']??'','text',100)?>
            <label>Minimum points<input name="points" type="number" min="0" max="2147483647" required value="<?=(int)($rank['points']??0)?>"></label>
            <?=box('enabled','Enable rank',!empty($rank['enabled']))?>
            <button class="primary">Save rank</button>
            </form>
        </section>
        <section class="card list">
            <div class="line tools"><h2 class="grow">Badges</h2><a class="btn soft" href="?p=achievement-admin#edit-badge">New badge</a></div>
            <?php foreach (rows('SELECT * FROM achievement_badges ORDER BY enabled DESC,title,id') as $b):?>
                <a class="line tools" href="?p=achievement-admin&amp;badge=<?=$b['id']?>#edit-badge">
                    <strong class="grow"><?=esc($b['title'])?></strong>
                    <?php if ($b['source_id']):?><span class="muted">Imported</span><?php endif;?>
                    <span><?=$b['metric']==='manual'?'Manual':ACHIEVEMENT_METRICS[$b['metric']].' · '.number_format($b['target'])?></span>
                    <span class="badge"><?=$b['enabled']?'Enabled':'Hidden'?></span><?=icon('next',16)?>
                </a>
            <?php endforeach;?>
        </section>
        <section class="card pad" id="edit-badge">
            <h2><?=$badge?'Edit badge':'New badge'?></h2>
            <?=form('achievement-badge',$badgeId)?>
            <input type="hidden" name="revision" value="<?=(int)($badge['revision']??0)?>">
            <?=input('title','Badge name',$badge['title']??'','text',100)?>
            <label>Description<textarea name="description" rows="2" maxlength="500"><?=esc($badge['description']??'')?></textarea></label>
            <label>Award rule<select name="metric"><?=options(['manual'=>'Award manually']+ACHIEVEMENT_METRICS,$badge['metric']??'manual')?></select></label>
            <label>Minimum total for an automatic award<input type="number" min="1" max="2147483647" name="target" value="<?=(int)($badge['target']??1)?>"></label>
            <?=box('enabled','Enable badge',!empty($badge['enabled']))?>
            <button class="primary">Save badge</button>
            </form>
        </section>
        <?php if ($badge && $badge['metric']==='manual'):?>
            <section class="card pad" id="award">
                <h2><?=esc($badge['title'])?> · Manual awards</h2>
                <p>Use a member number from the member directory. New manual awards are public. Imported awards remain private.</p>
                <div class="stack">
                    <?php foreach (['award'=>'Award badge','revoke'=>'Revoke badge'] as $key=>$label):
                        if (!$badge['enabled'] && $key==='award') continue;?>
                        <?=form('achievement-'.$key,$badgeId,'tools')?>
                        <input type="hidden" name="revision" value="<?=(int)$badge['revision']?>">
                        <label class="grow">Member number<input name="recipient" type="number" min="1" max="2147483647" required></label>
                        <button class="<?=$key==='award'?'primary':'soft'?>"><?=$label?></button>
                        </form>
                    <?php endforeach;?>
                </div>
            </section>
        <?php endif;?>
    </div>
    <?php
}
