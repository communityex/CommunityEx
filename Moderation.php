<?php
declare(strict_types=1);

// Member pages query only the dedicated notice table. Case subjects, notes,
// archived warnings and report text must never enter a member-facing response.
function moderationNoticeCount(): int {
    global $me;
    return !$me?0:(int)value("SELECT count(*) FROM moderation_notices WHERE recipient=? AND origin='native'
        AND withdrawn IS NULL AND acknowledged IS NULL",[$me['id']]);
}

function moderationCase(int $id): array {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $row=one('SELECT c.*,u.name FROM moderation_cases c LEFT JOIN users u ON u.id=c.member WHERE c.id=?',[$id]);
    ensure($row,'Case not found.',404);
    return $row;
}

function moderationLog(int $case,int $actor,string $event,string $note=''): void {
    add('moderation_history',['parent'=>$case,'actor'=>$actor,'event'=>$event,'note'=>$note,'created'=>time()]);
    query('UPDATE moderation_cases SET revision=revision+1,updated=? WHERE id=?',[time(),$case]);
    audit($actor,"Moderation case #$case $event");
}

function moderationAction(string $action,int $id): string {
    global $admin;
    $uid=member();
    if ($action==='moderation-ack') {
        $parent=value("SELECT parent FROM moderation_notices WHERE id=? AND origin='native' AND recipient=? AND withdrawn IS NULL",[$id,$uid]);
        ensure($parent,'Notice not found.',404);
        $changed=query('UPDATE moderation_notices SET acknowledged=? WHERE id=? AND acknowledged IS NULL',[time(),$id]);
        if ($changed->rowCount()) moderationLog((int)$parent,$uid,'acknowledged');
        $_SESSION['notice']='Notice acknowledged.';
        return '?p=warnings&id='.$id;
    }
    ensure($admin,'Administrator access required.',403);
    if ($action==='moderation-open') {
        $member=field('recipient',16);
        ensure(ctype_digit($member) && value('SELECT id FROM users WHERE id=?',[$member]),'Choose an existing member number.');
        $id=add('moderation_cases',['origin'=>'native','member'=>(int)$member,'subject'=>field('subject',160),
            'created'=>time(),'updated'=>time()]);
        moderationLog($id,$uid,'opened',field('note',5000));
        $_SESSION['notice']='Private case opened. No member notice was issued.';
        return '?p=moderation&id='.$id;
    }
    $case=moderationCase($id);
    ensure(field('revision',12,false)===(string)$case['revision'],'This case changed. Reload before continuing.',409);
    $note='';
    switch ($action) {
        case 'moderation-note':
            $event='note';
            $note=field('note',5000);
            break;
        case 'moderation-close':
        case 'moderation-reopen':
            $close=$action==='moderation-close';
            ensure($case['state']===($close?'open':'closed'),'Case status changed.',409);
            $event=$close?'closed':'reopened';
            $note=field('note',5000);
            query('UPDATE moderation_cases SET state=? WHERE id=?',[$close?'closed':'open',$id]);
            break;
        case 'moderation-issue':
            ensure($case['origin']==='native' && $case['state']==='open','Only open native cases can issue a notice.',403);
            ensure(!value('SELECT 1 FROM moderation_notices WHERE parent=?',[$id]),'A notice already exists on this case.',409);
            ensure(value('SELECT 1 FROM users WHERE id=? AND blocked=0',[$case['member']]),'This account is unavailable.');
            ensure(field('confirm',8,false)==='on','Confirm the recipient and the text visible to them.');
            add('moderation_notices',['parent'=>$id,'recipient'=>$case['member'],'issued'=>time(),
                'title'=>field('title',160),'body'=>field('body',5000)]);
            $event='issued';
            break;
        case 'moderation-withdraw':
            ensure($case['origin']==='native','Historical cases have no member notice.',403);
            $note=field('note',5000);
            ensure(query('UPDATE moderation_notices SET withdrawn=? WHERE parent=? AND withdrawn IS NULL',[time(),$id])->rowCount(),
                'No active notice to withdraw.',409);
            $event='withdrawn';
            break;
        default: throw new Problem('Unknown moderation action.',400);
    }
    moderationLog($id,$uid,$event,$note);
    $_SESSION['notice']=match ($event) {
        'issued'=>'A private notice is now available to the member.',
        'withdrawn'=>'The notice has been withdrawn.',
        default=>'Private case history updated.',
    };
    return '?p=moderation&id='.$id;
}

function moderationPage(string $route,int $id=0): void {
    global $admin;
    if ($route==='warnings') {
        moderationNotices($id);
        return;
    }
    ensure($admin,'Administrator access required.',403);
    if ($id) moderationDetails(moderationCase($id));
    else moderationDirectory();
}

function moderationNotices(int $id): void {
    global $offset;
    $uid=member();
    $scope=" FROM moderation_notices WHERE origin='native' AND recipient=? AND withdrawn IS NULL";
    if ($id) {
        $row=one('SELECT id,title,body,issued,acknowledged'.$scope.' AND id=?',[$uid,$id]);
        ensure($row,'Notice not found.',404);
        titleBar('Member notice','<a class="btn soft" href="?p=warnings">All notices</a>');
        echo '<section class="card pad"><h2>'.esc($row['title']).'</h2><span class="muted">Issued '.ago((int)$row['issued']).'</span>';
        echo '<p class="body">'.nl2br(esc($row['body'])).'</p>';
        if ($row['acknowledged']) echo '<p class="muted">Acknowledged '.ago((int)$row['acknowledged']).'</p>';
        else echo form('moderation-ack',$id).'<p>Acknowledging confirms you have read this message.</p><button class="primary">Acknowledge</button></form>';
        echo '</section>';
        return;
    }
    titleBar('My notices');
    $pages=pageCount((int)value('SELECT count(*)'.$scope,[$uid]),20);
    $items=rows('SELECT id,title,issued,acknowledged'.$scope.' ORDER BY issued DESC,id DESC LIMIT 20 OFFSET ?',[$uid,$offset]);
    if (!$items) echo '<p class="card pad">You have no notices.</p>';
    else {
        echo '<div class="card list">';
        foreach ($items as $n) {
            echo '<a class="line tools" href="?p=warnings&amp;id='.$n['id'].'"><strong class="grow">'.esc($n['title']).'</strong>';
            echo '<span class="muted">'.ago((int)$n['issued']).'</span><span class="badge">'.($n['acknowledged']?'Acknowledged':'New').'</span></a>';
        }
        echo '</div>';
        pagination($pages);
    }
}

function moderationDirectory(): void {
    global $offset;
    $filter=param('filter','open');
    $filters=['open'=>'Open cases','closed'=>'Closed cases','native'=>'Native cases','warning'=>'Imported warnings','report'=>'Imported reports','all'=>'All cases'];
    ensure(isset($filters[$filter]),'Choose a case filter.',400);
    $text=param('q');
    $from=' FROM moderation_cases c LEFT JOIN users u ON u.id=c.member WHERE 1';
    $params=[];
    if ($filter!=='all') {
        $from.=in_array($filter,['open','closed'],true)?' AND c.state=?':' AND c.origin=?';
        $params[]=$filter;
    }
    // Parameterized substring searches treat punctuation as ordinary text.
    if ($text!=='') {
        $from.=' AND (instr(lower(c.subject),lower(?)) OR instr(lower(u.name),lower(?))
            OR instr(lower(c.material),lower(?)) OR c.id=? OR c.member=? OR c.source_id=?
            OR EXISTS(SELECT 1 FROM moderation_history h WHERE h.parent=c.id AND instr(lower(h.note),lower(?)))
            OR EXISTS(SELECT 1 FROM moderation_reports r WHERE r.parent=c.id AND instr(lower(r.body),lower(?))))';
        $params=array_merge($params,array_fill(0,8,$text));
    }
    $count=(int)value('SELECT count(*)'.$from,$params);
    $pages=pageCount($count,20);
    $items=rows('SELECT c.id,c.subject,c.state,c.origin,c.updated,u.name'.$from.' ORDER BY c.updated DESC,c.id DESC LIMIT 20 OFFSET ?',
        [...$params,$offset]);
    titleBar('Moderation cases','<a class="btn primary" href="#open-case">'.icon('plus',16).'New case</a>');
    ?>
    <div class="stack">
        <p class="notice">Administrator records only. Closing or reopening a case does not change account access or issue a notice.</p>
        <form method="get" action="./" class="tools">
            <input type="hidden" name="p" value="moderation">
            <label class="grow">Search cases, members or notes<input type="search" name="q" maxlength="250" value="<?=esc($text)?>"></label>
            <label>Show<select name="filter"><?=options($filters,$filter)?></select></label>
            <button class="soft">Search</button>
        </form>
        <section class="card list">
            <div class="line"><h2><?=esc($filters[$filter])?> <span class="badge"><?=number_format($count)?></span></h2></div>
            <?php if (!$items):?><div class="line muted">No matching cases.</div><?php endif;?>
            <?php foreach ($items as $row):?>
                <a class="line tools" href="?p=moderation&amp;id=<?=$row['id']?>">
                    <div class="grow">
                        <strong>#<?=$row['id']?> · <?=esc($row['subject'])?></strong>
                        <div class="muted"><?=esc($row['name']??'Unmapped account')?> · <?=$row['origin']==='native'?'Native case':'Imported '.$row['origin']?></div>
                    </div>
                    <span class="muted"><?=ago((int)$row['updated'])?></span><span class="badge"><?=ucfirst($row['state'])?></span><?=icon('next',16)?>
                </a>
            <?php endforeach;?>
        </section>
        <?php pagination($pages);?>
        <section class="card pad" id="open-case">
            <h2>Open a private case</h2>
            <?=form('moderation-open')?>
            <label>Member number<input type="number" name="recipient" min="1" required></label>
            <?=input('subject','Private case subject','','text',160)?>
            <label>Administrator note<textarea name="note" rows="4" maxlength="5000" required></textarea></label>
            <p class="muted">This creates a private record. Member notices require a separate step.</p>
            <button class="primary">Open private case</button>
            </form>
        </section>
    </div>
    <?php
}

function moderationForm(string $action,array $case): string {
    return form('moderation-'.$action,(int)$case['id']).'<input type="hidden" name="revision" value="'.(int)$case['revision'].'">';
}

function moderationDetails(array $case): void {
    global $offset;
    $id=(int)$case['id'];
    $native=$case['origin']==='native';
    $notice=$native?one('SELECT title,body,issued,withdrawn,acknowledged FROM moderation_notices WHERE parent=?',[$id]):null;
    $closed=$case['state']==='closed';
    titleBar('Case #'.$id,'<a class="btn soft" href="?p=moderation">All cases</a>');
    ?>
    <div class="stack">
        <section class="card pad">
            <h2><?=esc($case['subject'])?> <span class="badge"><?=ucfirst($case['state'])?></span></h2>
            <p>Member · <?=esc($case['name']??'Unmapped')?><?=$case['member']?' (#'.(int)$case['member'].')':''?></p>
            <?php if (!$native):?>
                <p class="notice">Imported <?=$case['origin']?> #<?=$case['source_id']?> · Private historical record. No penalties or notices have been applied.</p>
                <p>Original member number · <?=esc($case['source_member']??'Unknown')?></p>
                <p class="body"><?=nl2br(esc($case['material']))?></p>
            <?php endif;?>
        </section>
        <?php if ($case['origin']==='report'):?>
            <section class="card list">
                <div class="line"><h2>Imported reports</h2></div>
                <?php foreach (query('SELECT * FROM moderation_reports WHERE parent=? ORDER BY reported,source_id',[$id]) as $report):?>
                    <div class="line">
                        <strong>Report #<?=$report['source_id']?></strong>
                        <span class="muted">Source reporter <?=esc($report['reporter_source']??'Unknown')?> · <?=esc($report['category'])?></span>
                        <?php if ($report['reported']):?><?=ago((int)$report['reported'])?><?php endif;?>
                        <p><?=nl2br(esc($report['body']))?></p>
                    </div>
                <?php endforeach;?>
            </section>
        <?php endif;?>
        <?php if ($notice):?>
            <section class="card pad">
                <h2>Member notice <span class="badge"><?=$notice['withdrawn']?'Withdrawn':($notice['acknowledged']?'Acknowledged':'Issued')?></span></h2>
                <strong><?=esc($notice['title'])?></strong>
                <p class="body"><?=nl2br(esc($notice['body']))?></p>
                <?php if (!$notice['withdrawn']):?>
                    <details><summary>Withdraw notice</summary>
                        <?=moderationForm('withdraw',$case)?>
                        <label>Private reason<textarea name="note" maxlength="5000" rows="2" required></textarea></label>
                        <button class="soft">Withdraw notice</button>
                        </form>
                    </details>
                <?php endif;?>
            </section>
        <?php elseif ($native && !$closed):?>
            <details class="card pad">
                <summary>Issue a notice to <?=esc($case['name'])?></summary>
                <?=moderationForm('issue',$case)?>
                <?=input('title','Title visible to the member','','text',160)?>
                <label>Message visible to the member<textarea name="body" rows="5" maxlength="5000" required></textarea></label>
                <p>This displays an in-app notice. It sends no email and does not change posting rights, points, billing or account access.</p>
                <?=box('confirm','I checked the recipient and the member-facing text.',false)?>
                <button class="primary">Issue member notice</button>
                </form>
            </details>
        <?php endif;?>
        <section class="card list">
            <div class="line"><h2>Private case history</h2></div>
            <?php $pages=pageCount((int)value('SELECT count(*) FROM moderation_history WHERE parent=?',[$id]),20);
            foreach (rows('SELECT h.*,u.name FROM moderation_history h LEFT JOIN users u ON u.id=h.actor
                WHERE h.parent=? ORDER BY h.id DESC LIMIT 20 OFFSET ?',[$id,$offset]) as $event):?>
                <div class="line">
                    <strong><?=ucfirst($event['event'])?></strong>
                    <span class="muted"><?=esc($event['name']??'System')?> · <?=ago((int)$event['created'])?></span>
                    <?php if ($event['note']!==''):?><p><?=nl2br(esc($event['note']))?></p><?php endif;?>
                </div>
            <?php endforeach;?>
        </section>
        <?php pagination($pages);?>
        <section class="card pad stack">
            <?=moderationForm('note',$case)?>
            <label>Private administrator note<textarea name="note" rows="3" maxlength="5000" required></textarea></label>
            <button class="soft">Add note</button></form>
            <?=moderationForm($closed?'reopen':'close',$case)?>
            <label>Private reason to <?=$closed?'reopen':'close'?><textarea name="note" rows="2" maxlength="5000" required></textarea></label>
            <?php if ($notice && !$notice['withdrawn']):?><p class="muted">Changing case status leaves the current notice visible.</p><?php endif;?>
            <button class="primary"><?=$closed?'Reopen':'Close'?> case</button></form>
        </section>
    </div>
    <?php
}

// Only previously allowlisted history datasets are consulted. Never restore
// an old sanction, publish a warning or treat a source member ID as a local ID.
function moderationText(mixed $raw): string {
    if (!is_string($raw) && !is_numeric($raw)) return '';
    $text=preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is','',(string)$raw);
    $text=preg_replace('~<(?:br\b[^>]*|/p|/div|/li|/blockquote|/tr)\s*>~i',"\n",$text??'');
    $text=html_entity_decode(strip_tags($text??''),ENT_QUOTES|ENT_HTML5,'UTF-8');
    return mb_substr(trim(preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/u',' ',$text)??''),0,50000);
}

function moderationNumber(mixed $value): int {
    if ((!is_int($value) && !is_string($value)) || !ctype_digit((string)$value) || strlen((string)$value)>10) return 0;
    return (int)$value;
}

function importModeration(bool $apply=false): array {
    ensure(PHP_SAPI==='cli','Run the moderation import from the console.',403);
    return importModule(static function() use($apply): array {
        $counts=['warnings'=>0,'report_cases'=>0,'reports'=>0,'unmapped_members'=>0,'unlinked_reports'=>0,'already_staged'=>0,'invalid'=>0];
        $datasets=['core_members_warn_logs'=>'warning','core_rc_index'=>'report','core_rc_reports'=>'submission'];
        foreach ($datasets as $dataset=>$kind) {
            foreach (query('SELECT metadata FROM history WHERE dataset=? ORDER BY item',[$dataset]) as $item) {
                $r=json_decode($item['metadata'],true,32,JSON_THROW_ON_ERROR);
                $source=moderationNumber($r[$kind==='warning'?'wl_id':'id']??null);
                if (!$source) {$counts['invalid']++;continue;}
                if ($kind==='submission') {
                    $rid=moderationNumber($r['rid']??null);
                    $parent=value("SELECT id FROM moderation_cases WHERE origin='report' AND source_id=?",[$rid]);
                    if (!$parent) {$counts['unlinked_reports']++;continue;}
                    $saved=query('INSERT INTO moderation_reports(source_id,parent,reporter_source,reported,category,body)
                        VALUES(?,?,?,?,?,?) ON CONFLICT(source_id) DO NOTHING',[$source,$parent,moderationNumber($r['report_by']??null)?:null,
                        moderationNumber($r['date_reported']??null),moderationText($r['report_type']??''),moderationText($r['report']??'')]);
                    $counts[$saved->rowCount()?'reports':'already_staged']++;
                    continue;
                }
                if (value('SELECT id FROM moderation_cases WHERE origin=? AND source_id=?',[$kind,$source])) {
                    $counts['already_staged']++;continue;
                }
                $warning=$kind==='warning';
                $sourceMember=moderationNumber($r[$warning?'wl_member':'author']??null);
                $member=$sourceMember?value("SELECT u.id FROM legacy l JOIN users u ON u.id=l.local_id
                    WHERE l.kind='members' AND l.source_id=? AND u.id<>1",[(string)$sourceMember]):null;
                if (!$member) $counts['unmapped_members']++;
                $fields=$warning?[
                    'wl_reason'=>'Reason','wl_moderator'=>'Source moderator','wl_points'=>'Historical points',
                    'wl_note_member'=>'Historical member note','wl_note_mods'=>'Historical moderator note',
                    'wl_suspend'=>'Historical suspension value','wl_expire_date'=>'Expiry value','wl_removed_on'=>'Removal value'
                ]:[
                    'class'=>'Source content type','content_id'=>'Content number','item_id'=>'Item number',
                    'node_id'=>'Container number','status'=>'Original status','num_reports'=>'Reported count'
                ];
                $material=[];
                foreach ($fields as $field=>$label) {
                    $text=moderationText($r[$field]??'');
                    if ($text!=='') $material[]=$label.' · '.$text;
                }
                $created=moderationNumber($r[$warning?'wl_date':'first_report_date']??null);
                $id=add('moderation_cases',['origin'=>$kind,'source_id'=>$source,'member'=>$member?:null,'source_member'=>$sourceMember?:null,
                    'subject'=>'Imported '.$kind.' #'.$source,'material'=>implode("\n\n",$material),
                    'created'=>$created,'updated'=>max($created,moderationNumber($r['last_updated']??null))]);
                add('moderation_history',['parent'=>$id,'event'=>'opened','note'=>'Imported for private review.','created'=>time()]);
                $counts[$warning?'warnings':'report_cases']++;
            }
        }
        if ($apply && ($counts['warnings'] || $counts['report_cases'] || $counts['reports'])) {
            $entry=add('audit',['actor'=>null,'event'=>'Staged historical moderation records privately','created'=>time()]);
            Assurance::event('admin-record',0,$entry,'ok',Assurance::recordDigest('audit',$entry));
        }
        return ['status'=>$apply?'applied':'preview']+$counts;
    },!$apply);
}
