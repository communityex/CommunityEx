<?php
declare(strict_types=1);

return ['home.aside'=>static function(AddonContext $ctx): string {
    $now=time();
    $event=eventSchedule(null,1,$now)[0]??null;
    if (!$event) return '';
    $seconds=$event['start']->getTimestamp()-$now;
    if ($seconds>86400*(int)$ctx->options['days']) return '';
    $count=match(true) {
        $seconds<=0=>'Happening now',
        $seconds>=86400=>intdiv($seconds,86400).'d '.(intdiv($seconds,3600)%24).'h to go',
        $seconds>=3600=>intdiv($seconds,3600).'h '.(intdiv($seconds,60)%60).'m to go',
        default=>ceil($seconds/60).' min to go'
    };
    $when=$ctx->options['when']==='full'?'<div class="muted">'.eventWhen($event).'</div>':'';
    return '<section class="card pad highlights" id="addon-event-clock"><h2>'.icon('calendar').' '.esc($ctx->options['heading']).
        '</h2><div class="ax-count">'.esc($count).'</div><a class="subject" href="'.eventHref($event).'">'.
        esc($event['title']).'</a>'.$when.'</section>';
}];
