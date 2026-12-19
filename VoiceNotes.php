<?php
declare(strict_types=1);
require_once __DIR__.'/StorageBudgets.php';

// Chat setup owns this extension on all four database paths. Keep audio out
// of the message list, browser cache and public filesystem.
function voiceInstall(PDO $db): void {
    $text=isMysql($db)?'MEDIUMTEXT':'TEXT';
    $db->exec("CREATE TABLE IF NOT EXISTS chat_audio (
        message_id BIGINT PRIMARY KEY, duration INTEGER NOT NULL,
        bytes INTEGER NOT NULL, stored_bytes INTEGER NOT NULL, audio $text NOT NULL,
        FOREIGN KEY(message_id) REFERENCES chat_messages(id) ON DELETE CASCADE,
        CHECK(duration BETWEEN 1 AND 30), CHECK(bytes BETWEEN 8044 AND 960044),
        CHECK(stored_bytes BETWEEN 10728 AND 1280060)
    )".(isMysql($db)?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin':''));
    if (!$db->query("SELECT value FROM settings WHERE name='chat_audio_schema'")->fetchColumn())
        $db->exec("INSERT INTO settings(name,value) VALUES('chat_audio_schema','1')");
}

// Accept a single uncompressed format. Validate every header byte against
// the actual sample length, excluding metadata, extra chunks and codecs.
function voiceDecode(mixed $encoded): string {
    $invalid='Use a recorded voice note from a quarter second to 30 seconds long.';
    ensure(is_string($encoded) && strlen($encoded)>=10728 && strlen($encoded)<=1280060,$invalid);
    $audio=base64_decode($encoded,true);
    ensure(is_string($audio) && base64_encode($audio)===$encoded,$invalid);
    $data=strlen($audio)-44;
    ensure($data>=8000 && $data<=960000 && $data%2===0,$invalid);
    $header='RIFF'.pack('V',$data+36).'WAVEfmt '.pack('VvvVVvv',16,1,1,16000,32000,2,16).'data'.pack('V',$data);
    ensure(substr($audio,0,44)===$header,$invalid);
    return $audio;
}

function voiceSend(int $room): string {
    global $db;
    $uid=member();
    ensure($db->inTransaction(),'Send voice notes inside a chat transaction.',500);
    ensure(chatVoiceNotes() && setting('chat_audio_schema')==='1','Voice notes unavailable.',404);
    $encoded=$_POST['audio']??null;
    $length=strlen(voiceDecode($encoded));
    $stored=strlen($encoded);
    $duration=intdiv($length-44+31999,32000);

    // The caller owns one serialized forum write. Send through the regular
    // gates and roll back the message with any failed storage check.
    $submitted=$_POST;
    try {
        $_POST=['body'=>'Voice message'];
        $next=chatChange('chat-send',$room);
    } finally {$_POST=$submitted;}
    $id=(int)value('SELECT id FROM chat_messages WHERE room=? AND author=? ORDER BY id DESC LIMIT 1',[$room,$uid]);
    ensure($id>0,'The voice note could not be attached.',500);
    $limits=postUploadLimits($uid);
    ensure($limits['count'] && $limits['bytes'],'Uploads are unavailable for your group.',403);
    ensure($length<=min($limits['bytes'],$limits['total']),'Record a shorter voice note.');
    ensure($limits['retained']===null || $length<=$limits['retained'],'Stored attachment allowance reached.');
    // Charge the actual WAV size to the member. The community total includes
    // the larger encoded representation on disk.
    $budget=storageBudget();
    ensure(!$budget['total_mib'] || $stored<=$budget['total_mib']*STORAGE_MIB-$budget['used'],
        'Community media storage limit reached.');
    chargeMemberUpload($uid,$length,$length);
    query('INSERT INTO chat_audio(message_id,duration,bytes,stored_bytes,audio) VALUES(?,?,?,?,?)',
        [$id,$duration,$length,$stored,$encoded]);
    return $next;
}

function voiceRead(int $id): string {
    member();
    $unavailable='Voice note unavailable.';
    ensure($id>0 && chatVoiceNotes() && setting('chat_audio_schema')==='1',$unavailable,404);
    $settings=chatSettings();
    $room=(int)value('SELECT room FROM chat_messages WHERE id=? AND created>=?',[$id,chatCutoff($settings)]);
    ensure($room>0,$unavailable,404);
    chatRoom($settings,$room);
    // Avoid reading the payload until the audience and retention checks pass.
    $record=one('SELECT a.bytes,a.audio FROM chat_audio a JOIN chat_messages m ON m.id=a.message_id
        WHERE a.message_id=? AND m.room=? AND m.created>=?',[$id,$room,chatCutoff($settings)]);
    ensure($record,$unavailable,404);
    try {$audio=voiceDecode($record['audio']);}
    catch (Problem) {throw new Problem($unavailable,404);}
    ensure(strlen($audio)===(int)$record['bytes'],$unavailable,404);
    return $audio;
}

function serveVoice(int $id): never {
    ensure(in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true),'Method not allowed.',405);
    $audio=voiceRead($id);
    session_write_close();
    header('Cache-Control: private, no-store');
    header('Content-Type: audio/wav');
    header('Content-Disposition: inline; filename="voice-note.wav"');
    header('X-Content-Type-Options: nosniff');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    ob_clean();
    $range=downloadRange(strlen($audio),$_SERVER['HTTP_RANGE']??null);
    if ($range!==null && $_SERVER['REQUEST_METHOD']==='GET') echo substr($audio,...$range);
    ob_end_flush();
    exit;
}
