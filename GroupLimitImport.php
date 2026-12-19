<?php
declare(strict_types=1);
require_once __DIR__.'/GroupLimits.php';

// Adapters translate source-specific units and sentinel values before
// creating a snapshot. The importer accepts only CommunityEx semantics.
final class GroupLimitImport {
    // Keep source values, user-controlled labels and SQL out of reports.
    public const REVIEW=[
        'rolling-window'=>'groups with rolling usage windows',
        'unsupported-unit'=>'groups with incompatible quota units',
        'unsupported-period'=>'groups with incompatible quota periods',
        'unsupported-scope'=>'groups with differently scoped limits',
        'invalid-value'=>'groups with invalid source limits',
        'unsupported-unlimited'=>'groups with incompatible unlimited settings',
        'download-bytes'=>'groups with download bandwidth quotas',
        'cumulative-storage'=>'groups with differently scoped storage quotas',
        'rounded-down'=>'groups with limits rounded down to whole units',
        'per-post-size'=>'groups with different combined post size limits',
        'download-counting'=>'groups with different download counting rules',
        'binary-kib'=>'groups with kB settings interpreted as binary KiB',
        'timed-removal'=>'groups with temporary limits kept until manual review'
    ];

    public static function summary(): array {
        return ['groups'=>0,'fields'=>[],'reviewGroups'=>0];
    }

    public static function reviewForTeam(int $team): array {
        $raw=value("SELECT original FROM legacy WHERE kind='groups' AND local_id=?",[$team]);
        if (!is_string($raw)) return [];
        $record=json_decode($raw,true,128);
        $notes=[];
        // Older snapshots may contain arbitrary provider metadata. Only
        // static, recognized explanations should reach the admin screen.
        if (is_array($record['limitsReview']??null)) foreach ($record['limitsReview'] as $code) {
            if (is_string($code) && isset(self::REVIEW[$code]))
                $notes[$code]=ucfirst(substr(self::REVIEW[$code],strlen('groups with ')));
        }
        return array_values($notes);
    }

    public static function normalize(array $row): array {
        $limits=array_key_exists('limits',$row)?$row['limits']:[];
        $review=array_key_exists('limitsReview',$row)?$row['limitsReview']:[];
        ensure(is_array($limits) && !array_diff_key($limits,GROUP_LIMIT_FIELDS,POST_ATTACHMENT_FIELDS,GROUP_QUOTA_FIELDS),
            'Unknown group limit or invalid limits map.');
        $rules=[];
        foreach ($limits as $key=>$value) {
            if ($value===null) continue; // Inheritance. Zero is an explicit denial.
            $max=GROUP_QUOTA_FIELDS[$key][1]??POST_ATTACHMENT_FIELDS[$key][1]??($key==='upload_mib'?1000000:10000);
            ensure(is_int($value) && $value>=0 && $value<=$max,
                "Use an integer from 0 to $max or null for $key.");
            $rules[$key]=$value;
        }
        ensure(is_array($review) && array_is_list($review) && count($review)<=64,'Invalid group limit review list.');
        $reasons=[];
        foreach ($review as $code) {
            ensure(is_string($code) && isset(self::REVIEW[$code]),'Unknown group limit review reason.');
            $reasons[$code]=true;
        }
        return [$rules,array_keys($reasons)];
    }

    // The team is the newly mapped local ID, never the source identifier.
    // Run under the import transaction so preview and any subsequent error
    // roll back the group, both policy stores and all member assignments.
    public static function apply(int $team,array $group,array &$report): void {
        global $db;
        ensure($db->inTransaction() && $team>0,'Group limits require the import transaction.',500);
        [$rules,$reasons]=self::normalize($group);
        $report['groupLimits']??=self::summary();
        if ($reasons) {
            ++$report['groupLimits']['reviewGroups'];
            foreach ($reasons as $code) {
                $label=self::REVIEW[$code];
                $report['review'][$label]=1+($report['review'][$label]??0);
            }
        }
        if (!$rules) return;
        ++$report['groupLimits']['groups'];
        foreach (array_keys($rules) as $key) {
            $report['groupLimits']['fields'][$key]=1+($report['groupLimits']['fields'][$key]??0);
        }

        $current=one('SELECT * FROM group_limits WHERE team=?',[$team]);
        $daily=array_fill_keys(array_keys(GROUP_LIMIT_FIELDS),null);
        if ($current) $daily=array_replace($daily,array_intersect_key($current,GROUP_LIMIT_FIELDS));
        $storage='group_attachment_'.$team;
        $files=decodePostLimits(setting($storage,'{}'));
        $quotaKey='group_quota_'.$team;
        $quotas=decodeGroupQuotas(setting($quotaKey,'{}'));
        $previous=$files;
        $previousQuotas=$quotas;
        $changed=false;
        foreach ($rules as $key=>$value) {
            if (isset(GROUP_LIMIT_FIELDS[$key])) {
                if ($daily[$key]===null || $daily[$key]>$value) {
                    $daily[$key]=$value;
                    $changed=true;
                }
            } elseif (isset(GROUP_QUOTA_FIELDS[$key])) {
                // A higher post threshold is stricter, unlike a usage cap.
                $quotas[$key]=$key==='download_min_posts'?max($value,$quotas[$key]??0):min($value,$quotas[$key]??PHP_INT_MAX);
            } else $files[$key]=min($value,$files[$key]??PHP_INT_MAX);
        }
        // Even an attachment-only policy needs an anchor for the membership
        // join. Import never clears or relaxes an existing explicit limit.
        $values=[$daily['upload_mib'],$daily['downloads'],$daily['topics'],$daily['posts'],
            $daily['conversations'],$daily['messages'],$daily['reports']];
        if (!$current) {
            query('INSERT INTO group_limits(team,upload_mib,downloads,topics,posts,conversations,messages,reports)
                VALUES(?,?,?,?,?,?,?,?)',[$team,...$values]);
        } elseif ($changed || $files!==$previous || $quotas!==$previousQuotas) {
            query('UPDATE group_limits SET upload_mib=?,downloads=?,topics=?,posts=?,conversations=?,messages=?,reports=?,
                revision=revision+1 WHERE team=?',[...$values,$team]);
        }
        if ($files!==$previous) configure($storage,json_encode($files,JSON_THROW_ON_ERROR));
        if ($quotas!==$previousQuotas) configure($quotaKey,json_encode($quotas,JSON_THROW_ON_ERROR));
    }
}
