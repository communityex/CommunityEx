<?php
declare(strict_types=1);

function pageLayoutAdmin(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $type=param('type');
    $add=param('add');
    $raw=param('id','0');
    $id=(int)$raw;
    ensure($id>=0 && (string)$id===$raw && (!$id || $add===''),'Invalid block.',404);
    if ($type==='') {
        ensure(!$id && $add==='','Choose a page type.',404);
        pageLayoutDirectory(pageLayoutTypes());
        return;
    }
    ensure(strlen($type)<=24,'Page type not found.',404);
    $types=pageLayoutTypes($type);
    ensure(isset($types[$type]),'Page type not found.',404);
    [$label,$view,$description]=$types[$type];
    $href='?p=layouts&amp;type='.rawurlencode($type);
    if (param('content')==='1') {
        ensure(!$id && $add==='' && str_starts_with($type,'page-'),'Page not found.',404);
        $row=one('SELECT id,title,body,revision FROM site_pages WHERE id=?',[(int)substr($type,5)]);
        ensure((bool)$row,'Page not found.',404);
        titleBar(cxText('Edit page'),'<a class="btn soft" href="'.$href.'">'.cxHtml('Layout and blocks').'</a>');
        echo '<div class="layout-admin stack"><section class="card pad">'.
            pageLayoutAdminForm('content',$type,(string)$row['revision'],(int)$row['id']).
            input('title','Page title',$row['title'],'text',180);
        pageComposer($row['body']);
        echo '<small>'.cxHtml('Use post formatting for text and links. The page address and audience stay the same.').'</small>'.
            '<button type="submit" class="primary">'.cxHtml('Save page').'</button></form></section></div>';
        return;
    }
    $layout=pageLayoutRead($type);
    $actions='<a class="btn soft" href="?p=layouts">'.cxHtml('All layouts').'</a>';
    if (in_array($type,['home','board'],true)) $actions.='<a class="btn soft" href="?p=blocks">'.cxHtml('Sidebar blocks').'</a>';
    if (str_starts_with($type,'page-')) $actions.='<a class="btn soft" href="?p=pages">'.cxHtml('Pages').'</a>';
    if ($view!=='') $actions.='<a class="btn soft" href="'.esc($view).'">'.icon('eye',16).cxHtml('View page').'</a>';
    if ($layout===null) {
        titleBar(cxText($label),$actions);
        echo '<section class="layout-admin card pad"><h2>Saved layout unavailable</h2>'.
            '<p>Reset this layout to remove the unreadable settings. The original page content will stay in place.</p>';
        pageLayoutResetForm($type,pageLayoutRevision($type));
        echo '</section>';
        return;
    }
    $audiences=blockAudienceOptions();
    foreach ($audiences as $key=>$name) {
        $audiences[$key]=isset(BLOCK_AUDIENCES[$key])?cxText($name):cxText('Group').substr($name,5);
    }
    // Standard presets can appear only once. Donation blocks have individual goals.
    $kinds=PAGE_LAYOUT_KINDS;
    $goals=[];
    if ($id || $add!=='') {
        foreach (rows('SELECT id,title,enabled FROM donation_goals ORDER BY enabled DESC,title,id') as $goal)
            $goals[$goal['id']]=$goal['title'].($goal['enabled']?'':' ('.cxText('Closed').')');
        if (!$goals) unset($kinds['donations']);
    } elseif (!value('SELECT 1 FROM donation_goals LIMIT 1')) unset($kinds['donations']);
    $selected=null;
    $slots=array_fill_keys(array_keys(PAGE_LAYOUT_SLOTS),[]);
    foreach ($layout['items'] as $item) {
        $slots[$item['placement']][]=$item;
        if ($item['id']===$id) $selected=$item;
        elseif (isset(BLOCK_PRESETS[$item['kind']])) unset($kinds[$item['kind']]);
    }
    $revision=$layout['revision'];
    $sections=PAGE_LAYOUT_SECTIONS[$type]??[];
    $full=count($layout['items'])>=PAGE_LAYOUT_LIMIT;
    if ($id || $add!=='') {
        ensure(!$id || $selected!==null,'Block not found.',404);
        if (!$id) {
            ensure(isset(PAGE_LAYOUT_KINDS[$add]),'Unknown block type.',404);
            ensure(!$full && isset($kinds[$add]),'This block is no longer available. Check the layout.',409);
            $placement=param('placement','top');
            ensure(isset(PAGE_LAYOUT_SLOTS[$placement]),'Choose an available position.');
            $selected=['id'=>0,'kind'=>$add,'placement'=>$placement,'audience'=>'everyone','enabled'=>false,
                'title'=>in_array($add,['text','html'],true)?'':PAGE_LAYOUT_KINDS[$add],'body'=>'','start'=>'','end'=>''];
        }
        $back=$href.($id?'#layout-block-'.$id:'#layout-'.$selected['placement']);
        titleBar(cxText($id?'Edit block':'Add block'),'<a class="btn soft" href="'.$back.'">'.cxHtml($label).'</a>');
        if ($selected['kind']==='donations') $kinds['donations']=PAGE_LAYOUT_KINDS['donations'];
        pageLayoutBlockEditor($type,$revision,$back,$selected,$kinds,$audiences,$layout,$goals);
        return;
    }
    titleBar(cxText('{page} layout',['page'=>cxText($label)]),$actions);
    ?>
    <div class="layout-admin stack">
        <section class="card pad layout-settings">
            <?=pageLayoutAdminForm('save',$type,$revision)?>
                <h2><?=cxHtml('Page settings')?></h2>
                <p class="muted"><?=cxHtml($description)?><?php if (!str_starts_with($type,'page-')):?> <?=cxHtml('Changes apply to all pages of this type.')?><?php endif;?></p>
                <?=input('heading','Heading (optional)',$layout['heading']??'','text',120,false)?>
                <label><?=cxHtml('Introduction (optional)')?><textarea name="intro" maxlength="2000" rows="3" aria-describedby="layout-intro-help"><?=esc($layout['intro'])?></textarea></label>
                <small id="layout-intro-help"><?=cxHtml('The introduction supports post formatting. Leave both fields blank to skip the banner.')?></small>
                <label><?=cxHtml('Sidebar position')?><select name="side"><?=options(['left'=>cxText('Left'),'right'=>cxText('Right')],$layout['side'])?></select></label>
                <?php if ($sections):?>
                    <fieldset class="layout-sections">
                        <legend><?=cxHtml('Hide page sections')?></legend>
                        <?php foreach ($sections as $key=>$name):?>
                            <label class="check"><input type="checkbox" name="hidden[]" value="<?=esc($key)?>"<?=in_array($key,$layout['hidden']??[],true)?' checked':''?>><?=cxHtml($name)?></label>
                        <?php endforeach;?>
                    </fieldset>
                <?php endif;?>
                <div class="tools">
                    <button class="primary"><?=icon('tick',16)?><?=cxHtml('Save layout')?></button>
                    <small><?=cxHtml('Save settings before editing blocks.')?></small>
                </div>
            </form>
        </section>
        <?php if ($full):?>
            <p class="notice"><?=cxHtml('This layout has reached the limit of {limit} blocks. Remove a block to add another.',['limit'=>PAGE_LAYOUT_LIMIT])?></p>
        <?php endif;?>
        <div class="stack" data-layout-sort>
            <?=pageLayoutAdminForm('order',$type,$revision,0,'layout-order-form')?><input type="hidden" name="order" value=""></form>
            <p class="muted"><?=cxHtml('Use the arrows to reorder blocks within a position. Choose Edit to change the position or audience.')?></p>
            <p role="status" aria-live="polite" data-layout-status data-empty="<?=cxHtml('Drag a handle to move a block between positions.')?>"></p>
        <?php foreach ($slots as $key=>$items):?>
            <section class="card block-list layout-slot" id="layout-<?=esc($key)?>" aria-labelledby="position-<?=esc($key)?>">
                <div class="layout-slot-head">
                    <?php $slotName='<span id="position-'.esc($key).'">'.cxHtml(PAGE_LAYOUT_SLOTS[$key]).' <span class="badge">'.count($items).'</span></span>';?>
                    <?php if (!$full):?>
                        <details class="layout-add">
                            <summary><h2><?=$slotName?><span class="btn soft"><?=icon('plus',16)?><?=cxHtml('Add block')?></span></h2></summary>
                            <div class="layout-kinds">
                                <?php foreach ($kinds as $kind=>$name):?>
                                    <a href="<?=$href?>&amp;add=<?=rawurlencode($kind)?>&amp;placement=<?=rawurlencode($key)?>">
                                        <?=icon(pageLayoutSymbol($kind),17)?><?=cxHtml($name)?>
                                    </a>
                                <?php endforeach;?>
                            </div>
                        </details>
                    <?php else:?><h2><?=$slotName?></h2><?php endif;?>
                </div>
                <ol class="block-rows" data-layout-slot="<?=esc($key)?>" aria-labelledby="position-<?=esc($key)?>"
                    data-empty="<?=cxHtml('No blocks in this position.')?>" data-drop="<?=cxHtml('Drop a block here')?>"><?php
                    foreach ($items as $position=>$item) {
                        pageLayoutAdminRow($type,$revision,$href,$item,$audiences,$position,count($items));
                    }
                ?></ol>
            </section>
        <?php endforeach;?>
        </div>
        <details class="card pad layout-remove">
            <summary><?=cxHtml('Reset layout')?></summary>
            <p><?=cxHtml('Remove the heading, introduction and all blocks for this page type. Hidden sections will reappear. Other layouts will stay in place.')?></p>
            <?php pageLayoutResetForm($type,$revision);?>
        </details>
    </div>
    <?php
}

function pageLayoutAdminForm(string $action,string $type,string $revision,int $id=0,string $class='stack'): string {
    return form('layout-'.$action,$id,$class).'<input type="hidden" name="type" value="'.esc($type).'">'.
        '<input type="hidden" name="revision" value="'.esc($revision).'">';
}

function pageLayoutResetForm(string $type,string $revision): void {
    echo pageLayoutAdminForm('reset',$type,$revision).
        '<label class="check"><input type="checkbox" name="confirm" required>' .cxHtml('Remove all customizations for this page type').'</label>'.
        '<button class="soft">'.cxHtml('Reset layout').'</button></form>';
}

function pageLayoutSymbol(string $key): string {
    return match($key) {
        'text','pages','blogs','courses'=>'book','html'=>'code','events'=>'calendar','activity'=>'activity',
        'stats','members','clubs'=>'members','downloads'=>'trend','topic','board','forums'=>'chat',
        'search'=>'search','gallery'=>'eye','home'=>'globe','donations','donate'=>'heart',default=>'layers'
    };
}

function pageLayoutDirectory(array $types): void {
    titleBar(cxText('Page layouts'),'<a class="btn soft" href="?p=pages">'.icon('book',16).cxHtml('Custom pages').'</a>'.
        '<a class="btn soft" href="?p=blocks">'.icon('layers',16).cxHtml('Sidebar blocks').'</a>');
    ?>
    <div class="layout-admin stack">
        <p>Choose a page type to add a heading, introduction or blocks around its existing content.</p>
        <nav class="layout-directory" aria-label="Edit a page layout">
            <?php foreach ($types as $type=>[$label,,$description]):
                $layout=pageLayoutRead($type);
                $items=$layout['items']??[];
                $count=count($items);
                $enabled=count(array_filter(array_column($items,'enabled')));
                $status=match(true) {
                    $layout===null=>cxText('Needs attention'),
                    $count>0=>cxText('{enabled} of {total} enabled',['enabled'=>$enabled,'total'=>$count]),
                    !empty($layout['hidden'])=>cxText('Sections hidden'),
                    ($layout['heading']??'')!=='' || $layout['intro']!==''=>cxText('Custom header'),
                    default=>cxText('No blocks')
                };
                ?>
                <a class="card" href="?p=layouts&amp;type=<?=rawurlencode($type)?>">
                    <span class="layout-icon"><?=icon(pageLayoutSymbol($type),20)?></span>
                    <strong><?=cxHtml($label)?></strong>
                    <?=icon('next',17)?>
                    <small><?=cxHtml($description)?></small>
                    <span class="layout-count"><?=esc($status)?></span>
                </a>
            <?php endforeach;?>
        </nav>
        <p class="muted">Manage individual layouts in <a class="more" href="?p=pages"><?=cxHtml('Custom pages')?></a>.
            For the original home and forum blocks, use <a class="more" href="?p=blocks"><?=cxHtml('Sidebar blocks')?></a>.</p>
    </div>
    <?php
}

function pageLayoutAdminRow(string $type,string $revision,string $href,array $item,array $audiences,int $index,int $count): void {
    $id=$item['id'];
    $title=$item['title'];
    $edit=$href.'&amp;id='.$id;
    $start=$item['start']??'';
    $end=$item['end']??'';
    $today=gmdate('Y-m-d');
    ?>
    <li class="block-row" id="layout-block-<?=$id?>" data-layout-item="<?=$id?>">
        <div class="block-order">
            <?=blockDragHandle($title)?>
            <?=pageLayoutAdminForm('block-move',$type,$revision,$id,'block-arrows')?>
                <?php foreach (['up'=>$index===0,'down'=>$index===$count-1] as $direction=>$disabled):?>
                    <button class="soft" name="direction" value="<?=$direction?>" title="<?=cxHtml('Move '.$direction)?>" aria-label="<?=cxHtml('Move '.$direction)?> · <?=esc($title)?>"<?=$disabled?' disabled':''?>><?=icon('down',16)?></button>
                <?php endforeach;?>
            </form>
        </div>
        <div class="block-info">
            <span class="block-symbol"><?=icon(pageLayoutSymbol($item['kind']),21)?></span>
            <div>
                <a class="subject" href="<?=$edit?>"><?=esc($title)?></a>
                <div class="muted"><?=cxHtml(PAGE_LAYOUT_KINDS[$item['kind']])?></div>
            </div>
        </div>
        <div class="block-scope">
            <strong><?=esc($audiences[$item['audience']]??cxText('Group unavailable'))?></strong>
            <?php if ($start!=='' || $end!==''):?>
                <div class="muted">
                    <?php if ($start!==''):?><?=cxHtml($start>$today?'Starts':'From')?> <?=esc($start)?><?php endif;?>
                    <?php if ($end!==''):?><?=cxHtml($end<$today?'Ended':'Through')?> <?=esc($end)?><?php endif;?> UTC
                </div>
            <?php endif;?>
        </div>
        <div class="block-tools">
            <?=pageLayoutAdminForm('block-toggle',$type,$revision,$id,'inline')?>
                <button class="block-switch" role="switch" aria-label="<?=cxHtml('Visibility of {title}',['title'=>$title])?>" aria-checked="<?=$item['enabled']?'true':'false'?>">
                    <span aria-hidden="true"></span><?=cxHtml($item['enabled']?'Enabled':'Hidden')?>
                </button>
            </form>
            <a class="btn soft" href="<?=$edit?>" aria-label="<?=cxHtml('Edit {title}',['title'=>$title])?>"><?=cxHtml('Edit')?></a>
        </div>
    </li>
    <?php
}

function pageLayoutBlockEditor(string $type,string $revision,string $back,array $item,array $kinds,array $audiences,array $layout,array $goals): void {
    $id=$item['id'];
    ?>
    <div class="layout-admin stack">
        <section class="card pad">
            <?=pageLayoutAdminForm('block-save',$type,$revision,$id,'stack layout-editor')?>
                <div class="layout-preview-tools" data-preview-tools hidden data-side="<?=esc($layout['side'])?>"
                     data-order="<?=esc(implode(',',array_column($layout['items'],'id')))?>">
                    <button type="button" class="soft" data-preview-jump><?=icon('eye',16)?><?=cxHtml('Preview')?></button>
                    <span class="muted" role="status" data-preview-status></span>
                </div>
                <div class="block-fields">
                    <label><?=cxHtml('Block type')?><select name="kind"><?=options(array_map('cxText',$kinds),$item['kind'])?></select></label>
                    <label><?=cxHtml('Position')?><select name="placement"><?=options(array_map('cxText',PAGE_LAYOUT_SLOTS),$item['placement'])?></select></label>
                </div>
                <?=input('title','Block title',$item['title'],'text',100)?>
                <?php if (isset($kinds['donations'])):?>
                    <div class="layout-goal">
                        <label><?=cxHtml('Donation goal')?><select name="goal">
                            <?php if (isset($item['goal']) && !isset($goals[$item['goal']])):?><option value="" selected><?=cxHtml('Choose a replacement goal')?></option><?php endif;?>
                            <?=options($goals,$item['goal']??array_key_first($goals))?>
                        </select></label>
                        <small><?=cxHtml('Only published goals appear. Store access and block visibility both apply.')?></small>
                    </div>
                <?php endif;?>
                <div class="layout-content">
                    <label><?=cxHtml('Block content')?><textarea name="body" maxlength="4000" rows="7" aria-describedby="layout-format"><?=esc($item['body'])?></textarea></label>
                    <small id="layout-format"><?=cxHtml('Text and Safe HTML blocks need content. Presets use current community data.')?></small>
                    <details>
                        <summary><?=cxHtml('Formatting help')?></summary>
                        <p><?=cxHtml('Text uses post formatting. Try **bold**, *italics* or [a link](https://example.org).')?></p>
                        <p><?=cxHtml('Safe HTML supports paragraphs, headings, lists, quotes and inline formatting. Close paired tags and use quoted HTTPS addresses for links.')?></p>
                        <code>&lt;p&gt;Read the &lt;a href="https://example.org/guide"&gt;guide&lt;/a&gt;.&lt;/p&gt;</code>
                    </details>
                </div>
                <small class="layout-preset"><?=cxHtml('Preset blocks use current community data. Each preset can appear once on this page type.')?><?php if ($item['body']!==''):?> <?=cxHtml('Saving a preset removes the previous block content.')?><?php endif;?></small>
                <fieldset class="stack">
                    <legend><?=cxHtml('Visibility')?></legend>
                    <label><?=cxHtml('Audience')?><select name="audience" required>
                        <?php if (!isset($audiences[$item['audience']])):?><option value="" disabled selected><?=cxHtml('Choose a replacement group')?></option><?php endif;?>
                        <?=options($audiences,$item['audience'])?>
                    </select></label>
                    <div class="block-fields">
                        <label><?=cxHtml('Start date (UTC)')?><input type="date" name="start" value="<?=esc($item['start']??'')?>"></label>
                        <label><?=cxHtml('End date (UTC)')?><input type="date" name="end" value="<?=esc($item['end']??'')?>"></label>
                    </div>
                    <small><?=cxHtml('Both dates include the whole day. Leave a date blank for no limit.')?></small>
                    <?=box('enabled','Show this block to the selected audience',$item['enabled'])?>
                </fieldset>
                <div class="tools">
                    <button class="primary"><?=icon('tick',16)?><?=cxHtml($id?'Save block':'Create block')?></button>
                    <a class="btn soft" href="<?=$back?>"><?=cxHtml('Cancel')?></a>
                </div>
            </form>
        </section>
        <?php if ($id):?>
            <details class="card pad layout-remove">
                <summary><?=cxHtml('Remove this block')?></summary>
                <?=pageLayoutAdminForm('block-delete',$type,$revision,$id)?>
                    <label class="check"><input type="checkbox" name="confirm" required><?=cxHtml('Permanently remove “{title}” and its settings',['title'=>$item['title']])?></label>
                    <button class="soft"><?=cxHtml('Remove block')?></button>
                </form>
            </details>
        <?php endif;?>
    </div>
    <?php
}
