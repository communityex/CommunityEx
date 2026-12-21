<?php
declare(strict_types=1);

// Keep the saved syntax independent of which buttons are currently displayed.
// The core parser owns the markup, limits, escaping and code-block handling.
return [
    'editor.formats'=>static function(AddonContext $ctx): string {
        $options=$ctx->options;
        $items=[];
        foreach (['spoiler','mark','kbd','sup','sub','small'] as $type)
            $items[$type]=['type'=>$type,'label'=>$ctx->text($type),'button'=>false];
        $basic=['b'=>'strong','i'=>'em','u'=>'u','s'=>'del'];
        $tag=strtolower(trim($options['alias']));
        if ($options['style']!=='disabled' && preg_match('/^[a-z][a-z0-9]{0,19}$/D',$tag)
            && !isset($basic[$tag]) && !isset($items[$tag])) {
            $items[$tag]=['type'=>$options['style'],'label'=>$options['caption'],'button'=>false];
        }
        $buttons=[];
        foreach (preg_split('/[\s,]+/',strtolower($options['order'])) as $name) {
            if ($name==='custom') $name=$tag;
            if (isset($items[$name])) $buttons[$name]=['button'=>true]+$items[$name];
        }
        if ($options['basic']==='on') foreach ($basic as $key=>$type)
            $items[$key]=['type'=>$type,'label'=>$type,'button'=>false];
        return json_encode($buttons+$items,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    }
];
