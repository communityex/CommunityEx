<?php
declare(strict_types=1);
require_once __DIR__.'/DownloadTrends.php';

const EVENT_FREQUENCIES=['none'=>'Once','daily'=>'Daily','weekly'=>'Weekly','monthly'=>'Monthly','yearly'=>'Yearly'];

function eventZones(): array {
    static $zones;
    return $zones??=array_combine(DateTimeZone::listIdentifiers(),DateTimeZone::listIdentifiers());
}
function eventMoment(string $date,string $time,DateTimeZone $zone): ?DateTimeImmutable {
    if (!preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D',$date) || !preg_match('/^\d\d:\d\d(?::\d\d)?$/D',$time)) return null;
    $input=$date.' '.$time.(strlen($time)===5?':00':'');
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$input,$zone);
    // PHP normalises impossible dates and local times inside a daylight-saving gap.
    return $dt && $dt->format('Y-m-d H:i:s')===$input?$dt:null;
}
function eventDate(int $stamp,DateTimeZone $zone): DateTimeImmutable {
    return (new DateTimeImmutable('@'.$stamp))->setTimezone($zone);
}
function eventLastDay(DateTimeImmutable $start,DateTimeImmutable $end): string {
    // End instants are exclusive. An event ending at midnight belongs to the previous day.
    return ($end>$start && $end->format('H:i:s')==='00:00:00'?$end->modify('-1 day'):$end)->format('Y-m-d');
}
function eventSlots(array $row,string $from,string $through): Generator {
    $zone=new DateTimeZone($row['timezone']);
    $base=eventDate($row['starts'],$zone);
    $end=eventDate($row['ends'],$zone);
    $last=eventLastDay($base,$end);
    $freq=$row['recurrence'];
    $every=(int)$row['repeat_every'];
    $limit=min($through,$row['until_date']?:$through);
    if ($base->format('Y-m-d')>$limit) return;
    if ($freq==='none') {
        if ($last>=$from) yield ['start'=>$base,'end'=>$end];
        return;
    }
    // Seek directly into the requested window, including events already in progress.
    // Iterate dates in UTC, then apply the original local time for each occurrence.
    $utc=new DateTimeZone('UTC');
    $anchor=new DateTimeImmutable($base->format('Y-m-d'),$utc);
    $span=$anchor->diff(new DateTimeImmutable($last,$utc))->days;
    $lower=(new DateTimeImmutable($from,$utc))->modify("-$span days");
    $monthBased=in_array($freq,['monthly','yearly'],true);
    $stride=$every*match ($freq) {'yearly'=>12,'weekly'=>7,default=>1};
    $distance=$monthBased
        ? 12*((int)$lower->format('Y')-(int)$anchor->format('Y'))+(int)$lower->format('n')-(int)$anchor->format('n')
        : intdiv($lower->getTimestamp()-$anchor->getTimestamp(),86400);
    $first=max(0,intdiv($distance,$stride))*$stride;
    $unit=$monthBased?'months':'days';
    for ($step=$first;;$step+=$stride) {
        $candidate=$anchor->modify("+$step $unit");
        $date=$candidate->format('Y-m-d');
        if (strlen($date)>10 || $date>$limit) return;
        // Anchor each date independently so e.g. 31 January never drifts into March.
        if ($monthBased && $candidate->format('j')!==$anchor->format('j')) continue;
        $start=$step===0?$base:eventMoment($date,$base->format('H:i:s'),$zone);
        if (!$start) continue;
        $finish=$row['all_day']?$start->modify('+'.($span+1).' days'):$start->setTimestamp($start->getTimestamp()+$row['ends']-$row['starts']);
        if (eventLastDay($start,$finish)>=$from) yield ['start'=>$start,'end'=>$finish];
    }
}
function nextEventSlot(array $row,int $now): ?array {
    $today=eventDate($now,new DateTimeZone($row['timezone']))->format('Y-m-d');
    foreach (eventSlots($row,$today,'9999-12-31') as $slot) {
        if ($slot['start']->getTimestamp()>=$now || $slot['end']->getTimestamp()>$now) return $slot;
    }
    return null;
}
function eventScope(): string {
    global $me,$admin;
    if ($admin) return '1';
    $id=(int)($me['id']??0);
    if (!$id || !empty($me['blocked'])) return "access='public'";
    return "(access IN ('public','members') OR (access='groups' AND team IN (SELECT team FROM membership WHERE user=$id)))";
}
function eventRecord(int $id): array {
    global $admin;
    $event=one('SELECT * FROM events WHERE id=? AND '.eventScope().($admin?'':' AND hidden=0'),[$id]);
    ensure($event,'Event not found.',404);
    return $event;
}
function eventSchedule(?string $month=null,int $limit=0,?int $now=null): array {
    $now??=time();
    $params=[$now];
    $range="(ends>=? OR recurrence<>'none')";
    if ($month!==null) {
        $first=eventMoment($month.'-01','00:00',new DateTimeZone('UTC'));
        ensure($first,'Choose a valid month.',400);
        $from=$first->format('Y-m-d');
        $through=$first->format('Y-m-t');
        // SQL filters instants coarsely. Individual event zones decide exact local days.
        $range="starts<? AND (ends>=? OR recurrence<>'none')";
        $params=[$first->modify('+1 month +1 day')->getTimestamp(),$first->modify('-1 day')->getTimestamp()];
    }
    $sql="SELECT id,title,substr(body,1,220) body,starts,ends,timezone,all_day,recurrence,repeat_every,until_date,access
        FROM events WHERE hidden=0 AND $range AND ".eventScope();
    $result=[];
    foreach (query($sql,$params) as $row) {
        if ($month!==null) {
            foreach (eventSlots($row,$from,$through) as $slot) $result[]=$slot+$row;
        } elseif ($slot=nextEventSlot($row,$now)) $result[]=$slot+$row;
    }
    usort($result,static fn($a,$b)=>($a['start']<=>$b['start'])?:($a['id']<=>$b['id']));
    return $limit?array_slice($result,0,$limit):$result;
}

function eventLinkValid(string $url): bool {
    return strlen($url)<=2048 && str_starts_with($url,'https://') && !str_contains($url,chr(92))
        && filter_var($url,FILTER_VALIDATE_URL) && parse_url($url,PHP_URL_USER)===null
        && !preg_match('/[?&#](?:csrf(?:key)?|api[_-]?key|password|token|access_token|secret|signature|session(?:id)?)=/i',rawurldecode($url));
}
function eventScheduleFields(array $fields): array {
    ensure(isset(eventZones()[$fields['timezone']]),'Choose a time zone.');
    $zone=new DateTimeZone($fields['timezone']);
    $allDay=!empty($fields['all_day']);
    $start=eventMoment($fields['start_date'],$allDay?'00:00':$fields['start_time'],$zone);
    ensure($start,'Enter a valid start date and time in that time zone.');
    $endDate=$fields['end_date']?:$fields['start_date'];
    $endTime=$allDay?'00:00':($fields['end_time']?:$fields['start_time']);
    $end=eventMoment($endDate,$endTime,$zone);
    ensure($end && $end>=$start,'Check the end date and time. The end cannot be before the start.');
    if ($allDay) $end=$end->modify('+1 day');
    $freq=$fields['recurrence'];
    ensure(isset(EVENT_FREQUENCIES[$freq]),'Choose a repeat schedule.');
    $repeat=$freq==='none'?'1':$fields['repeat_every'];
    ensure(preg_match('/^[1-9]\d?$/D',$repeat),'Choose a repeat interval from 1 to 99.');
    $until=$freq==='none'?'':$fields['until_date'];
    if ($until!=='') ensure(eventMoment($until,'12:00',$zone) && $until>=$fields['start_date'],'Check the final repeat date.');
    return ['starts'=>$start->getTimestamp(),'ends'=>$end->getTimestamp(),'timezone'=>$zone->getName(),'all_day'=>(int)$allDay,
        'recurrence'=>$freq,'repeat_every'=>(int)$repeat,'until_date'=>$until?:null];
}
function saveEvent(int $id): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $title=field('title',180);
    $body=field('body',100000,false);
    $url=field('url',2048,false);
    ensure($url==='' || eventLinkValid($url),'Enter an HTTPS link without sign-in details.');
    $state=field('state');
    ensure(in_array($state,['draft','published'],true),'Choose a publication status.');
    [$access,$team]=readAudience();
    $fields=[];
    foreach (['start_date','start_time','end_date','end_time','timezone','recurrence','repeat_every','until_date','all_day'] as $key) {
        $fields[$key]=field($key,80,false);
    }
    $venue=field('venue',240,false);
    $place=field('place_id',255,false);
    ensure($place==='' || ($venue!=='' && preg_match('/^[A-Za-z0-9_-]{1,255}$/D',$place)),'Use a venue and a valid Google Place ID.');
    $data=eventScheduleFields($fields)+['title'=>$title,'body'=>$body,'url'=>$url,'venue'=>$venue,'place_id'=>$place,'access'=>$access,'team'=>$team,
        'hidden'=>(int)($state==='draft'),'updated'=>time()];
    if ($id) {
        $revision=(int)field('revision',16);
        $set=implode('=?,',array_keys($data)).'=?';
        ensure(query("UPDATE events SET $set,revision=revision+1,review='' WHERE id=? AND revision=?",
            [...array_values($data),$id,$revision])->rowCount(),'Event changed while you were editing. Reload to review it.',409);
    } else $id=add('events',$data+['author'=>member()]);
    saveAttendance($id);
    audit(member(),"Saved event #$id ($state, $access)");
    $_SESSION['notice']='Event saved.';
    return '?p=events&id='.$id;
}

function importedEventDate(string $raw,DateTimeZone $zone): ?DateTimeImmutable {
    if (preg_match('/^[1-9]\d{8,10}$/D',$raw)) return eventDate((int)$raw,$zone);
    if (!preg_match('/^(\d{4}-\d\d-\d\d)(?:[ T](\d\d:\d\d(?::\d\d)?)(Z)?)?$/D',$raw,$match)) return null;
    $source=isset($match[3])?new DateTimeZone('UTC'):$zone;
    return eventMoment($match[1],$match[2]??'00:00',$source)?->setTimezone($zone);
}
function importedEventRule(string $rule,string $end,DateTimeImmutable $start): ?array {
    $once=['recurrence'=>'none','repeat_every'=>1,'until_date'=>null];
    if ($rule==='' || $rule==='0') return $once;
    if (strlen($rule)>512) return null;
    $parts=[];
    $rule=preg_replace('/^RRULE:/','',strtoupper($rule));
    foreach (explode(';',rtrim($rule,';')) as $token) {
        if (!preg_match('/^(FREQ|INTERVAL|UNTIL)=([A-Z0-9]+)$/D',$token,$m) || isset($parts[$m[1]])) return null;
        $parts[$m[1]]=$m[2];
    }
    $frequency=strtolower($parts['FREQ']??'');
    $interval=$parts['INTERVAL']??'1';
    if (!isset(EVENT_FREQUENCIES[$frequency]) || !preg_match('/^[1-9]\d?$/D',$interval)) return null;
    $until=null;
    if (isset($parts['UNTIL'])) {
        // Some older exports use five time digits. The inclusive final local date is what we store.
        if (!preg_match('/^(\d{4})(\d\d)(\d\d)(?:T\d{5,6}Z?)?$/D',$parts['UNTIL'],$m)) return null;
        $until=$m[1].'-'.$m[2].'-'.$m[3];
        if (!eventMoment($until,'12:00',$start->getTimezone())) return null;
    } elseif (!in_array($end,['','0','0000-00-00','0000-00-00 00:00:00'],true)) {
        $until=importedEventDate($end,$start->getTimezone())?->format('Y-m-d');
        if (!$until) return null;
    }
    if ($until && $until<$start->format('Y-m-d')) return null;
    return ['recurrence'=>$frequency,'repeat_every'=>(int)$interval,'until_date'=>$until];
}
function eventCoverPath(string $path): string {
    if (strlen($path)>512 || !preg_match('~^(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-][A-Za-z0-9_.() -]*\.(?:png|jpe?g|webp|gif)$~iD',$path)) return '';
    return $path;
}
// Only the event ID crosses the request boundary. Recheck its audience on
// every image request, including after a calendar is made private.
function eventCoverFile(array $event): ?string {
    if (empty($event['source_id']) || empty($event['cover_path'])) return null;
    $path=eventCoverPath($event['cover_path']);
    return $path!=='' ? mediaPath('uploads',$path) : null;
}
function serveEventCover(int $id): never {
    $file=eventCoverFile(eventRecord($id));
    ensure($file,'Cover unavailable.',404);
    session_write_close();
    $limit=12*1024*1024;
    $data=@file_get_contents($file,false,null,0,$limit+1);
    ensure(is_string($data) && strlen($data)<=$limit,'Cover unavailable.',404);
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    serveRasterPreview($data,false);
}
function importedEventText(string $raw,bool $videos=true): string {
    $source=$videos?importedVideoMarkup($raw):$raw;
    $prose=preg_replace('~<(script|style|iframe|object|template)\b[^>]*>.*?(?:</\1\s*>|\z)~is','',$source)??'';
    if (preg_match('~<\?|\{\{|\{%|\{\$|\{(?:template|expression|include|plugin)\b~i',$prose)) return '';
    return $source!==$raw?importedVideoSpacing(plain($prose)):plain($prose);
}

function importEvent(array $r): ?int {
    // This projection reads allowlisted data fields only. Keep unfamiliar schedules
    // in history for review rather than executing expressions from the backup.
    $get=static fn(string $key):string=>is_scalar($r[$key]??null)?trim((string)$r[$key]):'';
    $id=filter_var($get('event_id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$id || value('SELECT 1 FROM events WHERE source_id=?',[$id])) return null;
    $review=[];
    $tz=$get('event_timezone')?:'UTC';
    if (!isset(eventZones()[$tz])) {
        $review[]='Unknown time zone. Check the UTC times.';
        $tz='UTC';
    }
    $zone=new DateTimeZone($tz);
    $start=importedEventDate($get('event_start_date'),$zone);
    if (!$start) return null;
    $allDay=$get('event_all_day')==='1';
    $end=importedEventDate($get('event_end_date'),$zone);
    if ($allDay) {
        $start=$start->setTime(0,0);
        $end=$end?->setTime(0,0);
    }
    if (!$end || $end<$start) {
        if ($end) $review[]='The original end was before the start. Check the duration.';
        $end=$start;
    }
    if ($allDay) $end=$end->modify('+1 day');
    $recurring=importedEventRule($get('event_recurring'),$get('event_recurring_end_date'),$start);
    if (!$recurring) {
        $review[]='Unrecognized repeat schedule. The first occurrence was saved.';
        $recurring=['recurrence'=>'none','repeat_every'=>1,'until_date'=>null];
    }
    if ($get('event_approved')!=='1') $review[]='Check the original approval status.';
    $author=null;
    if ($get('event_is_anon')==='0' && (int)$get('event_member_id')>0) {
        $author=value("SELECT u.id FROM legacy l JOIN users u ON u.id=l.local_id WHERE l.kind='members' AND l.source_id=?",[$get('event_member_id')])?:null;
    }
    $url=$get('event_url');
    return add('events',$recurring+[
        'source_id'=>$id,'author'=>$author,'title'=>mb_substr(importedEventText($get('event_title'),false),0,180)?:'Event #'.$id,
        'body'=>mb_substr(importedEventText($get('event_content')),0,100000),'url'=>eventLinkValid($url)?$url:'',
        'timezone'=>$tz,'starts'=>$start->getTimestamp(),'ends'=>$end->getTimestamp(),'all_day'=>(int)$allDay,
        'review'=>implode(' ',$review),'cover_path'=>eventCoverPath($get('event_cover_photo')),
        'hidden'=>1,'access'=>'admin','updated'=>time(),
    ]);
}

// Only restore an original public audience when both read permissions and
// the absence of a club are explicit. Ambiguous or duplicate rows fail closed.
function restorePublicCalendar(): int {
    $calendars=$perms=$sources=[];
    foreach (query("SELECT dataset,metadata FROM history WHERE dataset IN ('calendar_calendars','core_permission_index','calendar_events')") as $row) {
        $r=json_decode($row['metadata'],true,32,JSON_THROW_ON_ERROR);
        if ($row['dataset']==='calendar_calendars') {
            $id=$r['cal_id']??'';
            if (!is_scalar($id) || !ctype_digit((string)$id)) continue;
            $calendars[$id]=!isset($calendars[$id]) && array_key_exists('cal_club_id',$r)
                && in_array($r['cal_club_id'],[null,'0',0],true);
        } elseif ($row['dataset']==='core_permission_index') {
            if (($r['app']??'')!=='calendar' || ($r['perm_type']??'')!=='calendar') continue;
            $id=$r['perm_type_id']??'';
            if (!is_scalar($id) || !ctype_digit((string)$id)) continue;
            $perms[$id]=!isset($perms[$id]) && ($r['perm_view']??'')==='*' && ($r['perm_2']??'')==='*';
        } else {
            $id=$r['event_id']??'';
            $calendar=$r['event_calendar_id']??'';
            if (!is_scalar($id) || !preg_match('/^[1-9][0-9]*$/D',(string)$id)) continue;
            $sources[$id]=!isset($sources[$id]) && is_scalar($calendar) && (int)$calendar>0 &&
                in_array($r['event_approved']??null,['1',1],true)?$calendar:0;
        }
    }
    $count=0;
    foreach ($sources as $id=>$cal) {
        if (!$cal || empty($calendars[$cal]) || empty($perms[$cal])) continue;
        $count+=query("UPDATE events SET access='public',hidden=0 WHERE source_id=? AND hidden=1
            AND access='admin' AND revision=1 AND review=''",[$id])->rowCount();
    }
    return $count;
}

function eventGlyph(): string {
    return '<svg aria-hidden="true" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-width="1.8"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M8 3v4m8-4v4M3 10h18M8 14h2m4 0h2m-8 3h2"/></svg>';
}
function eventMonthLabel(DateTimeImmutable $date): string {
    return UiLanguage::date($date,'M');
}
function eventDateLabel(DateTimeImmutable $date): string {
    return UiLanguage::date($date,'M j, Y');
}
function eventTile(DateTimeImmutable $start): string {
    return '<span class="event-tile" aria-hidden="true"><span>'.esc(eventMonthLabel($start)).'</span><b>'.$start->format('d').'</b></span>';
}
function eventHref(array $event): string {
    return '?p=events&amp;id='.$event['id'].'&amp;date='.$event['start']->format('Y-m-d');
}
function eventWhen(array $event): string {
    $start=$event['start'];$end=$event['end'];
    $when=UiLanguage::date($start,'D, M j, Y');
    if ($event['all_day']) {
        if (eventLastDay($start,$end)!==$start->format('Y-m-d')) $when.=' – '.eventDateLabel($end->modify('-1 day'));
        $when.=' · '.cxText('All day');
    } else {
        $when.=' · '.$start->format('H:i');
        if ($end>$start) $when.=' – '.($start->format('Y-m-d')===$end->format('Y-m-d')?'':eventDateLabel($end).' ').$end->format('H:i');
        $when.=' '.$event['timezone'];
    }
    return '<time datetime="'.$start->format($event['all_day']?'Y-m-d':'c').'">'.esc($when).'</time>';
}
function eventRepeat(array $event): string {
    $freq=$event['recurrence'];
    if ($freq==='none') return '';
    $units=['daily'=>'days','weekly'=>'weeks','monthly'=>'months','yearly'=>'years'];
    $text=$event['repeat_every']===1?cxText(EVENT_FREQUENCIES[$freq]):cxText('Every {n} '.$units[$freq],['n'=>$event['repeat_every']]);
    return esc($text.($event['until_date']?' '.cxText('through').' '.$event['until_date']:''));
}
function eventRow(array $event,bool $compact=false): void {
    global $admin;
    $anchor='occurrence-'.$event['id'].'-'.$event['start']->format('Y-m-d');
    echo '<div class="event-entry"'.($compact?'':' id="'.$anchor.'"').'>'.eventTile($event['start']);
    echo '<div class="grow"><a class="subject" href="'.eventHref($event).'">'.esc($event['title']).'</a>';
    echo '<div class="event-when">'.eventWhen($event).'</div>';
    if (!$compact) {
        if ($event['recurrence']!=='none') echo '<span class="badge">'.eventRepeat($event).'</span> ';
        if ($admin && $event['access']!=='public') echo '<span class="badge">'.esc(AUDIENCES[$event['access']]).'</span> ';
        if (!empty($event['hidden'])) echo '<span class="badge">'.cxHtml('Draft').'</span>';
    }
    if ($event['body']!=='') echo '<div class="muted event-summary">'.esc(mb_strimwidth($event['body'],0,$compact?95:200,'…')).'</div>';
    echo '</div>';
    if ($admin && !$compact) echo '<a class="btn soft" href="?p=event-edit&amp;id='.$event['id'].'">'.cxHtml('Edit').'</a>';
    echo '</div>';
}
function eventPanel(?string $title=null): void {
    $items=eventSchedule(null,3);
    echo '<section class="card pad highlights community-panel"><h2>'.eventGlyph().'<a href="?p=events">'.esc($title?:cxText('Upcoming Events')).'</a></h2>';
    if (!$items) echo '<p class="muted panel-empty">'.cxHtml('No upcoming events.').'</p>';
    foreach ($items as $item) eventRow($item,true);
    echo '<a class="more" href="?p=events&amp;view=month">'.cxHtml('View calendar').' '.icon('next',14).'</a></section>';
}
function topDownloadsPanel(?string $title=null,bool $compact=false): void {
    global $me;
    $collections=collectionsFor($me);
    if (!$collections) return;
    $period=downloadPeriod($compact?null:($_GET['period']??null));
    $list=topDownloadItems($collections,$period,intdiv(time(),86400));
    $bylines=downloadBylines($list);
    $title=$title?:cxText('Top Downloads');
    echo '<section'.($compact?'':' id="top-downloads"').' class="card pad highlights community-panel"><h2>'.icon('trend').'<a href="?p=downloads">'.esc($title).'</a></h2>';
    if (!$compact) downloadPeriodLinks($period,$title);
    elseif ($period!=='all') echo '<small class="download-window">'.esc(downloadPeriodLabels()[$period]).' &middot; UTC</small>';
    if (!$list) echo '<p class="muted panel-empty">'.($period==='all'?cxHtml('No downloads available yet.'):cxHtml('No downloads recorded for this period.')).'</p>';
    foreach ($list as $item) {
        $pic=$item['preview']?'<img alt="" loading="lazy" width="48" height="48" src="?p=preview&amp;id='.$item['preview'].'">':icon('layers');
        echo '<div class="download-entry"><span class="download-tile">'.$pic.'</span>';
        echo '<span class="grow"><b><a class="file-title" href="?p=downloads&amp;id='.$item['id'].'">'.esc($item['title']).'</a></b><span class="muted">'.number_format($item['hits']).' '.cxHtml($item['hits']===1?'download':'downloads');
        if ($period==='all') echo ' · '.number_format($item['views']).' '.cxHtml((int)$item['views']===1?'view':'views');
        if ($item['version']) echo ' · '.esc($item['version']);
        echo '</span>';
        if (!empty($item['listing_only'])) echo '<span class="badge">Listing only</span>';
        if (isset($bylines[$item['id']])) echo '<span class="muted">'.$bylines[$item['id']].'</span>';
        echo '</span></div>';
    }
    echo '<a class="more" href="?p=downloads">'.cxHtml('All downloads').' '.icon('next',14).'</a></section>';
}
function memberStatsPanel(?string $title=null): void {
    require_once __DIR__.'/SiteCache.php';
    $stats=GuestMemberStats::counts();
    $latest=one('SELECT id,name,joined FROM users WHERE listed=1 AND blocked=0 AND public_stats=1 ORDER BY joined DESC,id DESC LIMIT 1');
    echo '<section class="card pad highlights community-panel"><h2>'.icon('members').esc($title?:cxText('Member Statistics')).'</h2>';
    echo '<div class="member-totals"><div><b>'.number_format($stats['total']).'</b><span class="muted">'.cxHtml('Total members').'</span></div>';
    if (onlinePolicy()!=='off') echo '<div><b>'.number_format($stats['active']).'</b><span class="muted">'.cxHtml('Active in 24h').'</span></div>';
    echo '</div>';
    if ($latest) {
        echo '<a class="newest-member" href="?p=member&amp;id='.$latest['id'].'">'.avatar($latest['name'],$latest['id']);
        echo '<span><span class="muted">'.cxHtml('Newest member').'</span><b>'.esc($latest['name']).'</b>';
        if ($latest['joined']) echo '<span class="muted">'.cxHtml('Joined').' '.ago($latest['joined']).'</span>';
        echo '</span></a>';
    }
    echo '</section>';
    if (function_exists('onlinePanel')) onlinePanel();
}

function eventMapLinks(string $venue,string $place): string {
    if ($venue==='') return '';
    $url='https://www.google.com/maps/';
    $search=['api'=>1,'query'=>$venue];
    $directions=['api'=>1,'destination'=>$venue];
    if ($place!=='') {
        $search['query_place_id']=$place;
        $directions['destination_place_id']=$place;
    }
    return '<p><strong>'.cxHtml('Venue').'</strong> · '.esc($venue).'</p><div class="tools"><a class="btn soft" target="_blank" rel="noopener noreferrer nofollow" href="'.
        esc($url.'search/?'.http_build_query($search)).'">'.cxHtml('Open in Google Maps').'</a><a class="btn soft" target="_blank" rel="noopener noreferrer nofollow" href="'.
        esc($url.'dir/?'.http_build_query($directions)).'">'.cxHtml('Get directions').'</a></div>';
}
// Calendar imports often contain an editor link with a source-site placeholder.
// Link only the unedited caption, and resolve the topic against this reader's
// boards on every request. A private or missing destination stays plain text.
function eventBodyHtml(array $row): string {
    global $boards;
    $body=$row['body'];
    $fallback=static fn()=>bodyHtml($body,videosOnly:true);
    if (empty($row['source_id']) || (int)($row['revision']??1)!==1 || strlen($body)>100000) return $fallback();
    require_once __DIR__.'/Import.php';
    $match=static function(string $json) use($row): ?string {
        $data=json_decode($json,true,32);
        if ((int)($data['event_id']??0)!==(int)$row['source_id']) return null;
        return is_string($data['event_content']??null)?trim($data['event_content']):'';
    };
    $raw=$match((string)value("SELECT metadata FROM history WHERE dataset='calendar_events' AND item=?",[(string)$row['id']]));
    if ($raw===null) {
        foreach (query("SELECT metadata FROM history WHERE dataset='calendar_events'") as $record)
            if (($raw=$match($record['metadata']))!==null) break;
    }
    if (!$raw || strlen($raw)>500000 || !str_contains($raw,'<___base_url___>/topic/') || importedEventText($raw)!==$body) return $fallback();
    // Read only a local topic number and an optional page. Never replay the
    // source query string or iframe. Check the reader's access for every link.
    $replace=[];$token='LocalRef'.bin2hex(random_bytes(12));
    $matchTopic=static function(array $m) use(&$replace,$boards,$token): string {
        if (count($replace)>=32) return $m[0];
        $topic=one("SELECT t.id,t.title,t.board,t.hidden FROM legacy l JOIN topics t ON t.id=l.local_id
            WHERE l.kind='topics' AND l.source_id=?",[$m[2]]);
        if (!$topic || !isset($boards[$topic['board']]) || $topic['hidden']) return $m[0];
        $embed=!isset($m[4]);
        $label=$embed?$topic['title']:trim(html_entity_decode($m[4],ENT_QUOTES|ENT_HTML5,'UTF-8'));
        if ($label==='') return $m[0];
        $page=min(1000000,(int)($m[3]??0));
        if ($page>1) {
            $last=(int)ceil((int)value('SELECT COUNT(*) FROM posts WHERE topic=? AND hidden=0',[$topic['id']])/PAGE);
            $page=min($page,$last);
        }
        $key=$token.count($replace).'End';
        $replace[$key]='<a href="?p=topic&amp;id='.(int)$topic['id'].($page>1?'&amp;page='.$page:'').'">'.esc($label).'</a>';
        return $embed?"\n".$key."\n":$key;
    };
    $topicPath='(["\'])<___base_url___>/topic/([1-9][0-9]{0,17})(?:-[^/<>?#"\']*)?/?';
    $converted=preg_replace_callback('~<a\b[^>]*?\shref\s*=\s*'.$topicPath.'(?:\?page=([1-9]\d{0,5}))?\1[^>]*>([^<>]{1,500})</a\s*>~iu',
        $matchTopic,$raw);
    if (!is_string($converted)) return $fallback();
    $converted=preg_replace_callback('~<iframe\b[^>]*?\ssrc\s*=\s*'.$topicPath.'\?do=embed\1[^>]*>\s*</iframe\s*>~iu',
        $matchTopic,$converted);
    return $replace && is_string($converted)?strtr(bodyHtml(importedEventText($converted),videosOnly:true),$replace):$fallback();
}


function eventDetail(int $id): void {
    global $admin;
    $row=eventRecord($id);
    $date=param('date');
    if ($date!=='') {
        ensure(eventMoment($date,'12:00',new DateTimeZone('UTC')),'Choose a valid occurrence date.',400);
        $slot=null;
        foreach (eventSlots($row,$date,$date) as $item) {
            if ($item['start']->format('Y-m-d')===$date) {$slot=$item;break;}
        }
        ensure($slot,'Occurrence not found.',404);
    } else {
        $zone=new DateTimeZone($row['timezone']);
        $slot=nextEventSlot($row,time())??['start'=>eventDate($row['starts'],$zone),'end'=>eventDate($row['ends'],$zone)];
    }
    $event=$slot+$row;
    $actions='<a class="btn soft" href="?p=events">'.cxHtml('All events').'</a><a class="btn soft" href="?p=events&amp;view=month&amp;month='.$slot['start']->format('Y-m').'">'.cxHtml('Month').'</a>';
    if ($admin) $actions.='<a class="btn primary" href="?p=event-edit&amp;id='.$id.'">'.cxHtml('Edit event').'</a>';
    titleBar($row['title'],$actions);
    echo '<article class="card pad">';
    if (eventCoverFile($row)) echo '<img class="event-cover" src="?p=event-cover&amp;id='.$id.'" alt="" decoding="async">';
    if ($admin && $row['hidden']) echo '<p class="notice">Administrator preview · Draft</p>';
    echo '<div class="row">'.eventTile($slot['start']).'<div><b>'.eventWhen($event).'</b>';
    if ($event['recurrence']!=='none') echo '<div class="muted">'.eventRepeat($event).'</div>';
    if ($row['author'] && ($name=value('SELECT name FROM users WHERE id=? AND blocked=0 AND listed=1',[$row['author']]))) {
        echo '<div class="muted">'.cxHtml('By').' <a href="?p=member&amp;id='.$row['author'].'">'.esc($name).'</a></div>';
    }
    echo '</div></div><div class="body">'.eventBodyHtml($row).'</div>';
    echo eventMapLinks($row['venue'],$row['place_id']);
    if (eventLinkValid($row['url'])) echo '<a class="btn soft" rel="noreferrer nofollow" href="'.esc($row['url']).'">'.cxHtml('Event website').' '.icon('next',14).'</a>';
    echo '</article>';
    attendancePanel($event);
    feedbackPanel('event',$id);
}

function eventMonth(string $month): void {
    $events=eventSchedule($month);
    $first=new DateTimeImmutable($month.'-01',new DateTimeZone('UTC'));
    $last=$first->format('Y-m-t');
    $prev=$first->modify('-1 month')->format('Y-m');
    $next=$first->modify('+1 month')->format('Y-m');
    echo '<div class="bar"><h2>'.esc(UiLanguage::date($first,'F Y')).'</h2><div class="tools">';
    if ($month!=='1000-01') echo '<a class="btn soft" rel="prev" href="?p=events&amp;view=month&amp;month='.$prev.'">← '.cxHtml('Previous').'</a>';
    echo '<a class="btn soft" href="?p=events&amp;view=month">'.cxHtml('This month').'</a>';
    if ($month!=='9999-12') echo '<a class="btn soft" rel="next" href="?p=events&amp;view=month&amp;month='.$next.'">'.cxHtml('Next').' →</a>';
    echo '</div><form class="tools"><input type="hidden" name="p" value="events"><input type="hidden" name="view" value="month">';
    echo '<input aria-label="'.cxHtml('Jump to month').'" type="month" name="month" value="'.$month.'" required><button class="soft">'.cxHtml('Go').'</button></form></div>';
    $days=[];
    foreach ($events as $event) {
        $begin=max($month.'-01',$event['start']->format('Y-m-d'));
        $finish=min($last,eventLastDay($event['start'],$event['end']));
        for ($day=(int)substr($begin,8);$day<=(int)substr($finish,8);$day++) $days[$day][]=$event;
    }
    echo '<div class="card event-month" aria-label="'.esc(UiLanguage::date($first,'F Y')).'">';
    foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $weekday) echo '<b class="event-weekday">'.cxHtml($weekday).'</b>';
    echo str_repeat('<span class="event-blank"></span>',(int)$first->format('N')-1);
    for ($day=1;$day<=(int)$first->format('t');$day++) {
        $date=$month.'-'.sprintf('%02d',$day);
        $items=$days[$day]??[];
        $current=$date===siteDate('Y-m-d')?' aria-current="date"':'';
        echo '<div class="event-day"><time datetime="'.$date.'"'.$current.'>'.$day.'</time>';
        foreach (array_slice($items,0,2) as $item) echo '<a class="day-link" href="'.eventHref($item).'">'.esc($item['title']).'</a>';
        if ($items) {
            $jump=$items[2]??$items[0];
            $anchor='#occurrence-'.$jump['id'].'-'.$jump['start']->format('Y-m-d');
            if (count($items)>2) echo '<a class="day-link" href="'.$anchor.'">+'.(count($items)-2).' '.cxHtml('more').'</a>';
            echo '<a class="day-count" aria-label="'.cxHtml('{count} events on {date}',['count'=>count($items),'date'=>$date]).'" href="#occurrence-'.$items[0]['id'].'-'.$items[0]['start']->format('Y-m-d').'">'.count($items).'</a>';
        }
        echo '</div>';
    }
    echo '</div><h2 class="event-month-heading">'.cxHtml('Events in {month}',['month'=>cxText($first->format('F'))]).'</h2><div class="card event-list">';
    foreach ($events as $event) eventRow($event);
    if (!$events) echo '<p class="empty">'.cxHtml('No events scheduled this month.').'</p>';
    echo '</div>';
}

function eventsPage(int $id): void {
    global $admin,$offset;
    if ($id) {eventDetail($id);return;}
    $filter=param('filter');
    $management=in_array($filter,['drafts','all'],true);
    if ($management) ensure($admin,'Administrator access required.',403);
    $actions='<a class="btn soft" href="?p=events">'.cxHtml('Upcoming').'</a><a class="btn soft" href="?p=events&amp;view=month">'.eventGlyph().cxHtml('Month').'</a>';
    $actions.='<a class="btn soft" href="?p=events&amp;filter=past">Past events</a>';
    if ($admin) {
        $drafts=value('SELECT COUNT(*) FROM events WHERE hidden=1');
        $actions.='<a class="btn soft" href="?p=events&amp;filter=all">'.cxHtml('Manage').'</a><a class="btn soft" href="?p=events&amp;filter=drafts">'.cxHtml('Drafts').' ('.number_format($drafts).')</a>';
        $actions.='<a class="btn primary" href="?p=event-edit">'.icon('plus',16).cxHtml('Create event').'</a>';
    }
    titleBar(match($filter) {'past'=>'Past events','drafts'=>cxText('Event drafts'),'all'=>cxText('Manage events'),default=>cxText('Events')},$actions);
    if (!$management && param('view')==='month') {eventMonth(param('month',siteDate('Y-m')));return;}
    if ($management) {
        $where=$filter==='drafts'?' WHERE hidden=1':'';
        $pages=pageCount((int)value('SELECT COUNT(*) FROM events'.$where));
        $events=[];
        foreach (query("SELECT * FROM events$where ORDER BY updated DESC,id DESC LIMIT ".PAGE." OFFSET $offset") as $row) {
            $zone=new DateTimeZone($row['timezone']);
            $events[]=['start'=>eventDate($row['starts'],$zone),'end'=>eventDate($row['ends'],$zone)]+$row;
        }
        echo '<p class="muted">Each series is listed once with its original date. Drafts are visible to administrators only.</p>';
    } elseif ($filter==='past') {
        $events=[];
        $now=time();
        foreach (query("SELECT * FROM events WHERE hidden=0 AND ends<? AND ".eventScope()." ORDER BY starts DESC,id DESC",[$now]) as $row) {
            if ($row['recurrence']!=='none' && nextEventSlot($row,$now)) continue;
            $zone=new DateTimeZone($row['timezone']);
            $events[]=['start'=>eventDate($row['starts'],$zone),'end'=>eventDate($row['ends'],$zone)]+$row;
        }
        $pages=pageCount(count($events));
        $events=array_slice($events,$offset,PAGE);
        echo '<p class="muted">Completed events and series, shown by their original date.</p>';
    } else {
        $events=eventSchedule();
        $pages=pageCount(count($events));
        $events=array_slice($events,$offset,PAGE);
        echo '<p class="muted">'.cxHtml('Upcoming events and the next date of each repeating series. Times are local to the event.').'</p>';
    }
    pagination($pages,'Top');
    echo '<div class="card event-list">';
    if (!$events) echo '<p class="empty">'.($management?'No events to review.':($filter==='past'?'No past events.':cxHtml('No upcoming events.'))).'</p>';
    foreach ($events as $event) eventRow($event);
    echo '</div>';
    pagination($pages);
}

function editEventPage(int $id): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $row=$id?eventRecord($id):[];
    $zone=new DateTimeZone($row['timezone']??siteZone()->getName());
    $start=$id?eventDate($row['starts'],$zone):new DateTimeImmutable('tomorrow 12:00',$zone);
    $end=$id?eventDate($row['ends'],$zone):$start->modify('+1 hour');
    if (!empty($row['all_day'])) $end=$end->modify('-1 day');
    titleBar($id?cxText('Edit event'):cxText('Create event'),'<a class="btn soft" href="?p=events">'.cxHtml('All events').'</a>'.($id?'<a class="btn soft" href="?p=events&amp;id='.$id.'">'.cxHtml('View event').'</a>':''));
    echo form('event',$id).'<div class="columns admin"><section class="card pad stack">';
    if (!empty($row['source_id'])) {
        echo '<div class="notice">Imported event #'.$row['source_id'].'. Review the schedule, content and audience before publishing. '.esc($row['review']);
        if ($row['cover_path']!=='') echo '<br>Original cover file · '.esc(basename($row['cover_path'])).' (private)';
        echo '</div>';
    }
    echo '<input type="hidden" name="revision" value="'.($row['revision']??0).'">'.input('title','Event title',$row['title']??'');
    echo '<div class="event-fields">'.input('start_date','Start date',$start->format('Y-m-d'),'date',10);
    echo input('start_time','Start time',$start->format('H:i'),'time',8,false).input('end_date','End date',$end->format('Y-m-d'),'date',10,false);
    echo input('end_time','End time',$end->format('H:i'),'time',8,false).'</div>';
    echo box('all_day','All day · Includes the end date and ignores both times',!empty($row['all_day']));
    echo '<label>Time zone<select name="timezone">'.options(eventZones(),$zone->getName()).'</select></label>';
    echo '<label>Event details<textarea name="body" rows="9" maxlength="100000">'.esc($row['body']??'').'</textarea></label>';
    echo input('venue','Venue or street address (optional)',$row['venue']??'','text',240,false);
    echo input('place_id','Google Place ID (optional)',$row['place_id']??'','text',255,false);
    echo '<small>A venue adds Google Maps and directions links. Enter a Place ID to pinpoint a specific listing. Use a location suitable for the selected audience.</small>';
    echo input('url','Event website (optional)',$row['url']??'','url',2048,false).'</section><aside class="stack">';
    echo '<section class="card pad stack"><h2>Schedule</h2><label>Repeats<select name="recurrence">'.options(EVENT_FREQUENCIES,$row['recurrence']??'none').'</select></label>';
    echo '<label>Repeat interval<input type="number" name="repeat_every" min="1" max="99" value="'.($row['repeat_every']??1).'"></label>';
    echo input('until_date','Repeat through (optional)',$row['until_date']??'','date',10,false);
    echo '<small>Choose Weekly and 2 for every other week. Missing dates are skipped. Changes apply to the entire series.</small></section>';
    attendanceSettings($id);
    echo '<section class="card pad stack"><h2>Publishing</h2><label>Status<select name="state">'.options(['draft'=>'Draft','published'=>'Published'],($row['hidden']??1)?'draft':'published').'</select></label>';
    echo audienceControls($row).'<button class="primary">Save event</button></section></aside></div></form>';
}
