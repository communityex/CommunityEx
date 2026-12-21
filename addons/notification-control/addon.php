<?php
declare(strict_types=1);

// Notification email has its own verification and consent flow. This form
// changes only the three indicators shown inside the forum.
$keys=['topics'=>'reply','boards'=>'chat','messages'=>'mail'];
return [
    'member.settings'=>static function(AddonContext $ctx) use ($keys): string {
        if (!$ctx->member || !class_exists(NotificationControl::class)) return '';
        $prefs=NotificationControl::preferences($ctx->member);
        $labels=['topics'=>cxHtml('Replies to topics I follow'),'boards'=>cxHtml('New topics in forums I follow'),
            'messages'=>esc($ctx->text('messages'))];
        $html='<section id="addon-notification-control" class="card pad ax-notify" aria-labelledby="ax-notify-title">'.
            '<h2 id="ax-notify-title">'.icon('bell',20).' '.esc($ctx->text('title')).'</h2>';
        $editable=false;
        $rows='';
        foreach ($keys as $key=>$symbol) {
            $policy=$ctx->options[$key];
            $label='<span class="ax-notify-symbol">'.icon($symbol,17).'</span><span>'.$labels[$key].'</span>';
            if ($policy==='choice') {
                $editable=true;
                $rows.='<label>'.$label.'<input type="checkbox" name="notify_'.$key.'" value="1"'.
                    ($prefs[$key]?' checked':'').'></label>';
            } else {
                $rows.='<div>'.$label.'<strong class="ax-notify-status'.($policy==='on'?' is-on':'').'">'.
                    esc($ctx->text($policy==='on'?'locked-on':'locked-off')).'</strong></div>';
            }
        }
        $list='<div class="ax-notify-items">'.$rows.'</div>';
        if ($editable) $list='<p>'.esc($ctx->text('intro')).'</p>'.$ctx->formStart('save',0,'ax-notify-form').$list.
            '<button class="primary">'.esc($ctx->text('save')).'</button></form>';
        return $html.$list.'</section>';
    },
    'action.save'=>static function(AddonContext $ctx,array $data) use ($keys): void {
        ensure($ctx->member>0 && ($data['target']??null)===0 && class_exists(NotificationControl::class),
            'Sign in to change your own notifications.',403);
        $name='am:notification-control:'.$ctx->member;
        $prior=json_decode(setting($name),true,4);
        $next=[];
        $editable=false;
        foreach ($keys as $key=>$_) {
            $input='notify_'.$key;
            $present=array_key_exists($input,$_POST);
            if ($ctx->options[$key]!=='choice') {
                // Keep a previously chosen value dormant while policy is locked.
                ensure(!$present,'An administrator controls this notification.',403);
                if (is_bool($prior[$key]??null)) $next[$key]=$prior[$key];
                continue;
            }
            $editable=true;
            ensure(!$present || $_POST[$input]==='1','Invalid notification choice.');
            $next[$key]=$present;
        }
        ensure($editable,'An administrator controls these notifications.',403);
        configure($name,json_encode($next,JSON_THROW_ON_ERROR));
        $_SESSION['notice']=$ctx->text('saved');
    }
];
