<?php
declare(strict_types=1);

return ['post.footer'=>static function(AddonContext $ctx,array $data): string {
    $p=$data['post'];
    if ($p['hidden']) return '';
    // Approximate words, including individual characters in unspaced text.
    $text=preg_replace('~https?://\S+|[*_#\x60\~\[\]()]~u',' ',$p['body']);
    $words=preg_match_all('/[\p{Han}\p{Hiragana}\p{Katakana}]|(?:(?![\p{Han}\p{Hiragana}\p{Katakana}])[\p{L}\p{M}\p{N}])+/u',$text);
    if ($words<(int)$ctx->options['minimum']) return '';
    $detail=$ctx->options['detail']==='words'?' · '.number_format($words).' '.($words===1?'word':'words'):'';
    return '<div class="muted ax-reading">'.icon('book',15).' '.ceil($words/(int)$ctx->options['speed']).' min read'.$detail.'</div>';
}];
