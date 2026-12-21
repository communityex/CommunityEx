<?php
declare(strict_types=1);

require_once __DIR__.'/Chat.php';

// Every chat endpoint goes through the same forum session, gates and room checks.
// A stale tab must never start displaying messages from a different login.
function chatViewToken(): string {
    return hash_hmac('sha256','chat-view-'.member(),$_SESSION['csrf']);
}

function chatViewRevision(array $state,bool $feed=false): string {
    global $admin,$staff;
    $part=$feed?[$state['messages'],$state['older'],$state['canSend'],$state['pin']['id']??0]:$state;
    // Periodically refresh profile visibility and photos even in a quiet room.
    return hash('sha256',serialize([$part,$admin,$staff,cxLocale(),intdiv(time(),60)]));
}

function chatPoll(int $id): never {
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Cache-Control: private, no-store');
    header('Content-Type: application/json; charset=UTF-8');
    $view=chatViewToken();
    ensure(hash_equals($view,$_SERVER['HTTP_X_CHAT_VIEW']??$view),'Your session changed. Reload chat.',403);
    session_write_close();
    $state=chatState($id);
    $revision=chatViewRevision($state);
    if (hash_equals($revision,$_SERVER['HTTP_X_CHAT_REVISION']??'')) {
        http_response_code(204);
        exit;
    }
    $feed=chatViewRevision($state,true);
    $fragments=[];
    foreach (['start','rooms','blocks','heading','people','pin','reports','composer','feed'] as $part) {
        if ($part==='feed' && hash_equals($feed,$_SERVER['HTTP_X_CHAT_FEED']??'')) continue;
        ob_start();
        chatFragment($part,$state);
        $fragments[$part]=FriendlyUrls::html(ob_get_clean());
    }
    echo json_encode(['room'=>(int)($state['room']['id']??0),'view'=>$view,
        'unread'=>(int)array_sum(array_column($state['rooms'],'unread')),
        'revision'=>$revision,'feedRevision'=>$feed,'fragments'=>$fragments],
        JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function chatAudience(string $kind): string {
    return match($kind) {
        'direct'=>'Direct chat','staff'=>'Staff','group'=>'Member group',default=>'Members'
    };
}

function chatWhen(int $stamp,string $format='H:i'): string {
    return '<time datetime="'.gmdate('c',$stamp).'" title="'.esc(siteDate('Y-m-d H:i:s T',$stamp)).'">'.
        esc(siteDate($format,$stamp)).'</time>';
}

function chatHidden(string $field,string|int $value): string {
    return '<input type="hidden" name="'.esc($field).'" value="'.esc($value).'">';
}

function chatDirectVisible(array $s): bool {
    global $me;
    return $s['settings']['direct'] && $me['listed'] && $me['password']!==null;
}

function chatStartView(array $s): void {
    if (!chatDirectVisible($s) || $s['muted']) return;
    echo '<details class="cx-start"><summary>'.icon('plus',16).' '.cxHtml('New direct chat').'</summary>'.
        form('chat-direct',0,'cx-mini').input('name','Exact member name','','text',180).
        '<button class="primary">'.cxHtml('Open chat').'</button></form></details>';
}

function chatBlocksView(array $s): void {
    if (!$s['blocks']) return;
    echo '<details class="cx-blocks"><summary>'.cxHtml('Blocked members').' ('.count($s['blocks']).')</summary>';
    foreach ($s['blocks'] as $b) echo '<div>'.profileName((int)$b['uid'],$b['name']).actionBtn('chat-block',(int)$b['uid'],'Unblock','','plain').'</div>';
    echo '</details>';
}

function chatRoomLinks(array $state): void {
    $current=$state['room']['id']??0;
    foreach ([false,true] as $private) {
        if ($private && !chatDirectVisible($state)) continue;
        echo '<h2>'.cxHtml($private?'Direct chats':'Rooms').'</h2>';
        $empty=true;
        foreach ($state['rooms'] as $r) {
            if (($r['kind']==='direct')!==$private) continue;
            $empty=false;
            $glyph=$private?'chat':($r['kind']==='members'?'globe':($r['kind']==='group'?'members':'lock'));
            echo '<a class="cx-room" href="?p=chat&amp;id='.(int)$r['id'].'"'.
                ($r['id']===$current?' aria-current="page"':'').'>'.icon($glyph,17).
                '<span>'.esc($r['name']).'</span>';
            if ($r['locked']) echo '<span title="'.cxHtml('Locked').'">'.icon('lock',14).'</span>';
            if ($r['unread']) echo '<strong aria-label="'.(int)$r['unread'].' '.cxHtml('unread').'">'.
                ((int)$r['unread']>99?'99+':(int)$r['unread']).'</strong>';
            echo '</a>';
        }
        if ($empty) echo '<p class="muted">'.cxHtml($private?'No direct chats yet.':'No rooms available.').'</p>';
    }
}

function chatHeading(array $room): void {
    global $staff;
    $private=$room['kind']==='direct';
    echo '<div class="cx-subject"><div><span class="cx-eyebrow">'.cxHtml(chatAudience($room['kind'])).'</span>'.
        '<h2>'.($private?profileName((int)$room['peer'],$room['name']):esc($room['name'])).'</h2></div>';
    if ($room['locked']) echo '<span class="badge">'.icon('lock',14).' '.cxHtml('Locked').'</span>';
    if ($private) {
        echo '<details><summary>'.cxHtml('Block').'</summary>'.
            form('chat-block',(int)$room['peer'],'cx-confirm').'<span>'.cxHtml('Hide this conversation and stop direct chats with this member?').'</span>'.
            '<button class="soft">'.cxHtml('Block member').'</button></form></details>';
    } elseif ($staff) {
        echo actionBtn('chat-lock',(int)$room['id'],$room['locked']?'Unlock':'Lock room','lock');
    }
    echo '</div>';
    if ($room['description']!=='') echo '<div class="cx-description">'.esc($room['description']).'</div>';
}

function chatPeople(array $state): void {
    if (onlinePolicy()==='off') return;
    $people=$state['people'];
    $typing=[];
    echo '<details><summary><span class="cx-light"></span>'.count($people).' '.cxHtml('online here').'</summary>'.
        '<div class="cx-roster">';
    foreach ($people as $person) {
        if ($person['typing'] && $person['id']!==member()) $typing[]=profileName((int)$person['id'],$person['name']);
        echo '<span>'.profileName((int)$person['id'],$person['name']).'</span>';
    }
    if (!$people) echo '<span>'.cxHtml('No active members yet.').'</span>';
    echo '</div></details>';
    if ($typing) {
        $label=count($typing)>1?'{names} are typing…':'{names} is typing…';
        echo '<span class="cx-typing">'.str_replace('{names}',implode(', ',array_slice($typing,0,3)),cxHtml($label)).'</span>';
    }
}

function chatReports(array $state): void {
    global $staff;
    if (!$staff || !$state['reports']) return;
    echo '<details class="cx-flagged"><summary>'.cxHtml('Reports').' ('.count($state['reports']).')</summary>';
    foreach ($state['reports'] as $r) {
        echo '<div class="cx-report"><strong>'.personLink($r).'</strong><blockquote>'.esc($r['body']).
            '</blockquote><span>'.cxHtml('Reported by').' '.profileName((int)$r['uid'],$r['name']).' · '.esc($r['reason']).'</span><div class="tools">'.
            actionBtn('chat-resolve',(int)$r['id'],'Resolve report').
            '<details><summary>'.cxHtml('Delete message').'</summary>'.
            actionBtn('chat-delete',(int)$r['message'],'Confirm deletion').'</details></div></div>';
    }
    echo '</details>';
}

// Plain text is escaped before it reaches HTML, including replies, pins and edits.
// Native disclosures and forms keep all message actions usable without JavaScript.
function chatMessage(array $s,array $m): void {
    global $staff;
    $room=$s['room'];
    $id=(int)$m['id'];
    $mine=(int)$m['author']===member();
    $direct=$room['kind']==='direct';
    $pinned=(int)($s['pin']['id']??0)===$id;
    echo '<article class="cx-message'.($mine?' cx-mine':'').'" id="chat-message-'.$id.'" data-mid="'.$id.'">'.
        avatar($m['username'],(int)$m['author']).'<div class="cx-content"><div class="cx-meta"><strong>'.
        personLink($m).'</strong>'.chatWhen((int)$m['created']);
    if ($m['edited']) echo '<small>'.cxHtml('Edited').' '.chatWhen((int)$m['edited']).'</small>';
    if ($pinned) echo '<span class="cx-pinned">'.icon('pin',13).' '.cxHtml('Pinned').'</span>';
    echo '</div>';
    if ($m['reply']) echo '<blockquote>'.($m['quote']!==''?esc($m['quote']):cxHtml('Original message unavailable')).'</blockquote>';
    echo '<div class="cx-text" dir="auto">'.esc($m['body']).'</div>';
    if (isset($m['audio'])) echo '<audio controls preload="none" aria-label="'.cxHtml('Voice note').'" src="'.
        esc(FriendlyUrls::location('?p=chat-audio&id='.$id)).'"></audio> <small>'.(int)$m['audio'].' s</small>';
    echo '<div class="cx-options">';
    if ($s['canSend']) {
        echo form('chat-react',$id,'cx-reactions');
        foreach ($m['reactions'] as $emoji=>$total) {
            echo '<button class="soft" name="emoji" value="'.esc($emoji).'" aria-pressed="'.
                ($emoji===$m['reaction']?'true':'false').'">'.esc($emoji).' '.(int)$total.'</button>';
        }
        echo '<details><summary aria-label="'.cxHtml('React').'" title="'.cxHtml('React').'">'.icon('heart',15).
            '</summary><div class="cx-emojis">';
        foreach (CHAT_REACTIONS as $emoji) {
            echo '<button class="plain" name="emoji" value="'.esc($emoji).'" aria-pressed="'.
                ($emoji===$m['reaction']?'true':'false').'">'.esc($emoji).'</button>';
        }
        echo '</div></details></form><details class="cx-reply"><summary>'.cxHtml('Reply').'</summary>'.
            form('chat-send',(int)$room['id'],'cx-mini').chatHidden('reply',$id).
            '<label>'.cxHtml('Reply').'<textarea name="body" rows="2" maxlength="2000" required></textarea></label>'.
            '<button class="primary">'.cxHtml('Send').'</button></form></details>';
    } elseif ($m['reactions']) {
        foreach ($m['reactions'] as $emoji=>$total) echo '<span>'.esc($emoji).' '.(int)$total.'</span>';
    }
    if ($m['canEdit']) echo '<details><summary>'.cxHtml('Edit').'</summary>'.form('chat-edit',$id,'cx-mini').
        '<label>'.cxHtml('Edit message').'<textarea name="body" rows="3" maxlength="2000" required>'.
        esc($m['body']).'</textarea></label><button class="primary">'.cxHtml('Save changes').'</button></form></details>';
    if (!$mine && !$direct) echo '<details><summary>'.cxHtml('Report').'</summary>'.form('chat-report',$id,'cx-mini').
        input('reason','Reason for report','','text',240).'<button class="soft">'.cxHtml('Report message').'</button></form></details>';
    if ($staff && !$direct) echo actionBtn('chat-pin',$id,$pinned?'Unpin':'Pin','pin','plain');
    if ($m['canMute']) echo '<details><summary>'.cxHtml('Mute').'</summary>'.form('chat-mute',(int)$m['author'],'cx-mini').
        chatHidden('room',(int)$room['id']).'<label>'.cxHtml('Mute across chat for').'<select name="minutes">'.
        options([5=>'5 minutes',15=>'15 minutes',60=>'1 hour',1440=>'1 day',10080=>'7 days',0=>'Lift mute'],15).
        '</select></label><button class="soft">'.cxHtml('Apply').'</button></form></details>';
    if ($m['canDelete']) echo '<details><summary>'.cxHtml('Delete').'</summary>'.
        actionBtn('chat-delete',$id,'Confirm deletion').'</details>';
    echo '</div></div></article>';
}

function chatFeed(array $s,int $before=0,string $search=''): void {
    $id=(int)$s['room']['id'];
    if ($s['older']) echo '<a class="cx-older" href="?p=chat&amp;id='.$id.'&amp;before='.(int)$s['older'].
        ($search!==''?'&amp;filter='.rawurlencode($search):'').'">'.cxHtml($search!==''?'Older matches':'Earlier messages').'</a>';
    if (!$s['messages']) {
        $archived=$before || $search!=='';
        echo '<div class="cx-empty">'.icon($archived?'search':'chat',32).
            '<strong>'.cxHtml($archived?'No messages found':'Start the conversation').'</strong>'.
            '<span>'.cxHtml($archived?'Try a different search or return to the latest messages.':
                ($s['canSend']?'Send the first message here.':'There are no messages here yet.')).'</span></div>';
    }
    // Skip avatar work entirely on polls whose feed has not changed.
    ProfileTiles::prepare(array_column($s['messages'],'author'));
    $date='';
    foreach ($s['messages'] as $m) {
        $label=siteDate('D, j M Y',(int)$m['created']);
        if ($label!==$date) {
            echo '<div class="cx-day">'.esc($label).'</div>';
            $date=$label;
        }
        chatMessage($s,$m);
    }
}

function chatComposer(array $s): void {
    if (!$s['canSend']) {
        echo '<div class="cx-paused">'.icon('lock',16).' ';
        if ($s['muted']) echo cxHtml('Muted until').' '.chatWhen((int)$s['muted'],'D, j M Y H:i T');
        else echo cxHtml('This conversation is read only.');
        echo '</div>';
        return;
    }
    echo form('chat-send',(int)$s['room']['id'],'cx-compose').chatHidden('reply',0).
        '<div class="cx-quote" hidden><span></span><button type="button" class="plain" data-cancel>'.cxHtml('Cancel reply').'</button></div>'.
        '<div class="cx-write"><textarea rows="2" name="body" aria-label="'.cxHtml('Message').'" '.
        'placeholder="'.cxHtml('Write a message…').'" maxlength="2000" required dir="auto"></textarea>'.
        '<button type="submit" class="primary">'.icon('next',17).cxHtml('Send').'</button></div>'.
        '<div class="cx-tip"><span data-keys hidden>'.cxHtml('Enter to send · Shift + Enter for a new line').'</span>';
    if ($s['settings']['slow']) echo '<span>'.cxHtml('Slow mode').' · '.(int)$s['settings']['slow'].' s</span>';
    echo '<span data-counter hidden></span></div></form>';
}

function chatFragment(string $part,array $s,int $before=0,string $search=''): void {
    switch ($part) {
        case 'start': chatStartView($s); break;
        case 'rooms': chatRoomLinks($s); break;
        case 'blocks': chatBlocksView($s); break;
        case 'heading': chatHeading($s['room']); break;
        case 'people': chatPeople($s); break;
        case 'reports': chatReports($s); break;
        case 'pin':
            if ($pin=$s['pin']) echo '<details class="cx-pin"><summary>'.icon('pin',16).' '.cxHtml('Pinned').' · '.
                personLink($pin).' · '.esc(mb_strimwidth($pin['body'],0,72,'…')).'</summary>'.
                '<div class="cx-text">'.esc($pin['body']).'</div></details>';
            break;
        case 'feed': chatFeed($s,$before,$search); break;
        case 'composer': chatComposer($s); break;
    }
}

function chatPage(int $id): void {
    global $admin;
    member();
    $before=param('before','0');
    ensure(ctype_digit($before) && (string)(int)$before===$before,'Invalid chat history.',400);
    $before=(int)$before;
    $search=param('filter');
    $history=$before || $search!=='';
    try {
        $s=chatState($id,$before,$search,allowEmpty:true);
    } catch (Problem $e) {
        if ($e->getCode()!==404) throw $e;
        // Keep the forum frame without disclosing whether a private room exists.
        http_response_code(404);
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        titleBar(cxText('Chat'));
        echo '<section class="card pad"><p>'.cxHtml('Chat unavailable.').'</p><a href="./">'.
            cxHtml('Back to forums').'</a></section>';
        return;
    }
    $room=(int)($s['room']['id']??0);
    $settings=$s['settings'];
    $latest='?p=chat&amp;id='.$room;
    $last=$s['messages']?end($s['messages'])['id']:0;
    $actions=$admin?'<a class="btn soft" href="?p=chat-admin">'.icon('tool',16).cxHtml('Manage chat').'</a>':'';
    titleBar(cxText('Chat'),$actions);
    ?>
    <div class="cx-chat card" data-chat data-room="<?=$room?>" data-history="<?=(int)$history?>"
         data-view="<?=chatViewToken()?>" data-revision="<?=chatViewRevision($s)?>" data-feed="<?=chatViewRevision($s,true)?>"
         data-poll="<?=esc(FriendlyUrls::location('?p=chat-poll&id='.$room))?>">
        <details class="cx-rail" open>
            <summary><?=icon('layers',16)?> <?=cxHtml('Conversations')?></summary>
            <div class="cx-directory">
                <div data-part="start"><?php chatStartView($s); ?></div>
                <nav data-part="rooms" aria-label="<?=cxHtml('Chat rooms')?>"><?php chatRoomLinks($s); ?></nav>
                <div data-part="blocks"><?php chatBlocksView($s); ?></div>
            </div>
        </details>
        <?php if (!$room): ?>
            <div class="cx-empty"><?=icon('chat',32)?><strong><?=cxHtml('No chats available')?></strong>
                <span><?=cxHtml($settings['direct']?'Start a direct chat with a member.':'Ask an administrator about access to rooms.')?></span></div>
        <?php else: ?>
        <section class="cx-conversation" aria-label="<?=esc($s['room']['name'])?>">
            <div class="cx-top">
                <div data-part="heading"><?php chatHeading($s['room']); ?></div>
                <div class="cx-strip">
                    <div data-part="people"><?php chatPeople($s); ?></div>
                    <details class="cx-find" <?=$search!==''?'open':''?>><summary><?=icon('search',15)?> <?=cxHtml('Search')?></summary>
                        <form method="get" action="./">
                            <?=chatHidden('p','chat').chatHidden('id',$room)?>
                            <input type="search" name="filter" maxlength="100" aria-label="<?=cxHtml('Search messages')?>" placeholder="<?=cxHtml('Search messages')?>" value="<?=esc($search)?>" required>
                            <button class="soft"><?=cxHtml('Find')?></button>
                        </form>
                    </details>
                </div>
            </div>
            <div data-part="reports"><?php chatReports($s); ?></div>
            <?php if (!$history && $s['canSend'] && $s['room']['kind']==='direct' && chatCalls()) callControls($room); ?>
            <div data-part="pin"><?php chatFragment('pin',$s); ?></div>
            <?php if ($history): ?>
                <div class="cx-history"><span><?=cxHtml($search!==''?'Search results':'Chat history')?></span>
                    <a class="btn soft" href="<?=$latest?>"><?=cxHtml('Back to latest')?></a></div>
            <?php endif; ?>
            <div class="cx-scroll">
                <div data-part="feed" tabindex="0" role="region" aria-label="<?=cxHtml('Messages')?>"><?php chatFeed($s,$before,$search); ?></div>
                <button class="primary cx-jump" type="button" hidden><?=cxHtml('New messages')?> <?=icon('down',16)?></button>
            </div>
            <div class="cx-bottom">
                <div class="cx-status">
                    <span role="status" data-connection><?=cxHtml($history?'History':'Latest messages')?></span>
                    <a href="<?=$latest?>"><?=cxHtml('Refresh')?></a>
                    <?php if (!$history): ?>
                        <?=form('chat-read',$room,'cx-read').chatHidden('message',(int)$last)?>
                        <button class="plain"><?=cxHtml('Mark as read')?></button></form>
                    <?php endif; ?>
                </div>
                <div role="alert" class="cx-error" hidden></div>
                <div role="status" class="cx-saved" hidden></div>
                <div class="cx-sr" aria-live="polite" data-incoming></div>
                <?php if (!$history): ?>
                    <?php if ($s['canSend'] && chatVoiceNotes()): ?>
                    <div data-voice hidden>
                        <?=form('chat-voice',$room,'cx-voice')?>
                        <button type="button" class="soft" data-record><?=cxHtml('Record voice note')?></button>
                        <button type="button" class="soft" data-stop hidden><?=cxHtml('Stop')?></button>
                        <span role="status" data-status></span><audio controls data-playback hidden></audio>
                        <input type="hidden" name="audio">
                        <button type="button" class="soft" data-discard hidden><?=cxHtml('Discard')?></button>
                        <button type="submit" class="primary" data-send hidden><?=cxHtml('Send voice note')?></button></form>
                    </div>
                    <?php endif; ?>
                    <div data-part="composer"><?php chatComposer($s); ?></div>
                <?php else: ?>
                    <a class="more" href="<?=$latest?>"><?=cxHtml('Go to the conversation')?> <?=icon('next',14)?></a>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>
    </div>
    <?php
}

function chatRoomEditor(?array $room,array $teams): void {
    $id=(int)($room['id']??0);
    $kind=$room['kind']??'members';
    echo form('chat-room',$id).chatHidden('from','admin').
        input('name','Room name',$room['name']??'','text',60).
        input('description','Description',$room['description']??'','text',240,false);
    if (!$room) {
        $types=['members'=>'All members','staff'=>'Staff only'];
        if ($teams) $types['group']='One member group';
        echo '<label>'.cxHtml('Who can join').'<select name="kind">'.options($types,$kind).'</select></label>';
        if ($teams) echo '<label class="cx-group">'.cxHtml('Group').' <small>'.cxHtml('For group rooms only').
            '</small><select name="team">'.options([0=>'Choose a group']+$teams,0).'</select></label>';
        echo '<small>'.cxHtml('Room access cannot be widened later. Create a new room to change the audience.').'</small>';
    } else {
        echo chatHidden('kind',$kind).chatHidden('team',(int)$room['team']);
    }
    echo box('locked','Lock room',(bool)($room['locked']??false)).
        '<button class="'.($room?'soft':'primary').'">'.cxHtml($room?'Save room':'Create room').'</button></form>';
}

function chatAdminPage(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    titleBar(cxText('Chat'),chatEnabled()?'<a class="btn soft" href="?p=chat">'.icon('chat').cxHtml('Open chat').'</a>':'');
    if (!chatInstalled()) {
        echo '<section class="card pad"><h2>'.cxHtml('Finish chat setup').'</h2><p>'.
            cxHtml('Back up the forum database. From the application directory, run').' <code>php console.php chat-setup</code>. '.
            cxHtml('Reload this page to configure chat.').'</p></section>';
        return;
    }
    $s=chatAdminState();
    $cfg=$s['settings'];
    ?>
    <div class="admin-dash cx-admin">
        <div class="stack">
            <section class="card pad">
                <h2><?=cxHtml('Chat settings')?></h2>
                <?=form('chat-settings').chatHidden('from','admin')?>
                <?=box('enabled','Enable member chat',(bool)$cfg['enabled'])?>
                <?=box('direct','Allow direct chats between members',(bool)$cfg['direct'])?>
                <?=box('voice','Allow voice notes in chat',setting('chat_voice')==='1')?>
                <small>Recordings use private storage and follow chat retention and upload limits.</small>
                <?=box('calls','Allow voice calls in direct chats',setting('chat_calls')==='1')?>
                <label id="call-setup">Call connection<select name="transport"><?=options(CALL_MODES,callMode())?></select></label>
                <small>Choose Forum HTTPS relay to use this host without another service. It may add delay.
                    Direct calls can reveal participants’ network addresses and require consent on both sides.</small>
                <?php $relayReady=turnReady(); ?>
                <details>
                    <summary>TURN relay setup · <?=$relayReady?'Configuration valid':'Setup needed for TURN only'?></summary>
                    <p>For relay-only WebRTC, ask the server operator to set these values in the forum’s PHP environment.
                        The relay address and shared secret must be managed together.</p>
                    <ul>
                        <li><code>CX_TURN_URL</code> · <?=getenv('CX_TURN_URL')?'Set':'Missing'?>.
                            Use a TURN endpoint such as <code>turns:relay.example.org:5349?transport=tcp</code>.</li>
                        <li><code>CX_TURN_SECRET</code> · <?=preg_match('/^[!-~]{32,512}$/D',(string)getenv('CX_TURN_SECRET'))?'Format valid':'Missing or invalid'?>.
                            Use the same random REST secret as the relay, 32 to 512 printable ASCII characters without spaces. Keep it private.</li>
                        <li><code>CX_TURN_RELAY_IPS</code> · <?=getenv('CX_TURN_RELAY_IPS')?'Set':'Unset'?>.
                            List up to 16 public relay IPv4 addresses separated by commas. Required for hostnames.
                            An IPv4 endpoint defaults to its own address.</li>
                    </ul>
                    <p>Reload PHP and reopen this page. Once the configuration is valid, select TURN relay only, enable direct chats
                        and voice calls, then save. Check a call with two members on different networks.
                        This page checks the settings locally. It cannot confirm connectivity or authentication.</p>
                </details>
                <label><?=cxHtml('Seconds between messages')?>
                    <input type="number" min="0" max="300" name="slow" value="<?=(int)$cfg['slow']?>" required>
                    <small><?=cxHtml('Set to zero to turn off slow mode. Flood limits still apply.')?></small>
                </label>
                <label><?=cxHtml('Keep messages for this many days')?>
                    <input type="number" min="0" max="3650" name="retention" value="<?=(int)$cfg['retention']?>" required>
                    <small><?=cxHtml('Zero keeps history indefinitely. Shortening retention can permanently remove older messages, including pins and direct chats.')?></small>
                </label>
                <small><?=cxHtml('Schedule the following command daily to remove expired messages.')?> <code>php console.php chat-prune</code></small>
                <button class="primary"><?=cxHtml('Save settings')?></button></form>
            </section>
            <section class="card pad"><h2><?=cxHtml('New room')?></h2>
                <?php chatRoomEditor(null,$s['teams']); ?>
            </section>
        </div>
        <div class="stack">
            <section class="card pad">
                <h2><?=cxHtml('Manage rooms')?></h2>
                <p class="muted"><?=cxHtml('Open a room to review reports, pin a message or mute a member. Direct conversations are private to their participants.')?></p>
                <?php foreach ($s['rooms'] as $room):
                    $id=(int)$room['id'];
                    $audience=$room['kind']==='group'?($s['teams'][$room['team']]??'Group'):cxText(chatAudience($room['kind']));
                    ?>
                    <details class="cx-room-edit">
                        <summary><?=esc($room['name'])?> <span class="badge"><?=esc($audience)?></span>
                            <?=$room['locked']?icon('lock',14):''?></summary>
                        <?php if ($cfg['enabled']): ?><a class="more" href="?p=chat&amp;id=<?=$id?>"><?=cxHtml('Open room')?> <?=icon('next',14)?></a><?php endif; ?>
                        <?php chatRoomEditor($room,$s['teams']); ?>
                    </details>
                <?php endforeach; ?>
            </section>
            <section class="card pad"><h2><?=cxHtml('Active mutes')?></h2>
                <small><?=cxHtml('A mute stops a member from sending messages across chat.')?></small>
                <?php if (!$s['mutes']) echo '<p>'.cxHtml('No active mutes.').'</p>';
                foreach ($s['mutes'] as $mute) echo '<div class="cx-mute"><b>'.profileName((int)$mute['uid'],$mute['name']).'</b> · '.
                    chatWhen((int)$mute['until'],'D, j M Y H:i T').form('chat-mute',(int)$mute['uid'],'inline').
                    chatHidden('minutes',0).chatHidden('from','admin').'<button class="soft">'.cxHtml('Lift mute').'</button></form></div>'; ?>
            </section>
        </div>
    </div>
    <?php
}
