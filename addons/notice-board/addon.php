<?php
declare(strict_types=1);

$render=static function(AddonContext $ctx,array $data): string {
    $o=$ctx->options;
    if ($o['placement']!=='both' && $o['placement']!==(isset($data['topic'])?'topics':'directory')) return '';
    $today=gmdate('Y-m-d');
    if ($o['start']>$today || ($o['end']!=='' && $o['end']<$today)) return '';
    $link=$o['link']===''?'':'<a class="btn soft" rel="noreferrer" href="'.esc($o['link']).'">'.esc($o['button']).'</a>';
    return '<section class="card pad ax-notice" id="addon-notice-board"><div><h2>'.icon('announce').' '.esc($o['headline']).
        '</h2><p>'.nl2br(esc($o['message'])).'</p></div>'.$link.'</section>';
};
return ['home.top'=>$render,'topic.top'=>$render];
