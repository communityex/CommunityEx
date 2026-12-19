<?php
declare(strict_types=1);

// Preserve KiB policies without rounding small attachment limits down to zero.
// An administrator can layer them over the existing MiB controls.
const GROUP_QUOTA_FIELDS=[
    'attachment_kib'=>['Maximum per attachment in KiB',5120,'Per-file allowance'],
    'attachment_total_kib'=>['Total attachments per post in KiB',4294967295,'No separate group cap'],
    'attachment_storage_kib'=>['Retained attachments per member in KiB',1024000000,'Stored file allowance'],
    'downloads_weekly'=>['Distinct downloads per week',10000000,'No group cap'],
    'downloads_monthly'=>['Distinct downloads per month',10000000,'No group cap'],
    'download_day_kib'=>['Transfer per day in KiB',1000000000,'No group cap'],
    'download_week_kib'=>['Transfer per week in KiB',1000000000,'No group cap'],
    'download_month_kib'=>['Transfer per month in KiB',1000000000,'No group cap'],
    'download_min_posts'=>['Published posts required to download',10000000,'No minimum'],
];

function decodeGroupQuotas(string $raw): array {
    $limits=json_decode($raw,true,4);
    ensure(is_array($limits) && !array_diff_key($limits,GROUP_QUOTA_FIELDS),'Invalid group quotas.',503);
    foreach ($limits as $name=>$value) {
        ensure(is_int($value) && $value>=0 && $value<=GROUP_QUOTA_FIELDS[$name][1],
            'Review the group quotas.',503);
    }
    return $limits;
}

function groupQuotasFor(int $user): array {
    $rules=[];
    if ($user<=0) return [];
    $keys=array_map(static fn($id)=>'group_quota_'.$id,array_column(rows(
        'SELECT team FROM membership WHERE user=?',[$user]),'team'));
    foreach (array_chunk($keys,200) as $batch) {
        $marks=implode(',',array_fill(0,count($batch),'?'));
        foreach (rows("SELECT value FROM settings WHERE name IN ($marks)",$batch) as $row) {
            foreach (decodeGroupQuotas($row['value']) as $field=>$number) {
                $rules[$field]=$field==='download_min_posts' ? max($rules[$field]??0,$number)
                    : min($rules[$field]??PHP_INT_MAX,$number);
            }
        }
    }
    return $rules;
}

function saveGroupQuotas(int $team): void {
    if (!array_intersect_key($_POST,GROUP_QUOTA_FIELDS)) return;
    $values=[];
    foreach (GROUP_QUOTA_FIELDS as $name=>[$label,$max]) {
        ensure(array_key_exists($name,$_POST),'Incomplete group quotas. Reload the form.');
        $input=field($name,10,false);
        if ($input==='') continue;
        ensure(preg_match('/^(0|[1-9][0-9]{0,9})$/D',$input) && (int)$input<=$max,
            "Use a whole number from 0 to $max for $label or leave it blank.");
        $values[$name]=(int)$input;
    }
    $key='group_quota_'.$team;
    if ($values) configure($key,json_encode($values,JSON_THROW_ON_ERROR));
    else query('DELETE FROM settings WHERE name=?',[$key]);
}

function groupQuotasForm(int $team): void {
    $values=decodeGroupQuotas(setting('group_quota_'.$team,'{}'));
    echo '<fieldset class="stack"><legend>Attachment sizes in KiB</legend><p>Use these for exact imported values. The smaller of the KiB and MiB limits applies. 1,024 KiB equals 1 MiB.</p>';
    foreach (GROUP_QUOTA_FIELDS as $key=>[$label,$max,$placeholder]) {
        if ($key==='downloads_weekly') echo '</fieldset><fieldset class="stack"><legend>Download restrictions</legend>'.
            '<p>Weeks start on Monday and months start on the first, at midnight UTC. A listing uses one slot per period. Transfers count every requested byte, including retries and ranges.</p>'.
            '<p>The highest post requirement applies. Zero removes this group’s minimum. Zero for a count or transfer allowance blocks downloads.</p>';
        echo '<label>'.esc($label).'<input name="'.$key.'" type="number" inputmode="numeric" min="0" max="'.$max.
            '" step="1" placeholder="Inherit · '.esc($placeholder).'" value="'.esc($values[$key]??'').'"></label>';
    }
    echo '</fieldset>';
}

function quotaPeriodStarts(int $now): array {
    $day=intdiv($now,86400);
    return ['day'=>$day,'week'=>$day+1-(int)gmdate('N',$now),'month'=>$day+1-(int)gmdate('j',$now)];
}

// Keep only three running totals per account. Range retries use the actual
// server-approved response length. The caller serializes all quota writes.
function reserveTransferBytes(int $uid,int $bytes,array $rules,array $starts): void {
    $key='download_transfer_'.$uid;
    $previous=json_decode(setting($key,'{}'),true,4);
    ensure(is_array($previous) && $bytes>=0,'Review download transfer accounting.',503);
    $next=[];
    foreach ($starts as $period=>$start) {
        $used=$previous[$period]??[$start,0];
        ensure(is_array($used) && is_int($used[0]??null) && is_int($used[1]??null) && $used[1]>=0,
            'Review the download transfer counter.',503);
        $before=$used[0]===$start?$used[1]:0;
        $limit=$rules['download_'.$period.'_kib']??null;
        if ($limit!==null) {
            ensure($limit>0,'Downloads are unavailable for your group.',403);
            ensure($bytes<=$limit*1024-$before,"Download transfer allowance reached for this $period (UTC).",429);
        }
        ensure($bytes<=PHP_INT_MAX-$before,'Transfer total exceeds the supported range.',503);
        $next[$period]=[$start,$before+$bytes];
    }
    configure($key,json_encode($next,JSON_THROW_ON_ERROR));
}

function reserveListingSlots(int $uid,int $listing,?int $daily,array $rules,array $starts): void {
    $periods=[['Daily',$starts['day'],$daily],['Weekly',$starts['week'],$rules['downloads_weekly']??null],
        ['Monthly',$starts['month'],$rules['downloads_monthly']??null]];
    $windows=[];
    foreach ($periods as [$name,$from,$cap]) {
        if ($cap===null) continue;
        ensure($cap>0,'Downloads are unavailable for your group.',403);
        $windows[]=[$name,$from,$cap];
    }
    if (!$windows) return;
    $today=$starts['day'];
    // A member may leave and rejoin a group partway through a week or
    // month. Keep the history for those windows even during a daily-only cap.
    query('DELETE FROM group_download_usage WHERE day<?',[min($starts['week'],$starts['month'])]);
    $last=value('SELECT MAX(day) FROM group_download_usage WHERE member=? AND listing=? AND day<=?',[$uid,$listing,$today]);
    if ($last!==null && $last!==false && (int)$last===$today) return;
    foreach ($windows as [$name,$from,$cap]) {
        if ($last!==null && $last!==false && (int)$last>=$from) continue;
        ensure(value('SELECT count(DISTINCT listing) FROM group_download_usage WHERE member=? AND day BETWEEN ? AND ?',
            [$uid,$from,$today])<$cap,"$name download allowance reached. Try again at the next UTC reset.",429);
    }
    add('group_download_usage',['day'=>$today,'member'=>$uid,'listing'=>$listing]);
}
