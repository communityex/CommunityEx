<?php
declare(strict_types=1);

const PALETTE_SWATCHES=['base'=>'Page','paper'=>'Cards','ink'=>'Text','accent'=>'Links','button'=>'Buttons'];
const PALETTE_FONTS=[
    'default'=>['Layout default',''],
    'system'=>['System sans','system-ui,sans-serif'],
    'humanist'=>['Humanist','"Trebuchet MS","Segoe UI",sans-serif'],
    'serif'=>['Book serif','Georgia,Cambria,serif'],
    'rounded'=>['Rounded','ui-rounded,"Arial Rounded MT Bold",system-ui,sans-serif']
];
const PALETTE_DENSITY=['default'=>'Layout default','compact'=>'Compact','relaxed'=>'Relaxed'];
const PALETTE_DIMENSIONS=[
    'radius'=>[0,24,'pixels'],'width'=>[1060,1920,'pixels'],
    'font_size'=>[14,20,'pixels'],'line_height'=>[130,190,'percent'],
    'button_radius'=>[0,30,'pixels'],'avatar_radius'=>[0,50,'percent']
];

function palettePresets(): array {
    $choices=[
        'Iris'=>['#f4f6fb #ffffff #1a223b #5049d9 #5149dc','#101423 #1b2135 #f4f5ff #b3acff #b3acff'],
        'Harbor'=>['#edf6f5 #ffffff #123337 #006865 #007671','#091d22 #102b30 #ecfbff #7ce3d4 #6adacb'],
        'Terracotta'=>['#faf3ec #fffdf9 #3d2924 #9c371b #a63a21','#251b19 #332421 #fff4e8 #ffb38c #ffc197'],
        'Nightfall'=>['#eff5f4 #ffffff #122e31 #0c6759 #9cebd6','#0b1216 #121e22 #ecf5f3 #7fe0cd #9cebd6']
    ];
    $presets=[];
    foreach ($choices as $name=>$pair) {
        foreach (['light','dark'] as $i=>$mode) {
            $presets[$name][$mode]=array_combine(array_keys(PALETTE_SWATCHES),explode(' ',$pair[$i]));
        }
    }
    return $presets;
}

// The same linear sRGB calculation drives the preview and the server-side check.
function paletteContrast(string $a,string $b): float {
    $luminance=static function(string $hex): float {
        $sum=0;
        foreach ([.2126,.7152,.0722] as $i=>$weight) {
            $v=hexdec(substr($hex,1+$i*2,2))/255;
            $sum+=$weight*($v<=.04045?$v/12.92:(($v+.055)/1.055)**2.4);
        }
        return $sum;
    };
    $x=$luminance($a);
    $y=$luminance($b);
    return (max($x,$y)+.05)/(min($x,$y)+.05);
}

function checkedPalette(array $input): array {
    $result=[];
    foreach (['light','dark'] as $mode) {
        $name=ucfirst($mode);
        ensure(is_array($input[$mode]??null),"Complete the $mode palette.");
        foreach (PALETTE_SWATCHES as $key=>$label) {
            $value=$input[$mode][$key]??null;
            ensure(is_string($value) && preg_match('/^#[a-f0-9]{6}$/iD',$value),"$name mode needs a six-digit hex color for ".strtolower($label).'.');
            $result[$mode][$key]=strtolower($value);
        }
        $colors=$result[$mode];
        foreach (['ink','accent'] as $key) {
            foreach (['base','paper'] as $bg) {
                ensure(paletteContrast($colors[$key],$colors[$bg])>=4.5,
                    "$name mode needs at least 4.5:1 contrast between ".strtolower(PALETTE_SWATCHES[$key]).' and '.strtolower(PALETTE_SWATCHES[$bg]).'.');
            }
        }
    }
    foreach (['font'=>PALETTE_FONTS,'density'=>PALETTE_DENSITY] as $key=>$options) {
        $value=$input[$key]??'default';
        ensure(is_string($value) && isset($options[$value]),'Choose a listed '.$key.'.');
        if ($value!=='default') $result[$key]=$value;
    }
    foreach (PALETTE_DIMENSIONS as $key=>[$min,$max,$unit]) {
        $value=$input[$key]??'';
        if ($value==='') continue;
        ensure((is_int($value) || is_string($value)) && preg_match('/^(?:0|[1-9][0-9]{0,3})$/D',(string)$value)
            && $value>=$min && $value<=$max,'Choose a '.str_replace('_',' ',$key)." from $min to $max $unit.");
        $result[$key]=(int)$value;
    }
    return $result;
}

function readPalette(): array {
    if (!isset($_POST['palette_enabled'])) return [];
    ensure($_POST['palette_enabled']==='1' && is_array($_POST['palette']??null),'Invalid custom palette.');
    return checkedPalette($_POST['palette']);
}

// Discard unrecognized fields and fall back to the built-in layout if a stored
// palette is incomplete. No submitted selectors, declarations or font URLs.
function paletteOrDefault(array $stored): array {
    if (!$stored) return [];
    try { return checkedPalette($stored); }
    catch (Problem) { return []; }
}

function paletteMix(string $a,string $b,int $percent): string {
    $out='#';
    foreach ([1,3,5] as $offset) {
        $x=hexdec(substr($a,$offset,2));$y=hexdec(substr($b,$offset,2));
        $out.=sprintf('%02x',(int)round(($x*(100-$percent)+$y*$percent)/100));
    }
    return $out;
}

function paletteSurfaces(array $c): array {
    // Keep secondary text readable even if an administrator chose colors right
    // at the contrast threshold. A tint may safely fall back to the card color.
    foreach (['shade'=>['ink',3],'soft'=>['accent',9]] as $key=>[$color,$amount]) {
        do {
            $tint=paletteMix($c['paper'],$c[$color],$amount--);
        } while ($amount>=0 && min(paletteContrast($c['ink'],$tint),paletteContrast($c['accent'],$tint))<4.5);
        $c[$key]=$tint;
    }
    for ($amount=68;$amount<=100;$amount+=2) {
        $c['dim']=paletteMix($c['paper'],$c['ink'],$amount);
        $legible=true;
        foreach (['paper','base','shade','soft'] as $key) {
            if (paletteContrast($c['dim'],$c[$key])<4.5) $legible=false;
        }
        if ($legible) break;
    }
    $c['line']=paletteMix($c['paper'],$c['ink'],15);
    $darkText=paletteContrast('#000000',$c['button'])>paletteContrast('#ffffff',$c['button']);
    $c['button-ink']=$darkText?'#000000':'#ffffff';
    $c['button-hover']=paletteMix($c['button'],$darkText?'#ffffff':'#000000',10);
    return $c;
}

function paletteCss(array $palette): string {
    $palette=paletteOrDefault($palette);
    if (!$palette) return '';
    $css='';
    foreach (['light','dark'] as $mode) {
        $css.=":root[data-layout][data-theme=$mode]{";
        foreach (paletteSurfaces($palette[$mode]) as $key=>$value) $css.='--'.$key.':'.$value.';';
        $css.="}\n";
    }
    $css.=<<<'CSS'
:root[data-theme] .primary{background:var(--button);color:var(--button-ink);border-color:transparent}
:root[data-theme] .primary:hover{background:var(--button-hover);color:var(--button-ink)}
:root[data-theme] :focus-visible{outline-color:var(--accent)}
:root[data-theme] :is(header,.sectiontitle){background:var(--shade);color:var(--ink);border-color:var(--line)}
:root[data-theme] header :is(.brand small,.glyph,.theme,.tabs>a,.drop summary){color:var(--ink)}
:root[data-theme] header .tabs :is(a:hover,a[aria-current],.drop[open] summary,.drop summary:hover){color:var(--accent);background:var(--soft)}
:root[data-theme] .boardrow .tile{background:var(--soft);color:var(--accent);border-color:var(--line)}
:root[data-theme] .composer{--compose-accent:var(--accent)}
CSS;
    if (isset($palette['font'])) $css.="\nbody{font-family:".PALETTE_FONTS[$palette['font']][1].'}';
    if (isset($palette['radius'])) {
        $radius=$palette['radius'];
        $control=min($radius,12);
        $css.="\n:root[data-theme] :is(.card,.hero,.compose-box){border-radius:{$radius}px}";
        $css.="\n:root[data-theme] :is(.btn,button,.search,input,select,textarea){border-radius:{$control}px}";
    }
    // Use relative type so the reader's browser font preferences still apply.
    if (isset($palette['font_size'])) {
        $size=$palette['font_size']/16;
        $css.="\n:root[data-theme] :is(body,.body){font-size:{$size}rem}";
    }
    if (isset($palette['line_height'])) {
        $height=$palette['line_height']/100;
        $css.="\n:root[data-theme] :is(body,.body){line-height:{$height}}";
    }
    if (isset($palette['button_radius'])) {
        $css.="\n:root[data-theme] :is(.btn,button){border-radius:{$palette['button_radius']}px}";
    }
    if (isset($palette['avatar_radius'])) {
        $css.="\n:root[data-theme] .avatar{border-radius:{$palette['avatar_radius']}%}";
    }
    if (isset($palette['width'])) {
        $width=$palette['width'];
        $css.="\n@media(min-width:1111px){:root[data-theme] .wrap{width:min(92%,{$width}px)}:root[data-layout=midnight] .wrap{width:min(94%,{$width}px)}}";
    }
    if (isset($palette['density'])) {
        $space=$palette['density']==='compact'?11:24;
        $css.="\n@media(min-width:621px){:root[data-theme] :is(.boardrow,.sectiontitle,.line){padding-block:{$space}px}}";
    }
    return $css."\n";
}

function paletteControls(array $palette): void {
    $saved=paletteOrDefault($palette);
    $presets=palettePresets();
    $values=$saved?:$presets['Iris'];
    $dimensions=[
        'font_size'=>'Font size','line_height'=>'Line height',
        'radius'=>'Card corners','width'=>'Max width',
        'button_radius'=>'Button corners','avatar_radius'=>'Avatar corners',
    ];
    ?><section class="palette-editor card" data-palette-editor>
    <div class="palette-heading">
        <div><h2>Colors &amp; typography</h2>
        <small>Customize both modes or leave this off to keep the layout’s original styling.</small></div>
        <label class="check"><input type="checkbox" name="palette_enabled" value="1" data-palette-enable<?=$saved?' checked':''?>> Customize</label>
    </div>
    <fieldset class="palette-body"><legend>Custom appearance</legend>
        <div class="palette-tools" hidden>
            <div class="palette-presets" role="group" aria-label="Color presets">
                <?php foreach ($presets as $name=>$pair):
                    $colors=implode(',',array_merge(array_values($pair['light']),array_values($pair['dark'])));
                    ?><button type="button" class="soft" data-palette-preset="<?=$colors?>">
                    <svg aria-hidden="true" width="28" height="16" viewBox="0 0 28 16">
                    <?php foreach ([$pair['dark']['paper'],$pair['light']['accent'],$pair['dark']['button']] as $i=>$color):?>
                        <circle cx="<?=7+$i*7?>" cy="8" r="6" fill="<?=$color?>"/>
                    <?php endforeach;?></svg><?=$name?></button><?php endforeach;?>
            </div>
            <div class="palette-history" role="group" aria-label="Customization history">
                <button type="button" class="soft" data-palette-undo disabled><span aria-hidden="true">↶</span>Undo</button>
                <button type="button" class="soft" data-palette-redo disabled><span aria-hidden="true">↷</span>Redo</button>
                <button type="button" class="plain" data-palette-reset>Restore saved</button>
            </div>
        </div>
        <div class="palette-columns">
            <div class="palette-stage" hidden>
                <div class="palette-stage-head">
                    <strong>Live preview</strong>
                    <span role="status" data-palette-status></span>
                </div>
                <div class="palette-switches">
                    <div role="group" aria-label="Sample page">
                        <button type="button" data-preview-view="forum">Forums</button>
                        <button type="button" data-preview-view="topic">Topic</button>
                    </div>
                    <div role="group" aria-label="Preview colors">
                        <button type="button" data-preview-mode="light">Light</button>
                        <button type="button" data-preview-mode="dark">Dark</button>
                    </div>
                    <div role="group" aria-label="Preview size">
                        <button type="button" data-preview-device="desktop">Desktop</button>
                        <button type="button" data-preview-device="mobile">Mobile</button>
                    </div>
                </div>
                <div class="palette-canvas">
                    <div class="palette-empty" hidden>Complete the six-digit colors to see this mode.</div>
                    <div class="palette-sample" data-palette-preview data-mode="light" data-view="forum" data-device="desktop" aria-hidden="true">
                        <div class="palette-mast">
                            <span class="palette-mark">
                                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M3 6a3 3 0 0 1 3-3h12a3 3 0 0 1 3 3v9a3 3 0 0 1-3 3H9l-5 3v-4a3 3 0 0 1-1-2zM7 9h10M7 13h7"/>
                                </svg>
                            </span>
                            <strong data-sample-title>CommunityEx</strong>
                            <span class="palette-person">JL</span>
                        </div>
                        <div class="palette-content" data-sample-view="forum">
                            <div class="palette-sample-title">Forums <span class="palette-action">+ Start topic</span></div>
                            <div class="palette-sample-card">
                                <div class="palette-category">Community</div>
                                <div class="palette-row">
                                    <span class="palette-person">AM</span>
                                    <div><b>Introductions</b><span class="palette-meta">Welcome to the community</span></div>
                                    <span class="palette-stat">12 topics</span>
                                </div>
                                <div class="palette-row">
                                    <span class="palette-person">RS</span>
                                    <div><b>Projects</b><span class="palette-meta">Share your latest work</span></div>
                                    <span class="palette-stat">48 topics</span>
                                </div>
                            </div>
                        </div>
                        <div class="palette-content" data-sample-view="topic" hidden>
                            <div class="palette-sample-title">Introductions <span class="palette-action">Reply</span></div>
                            <div class="palette-sample-card">
                                <div class="palette-row">
                                    <span class="palette-person">AM</span>
                                    <div><b>Alex Morgan</b><span class="palette-meta">Today, 10:42</span></div>
                                </div>
                                <div class="palette-copy"><strong>Welcome to the community</strong>
                                    <div>Tell us a little about yourself and what you’re working on. You can also share a photo in <b>Projects</b>.</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <small>Sample layout. Save the theme to preview the full site with your latest artwork.</small>
            </div>
            <div class="palette-inspector">
                <div class="palette-modes">
                    <?php foreach (['light','dark'] as $mode):?>
                    <fieldset class="palette-mode" data-palette-mode="<?=$mode?>">
                        <legend><?=ucfirst($mode)?> mode</legend>
                        <div class="palette-fields">
                        <?php foreach (PALETTE_SWATCHES as $key=>$title):
                            $color=$values[$mode][$key];
                            $id='palette-'.$mode.'-'.$key;
                            ?><div class="palette-swatch">
                                <label for="<?=$id?>"><?=$title?></label>
                                <div><input type="color" value="<?=$color?>" aria-label="Pick <?=$mode?> <?=strtolower($title)?> color" hidden>
                                <input id="<?=$id?>" name="palette[<?=$mode?>][<?=$key?>]" value="<?=$color?>" data-color="<?=$key?>" type="text" spellcheck="false" autocomplete="off" pattern="#[0-9a-fA-F]{6}" maxlength="7" required></div>
                            </div>
                        <?php endforeach;?></div>
                        <output class="palette-report" aria-live="polite" hidden></output>
                    </fieldset>
                    <?php endforeach;?>
                </div>
                <small>Use six-digit hex colors. Text and links need 4.5:1 contrast on page and card backgrounds. Button text adjusts automatically.</small>
                <fieldset class="palette-mode"><legend>Type &amp; layout</legend>
                    <div class="palette-details">
                        <label>Typeface<select name="palette[font]" data-palette-font>
                        <?php foreach (PALETTE_FONTS as $name=>[$label]):?>
                            <option value="<?=$name?>"<?=($values['font']??'default')===$name?' selected':''?>><?=$label?></option>
                        <?php endforeach;?></select></label>
                        <label>Row spacing<select name="palette[density]" data-palette-density>
                        <?php foreach (PALETTE_DENSITY as $name=>$label):?>
                            <option value="<?=$name?>"<?=($values['density']??'default')===$name?' selected':''?>><?=$label?></option>
                        <?php endforeach;?></select></label>
                        <?php foreach ($dimensions as $key=>$label):
                            [$min,$max,$units]=PALETTE_DIMENSIONS[$key];
                            $unit=$units==='pixels'?'px':'%'; ?>
                        <div class="palette-dimension" data-dimension="<?=$key?>">
                            <label><?=$label?> (<?=$unit?>)<input type="number" name="palette[<?=$key?>]" data-palette-<?=str_replace('_','-',$key)?> min="<?=$min?>" max="<?=$max?>" value="<?=$values[$key]??''?>" placeholder="Default" aria-describedby="range-<?=$key?>"></label>
                            <div hidden><input type="range" min="<?=$min?>" max="<?=$max?>" aria-label="Adjust <?=strtolower($label)?> in <?=$units?>"></div>
                            <small id="range-<?=$key?>"><?=$min?>–<?=$max?><?=$unit?></small>
                        </div>
                        <?php endforeach;?>
                    </div>
                </fieldset>
                <small>Clear a number to use the layout default.</small>
            </div>
        </div>
    </fieldset>
    </section><?php
}
