<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/ThemePalette.php';

function paletteTests(string $dir): void {
    $before=$_POST;
    $controls=static function(array $colors): string {
        ob_start();
        try {paletteControls($colors);return ob_get_contents();}
        finally {ob_end_clean();}
    };
    $save=static function(array $colors): array {
        $_POST=['palette_enabled'=>'1','palette'=>$colors];
        return readPalette();
    };
    try {
        $presets=palettePresets();
        $iris=$presets['Iris'];
        check(paletteCss([])==='','no change to the original layout without a custom palette');
        $_POST=['palette'=>$iris];
        check(readPalette()===[],'unchecked form restores layout defaults');
        $_POST=['palette_enabled'=>'yes','palette'=>$iris];
        rejects(fn()=>readPalette(),'Invalid custom palette');
        $_POST=['palette_enabled'=>'1','palette'=>'invalid'];
        rejects(fn()=>readPalette(),'Invalid custom palette');
        $empty=$controls([]);
        check(str_contains($empty,'data-palette-enable>') && !str_contains($empty,'data-palette-enable checked'),'palette controls opt in');
        check(substr_count($empty,'type="color"')===10 && substr_count($empty,'data-palette-mode=')===2,'pickers for both appearances');
        check(preg_match_all('/<input type="color"[^>]* hidden>/', $empty)===10 && substr_count($empty,'data-color=')===10,'each swatch starts with one editable hex field until native color support is detected');
        check(substr_count($empty,'data-palette-preset=')===count($presets),'all starters are presented');
        check(!preg_match('/<(script|style|form)\b|\s(?:style|on\w+)=/i',$empty),'no inline styles, scripts, handlers or nested forms');
        check(abs(paletteContrast('#ffffff','#000000')-21)<1e-8,'contrast of black and white');
        check(abs(paletteContrast('#9154aa','#9154aa')-1)<1e-8,'matching color contrast');

        foreach ($presets as $name=>$starter) {
            $color=$save($starter);
            check($color===$starter,$name.' round trip');
            $css=paletteCss($color);
            check(!preg_match('/(?:url\s*\(|@import|<|>style)/i',$css),$name.' has no remote resources');
            foreach (['light','dark'] as $mode) {
                check(str_contains($css,'[data-theme='.$mode.']{--base:'.$color[$mode]['base']),$name.' '.$mode.' root');
                $surfaces=paletteSurfaces($color[$mode]);
                foreach ($surfaces as $key=>$value) {
                    check((bool)preg_match('/^#[a-f0-9]{6}$/D',$value) && str_contains($css,'--'.$key.':'.$value.';'),$name.' '.$mode.' emits only canonical color '.$key);
                }
                foreach (['ink','accent','dim'] as $fg) {
                    foreach (['base','paper','shade','soft'] as $bg) {
                        check(paletteContrast($surfaces[$fg],$surfaces[$bg])>=4.5,$name.' '.$mode.' readable '.$fg.' on '.$bg);
                    }
                }
                foreach (['button','button-hover'] as $bg) {
                    check(paletteContrast($surfaces['button-ink'],$surfaces[$bg])>=4.5,$name.' '.$mode.' button readability');
                }
            }
        }
        $custom=$iris+['font'=>'serif','density'=>'compact','width'=>'1060','radius'=>'0'];
        $custom['dark']['button']='#AFAFAF';
        $saved=$save($custom);
        check($saved['radius']===0 && $saved['width']===1060 && $saved['dark']['button']==='#afafaf','zero radius, minimum width, normalized color');
        $css=paletteCss(json_decode(json_encode($saved),true));
        check(str_contains($css,'border-radius:0px') && str_contains($css,'1060px') && str_contains($css,'font-family:Georgia') && str_contains($css,'padding-block:11px'),'layout overrides survive JSON storage');
        $markup=$controls($saved);
        check(str_contains($markup,'data-palette-enable checked') && str_contains($markup,'value="serif" selected') && str_contains($markup,'value="compact" selected'),'saved choices are editable');
        $saved=$save(['radius'=>'24','width'=>'1920','density'=>'relaxed']+$custom);
        check(str_contains(paletteCss($saved),'1920px') && str_contains(paletteCss($saved),'border-radius:24px'),'maximum dimensions');
        check($save($iris+['radius'=>'','width'=>'','font'=>'default','density'=>'default'])===$iris,'optional defaults stay unset');
        check($save($iris+['unexpected'=>'extra'])===$iris,'ignore unrecognized options');
        $shapes=['font_size'=>'18','line_height'=>'160','button_radius'=>'30','avatar_radius'=>'0'];
        $resized=$save($iris+$shapes);
        $rules=paletteCss($resized);
        foreach (['font-size:1.125rem','line-height:1.6','border-radius:30px','border-radius:0%'] as $rule)
            check(str_contains($rules,$rule),'theme rule '.$rule);
        foreach ($shapes as $name=>$size) {
            [$lo,$hi]=PALETTE_DIMENSIONS[$name];
            foreach ([$lo,$hi] as $end) check($save($iris+[$name=>(string)$end])[$name]===$end,'accept theme setting boundary');
            foreach ([$lo-1,$hi+1,'1px','0;background:red',[]] as $value)
                check(paletteCss($iris+[$name=>$value])==='','invalid theme dimension refused');
        }
        foreach (['font'=>['fantasy',['system']],'density'=>['tall',false],'radius'=>[-1,25,'6px','2.5'],'width'=>['1059',1921,'100%','0',[]]] as $key=>$bad) {
            foreach ($bad as $value) {
                $input=[$key=>$value]+$iris;
                rejects(fn()=>$save($input),$key);
                check(paletteCss($input)==='','malformed '.$key.' falls back to the layout');
            }
        }
        rejects(fn()=>$save(['light'=>$iris['light']]),'dark palette');
        foreach (['#fff','rgb(1,2,3)','#fff000ff','#zzzzzz',"#fefefe\n",'#ff0000;','transparent',null,[]] as $invalid) {
            $bad=$iris;
            $bad['dark']['paper']=$invalid;
            rejects(fn()=>$save($bad),'six-digit hex');
            check(paletteCss($bad)==='' && $controls($bad)===$empty,'invalid stored color cannot affect the stylesheet or admin form');
        }
        foreach (['light','dark'] as $mode) {
            foreach (['accent','ink'] as $key) {
                foreach (['base','paper'] as $background) {
                    $bad=$iris;
                    $bad[$mode][$background]=$bad[$mode][$key];
                    rejects(fn()=>$save($bad),'contrast');
                }
            }
        }
        $threshold=$iris;
        $threshold['light']['base']=$threshold['light']['paper']='#ffffff';
        $threshold['light']['ink']=$threshold['light']['accent']='#777777';
        rejects(fn()=>$save($threshold),'contrast');
        $threshold['light']['ink']=$threshold['light']['accent']='#767676';
        $derived=paletteSurfaces($save($threshold)['light']);
        check(paletteContrast($derived['dim'],$derived['soft'])>=4.5,'edge-case colors retain readable secondary text');
        echo "Theme palette checks passed.\n";
    } finally {
        $_POST=$before;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    paletteTests(sys_get_temp_dir());
    echo "PASS $checks assertions.\n";
}
