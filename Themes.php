<?php
declare(strict_types=1);
require_once __DIR__.'/ThemePalette.php';

// Keep binary artwork out of ordinary page reads. An enabled theme may be
// selected by anyone. A private work in progress is for administrators only.
function themeRecord(int $id,bool $editing=false): array {
    global $admin;
    $theme=one('SELECT * FROM themes WHERE id=?'.($admin?'':' AND enabled=1'),[$id]);
    ensure($theme && (!$editing || $admin),'Theme unavailable.',404);
    $theme['palette']=json_decode($theme['palette'],true,12,JSON_THROW_ON_ERROR);
    $theme['values']=array_column(rows("SELECT name,value FROM theme_fields WHERE theme=? AND name NOT IN ('art_logo','art_banner')",[$id]),'value','name');
    return $theme;
}
function themeChoice(): int {
    global $me;
    return $me?(int)value('SELECT theme FROM theme_choices WHERE user=?',[$me['id']]):(int)($_SESSION['choice']??0);
}
function currentTheme(): array {
    global $admin;
    static $resolved;
    if (isset($resolved)) return $resolved;
    if ($admin && ($id=(int)param('preview_theme'))) return $resolved=themeRecord($id,true);
    $id=themeChoice();
    if (!$id || !value('SELECT enabled FROM themes WHERE id=?',[$id])) $id=(int)setting('default_theme','1');
    return $resolved=themeRecord($id);
}
function themeValue(string $key,string $fallback=''): string {
    return currentTheme()['values'][$key]??$fallback;
}
function pickTheme(): string {
    global $me;
    $id=filter_var(field('choice',12),FILTER_VALIDATE_INT);
    ensure($id===0 || ($id>0 && value('SELECT 1 FROM themes WHERE enabled=1 AND id=?',[$id])),'Choose an available theme.');
    if ($me) {
        query('DELETE FROM theme_choices WHERE user=?',[$me['id']]);
        if ($id) add('theme_choices',['theme'=>$id,'user'=>$me['id']]);
    } else $_SESSION['choice']=$id;
    $back=$_POST['back']??[];
    $dest=class_exists(UiLanguage::class,false) && is_array($back)?UiLanguage::route($back):[];
    return $dest?'?'.http_build_query($dest,'','&',PHP_QUERY_RFC3986):'';
}
function themePicker(): void {
    $choices=rows('SELECT id,name FROM themes WHERE enabled=1 ORDER BY name');
    if (count($choices)<2) return;
    $list=array_column($choices,'name','id');
    $default=(int)setting('default_theme');
    echo form('theme-pick',0,'row theme-picker').'<label>'.cxHtml('Theme').'<select name="choice">'.options([0=>cxText('Site default').' · '.($list[$default]??'')]+$list,themeChoice()).'</select></label>';
    if (class_exists(UiLanguage::class,false)) foreach (UiLanguage::route($_GET) as $key=>$value)
        echo '<input type="hidden" name="back['.$key.']" value="'.esc($value).'">';
    echo '<button class="soft">'.cxHtml('Apply').'</button></form>';
}
function themeHead(string $route): void {
    $theme=currentTheme();
    if ($theme['palette']) echo '<link rel="stylesheet" href="?p=theme-css&amp;id='.$theme['id'].'&amp;v='.$theme['revision'].'">';
    if ($route==='appearance') echo '<link rel="stylesheet" href="theme-studio.css?v=5"><script src="theme-studio.js?v=4" defer></script>';
}
function themeStylesheet(int $id): never {
    session_write_close();
    $theme=themeRecord($id);
    header('Content-Type: text/css; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo paletteCss($theme['palette']);
    exit;
}
function themePreviewNotice(): void {
    global $admin;
    if (!$admin || !(int)param('preview_theme')) return;
    $t=currentTheme();
    echo '<div class="notice row theme-preview-notice"><strong class="grow">Previewing '.esc($t['name']).'</strong><a class="btn soft" href="?p=appearance&amp;id='.$t['id'].'">Edit theme</a><a class="btn soft" href="./">Exit preview</a></div>';
}
function themeName(int $id=0): string {
    $name=field('theme_name',60);
    ensure(!preg_match('/[\x00-\x1f\x7f]/',$name) && !value('SELECT 1 FROM themes WHERE id<>? AND name=?',[$id,$name]),'Choose a unique theme name.');
    return $name;
}
// Keep the active snapshot compatible with existing site settings and tools.
// All editable keys come from the application, never arbitrary form field names.
function syncDefaultTheme(int $id): void {
    configure('default_theme',(string)$id);
    $fields=array_column(rows('SELECT name,value FROM theme_fields WHERE theme=?',[$id]),'value','name');
    foreach (['layout','strapline','eyebrow','support','support_page_url','support_url','annual_url','product','product_url','second','second_url','third','third_url','art_logo','art_logo_key','art_banner','art_banner_key'] as $key) {
        configure($key,$fields[$key]??'');
    }
}
function themeAdmin(string $action,int $id): string {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $default=(int)setting('default_theme');
    $record=themeRecord($id?:$default,true);
    $legacy=$action==='appearance' && !$id && !isset($_POST['revision']);
    $id=$record['id'];
    if (!$legacy) ensure((int)field('revision',12)===$record['revision'],'Theme was changed. Reload before saving.',409);
    if ($action==='theme-copy') {
        ensure(value('SELECT count(*) FROM themes')<50,'The theme library is full.');
        $copy=add('themes',['name'=>themeName(),'palette'=>json_encode($record['palette'],JSON_THROW_ON_ERROR)]);
        query('INSERT INTO theme_fields(theme,name,value) SELECT ?,name,value FROM theme_fields WHERE theme=?',[$copy,$id]);
        $id=$copy;
        $feedback='Private copy created. Edit and preview it before making it available.';
    } elseif ($action==='theme-default') {
        query('UPDATE themes SET enabled=1,revision=revision+1 WHERE id=?',[$id]);
        syncDefaultTheme($id);
        query('DELETE FROM theme_choices WHERE user=?',[member()]);
        $feedback='Site default changed. Other members keep their personal selections.';
    } elseif ($action==='theme-toggle') {
        ensure($id!==$default,'Select another default first.');
        query('UPDATE themes SET enabled=1-enabled,revision=revision+1 WHERE id=?',[$id]);
        if ($record['enabled']) query('DELETE FROM theme_choices WHERE theme=?',[$id]);
        $feedback=$record['enabled']?'Theme hidden. Members using it now see the site default.':'Theme available for selection.';
    } elseif ($action==='appearance') {
        $name=$legacy?$record['name']:themeName($id);
        $palette=$legacy?$record['palette']:readPalette();
        saveAppearance($id);
        query('UPDATE themes SET name=?,palette=?,revision=revision+1 WHERE id=?',[$name,json_encode($palette,JSON_THROW_ON_ERROR),$id]);
        if ($id===$default) syncDefaultTheme($id);
        $feedback='Theme saved.';
    } else throw new Problem('Unknown theme action.');
    audit(member(),"$action theme #$id");
    $_SESSION['notice']=$feedback;
    return '?p=appearance&id='.$id;
}
function themeForm(string $action,array $r,string $class='inline'): string {
    return form($action,$r['id'],$class).'<input type="hidden" name="revision" value="'.$r['revision'].'">';
}
// Preview only validated colors and dimensions, using SVG presentation
// attributes so the library works under the site's strict style policy.
function themeMiniature(array $colors,bool $midnight,bool $custom,int $radius,string $density): void {
    $c=paletteSurfaces($colors);
    $nav=$midnight && !$custom?'#101625':($custom?$c['shade']:$c['paper']);
    $mark=$midnight && !$custom?'#a2d8ff':$c['accent'];
    $navInk=$midnight && !$custom?'#f3f6ff':$c['ink'];
    $r=round($radius/6,1);
    $step=match ($density) {'compact'=>17,'relaxed'=>25,default=>21};
    $first=$midnight?69:48;
    ?>
    <svg viewBox="0 0 208 142" width="208" height="142" aria-hidden="true" focusable="false">
        <rect width="208" height="142" fill="<?=$c['base']?>"/>
        <path d="M0 0H208V20H0Z" fill="<?=$nav?>"/>
        <path d="M12 5h9v8h-5l-4 3Z" fill="<?=$mark?>"/>
        <path d="M24 8h26v4H24zm40 1h16v2H64zm22 0h12v2H86zm18 0h16v2h-16z" fill="<?=$navInk?>"/>
        <circle cx="191" cy="10" r="4" fill="<?=$mark?>"/>
        <?php if ($midnight):?>
            <rect x="10" y="26" width="188" height="25" rx="<?=$r?>" fill="#17243c"/>
            <path d="M10 26h124l-29 25H10Z" fill="<?=$c['accent']?>" opacity=".23"/>
            <path d="M20 34h51v4H20zm0 7h30v2H20z" fill="#ffffff"/>
            <rect x="160" y="34" width="30" height="9" rx="<?=min($r,2)?>" fill="<?=$c['button']?>"/>
        <?php else:?>
            <rect x="10" y="31" width="48" height="5" rx="1" fill="<?=$c['ink']?>"/>
            <rect x="164" y="28" width="34" height="11" rx="<?=min($r,2)?>" fill="<?=$c['button']?>"/>
            <path d="M169 33h5m-2.5-2.5v5m5-2.5h16" stroke="<?=$c['button-ink']?>"/>
        <?php endif;?>
        <rect x="10" y="<?=$first-10?>" width="125" height="112" rx="<?=$r?>" fill="<?=$c['paper']?>" stroke="<?=$c['line']?>"/>
        <rect x="17" y="<?=$first-6?>" width="31" height="3" rx="1" fill="<?=$c['ink']?>"/>
        <rect x="141" y="<?=$first-10?>" width="57" height="63" rx="<?=$r?>" fill="<?=$c['paper']?>" stroke="<?=$c['line']?>"/>
        <rect x="147" y="<?=$first-5?>" width="23" height="3" rx="1" fill="<?=$c['ink']?>"/>
        <?php foreach ([52,36,62,44,53] as $i=>$length):
            $y=$first+($i*$step);
            if ($y>139) break;?>
            <g transform="translate(10 <?=$y?>)">
                <path d="M0 0h125" stroke="<?=$c['line']?>"/>
                <rect x="7" y="4" width="11" height="10" rx="<?=min(2,$r)?>" fill="<?=$c['soft']?>"/>
                <path d="M10 7h5v4h-3l-2 1Z" fill="<?=$c['accent']?>"/>
                <rect x="23" y="5" width="<?=$length?>" height="3" rx="1" fill="<?=$c['accent']?>"/>
                <rect x="23" y="10" width="<?=$length+9?>" height="2" rx="1" fill="<?=$c['dim']?>" opacity=".65"/>
                <circle cx="108" cy="9" r="4" fill="<?=$c['soft']?>"/>
            </g>
        <?php endforeach;?>
        <?php foreach ([28,19,25] as $i=>$length):?>
            <g transform="translate(147 <?=$first+8+$i*16?>)">
                <circle cx="4" r="4" fill="<?=$c['accent']?>" opacity=".7"/>
                <rect x="12" y="-3" width="<?=$length?>" height="3" rx="1" fill="<?=$c['ink']?>"/>
                <rect x="12" y="2" width="15" height="2" rx="1" fill="<?=$c['dim']?>" opacity=".65"/>
            </g>
        <?php endforeach;?>
    </svg>
    <?php
}

function themeLibraryCard(array $record,int $default,int $editing): void {
    $id=(int)$record['id'];
    $current=$id===$default;
    $state=$current?'default':($record['enabled']?'available':'hidden');
    $name=esc($record['name']);
    $midnight=$record['layout']==='midnight';
    $stored=json_decode($record['palette'],true,12);
    $palette=is_array($stored)?paletteOrDefault($stored):[];
    $colors=$palette;
    if (!$colors) {
        $presets=palettePresets();
        $colors=$presets['Iris'];
        // Match the preview to the default buttons in each layout.
        $colors['dark']['button']=$colors['light']['button'];
        if ($midnight) {
            $colors['light']=$presets['Nightfall']['light'];
            $colors['dark']=$presets['Nightfall']['dark'];
        }
    }
    $status=match ($state) {'default'=>'Site default','available'=>'Available',default=>'Hidden'};
    ?>
    <article class="theme-tile<?=$editing===$id?' is-editing':''?>" aria-labelledby="theme-name-<?=$id?>">
        <div class="theme-tile-heading">
            <h3 id="theme-name-<?=$id?>"><?=$name?></h3>
            <span class="theme-status" data-status="<?=$state?>"><?=icon(match ($state) {'default'=>'pin','available'=>'globe',default=>'lock'},14)?><?=$status?></span>
        </div>
        <p class="theme-meta"><?=$midnight?'Midnight':'Classic'?> · <?=$palette?'Custom colors':'Layout colors'?></p>
        <a class="theme-pair" href="?p=home&amp;preview_theme=<?=$id?>" aria-label="Preview <?=$name?> on the forum">
            <?php foreach (['light','dark'] as $mode):?>
                <span>
                    <?php themeMiniature($colors[$mode],$midnight,(bool)$palette,$palette['radius']??15,$palette['density']??'default');?>
                    <span><?=ucfirst($mode)?></span>
                </span>
            <?php endforeach;?>
        </a>
        <div class="theme-controls">
            <a class="btn soft" href="?p=home&amp;preview_theme=<?=$id?>" aria-label="Preview <?=$name?>">Preview</a>
            <a class="btn <?=$id===$editing?'primary':'soft'?>" href="?p=appearance&amp;id=<?=$id?>#customize" aria-label="Edit <?=$name?>"<?=$id===$editing?' aria-current="true"':''?>><?=icon('tool',16)?><?=cxHtml('Edit')?></a>
        </div>
        <details class="theme-manage">
            <summary aria-label="Manage <?=$name?>">Manage theme</summary>
            <?php if (!$current):?>
                <div class="theme-options">
                    <?=themeForm('theme-toggle',$record)?><button class="soft"><?=$record['enabled']?'Hide':'Offer to members'?></button></form>
                    <?=themeForm('theme-default',$record)?><button class="soft">Use as default</button></form>
                </div>
            <?php else:?>
                <p>Choose another default before hiding this theme.</p>
            <?php endif;?>
            <?=themeForm('theme-copy',$record,'stack theme-copy')?>
                <?=input('theme_name','New theme name','','text',60)?>
                <button class="primary">Create private copy</button>
            </form>
        </details>
    </article>
    <?php
}

function themeLibrary(int $id): array {
    $default=(int)setting('default_theme');
    $selected=themeRecord($id?:$default,true);
    // Fetch layout and palette in one query. Artwork stays out of the library.
    $themes=rows("SELECT t.id,t.name,t.enabled,t.revision,t.palette,f.value layout
        FROM themes t LEFT JOIN theme_fields f ON t.id=f.theme AND f.name='layout'
        ORDER BY t.id=? DESC,t.name",[$default]);
    $import=Assurance::restricted()?'':'<a class="btn primary" href="#theme-import">'.icon('plus',17).'Import theme</a>';
    titleBar('Themes','<a class="btn soft" href="?p=admin">'.cxHtml('Administration').'</a>'.$import);
    ?>
    <section class="card pad library theme-library" aria-labelledby="library-title">
        <div class="theme-library-heading">
            <h2 id="library-title">Theme library</h2>
            <a href="#customize" class="more">Editing <?=esc($selected['name'])?> <?=icon('down',16)?></a>
        </div>
        <p>Preview a theme on the forum, or open Manage theme to make a private copy. Saving changes to an active theme affects everyone using it.</p>
        <div class="theme-grid">
            <?php foreach ($themes as $record) themeLibraryCard($record,$default,(int)$selected['id']);?>
        </div>
    </section>
    <?php
    return $selected;
}
