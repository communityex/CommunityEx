<?php
declare(strict_types=1);
require_once __DIR__.'/GroupLimits.php';

const STORAGE_MIB=1048576;

// Run once inside the schema upgrade. A large site pays for one metadata scan,
// then every upload checks a single counter row and at most one member row.
function installStorageBudgets(PDO $db): void {
    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS storage_budget (
            id INTEGER PRIMARY KEY CHECK(id=1),
            daily_mib INTEGER NOT NULL DEFAULT 50 CHECK(daily_mib>=0),
            total_mib INTEGER NOT NULL DEFAULT 10240 CHECK(total_mib>=0),
            database_bytes INTEGER NOT NULL CHECK(database_bytes>=0),
            folder_bytes INTEGER NOT NULL CHECK(folder_bytes>=0),
            gallery_bytes INTEGER NOT NULL CHECK(gallery_bytes>=0)
        );
        CREATE TABLE IF NOT EXISTS member_upload_usage (
            member INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
            day INTEGER NOT NULL,
            bytes INTEGER NOT NULL CHECK(bytes>0)
        );
        INSERT OR IGNORE INTO storage_budget(id,database_bytes,folder_bytes,gallery_bytes)
        SELECT 1,
            (SELECT coalesce(sum(bytes),0) FROM objects),
            (SELECT coalesce(sum(f.bytes),0) FROM native_files n JOIN files f ON f.id=n.file),
            (SELECT coalesce(sum(bytes+length(thumb)),0) FROM gallery_images)
        WHERE NOT EXISTS(SELECT 1 FROM storage_budget WHERE id=1);

        CREATE TRIGGER IF NOT EXISTS storage_file_resize AFTER UPDATE OF bytes ON files
        WHEN NEW.bytes<>OLD.bytes AND EXISTS(SELECT 1 FROM native_files WHERE file=NEW.id) BEGIN
            UPDATE storage_budget SET folder_bytes=folder_bytes+NEW.bytes-OLD.bytes WHERE id=1;
        END;
        SQL);

    // Count an object once even when many posts reference it. A folder upload
    // always has its own file. Gallery review and visibility never free bytes.
    foreach ([
        ['objects','database_bytes','bytes','NEW.bytes'],
        ['native_files','folder_bytes','file','(SELECT bytes FROM files WHERE id=NEW.file)'],
        ['gallery_images','gallery_bytes','bytes,thumb','(NEW.bytes+length(NEW.thumb))']
    ] as [$table,$column,$fields,$added]) {
        $removed=str_replace('NEW.','OLD.',$added);
        $db->exec("
            CREATE TRIGGER IF NOT EXISTS storage_{$table}_add AFTER INSERT ON $table BEGIN
                UPDATE storage_budget SET $column=$column+$added WHERE id=1;
            END;
            CREATE TRIGGER IF NOT EXISTS storage_{$table}_remove AFTER DELETE ON $table BEGIN
                UPDATE storage_budget SET $column=$column-$removed WHERE id=1;
            END;
            CREATE TRIGGER IF NOT EXISTS storage_{$table}_resize AFTER UPDATE OF $fields ON $table BEGIN
                UPDATE storage_budget SET $column=$column+$added-$removed WHERE id=1;
            END;
        ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn()<10) $db->exec('PRAGMA user_version=10');
}

function storageBudget(): array {
    $row=one('SELECT *,database_bytes+folder_bytes+gallery_bytes AS used FROM storage_budget WHERE id=1');
    ensure($row,'Storage accounting is unavailable. Contact an administrator.',503);
    if (setting('chat_audio_schema')==='1') {
        $voice=(int)value('SELECT COALESCE(SUM(stored_bytes),0) FROM chat_audio');
        $row['used']+=$voice;
        $row['database_bytes']+=$voice;
    }
    return $row;
}

// Call only from the upload write transaction. A failed save or preview
// rolls back the member charge and all physical byte counters together.
function chargeMemberUpload(int $member,int $submitted,int $additional): void {
    global $db;
    ensure($db->inTransaction() && $submitted>0 && $additional>=0 && $additional<=$submitted,
        'Upload accounting requires a valid transaction.',500);
    $budget=storageBudget();
    $total=$budget['total_mib']*STORAGE_MIB;
    ensure(!$total || !$additional || $additional<=$total-$budget['used'],
        'This upload would exceed the community storage limit. Contact an administrator.',422);
    // Offline posts can be authorless. Web uploads must be attributed to an account.
    if (!$member && PHP_SAPI==='cli') return;
    ensure($member>0,'Sign in to upload files.',403);
    $day=intdiv(time(),86400);
    $used=(int)value('SELECT bytes FROM member_upload_usage WHERE member=? AND day=?',[$member,$day]);
    $limit=groupDailyLimit($budget['daily_mib'],memberGroupLimits($member)['upload_mib']);
    ensure($limit!==0,'Uploads are unavailable for your group.',403);
    ensure($limit===null || $submitted<=$limit*STORAGE_MIB-$used,
        'This upload would exceed your daily allowance. Try a smaller file or wait until midnight UTC.',429);
    // Keep only the last active UTC day per account. Count uploads while the
    // daily limit is off so re-enabling it cannot issue a second allowance.
    query('INSERT INTO member_upload_usage(member,day,bytes) VALUES(?,?,?)
        ON CONFLICT(member) DO UPDATE SET day=excluded.day,bytes=excluded.bytes',
        [$member,$day,$used+$submitted]);
}

function chargePostUpload(int $post,int $length,string $bytes): void {
    $author=(int)value('SELECT author FROM posts WHERE id=?',[$post]);
    $duplicate=setting('attachment_store','database')==='database'
        && value('SELECT 1 FROM objects WHERE digest=?',[hash('sha256',$bytes)]);
    chargeMemberUpload($author,$length,$duplicate?0:$length);
}

function saveStorageBudgets(int $uid): string {
    global $admin,$me,$db;
    ensure($admin && ($me['id']??0)===$uid,'Administrator access required.',403);
    ensure($db->inTransaction(),'Save upload limits within the settings transaction.',500);
    $limit=static function(string $key): int {
        $raw=field($key,16);
        ensure(preg_match('/^[0-9]+$/D',$raw) && (int)$raw<=intdiv(PHP_INT_MAX,STORAGE_MIB),
            'Enter a whole number of MiB, or zero for no limit.');
        return (int)$raw;
    };
    $daily=$limit('daily_mib');
    $total=$limit('total_mib');
    $current=storageBudget();
    query('UPDATE storage_budget SET daily_mib=?,total_mib=? WHERE id=1',[$daily,$total]);
    audit($uid,"Changed upload limits to $daily MiB per account per UTC day and $total MiB in total (0 = unlimited)");
    $_SESSION['notice']='Upload limits saved.'.($total && $current['used']>=$total*STORAGE_MIB
        ?' The storage limit is already reached. Uploads that require more space will be refused.':'');
    return '?p=storage#budgets';
}

function storageBudgetControls(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $usage=storageBudget();
    $size=static fn(int $bytes): string => $bytes<STORAGE_MIB
        ? number_format($bytes).' bytes' : number_format($bytes/STORAGE_MIB,2).' MiB';
    $max=intdiv(PHP_INT_MAX,STORAGE_MIB);
    $limit=$usage['total_mib']*STORAGE_MIB;
    ?>
    <section id="budgets" class="card pad">
    <h2>Upload limits</h2>
    <p><strong><?=$size($usage['used'])?> stored</strong> · <?=$limit?$size(max(0,$limit-$usage['used'])).' available within the limit':'No community limit'?></p>
    <?php foreach (['database_bytes'=>'Database files','folder_bytes'=>'Private folder attachments','gallery_bytes'=>'Gallery photos and thumbnails'] as $key=>$label): ?>
        <div class="row stat"><span><?=$label?></span><b><?=$size($usage[$key])?></b></div>
    <?php endforeach; ?>
    <p>Linked files on existing storage are excluded. Check free disk space separately on the server.</p>
    <?php if ($limit && $usage['used']>=$limit): ?>
        <p class="notice">The community storage limit is reached. Uploads requiring more space are paused.</p>
    <?php endif; ?>
    <?=form('storage-budgets')?>
        <label>Per account per day (MiB)
            <input type="number" name="daily_mib" min="0" max="<?=$max?>" step="1" required value="<?=$usage['daily_mib']?>">
        </label>
        <small>Members and staff share the same rules. Each account gets a fresh allowance at midnight UTC. Repeat uploads count each time.</small>
        <label>Community media storage (MiB)
            <input type="number" name="total_mib" min="0" max="<?=$max?>" step="1" required value="<?=$usage['total_mib']?>">
        </label>
        <small>Set either value to zero for no limit. 1,024 MiB equals 1 GiB. Lowering a limit leaves existing content in place.</small>
        <button class="primary">Save upload limits</button>
    </form></section>
    <?php
}
