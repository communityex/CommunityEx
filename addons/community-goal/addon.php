<?php
declare(strict_types=1);

// Only the aggregate tally is saved. Throttling uses the same expiring
// buckets as forum submissions and does not depend on a browser cookie.
$total=static fn(AddonContext $ctx): int=>$ctx->get('campaign')===$ctx->options['campaign']?(int)$ctx->get('total','0'):0;
return [
    'home.top'=>static function(AddonContext $ctx) use ($total): string {
        $o=$ctx->options;
        $n=$total($ctx);
        $target=(int)$o['target'];
        $button=$n>=$target?'<strong>Goal reached!</strong>':$ctx->button('contribute',$o['button']);
        return '<section class="card pad ax-goal" id="addon-community-goal"><h2>'.esc($o['heading']).'</h2>'.
            '<p>'.esc($o['prompt']).'</p><progress aria-label="Contributions" max="'.$target.'" value="'.min($target,$n).'"></progress>'.
            '<div class="ax-head"><strong>'.number_format($n).' of '.number_format($target).'</strong>'.$button.'</div></section>';
    },
    'action.contribute'=>static function(AddonContext $ctx) use ($total): void {
        $n=$total($ctx);
        ensure($n<(int)$ctx->options['target'],'This challenge has reached its goal.',409);
        throttle('addon-goal:'.$ctx->options['campaign'].':'.$ctx->member,1,86400);
        $ctx->put('campaign',$ctx->options['campaign']);
        $ctx->put('total',(string)($n+1));
        $_SESSION['notice']='Your contribution has been counted.';
    }
];
