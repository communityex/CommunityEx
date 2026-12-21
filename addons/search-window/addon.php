<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/SearchIndex.php';

return [
    'admin.dashboard'=>static function(AddonContext $ctx): string {
        global $admin,$db;
        if (!$admin || !$ctx->member) return '';
        $html='<section class="card pad ax-window"><h2>'.icon('search',18).' Search window</h2>';
        if (!method_exists(SearchIndex::class,'refresh'))
            return $html.'<p>Update CommunityEx to a version that supports search windows.</p></section>';
        $html.='<p>'.esc(SearchIndex::status()).'</p>';
        if (SearchIndex::supported($db)) {
            $days=(int)$ctx->options['days'];
            $html.='<div class="ax-head"><span>Configured window</span><strong class="ax-total">'.$days.($days===1?' day':' days').'</strong></div>'.
                '<details class="ax-config"><summary>Apply or change the index</summary>'.
                '<p>A shorter window saves space. Searches of older posts can take longer.</p>'.
                '<p>Back up first. Rebuilding can delay writes, so run this during quiet hours.</p><code>php console.php search-index refresh</code>'.
                '<p>Schedule this command daily to advance the window.</p><code>php console.php addon-tasks</code>'.
                '<p>Pausing keeps the current window. To restore the full index, run</p><code>php console.php search-index build</code></details>';
        }
        return $html.'</section>';
    },
    'task.advance'=>static function(AddonContext $ctx): void {
        global $db;
        if (method_exists(SearchIndex::class,'refresh') && SearchIndex::supported($db)) SearchIndex::refresh(true);
    }
];
