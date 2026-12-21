<?php
declare(strict_types=1);

// The package manager gates the shared audience first. Each campaign can
// narrow that audience further, but cannot make a placement more public.
$render=static function(AddonContext $ctx,string $page,int $board): string {
    if (!adSenseAvailable() || ($_SERVER['REQUEST_METHOD']??'')!=='GET' ||
        ($_SERVER['HTTP_SEC_GPC']??'')==='1' || ($_SERVER['HTTP_DNT']??'')==='1') return '';
    if ($page!=='home' && $board<1) return '';
    $o=$ctx->options;
    $today=gmdate('Y-m-d');
    $weights=[];
    foreach (['a','b'] as $key) {
        $weight=(int)$o["$key-weight"];
        $url=$o["$key-url"];
        $forum=(int)$o["$key-board"];
        if (!$weight || trim($o["$key-sponsor"])==='' || $url==='' || !blockDestinationValid($url)) continue;
        if ($forum!==0 && $forum!==$board) continue;
        if ($o["$key-start"]>$today || ($o["$key-end"]!=='' && $o["$key-end"]<$today)) continue;
        $placement=$o["$key-placement"];
        if ($placement!=='all' && $placement!==$page && !($placement==='discussion' && $page!=='home')) continue;
        $audience=$o["$key-audience"];
        if ($audience!=='everyone' && $audience!==($ctx->member?'members':'guests')) continue;
        $weights[$key]=$weight;
    }
    if (!$weights) return '';

    // An independent draw per page needs no tracking cookies or writes.
    $ticket=random_int(1,array_sum($weights));
    foreach ($weights as $key=>$weight) {
        if ($ticket<=$weight) break;
        $ticket-=$weight;
    }
    $url=$o["$key-url"];
    $button=$o["$key-button"];
    $message=$o["$key-message"];
    return '<section class="card ax-sponsor" id="addon-sponsor-rotation" aria-labelledby="ax-sponsor-title">'.
        '<div><div class="ax-sponsor-meta"><span>'.cxHtml('Sponsored').'</span><bdi dir="ltr">'.esc(parse_url($url,PHP_URL_HOST)).'</bdi></div>'.
        '<h2 id="ax-sponsor-title"><bdi>'.esc($o["$key-sponsor"]).'</bdi></h2>'.
        ($message!==''?'<p dir="auto">'.esc($message).'</p>':'').'</div>'.
        '<a class="btn soft" rel="sponsored nofollow noopener noreferrer" referrerpolicy="no-referrer" href="'.esc($url).'">'.
        '<bdi>'.($button!==''?esc($button):cxHtml('Visit')).'</bdi> <span aria-hidden="true">↗</span></a></section>';
};

return [
    'home.top'=>static fn(AddonContext $ctx,array $data): string=>$render($ctx,'home',0),
    'board.top'=>static fn(AddonContext $ctx,array $data): string=>$render($ctx,'board',(int)($data['board']['id']??0)),
    // Staff can also visit hidden discussions. Never place a sponsor there.
    'topic.top'=>static fn(AddonContext $ctx,array $data): string=>($data['topic']['hidden']??1)
        ?'':$render($ctx,'topic',(int)($data['topic']['board']??0)),
];
