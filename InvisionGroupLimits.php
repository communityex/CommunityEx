<?php
declare(strict_types=1);
require_once __DIR__.'/GroupLimitImport.php';

/** Read only recognized, data-only restrictions from an Invision group row. */
final class InvisionGroupLimits {
    private array $limits=[];
    private array $review=[];

    public static function project(array $group): array {
        $policy=new self();
        $policy->posting($group);
        $policy->attachments($group);
        $policy->downloads($group['idm_restrictions']??null);
        foreach (['idm_wait_period','idm_throttling','g_pm_flood_mins'] as $field) {
            if ($policy->number($group[$field]??null)>0) $policy->review['unsupported-period']=true;
        }
        $result=[];
        if ($policy->limits) $result['limits']=$policy->limits;
        if ($policy->review) $result['limitsReview']=array_keys($policy->review);
        return $result;
    }

    // The SQL reader returns text. JSON numbers may instead arrive as integers.
    // Never let a malformed value, boolean or object become an accidental zero.
    private function number(mixed $raw): ?int {
        if ($raw===null || $raw==='') return null;
        if (is_int($raw) || is_string($raw)) {
            $value=filter_var($raw,FILTER_VALIDATE_INT);
            if ($value!==false && $value>=-1) return $value;
        }
        $this->review['invalid-value']=true;
        return null;
    }

    private function flag(mixed $raw): ?int {
        $value=$this->number($raw);
        if ($value===null || $value===0 || $value===1) return $value;
        $this->review['invalid-value']=true;
        return null;
    }

    private function cap(string $name,int $value): void {
        $maximum=GROUP_QUOTA_FIELDS[$name][1]??10000;
        if ($value>$maximum) {
            $this->review[$name==='attachment_total_kib'?'per-post-size':'invalid-value']=true;
            $value=$maximum;
        }
        $this->limits[$name]=min($value,$this->limits[$name]??$value);
    }

    private function posting(array $g): void {
        $topics=$this->flag($g['g_post_new_topics']??null);
        $own=$this->flag($g['g_reply_own_topics']??null);
        $other=$this->flag($g['g_reply_other_topics']??null);
        if ($topics===0) $this->cap('topics',0);
        // A post allowance includes topic starters and replies together.
        if ($topics===0 && $own===0 && $other===0) $this->cap('posts',0);
        elseif ($own===0 || $other===0) $this->review['unsupported-scope']=true;

        $posts=$this->number($g['g_ppd_limit']??null);
        if ($posts>0) {
            $this->cap('posts',$posts);
            $this->review['rolling-window']=$this->review['unsupported-scope']=true;
            // The source can lift its posting limit after a qualifying period.
            // Keep the cap in force pending manual review of the condition.
            if ($this->number($g['g_ppd_unit']??null)) $this->review['timed-removal']=true;
        }
        if ($this->flag($g['g_use_pm']??null)===0) {
            $this->cap('messages',0);
            $this->cap('conversations',0);
        }
        // -1 is unlimited. This field only counts conversations started.
        $starts=$this->number($g['g_pm_perday']??null);
        if ($starts!==null && $starts>=0) {
            $this->cap('conversations',$starts);
            if ($starts>0) $this->review['rolling-window']=true;
        }
    }

    private function attachments(array $g): void {
        // Cumulative storage uses -1 for unlimited and 0 for no upload access.
        // Per-submission storage uses 0 for no separate cap.
        $total=$this->number($g['g_attach_max']??null);
        if ($total!==null && $total>=0) {
            $this->cap('attachment_storage_kib',$total);
            if ($total>0) $this->review['binary-kib']=$this->review['cumulative-storage']=true;
        }
        $post=$this->number($g['g_attach_per_post']??null);
        if ($post>0) {
            $this->cap('attachment_total_kib',$post);
            $this->review['binary-kib']=true;
        }
    }

    private function downloads(mixed $raw): void {
        if ($raw===null || $raw==='') return;
        // Only flat JSON objects are supported. Never interpret a PHP payload.
        $data=is_string($raw) && strlen($raw)<=16384 ? json_decode($raw,false,4,JSON_BIGINT_AS_STRING) : null;
        if ($data===[]) return;
        if (!is_object($data)) {
            $this->review['invalid-value']=true;
            return;
        }
        $fields=[
            'daily_dl'=>'downloads','weekly_dl'=>'downloads_weekly','monthly_dl'=>'downloads_monthly',
            'daily_bw'=>'download_day_kib','weekly_bw'=>'download_week_kib','monthly_bw'=>'download_month_kib'
        ];
        foreach ($data as $field=>$rawValue) {
            if ($field!=='limit_sim' && $field!=='min_posts' && !isset($fields[$field])) {
                $this->review['unsupported-scope']=true;
                continue;
            }
            $value=$this->number($rawValue);
            if ($value===-1) $this->review['unsupported-unlimited']=true;
            if ($value===null || $value<=0) continue; // Zero means no restriction here.
            if ($field==='limit_sim') {
                $this->review['unsupported-scope']=true;
            } elseif ($field==='min_posts') {
                // Clamping a minimum down could grant access prematurely.
                if ($value>GROUP_QUOTA_FIELDS['download_min_posts'][1]) {
                    $this->cap('downloads',0);
                    $this->review['invalid-value']=true;
                } else $this->limits['download_min_posts']=$value;
                $this->review['unsupported-scope']=true;
            } else {
                $this->cap($fields[$field],$value);
                $this->review['rolling-window']=$this->review['download-counting']=true;
                if (str_ends_with($field,'_bw')) $this->review['binary-kib']=true;
            }
        }
    }
}
