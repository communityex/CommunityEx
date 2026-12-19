<?php
declare(strict_types=1);

// Keep one short-lived pointer, without a title, excerpt, author or body.
// Recheck its current audience on every view, even for administrators.
$published=static function(AddonContext $ctx,array $data): void {
    if ($ctx->options['recent']==='show') $ctx->put('recent',(string)$data['post']);
};
return [
    'topic.published'=>$published,
    'reply.published'=>$published,
    'task.expire'=>static function(AddonContext $ctx,array $data): void {
        $id=(int)$ctx->get('recent','0');
        if ($id && !value('SELECT 1 FROM posts WHERE id=? AND created>=? AND hidden=0',[$id,$data['time']-86400]))
            $ctx->put('recent',null);
    },
    'page'=>static function(AddonContext $ctx): string {
        $scope=implode(',',array_map('intval',array_keys(accessible(null))))?:'0';
        $now=time();
        $start=intdiv($now,86400)*86400-6*86400;
        $days=[];
        for ($i=0;$i<7;$i++) $days[$start+86400*$i]=['posts'=>0,'topics'=>0];
        // Use fixed UTC day boundaries with bound values. A fresh query means
        // hiding a post or restricting any parent immediately changes totals.
        $bucket='CASE';
        $bounds=[];
        for ($index=0;$index<6;$index++) {
            $bucket.=' WHEN p.created<? THEN '.$index;
            $bounds[]=$start+86400*($index+1);
        }
        $counts=rows("SELECT $bucket ELSE 6 END AS day_slot, COUNT(*) AS amount, COUNT(DISTINCT p.topic) AS active_count
            FROM topics t JOIN posts p ON p.topic=t.id
            WHERE t.updated>=? AND t.board IN ($scope) AND t.hidden=0 AND p.hidden=0
            AND p.created>=? AND p.created<=? GROUP BY 1",[...$bounds,$start,$start,$now]);
        foreach ($counts as $post) {
            $day=$start+(int)$post['day_slot']*86400;
            $days[$day]=['posts'=>(int)$post['amount'],'topics'=>(int)$post['active_count']];
        }
        $max=max(1,max(array_column($days,'posts')));
        $html='<section class="card pad ax-pulse"><h2>'.esc($ctx->text('heading')).'</h2>';
        foreach ($days as $day=>$values) {
            $date=gmdate('Y-m-d',$day);
            $html.='<div class="ax-day"><time datetime="'.$date.'">'.$date.' UTC</time>'.
                '<meter value="'.$values['posts'].'" max="'.$max.'" aria-label="'.esc($ctx->text('posts')).'"></meter>'.
                '<span>'.esc($ctx->text('posts')).' <strong>'.number_format($values['posts']).'</strong> · '.
                esc($ctx->text('topics')).' <strong>'.number_format($values['topics']).'</strong></span></div>';
        }
        $id=(int)$ctx->get('recent','0');
        if ($id && $ctx->options['recent']==='show') {
            $title=value("SELECT t.title FROM posts p JOIN topics t ON t.id=p.topic WHERE p.id=?
                AND p.created>=? AND p.created<=? AND p.hidden=0 AND t.hidden=0 AND t.board IN ($scope)",[$id,$now-86400,$now]);
            if ($title!==false) $html.='<p>'.esc($ctx->text('recent')).' · <a class="more" href="?p=jump&amp;id='.$id.'">'.esc($title).'</a></p>';
        }
        return $html.'</section>';
    }
];
