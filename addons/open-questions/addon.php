<?php
declare(strict_types=1);

return ['home.aside'=>static function(AddonContext $ctx): string {
    global $boards;
    if (!$boards) return '';
    $o=$ctx->options;
    $scope=implode(',',array_map('intval',array_keys($boards)));
    $direction=$o['order']==='latest'?'DESC':'ASC';
    $open=TopicLocks::openSql();
    // Count only visible posts so hidden replies and pending reviews cannot
    // affect the decision. Both the topic and its parent must allow replies.
    $topics=rows("SELECT t.id,t.board,t.created,t.title FROM topics t
        JOIN boards b ON b.id=t.board
        WHERE t.board IN ($scope) AND t.created>=? AND t.hidden=0 AND $open AND t.archived=0
        AND b.readonly=0 AND b.kind NOT IN ('category','redirect')
        AND (SELECT count(*) FROM posts p WHERE p.topic=t.id AND p.hidden=0)=1
        ORDER BY t.created $direction,t.id $direction LIMIT ".(int)$o['count'],[time()-86400*(int)$o['days']]);
    if (!$topics) return '';
    $html='<section class="card pad highlights" id="addon-open-questions"><h2>'.icon('help').' '.esc($o['heading']).'</h2>';
    foreach ($topics as $t) $html.='<div class="highlight"><a href="?p=topic&amp;id='.(int)$t['id'].'">'.esc($t['title']).
        '</a><div class="muted">'.esc($boards[$t['board']]['name']).' · '.ago((int)$t['created']).'</div></div>';
    return $html.'</section>';
}];
