<?php
declare(strict_types=1);

/**
 * Keep imported and manual locks separate. An override is a fixed UTC
 * deadline, zero inherits the inactivity policy, and -1 exempts the topic.
 * A write checks exactly the same rule as a read, even with no task runner.
 */
final class TopicLocks {
    private const UNITS=['minute'=>60,'hour'=>3600,'day'=>86400,'week'=>604800];
    private const MAX_DAYS=3650;

    public static function days(): int {
        return (int)setting('topic_lock_days','0');
    }

    public static function validateDays(string $value): string {
        ensure(preg_match('/^(0|[1-9][0-9]{0,3})$/D',$value) && (int)$value<=self::MAX_DAYS,
            'Enter a whole number from 0 to 3650.');
        return $value;
    }

    public static function deadline(array $topic,?int $days=null): int {
        $at=(int)$topic['lock_at'];
        if ($at!==0) return max(0,$at);
        $days??=self::days();
        return $days>0 ? (int)$topic['updated']+$days*86400 : 0;
    }

    public static function locked(array $topic,int $now,?int $days=null): bool {
        if ($topic['locked']) return true;
        $at=self::deadline($topic,$days);
        return $at!==0 && $at<=$now;
    }

    // Use before LIMIT in Open questions so expired results don't displace
    // eligible ones. Only the clock and the validated, numeric policy enter SQL.
    public static function openSql(): string {
        $now=time();
        $days=self::days();
        $recent=$days>0?' AND t.updated>'.($now-$days*86400):'';
        return "t.locked=0 AND (t.lock_at=-1 OR t.lock_at>$now OR (t.lock_at=0$recent))";
    }

    /** Parse either a fixed interval from the time of saving or a local date. */
    public static function fromForm(int $now): int {
        global $admin;
        ensure($admin,'Administrator access required.',403);
        $mode=field('lock_mode',10);
        if ($mode==='default') return 0;
        if ($mode==='never') return -1;
        if ($mode==='after') {
            $amount=field('lock_amount',10);
            $scale=self::UNITS[field('lock_unit',8)]??0;
            ensure($scale && preg_match('/^[1-9][0-9]{0,6}$/D',$amount) && (int)$amount*$scale<=self::MAX_DAYS*86400,
                'Choose a duration from one minute to 3650 days.');
            return $now+(int)$amount*$scale;
        }
        ensure($mode==='at','Choose how to lock this topic.');
        $value=field('lock_date',19);
        $format=strlen($value)===16?'Y-m-d\TH:i':'Y-m-d\TH:i:s';
        $date=DateTimeImmutable::createFromFormat('!'.$format,$value,siteZone());
        // Reject normalised invalid calendar dates and skipped local hours.
        ensure($date && $date->format($format)===$value && $date->getTimestamp()>$now,
            'Choose a future date and time in the community time zone.');
        return $date->getTimestamp();
    }

    public static function save(int $id,int $actor,int $now): string {
        global $admin;
        ensure($admin,'Administrator access required.',403);
        $topic=topic($id);
        PostApprovals::requireOpen($topic);
        ensure(!$topic['archived'] && !$topic['manual_lock'],'Unlock this topic before changing its schedule.',409);
        $at=self::fromForm($now);
        query('UPDATE topics SET lock_at=? WHERE id=?',[$at,$id]);
        self::record($actor,$id,$at);
        $_SESSION['notice']='Topic lock settings saved.';
        return '?p=topic&id='.$id;
    }

    public static function record(int $actor,int $id,int $at): void {
        $choice=match($at) {0=>'site default',-1=>'exempt',default=>gmdate('Y-m-d H:i:s',$at).' UTC'};
        audit($actor,"Topic #$id auto-lock set to $choice");
    }

    public static function toggle(array $topic,int $actor): string {
        $id=(int)$topic['id'];
        $lock=!(bool)$topic['locked'];
        // An explicit unlock must not immediately fall back into an expired
        // inactivity lock. Keep a future admin deadline across a manual lock.
        $at=(int)$topic['lock_at'];
        if (!$lock && $at!==-1 && $at<=time()) {
            $topic['lock_at']=0;
            $deadline=self::deadline($topic);
            $at=$deadline && $deadline<=time()?-1:0;
        }
        query('UPDATE topics SET locked=?,lock_at=? WHERE id=?',[(int)$lock,$at,$id]);
        audit($actor,($lock?'Locked':'Unlocked')." topic #$id");
        return '?p=topic&id='.$id;
    }

    public static function controls(?array $topic=null,bool $expanded=false): void {
        $days=self::days();
        $at=(int)($topic['lock_at']??0);
        $mode=$at>0?'at':($at<0?'never':'default');
        $choices=['default'=>'Use site default','after'=>'Lock after','at'=>'Lock on a date','never'=>'Never auto-lock'];
        $units=['minute'=>'Minutes','hour'=>'Hours','day'=>'Days','week'=>'Weeks'];
        $default=match($days) {
            0=>cxHtml('Off'),1=>cxHtml('Locks after one day without a new post'),
            default=>cxHtml('Locks after {count} days without a new post',['count'=>$days])
        };
        ?><details class="topic-schedule" id="topic-lock"<?=$expanded?' open':''?>><summary><?=cxHtml('Schedule lock')?></summary>
        <?php if ($topic) echo form('topic-lock-schedule',(int)$topic['id']);?>
        <div class="lock-fields stack">
            <small><?=cxHtml('Site default')?> · <?=$default?></small>
            <label><?=cxHtml('Auto-lock topics')?><select name="lock_mode"><?=options(array_map('cxText',$choices),$mode)?></select></label>
            <div class="row" data-lock-mode="after">
                <label class="grow"><?=cxHtml('Duration')?><input name="lock_amount" type="number" min="1" max="5256000" value="7"></label>
                <label class="grow"><?=cxHtml('Unit')?><select name="lock_unit"><?=options(array_map('cxText',$units),'day')?></select></label>
            </div>
            <label data-lock-mode="at"><?=cxHtml('Date and time')?> · <?=esc(siteZone()->getName())?>
                <input name="lock_date" type="datetime-local" step="1" value="<?=$at>time()?siteDate('Y-m-d\TH:i:s',$at):''?>">
            </label>
            <small><?=cxHtml('A scheduled date stays fixed when members reply.')?></small>
            <?php if ($topic):?><button type="submit" class="primary"><?=cxHtml('Save schedule')?></button><?php endif;?>
        </div>
        <?php if ($topic) echo '</form>';?>
        </details><?php
    }
}
