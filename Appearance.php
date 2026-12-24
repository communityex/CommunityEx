<?php
declare(strict_types=1);

// A theme can supply pictures and labels, never templates or executable code.
function artwork(string $value): string {
    ensure(strlen($value)<=2800000 && preg_match('~\Adata:image/(svg\+xml|png|jpeg|webp|gif);base64,~',$value,$m),'Use a PNG, JPEG, WebP, GIF or simple SVG data URL.');
    $bytes=base64_decode(substr($value,strlen($m[0])),true);
    ensure($bytes!==false && $bytes!=='' && strlen($bytes)<=2097152,'Images must be 2 MiB or smaller.');
    if ($m[1]==='svg+xml') {
        ensure(strlen($bytes)<=100000 && mb_check_encoding($bytes,'UTF-8') && !str_contains($bytes,"\0") && !preg_match('/<!|<\?|&|\\\\/',$bytes),'Use a simple SVG without external references.');
        $doc=new DOMDocument();
        ensure(@$doc->loadXML($bytes,LIBXML_NONET|(defined('LIBXML_NO_XXE')?LIBXML_NO_XXE:0)) && $doc->documentElement->tagName==='svg','Invalid SVG.');
        $elements=['svg','path','g','circle','ellipse','line','polygon','polyline','rect','text','tspan','title','desc','defs','linearGradient','radialGradient','stop'];
        $attributes=explode(' ','id width height viewBox x y x1 x2 y1 y2 cx cy r rx ry points d fill fill-rule fill-opacity clip-rule stroke stroke-width stroke-linejoin stroke-linecap stroke-opacity opacity transform font-size font-weight font-style font-family text-anchor letter-spacing offset stop-color stop-opacity gradientUnits gradientTransform preserveAspectRatio role aria-hidden aria-label');
        foreach ($doc->getElementsByTagName('*') as $el) {
            ensure($el->namespaceURI==='http://www.w3.org/2000/svg' && in_array($el->tagName,$elements,true),'Unsupported SVG shape.');
            foreach ($el->attributes as $a) {
                ensure(in_array($a->nodeName,$attributes,true) && (!preg_match('/url\s*\(/i',$a->value) || preg_match('/^url\(#[\w-]+\)$/D',$a->value)),'Unsupported SVG attribute.');
            }
        }
    } else {
        $info=@getimagesizefromstring($bytes);
        ensure($info && $info['mime']==='image/'.$m[1] && $info[0]*$info[1]<=20000000,'Invalid image or dimensions.');
    }
    return $m[0].base64_encode($bytes);
}
function serveArt(string $slot): never {
    ensure(in_array($slot,['logo','banner'],true),'Unknown image.',404);
    $style=(int)param('theme')?:currentTheme()['id'];
    session_write_close();
    themeRecord($style);
    $value=(string)value('SELECT value FROM theme_fields WHERE theme=? AND name=?',[$style,'art_'.$slot]);
    ensure(preg_match('~^data:(image/(?:svg\+xml|png|jpeg|webp|gif));base64,~',$value,$m),'No image configured.',404);
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Content-Type: '.$m[1]);
    header('Cache-Control: private, no-store');
    echo base64_decode(substr($value,strlen($m[0])),true);
    exit;
}
function saveAppearance(int $id): void {
    $set=static function(string $name,string $v) use($id) {
        query('INSERT OR REPLACE INTO theme_fields(theme,name,value) VALUES(?,?,?)',[$id,$name,$v]);
    };
    $layout=field('layout');
    ensure(in_array($layout,['classic','midnight'],true),'Unknown theme.');
    $set('layout',$layout);
    foreach (['strapline','eyebrow','support'] as $key) $set($key,field($key,90,false));
    foreach (['support_page_url','support_url','annual_url','product_url','second_url','third_url'] as $key) {
        $url=field($key,350,false);
        ensure($url==='' || validSiteLink($url),'Enter an HTTPS link.');
        $set($key,$url);
    }
    foreach (['product','second','third'] as $key) $set($key,field($key,30,false));
    foreach (['logo','banner'] as $slot) {
        $data=field($slot,2800000,false);
        if (isset($_POST['clear_'.$slot])) $data='';
        elseif ($data==='') continue;
        $set('art_'.$slot,$data===''?'':artwork($data));
        $set('art_'.$slot.'_key',$data===''?'':substr(hash('sha256',$data),0,16));
    }
}
function artUrl(string $slot,?array $style=null): string {
    $style??=currentTheme();
    $key=$style['values']['art_'.$slot.'_key']??'';
    return $key?'?p=art&amp;slot='.$slot.'&amp;v='.esc($key).'&amp;theme='.$style['id']:'';
}
function appearancePage(int $id): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $style=themeLibrary($id);
    $allowArt=!Assurance::restricted();
    if ($allowArt) themeImportPanel();
    $val=static fn(string $key,string $fallback='')=>$style['values'][$key]??$fallback;
    echo themeForm('appearance',$style,'stack').'<div class="columns admin" id="customize"><section class="card pad stack"><h2>Customize '.esc($style['name']).'</h2>';
    echo input('theme_name','Theme name',$style['name'],'text',60);
    echo '<label>Layout<select name="layout">'.options(['classic'=>'Classic','midnight'=>'Midnight'],$val('layout','classic')).'</select></label>';
    echo input('strapline','Logo caption',$val('strapline'),'text',90,false).input('eyebrow','Banner label',$val('eyebrow'),'text',90,false);
    foreach (['logo'=>'Logo','banner'=>'Banner'] as $key=>$label) {
        if ($url=artUrl($key,$style)) echo '<img class="art-preview" src="'.$url.'" alt="Current '.$key.'">'.box('clear_'.$key,'Remove '.$key,false);
        if (!$allowArt) continue;
        echo '<label>'.$label.' image<input type="file" data-art="'.$key.'" accept="image/png,image/jpeg,image/webp,image/gif,image/svg+xml"></label>';
        echo '<details><summary>Paste '.$key.' data URL</summary><textarea name="'.$key.'" aria-label="'.$label.' data URL" rows="2" maxlength="2800000"></textarea></details>';
    }
    echo $allowArt
        ? '<p class="muted">Each image can be up to 2 MiB. Leave blank to keep the current artwork. Images are visible to visitors.</p></section>'
        : '<p class="muted">The restricted security profile disables new artwork and browser imports.</p></section>';
    echo '<section class="card pad stack"><h2>Optional header links</h2>';
    foreach (['support'=>'Support text','support_page_url'=>'Support heading link','support_url'=>'One-time donation link','annual_url'=>'Yearly donation link','product'=>'First website','product_url'=>'First website link','second'=>'Second website','second_url'=>'Second website link','third'=>'Third website','third_url'=>'Third website link'] as $key=>$label) {
        $url=str_ends_with($key,'_url');
        echo input($key,$label,$val($key),$url?'url':'text',$url?350:($key==='support'?90:30),false);
    }
    echo '<small>A matching imported store category opens the local Donate page. Leave the heading link empty to use the page for a mapped donation button. Other HTTPS links open the original websites.</small></section></div>';
    paletteControls($style['palette']);
    echo '<div class="row"><button class="primary">Save theme</button><a class="btn soft" href="?p=home&amp;preview_theme='.$style['id'].'">Preview saved theme</a></div></form>';
}
function supportHeadingLink(string $url,?array $info,bool $localOffer): string {
    // Older theme imports discarded the heading URL. A visible mapped offer
    // identifies its parent page without guessing a URL from the caption.
    if ($url==='') return $localOffer && $info?'?p=donate':'';
    if (!validSiteLink($url)) return '';
    $path=parse_url($url,PHP_URL_PATH)??'';
    if (preg_match('~(?:^|/)store/category/([1-9][0-9]{0,17})(?:-[^/]*)?/?$~iD',$path,$match)) {
        // Do not redirect a disabled or private campaign to a live store.
        return ($info['category']??null)===(int)$match[1]?'?p=donate':'';
    }
    return $url;
}

function supportBar(): void {
    $label=themeValue('support');
    $sites=[];
    foreach (['product','second','third'] as $key) {
        $name=themeValue($key);
        $url=themeValue($key.'_url');
        if ($name!=='' && str_starts_with($url,'https://') && validSiteLink($url)) {
            $sites[]='<a class="product" href="'.esc($url).'" target="_blank" rel="noopener noreferrer">'.esc($name).' ↗</a>';
        }
    }
    if (!$label && !$sites) return;
    echo '<div class="ribbon"><div class="wrap row">';
    $info=$label && function_exists('importedDonationInfo')?importedDonationInfo():null;
    $offers=$info?importedSupportLinks(['support_url'=>themeValue('support_url'),'annual_url'=>themeValue('annual_url')],$info):[];
    if ($label) {
        $link=supportHeadingLink(themeValue('support_page_url'),$info,(bool)array_filter($offers));
        $heading='<span aria-hidden="true">♥</span> '.esc($label);
        if ($link!=='') {
            $external=str_starts_with($link,'https://')?' target="_blank" rel="noopener noreferrer"':'';
            $heading='<a href="'.esc($link).'"'.$external.'>'.$heading.'</a>';
        }
        echo '<strong>'.$heading.'</strong>';
    }
    foreach (['support_url'=>'Donate once','annual_url'=>'Donate yearly'] as $key=>$name) {
        $href=themeValue($key);
        if (($local=$offers[$key]??null)!==null) {
            if ($local!=='') echo '<a class="btn '.($key==='support_url'?'primary':'soft').'" href="'.esc($local).'">'.esc($name).'</a>';
            continue;
        }
        if (str_starts_with($href,'https://')) echo '<a class="btn '.($key==='support_url'?'primary':'soft').'" href="'.esc($href).'" target="_blank" rel="noopener noreferrer">'.esc($name).'</a>';
    }
    if ($sites) echo '<span class="ribbon-products">'.implode('',$sites).'</span>';
    echo '</div></div>';
}

function nightBanner(bool $showIntro=true): void {
    global $me,$admin;
    ?><section class="skyline">
    <svg viewBox="0 0 690 226" preserveAspectRatio="xMaxYMid slice" aria-hidden="true" focusable="false">
      <defs>
        <linearGradient id="sky-disc" x1="0" y1="0" x2=".87" y2=".93">
          <stop stop-color="#edfff1"/><stop offset=".53" stop-color="#91f0dc"/><stop offset="1" stop-color="#5f94c5"/>
        </linearGradient>
        <linearGradient id="sky-ridge" x1="0" y1=".25" x2=".77" y2=".85">
          <stop stop-color="#48637d"/><stop offset="1" stop-color="#274259"/>
        </linearGradient>
        <radialGradient id="sky-halo"><stop stop-color="#57ddb6" stop-opacity=".33"/><stop offset="1" stop-color="#73bdf3" stop-opacity="0"/></radialGradient>
        <pattern id="sky-stars" width="175" height="110" patternUnits="userSpaceOnUse">
          <g fill="#eefbf9"><circle cx="60" cy="27" r=".9"/><circle cx="81" cy="70" r="1.1"/><circle cx="13" cy="64" r=".7"/><circle cx="146" cy="96" r=".8"/><circle cx="127" cy="41" r=".6"/></g>
        </pattern>
      </defs>
      <ellipse cx="469" cy="104" rx="215" ry="209" fill="url(#sky-halo)"/>
      <path fill="url(#sky-stars)" d="M0 0h690v226H0z"/>
      <g fill="none" stroke="#afffee" stroke-opacity=".17"><circle cx="469" cy="111" r="91"/><circle cx="469" cy="111" r="117"/><circle cx="469" cy="111" r="148"/></g>
      <circle cx="469" cy="111" r="70" fill="url(#sky-disc)"/>
      <g fill="#e1fff4"><path d="m281 47 2 7 7 2-7 2-2 7-2-7-7-2 7-2zM590 21l1 5 5 1-5 1-1 5-1-5-5-1 5-1z"/><circle cx="362" cy="64" r="2.6"/><circle cx="546" cy="61" r="2.5"/></g>
      <path d="M0 210Q134 195 247 162T439 157Q496 150 532 126T690 79V226H0Z" fill="url(#sky-ridge)"/>
      <path d="M0 217C190 217 229 124 364 147S518 226 690 130V226H0Z" fill="#1f4050"/>
      <path d="M88 218C182 191 236 155 343 175S475 166 530 142L603 117Q651 100 690 117V226H0Z" fill="#16333d"/>
      <path d="M0 193Q183 163 286 195C381 220 489 175 536 170Q626 153 690 182V226H0Z" fill="#10262d"/>
      <path d="M0 219Q141 181 288 205T509 212Q600 170 690 165V226H0Z" fill="#0b1a20"/>
      <g fill="none" stroke="#789789" stroke-opacity=".4"><path d="M515 216Q605 176 690 172M535 219Q620 184 690 181M554 222Q628 193 690 189M577 225Q640 202 690 198"/></g>
    </svg>
    <div><span class="star-label"><?=esc(themeValue('eyebrow')?:'Community')?></span><h1><?=cxHtml('Forums')?></h1>
    <?php if ($showIntro && ($intro=setting('intro'))!=='') echo '<p>'.esc($intro).'</p>';?>
    <div class="row"><?php if (boardChoices()) echo newTopic();
    else if (!$me) echo '<a class="btn primary" href="?p=login">'.cxHtml('Sign in').'</a>';?>
    <?php if (onlinePolicy()!=='off'):?><a class="sky-link" href="?p=members&amp;filter=online"><?=cxHtml('Who’s online')?></a><?php endif;?>
    <?php if ($admin) echo '<a class="sky-link" href="?p=admin">'.cxHtml('Manage').'</a>';?>
    </div></div></section><?php
}

function featureBanner(bool $showIntro=true): void {
    global $me,$admin;
    // Imported masthead art already spans the navigation. Avoid a second crop.
    if (artUrl('banner') && in_array(themeValue('import_header'),['mast','cover'],true)) {
        echo '<div class="row toolbar source-title"><h1>'.cxHtml('Forums').'</h1><div class="tools">';
        if (boardChoices()) echo newTopic();
        if ($admin) echo ' <a class="btn soft" href="?p=admin">'.cxHtml('Manage').'</a>';
        echo '</div></div>';
        if ($showIntro && ($intro=setting('intro'))!=='') echo '<p class="source-intro">'.esc($intro).'</p>';
        return;
    }
    echo '<section class="spotlight card">';
    if ($url=artUrl('banner')) echo '<img alt="" src="'.$url.'">';
    echo '<div><b>'.esc(themeValue('eyebrow')).'</b><h1>'.cxHtml('Forums').'</h1>';
    if ($showIntro && ($intro=setting('intro'))!=='') echo '<p>'.esc($intro).'</p>';
    if (boardChoices()) echo newTopic();
    elseif (!$me) echo '<a class="btn primary" href="?p=login">'.cxHtml('Sign in').'</a>';
    if ($admin) echo ' <a class="btn soft" href="?p=admin">'.cxHtml('Manage').'</a>';
    echo '</div></section>';
}
