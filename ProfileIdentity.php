<?php
declare(strict_types=1);
require_once __DIR__.'/Gallery.php';

const PROFILE_AVATAR_MAX=2097152;

// Keep only local storage keys. A member number is never a filename, and a
// cover may never be served as a side effect of a public author card.
function importedProfileCover(mixed $path,mixed $offset): ?array {
    if (!is_string($path) || strlen($path)>512 || !mb_check_encoding($path,'UTF-8')
        || !preg_match('~^monthly_[0-9]{4}_(?:0[1-9]|1[0-2])/[^\x00-\x1f\x7f/\\\\:]+\.(?:jpe?g|png|gif|webp)$~iD',$path)) return null;
    $y=filter_var($offset,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>100000]]);
    return ['path'=>$path,'offset'=>$y?:0];
}

function profileCover(int $member): ?array {
    if (!visibleProfile($member) || setting('profile_avatars','1')!=='1') return null;
    $raw=value("SELECT h.metadata FROM legacy l JOIN history h ON h.item=l.source_id AND h.dataset='core_member_covers'
        JOIN users u ON u.id=l.local_id WHERE l.kind='members' AND l.local_id=? AND u.blocked=0
        AND length(h.metadata)<=4096 LIMIT 1",[$member]);
    if (!$raw || !chosenRoot('uploads')) return null;
    $cover=json_decode($raw,true,8);
    return importedProfileCover($cover['path']??null,$cover['offset']??null);
}

function serveProfileCover(int $member): never {
    $cover=profileCover($member);
    ensure($cover,'Cover unavailable.',404);
    session_write_close();
    $path=mediaPath('uploads',$cover['path']);
    ensure($path && ($fp=@fopen($path,'rb')),'Cover unavailable.',404);
    try {
        $size=fstat($fp)['size']??0;
        ensure($size>0 && $size<=12*1024*1024,'Cover unavailable.',404);
        $data=stream_get_contents($fp,$size);
        ensure(is_string($data) && strlen($data)===$size,'Cover unavailable.',404);
    } finally {fclose($fp);}
    header('Cache-Control: private, no-store');
    serveRasterPreview($data,false);
}

function profileIdentity(int $member): array {
    return one('SELECT * FROM profile_identity WHERE member=?',[$member])?:[
        'member'=>$member,'avatar_override'=>0,'avatar_file'=>null,'signature'=>'','signature_visible'=>0,
        'show_signatures'=>1,'legacy_reviewed'=>0,'revision'=>0
    ];
}

// fileFor() checks the audience separately, including access to private profiles.
// A removed imported file must stay inaccessible through its old direct URL.
function profileAvatarAllowed(int $member,int $file): bool {
    // A storage change can mark an import pending until the next scan. Direct
    // requests still go through the linked file reader's live integrity checks.
    if (setting('profile_avatars','1')!=='1') return false;
    $identity=profileIdentity($member);
    return $identity['avatar_override']?$identity['avatar_file']===$file:
        (bool)value('SELECT 1 FROM media m JOIN files f ON f.id=m.file WHERE f.avatar=? AND f.id=?',[$member,$file]);
}

function profileAvatarFile(int $member): int {
    return profileAvatarFiles([$member])[$member]??0;
}

// Resolve one current avatar per displayed author in a single read. The
// result holds file numbers only. Serving a file still checks the viewer.
function profileAvatarFiles(array $members): array {
    if (!$members) return [];
    $scope=implode(',',array_map('intval',$members));
    $photos=rows("SELECT chosen.avatar,chosen.photo,m.state FROM (
        SELECT f.avatar,MAX(f.id) photo FROM files f LEFT JOIN media m ON m.file=f.id
        LEFT JOIN profile_identity p ON p.member=f.avatar WHERE f.avatar IN ($scope)
        AND COALESCE((SELECT value FROM settings WHERE name='profile_avatars'),'1')='1'
        AND (p.avatar_file=f.id OR (COALESCE(p.avatar_override,0)=0 AND
            (m.state IN ('present','verified') OR (m.state IN ('pending','size mismatch') AND m.root='uploads'))))
        GROUP BY f.avatar) chosen LEFT JOIN media m ON m.file=chosen.photo");
    $result=[];
    foreach ($photos as $photo) {
        if (in_array($photo['state'],['pending','size mismatch'],true) && !($root??=(bool)chosenRoot('uploads'))) continue;
        $result[(int)$photo['avatar']]=(int)$photo['photo'];
    }
    return $result;
}

function profileHasAvatar(array $identity): bool {
    return $identity['avatar_override']?(bool)$identity['avatar_file']:
        (bool)value('SELECT 1 FROM files WHERE avatar=? LIMIT 1',[$identity['member']]);
}

// This only drops the local override. The source tree and legacy records are
// read-only. A matching attachment may still own the same object and chunks.
function clearProfileAvatar(int $member): void {
    global $db;
    ensure($db->inTransaction(),'Profile changes require a transaction.',500);
    $file=one('SELECT f.id,f.digest FROM profile_identity p JOIN files f ON f.id=p.avatar_file
        WHERE p.member=? AND f.avatar=p.member AND f.digest IS NOT NULL',[$member]);
    query('INSERT INTO profile_identity(member,avatar_override,revision) VALUES(?,1,1)
        ON CONFLICT(member) DO UPDATE SET avatar_override=1,avatar_file=NULL,revision=revision+1',[$member]);
    if (!$file) return;
    query('DELETE FROM files WHERE id=? AND avatar=?',[$file['id'],$member]);
    if (!value('SELECT 1 FROM files WHERE digest=? LIMIT 1',[$file['digest']])) {
        query('DELETE FROM chunks WHERE digest=?',[$file['digest']]);
        query('DELETE FROM objects WHERE digest=?',[$file['digest']]);
    }
}

function clearProfileIdentity(int $member): void {
    clearProfileAvatar($member);
    query("DELETE FROM history WHERE dataset='core_member_covers'
        AND item IN (SELECT source_id FROM legacy WHERE kind='members' AND local_id=?)",[$member]);
    query("UPDATE profile_identity SET signature='',signature_visible=0,show_signatures=1,legacy_reviewed=1 WHERE member=?",[$member]);
}

function profileAvatarTypes(): array {
    if (Assurance::restricted() || setting('profile_avatars','1')!=='1') return [];
    return galleryUploadTypes();
}

function profileAvatarPng(string $bytes,string $name): string {
    $types=profileAvatarTypes();
    ensure($types,'Avatar uploads are unavailable.',403);
    ensure($bytes!=='' && strlen($bytes)<=PROFILE_AVATAR_MAX,'Choose an image up to 2 MiB.');
    checkPostFile($name,$bytes,$types);
    [$width,$height]=getimagesizefromstring($bytes);
    ensure(max($width,$height)<=8192 && $width*$height<=12000000,'Use an image up to 12 megapixels and 8192 pixels per side.');
    $limit=ini_parse_quantity(ini_get('memory_limit'));
    ensure($limit<=0 || memory_get_usage(true)+6*$width*$height+4194304<$limit,'Use a smaller photo for this server.');
    $source=@imagecreatefromstring($bytes);
    ensure($source && imagesx($source)===$width && imagesy($source)===$height,'Cannot decode this image.');
    $crop=min($width,$height);
    $edge=min(256,$crop);
    $canvas=imagecreatetruecolor($edge,$edge);
    ensure($canvas,'Image processing is unavailable.',503);
    imagealphablending($canvas,false);
    imagesavealpha($canvas,true);
    ensure(imagecopyresampled($canvas,$source,0,0,intdiv($width-$crop,2),intdiv($height-$crop,2),
        $edge,$edge,$crop,$crop),'Cannot resize this image.');
    ob_start();
    try {
        $ok=@imagepng($canvas,null,6);
        $png=ob_get_contents();
    } finally {ob_end_clean();}
    ensure($ok && is_string($png) && $png!=='','Cannot encode this image.');
    return $png;
}

function saveProfileAvatar(int $member): void {
    $upload=$_FILES['avatar']??null;
    ensure(is_array($upload) && ($upload['error']??null)===UPLOAD_ERR_OK && is_string($upload['name']??null)
        && is_string($upload['tmp_name']??null) && is_uploaded_file($upload['tmp_name'])
        && ($upload['size']??0)>0 && $upload['size']<=PROFILE_AVATAR_MAX,'Choose an image up to 2 MiB.');
    $bytes=file_get_contents($upload['tmp_name'],false,null,0,PROFILE_AVATAR_MAX+1);
    ensure(is_string($bytes) && strlen($bytes)===$upload['size'],'Could not read the complete image.');
    $png=profileAvatarPng($bytes,$upload['name']);
    $size=strlen($png);
    $digest=hash('sha256',$png);
    // Free only unshared storage before testing the new total. Any failure
    // rolls back both the previous image and the member's daily allowance.
    clearProfileAvatar($member);
    chargeMemberUpload($member,max($size,strlen($bytes)),value('SELECT 1 FROM objects WHERE digest=?',[$digest])?0:$size);
    $stream=fopen('php://memory','w+b');
    try {
        ensure(fwrite($stream,$png)===$size && rewind($stream),'Could not prepare the image.',503);
        $file=putObject('avatar',$member,'avatar.png',$stream,$size,$digest);
    } finally {fclose($stream);}
    query('UPDATE profile_identity SET avatar_file=? WHERE member=?',[$file,$member]);
}

function profileSignatureText(string $text): string {
    $text=str_replace(["\r\n","\r"],"\n",$text);
    ensure(mb_check_encoding($text,'UTF-8') && mb_strlen($text)<=300 && substr_count($text,"\n")<4,
        'Use up to 300 characters on four lines.');
    // Signatures repeat below existing posts. Keep them plain even on sites
    // that allow links and inline media in normal discussions.
    $plain=preg_replace('/[\p{Cf}\p{Mn}]/u','',$text);
    ensure(!preg_match('~[\x00-\x09\x0B-\x1F\x7F-\x9F\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]~u',$text)
        && !preg_match('~(?:<[/!?a-z]|\[/?(?:img|url|media|email)\b|://|//|www\.|\b(?:data|mailto|javascript):|\b[\p{L}\p{N}_-]+[.。][\p{L}]{2,}\b)~iu',$plain),
        'Use plain text without links, markup or control characters.');
    return trim($text);
}

// Only the account holder's own imported field is eligible. Decode HTML into
// an editable plain-text suggestion. No source markup or linked content runs.
function profileLegacySignature(int $member): string {
    $row=value("SELECT original FROM legacy WHERE kind='members' AND local_id=?
        AND length(original)<=131072 LIMIT 1",[$member]);
    if (!$row) return '';
    $data=json_decode($row,true,32);
    $text=$data['profile']['signature']??$data['signature']??'';
    if (!is_string($text) || trim($text)==='') return '';
    $text=html_entity_decode($text,ENT_QUOTES|ENT_HTML5,'UTF-8');
    $text=preg_replace('~<(script|style|iframe|object)\b[^>]*>.*?</\1\s*>~is','',$text)??'';
    $text=preg_replace('~<(?:br\b[^>]*|/p|/div|/li)\s*>~i',"\n",$text)??'';
    $text=preg_replace('~\[(img|media)\b[^]]*\].*?\[/\1\]|\[/?[a-z][^]\r\n]*\]~is','',strip_tags($text))??'';
    $text=preg_replace('~(?:[a-z][a-z0-9+.-]*://|www\.)\S+~i','',$text)??'';
    $text=preg_replace('/(?!\n)[\p{Cc}\p{Cf}]/u','',str_replace("\r","\n",$text))??'';
    $lines=preg_split('/\R+/u',trim($text))?:[];
    return mb_substr(trim(implode("\n",array_slice($lines,0,4))),0,300);
}

function profileMayModerate(array $subject): bool {
    global $admin,$staff,$me;
    return $staff && $subject['id']!==1 && $subject['id']!==($me['id']??0) && $subject['role']!=='admin'
        && ($admin || ($subject['role']==='member' && $subject['listed'] && !$subject['blocked']));
}

function profileIdentityAction(string $action,int $id): string {
    global $admin,$db;
    ensure($db->inTransaction(),'Profile changes require a transaction.',500);
    $actor=member();
    if ($action==='identity-policy') {
        ensure($admin,'Administrator access required.',403);
        foreach (['profile_avatars','profile_signatures'] as $key) configure($key,isset($_POST[$key])?'1':'0');
        audit($actor,'Updated profile policy · avatars '.setting('profile_avatars').' · signatures '.setting('profile_signatures'));
        $_SESSION['notice']='Profile settings saved.';
        return '?p=admin-members';
    }
    $target=$id?:$actor;
    $moderating=$target!==$actor;
    if ($moderating) {
        ensure(in_array($action,['identity-remove-avatar','identity-remove-signature'],true),'Access denied.',403);
        $subject=one('SELECT id,role,blocked,listed FROM users WHERE id=?',[$target]);
        ensure($subject && profileMayModerate($subject),'Access denied.',403);
    }
    $identity=profileIdentity($target);
    ensure(field('profile_revision',18)===(string)$identity['revision'],'Profile changed. Reload and try again.',409);
    switch ($action) {
        case 'identity-avatar':
            saveProfileAvatar($actor);
            break;
        case 'identity-remove-avatar':
            ensure(profileHasAvatar($identity) && (!$moderating || $admin || profileAvatarFile($target)),
                'Avatar unavailable.',404);
            clearProfileAvatar($target);
            break;
        case 'identity-signature':
            ensure(setting('profile_signatures','1')==='1','Signatures are disabled.',403);
            ensure(isset($_POST['signature']),'Enter a signature.');
            $text=profileSignatureText(field('signature',304,false));
            $visible=(int)($text!=='' && isset($_POST['signature_visible']));
            query('INSERT INTO profile_identity(member,signature,signature_visible,legacy_reviewed,revision)
                VALUES(?,?,?,1,1) ON CONFLICT(member) DO UPDATE SET signature=excluded.signature,
                signature_visible=excluded.signature_visible,legacy_reviewed=1,revision=revision+1',[$actor,$text,$visible]);
            break;
        case 'identity-remove-signature':
            ensure($identity['signature']!=='' && (!$moderating ||
                ($identity['signature_visible'] && ($admin || setting('profile_signatures','1')==='1'))),'Signature unavailable.',404);
            query("UPDATE profile_identity SET signature='',signature_visible=0,legacy_reviewed=1,revision=revision+1 WHERE member=?",[$target]);
            break;
        case 'identity-reader':
            query('INSERT INTO profile_identity(member,show_signatures,revision) VALUES(?,?,1)
                ON CONFLICT(member) DO UPDATE SET show_signatures=excluded.show_signatures,revision=revision+1',
                [$actor,(int)isset($_POST['show_signatures'])]);
            break;
        default: throw new Problem('Unknown action.',400);
    }
    if ($moderating) {
        audit($actor,($action==='identity-remove-avatar'?'Removed avatar':'Removed signature')." for member #$target");
        $_SESSION['notice']='Profile updated.';
        return $admin?'?p=admin-members&id='.$target:'?p=member&id='.$target;
    }
    $_SESSION['notice']='Profile settings saved.';
    return '?p=settings#profile-identity';
}

function profileSignatureEnabled(): bool {
    global $me;
    return setting('profile_signatures','1')==='1' && (!$me || profileIdentity($me['id'])['show_signatures']);
}

function profileSignatureHtml(string $text): string {
    if ($text==='') return '';
    return '<div class="profile-signature" dir="auto" role="note" aria-label="'.cxHtml('Signature').'">'.esc($text).'</div>';
}

// A remote signature image must not cause visitors to contact its host.
// Only a locally reviewed raster copy is eligible, and only its owner can see it.
function signatureImageSource(int $member): ?array {
    $row=one("SELECT l.original FROM legacy l JOIN users u ON u.id=l.local_id
        LEFT JOIN profile_identity pi ON pi.member=u.id WHERE l.kind='members' AND u.id=?
        AND u.blocked=0 AND COALESCE(pi.legacy_reviewed,0)=0 AND length(l.original)<=131072",[$member]);
    $html=json_decode($row['original']??'{}',true,32)['profile']['signature']??'';
    if (!is_string($html) || stripos($html,'<img')===false || !class_exists(DOMDocument::class)) return null;
    $dom=new DOMDocument();
    if (!@$dom->loadHTML($html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) return null;
    $images=$dom->getElementsByTagName('img');
    if ($images->length!==1) return null;
    $image=$images->item(0);
    $href='';
    for ($node=$image->parentNode;$node instanceof DOMElement;$node=$node->parentNode) {
        if ($node->tagName==='a') {$href=$node->getAttribute('href');break;}
    }
    $source=preg_match('~^<___base_url___>/files/file/([1-9][0-9]{0,17})(?:-[^/?#]*)?/?$~D',$href,$m)?$m[1]:null;
    $key=hash('sha256',$member."\0".$html);
    return ['path'=>dataDir().'/signature-previews/'.$key.'.png','download'=>$source];
}

function stageSignatureImage(int $member,string $file): void {
    ensure(PHP_SAPI==='cli' && extension_loaded('gd') && $member>0,'Use the CLI with GD enabled.');
    $source=signatureImageSource($member);
    ensure($source && is_file($file) && !is_link($file) && !str_contains($file,'://'),'Provide a reviewed local image for a pending imported signature.');
    $bytes=file_get_contents($file,false,null,0,2097153);
    $info=is_string($bytes)?@getimagesizefromstring($bytes):false;
    ensure($info && strlen($bytes)<=2097152 && $info[0]<=4096 && $info[1]<=2048 && $info[0]*$info[1]<=4000000
        && in_array($info[2],[IMAGETYPE_PNG,IMAGETYPE_JPEG,IMAGETYPE_GIF,IMAGETYPE_WEBP],true),'Choose a smaller valid raster image.');
    $image=@imagecreatefromstring($bytes);
    ensure($image && imagesx($image)===$info[0] && imagesy($image)===$info[1],'Cannot decode signature image.');
    imagesavealpha($image,true);
    $dir=dirname($source['path']);
    ensure(!is_link($dir) && (is_dir($dir) || mkdir($dir,0700)),'Cannot prepare private signature storage.');
    $temp=$dir.'/'.bin2hex(random_bytes(16)).'.tmp';
    try {
        ensure(imagepng($image,$temp,6) && filesize($temp)<=4194304 && rename($temp,$source['path']),'Cannot store this signature image.');
    } finally {if (is_file($temp)) unlink($temp);}
}

function privateSignatureImage(int $member,bool $serve=false): string {
    global $me,$admin;
    if (!$member || ($me['id']??0)!==$member || !profileSignatureEnabled() || !is_dir(dataDir().'/signature-previews')) return '';
    $source=signatureImageSource($member);
    if (!$source || !is_file($source['path']) || is_link($source['path']) || is_link(dirname($source['path']))) return '';
    if ($serve) {
        session_write_close();
        header('Cache-Control: private, no-store');
        header('Content-Security-Policy: default-src \'none\'; sandbox');
        header('Content-Type: image/png');
        header('X-Content-Type-Options: nosniff');
        readfile($source['path']);
        exit;
    }
    $image='<img loading="lazy" src="?p=signature-image&amp;id='.$member.'" alt="'.cxHtml('Signature').'">';
    if ($source['download']) {
        $d=one("SELECT d.id,d.collection,d.hidden,d.paid FROM downloads d JOIN legacy l ON l.local_id=d.id
            WHERE l.kind='downloads' AND l.source_id=?",[$source['download']]);
        if ($d && $d['hidden']!==4 && ($admin || (!$d['hidden'] && !$d['paid'])) && isset(collectionsFor($me)[$d['collection']]))
            $image='<a href="?p=downloads&amp;id='.$d['id'].'">'.$image.'</a>';
    }
    return '<div class="profile-signature private-signature" aria-label="Private signature preview">'.$image.'</div>';
}

function profileIdentityForm(string $action,array $identity,int $target=0): string {
    return form('identity-'.$action,$target).'<input type="hidden" name="profile_revision" value="'.$identity['revision'].'">';
}

function profileRemoveButton(array $identity,string $part,int $target=0): string {
    return profileIdentityForm('remove-'.$part,$identity,$target).
        '<div><button class="soft">'.cxHtml($part==='avatar'?'Remove avatar':'Remove signature').'</button></div></form>';
}

function profileSignatureForm(array $identity,?string $draft=null): string {
    return profileIdentityForm('signature',$identity).
        '<label>'.cxHtml('Signature').'<textarea name="signature" maxlength="300" rows="4" dir="auto">'.
        esc($draft??$identity['signature']).'</textarea></label>'.
        '<small>'.cxHtml('Plain text only. Use up to 300 characters on four lines, without links.').'</small>'.
        box('signature_visible','Show my signature on my profile and posts',$draft===null && $identity['signature_visible']).
        '<div><button class="primary">'.cxHtml($draft===null?'Save signature':'Save reviewed signature').'</button></div></form>';
}

function profileIdentityControls(): void {
    global $me;
    $member=member();
    $identity=profileIdentity($member);
    $types=profileAvatarTypes();
    $signatures=setting('profile_signatures','1')==='1';
    ?>
    <section class="card pad stack" id="profile-identity">
        <div class="row profile-photo"><?=avatar($me['name'],$member)?><div class="grow"><h2><?=cxHtml('Avatar')?></h2>
            <small><?=cxHtml($me['listed']?'Your profile is listed.':'Your profile is hidden from the directory.')?></small>
        </div></div>
        <?php if ($types):?>
            <?=profileIdentityForm('avatar',$identity)?>
            <label><?=cxHtml('Choose an image')?><input type="file" name="avatar" accept="<?=esc(implode(',',array_unique($types)))?>" required></label>
            <small><?=esc(strtoupper(implode(', ',array_keys($types))))?> · <?=cxHtml('Up to 2 MiB and 12 megapixels. We crop the center to a square.')?></small>
            <div><button class="primary"><?=cxHtml(profileHasAvatar($identity)?'Replace avatar':'Upload avatar')?></button></div></form>
        <?php else:?><small><?=cxHtml('Avatar uploads are unavailable.')?></small><?php endif;?>
        <?php if (profileHasAvatar($identity)) echo profileRemoveButton($identity,'avatar');?>
    </section>
    <section class="card pad stack" id="profile-signature">
        <h2><?=cxHtml('Forum signature')?></h2>
        <?php if ($signatures):?>
            <?php if ($image=privateSignatureImage($member)):?>
            <?=$image?><small>Only you can see this imported signature image. Saving a new signature replaces it.</small>
            <?php endif;?>
            <?=profileSignatureForm($identity)?>
            <?php if (!$identity['legacy_reviewed'] && ($draft=profileLegacySignature($member))!==''):?>
                <details><summary><?=cxHtml('Review imported signature')?></summary>
                    <p><?=cxHtml('This suggestion is private. Review the shortened text and choose whether to publish it before saving.')?></p>
                    <?=profileSignatureForm($identity,$draft)?>
                </details>
            <?php endif;?>
        <?php else:?><small><?=cxHtml('Signatures are disabled.')?></small><?php endif;?>
        <?php if ($identity['signature']!=='') echo profileRemoveButton($identity,'signature');?>
        <?php if ($signatures):?>
            <hr><?=profileIdentityForm('reader',$identity)?>
            <?=box('show_signatures','Show signatures when I read profiles and posts',(bool)$identity['show_signatures'])?>
            <div><button class="soft"><?=cxHtml('Save reading preference')?></button></div></form>
        <?php endif;?>
    </section>
    <?php
}

function profileModerationControls(array $subject): void {
    global $admin;
    if (!profileMayModerate($subject)) return;
    $member=$subject['id'];
    $identity=profileIdentity($member);
    $photo=$admin?profileHasAvatar($identity):profileAvatarFile($member);
    $signature=$identity['signature']!=='' && $identity['signature_visible'] && ($admin || setting('profile_signatures','1')==='1');
    if (!$photo && !$signature) return;
    echo '<details class="profile-moderation"><summary>'.cxHtml('Moderate profile').'</summary><div class="stack">';
    if ($photo) echo profileRemoveButton($identity,'avatar',$member);
    if ($signature) {
        if ($admin) echo profileSignatureHtml($identity['signature']);
        echo profileRemoveButton($identity,'signature',$member);
    }
    echo '</div></details>';
}

function profilePolicyControls(): void {
    echo '<details class="card pad"><summary>'.cxHtml('Avatars and signatures').'</summary>'.
        form('identity-policy').box('profile_avatars','Allow avatars',setting('profile_avatars','1')==='1').
        box('profile_signatures','Allow signatures',setting('profile_signatures','1')==='1').
        '<small>'.cxHtml('Turning a feature off hides existing content and pauses new submissions. Members can still remove their own content.').'</small>'.
        '<div><button class="soft">'.cxHtml('Save changes').'</button></div></form></details>';
}
