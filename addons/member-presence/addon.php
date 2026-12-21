<?php
declare(strict_types=1);

// The avatar renderer already checked activity visibility. Never look up a
// person here. An unknown page has no placement, even if all options are on.
return [
    'avatar.status'=>static function(AddonContext $ctx,array $data): string {
        $area=match ($data['route']??null) {
            'topic'=>'topics',
            'members'=>'directory',
            'home','board','search','activity','saved','following'=>'lists',
            default=>null,
        };
        $o=$ctx->options;
        if ($area===null || $o[$area]!=='show') return '';
        $label=esc($ctx->text($o['label']));
        return '<span class="ax-presence ax-presence-'.esc($o['color']).' ax-presence-'.esc($o['shape']).
            '" role="img" aria-label="'.$label.'" title="'.$label.'"></span>';
    }
];
