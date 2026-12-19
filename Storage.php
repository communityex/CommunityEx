<?php
declare(strict_types=1);

const STORAGE=['downloads'=>'Download packages','screenshots'=>'Download screenshots','uploads'=>'Forum uploads'];
require_once __DIR__.'/ForumRoot.php';

// These controls have no form or names. The browser can create a profile,
// while only the CLI operator can install it or authorize a transfer.
function mediaProfileGuide(): void {
    ?>
    <details class="card pad" id="media-profile">
        <summary><strong>Import remote files with SFTP, FTPS or FTP</strong></summary>
        <p>Use this when your media is on another server. Create one profile per library. The browser creates the JSON file locally. This page never tests the connection or sends these fields to the server.</p>
        <p>Use a read-only account. Keep passwords, private keys and passphrases out of this page.</p>
        <noscript><p class="notice">Enable JavaScript to build the profile, or follow the examples in <code>MEDIA-IMPORT.md</code>.</p></noscript>
        <fieldset id="media-profile-fields" class="poll" disabled>
            <legend>1. Choose a library and connection</legend>
            <div class="block-fields">
                <label>Library<select id="media-library">
                    <option value="uploads">Forum uploads</option>
                    <option value="downloads">Download packages</option>
                    <option value="screenshots">Download screenshots</option>
                </select></label>
                <label>Profile name<input id="media-name" required maxlength="32" value="old-uploads" autocomplete="off" spellcheck="false" aria-describedby="media-name-help">
                    <small id="media-name-help">Start with a lowercase letter. Use lowercase letters, numbers, underscores or hyphens.</small></label>
                <label>Protocol<select id="media-protocol">
                    <option value="sftp">SFTP over SSH</option>
                    <option value="ssh">SSH with the SFTP subsystem</option>
                    <option value="ftps">FTPS with explicit TLS</option>
                    <option value="ftps-implicit">FTPS with implicit TLS</option>
                    <option value="ftp">FTP without encryption</option>
                </select></label>
                <label>Port<input id="media-port" type="number" required min="1" max="65535" step="1" value="22" autocomplete="off"></label>
                <label>Host name or IPv4 address<input id="media-host" required maxlength="253" placeholder="files.example.org" autocomplete="off" spellcheck="false"></label>
                <label>Remote username<input id="media-user" required maxlength="255" placeholder="media-reader" autocomplete="off" spellcheck="false"></label>
            </div>
            <label>Absolute remote folder<input id="media-base" required maxlength="3073" placeholder="/srv/forum/uploads" autocomplete="off" spellcheck="false" aria-describedby="media-base-help"></label>
            <small id="media-base-help">Enter the library subfolder as seen by the remote account. Start with / and leave off the trailing slash.</small>
            <div id="media-ssh">
                <label>SSH host key fingerprint<input id="media-pin" required maxlength="51" placeholder="SHA256:…" autocomplete="off" spellcheck="false" aria-describedby="media-pin-help"></label>
                <small id="media-pin-help">Get the server’s SHA-256 fingerprint in Base64 from its operator through an independent channel.</small>
                <label class="check"><input type="checkbox" id="media-key" autocomplete="off">Use a private key installed separately on the server</label>
            </div>
            <p id="media-tls" hidden>Use a host name that matches the server’s TLS certificate.</p>
            <div id="media-risk" hidden>
                <p class="notice">Plain FTP exposes the username, password and files to anyone able to observe the connection.</p>
                <label class="check"><input type="checkbox" id="media-consent" required disabled autocomplete="off">I accept this risk and will use FTP only on a trusted, isolated network.</label>
            </div>
            <div class="row"><button type="button" id="media-download" class="primary">Download JSON profile</button>
                <span id="media-status" role="status"></span></div>
        </fieldset>
        <h3>2. Install the profile privately</h3>
        <p>Copy <code id="media-json">old-uploads.json</code> to <code>CX_DATA/media-sources/</code> in your private data directory. Restrict access to the operator. On Unix use 0700 for the folder and 0600 for each file.</p>
        <p id="media-pass-help">Supply <code>CX_MEDIA_PASSWORD</code> in the environment of the command-line worker when applying the transfer.</p>
        <p id="media-key-help" hidden>Place the private key beside the JSON as <code id="media-key-file">old-uploads.key</code>. If the key has a passphrase, supply <code>CX_MEDIA_KEY_PASSPHRASE</code> in the worker’s environment.</p>
        <h3>3. Choose how to copy the files</h3>
        <p>For automatic transfer set <code>CX_MEDIA_STAGE</code> to an empty private folder outside the application, its private data and existing libraries. Restart the import worker. Select remote profiles below and review the proposed copy. The worker connects only when you apply.</p>
        <p>For a manual transfer after importing, use the following commands.</p>
        <p>Replace <code>DEST</code> with an empty private local folder for this library. Run the preview from the CommunityEx directory.</p>
        <p><code id="media-command">php console.php media-copy uploads DEST old-uploads</code></p>
        <p>The preview counts references without downloading files. Review the plan, then repeat with <code>--apply</code>. Select the verified folder in File storage and run <code>php console.php media</code>. See <code>MEDIA-IMPORT.md</code> for troubleshooting.</p>
    </details>
    <?php
}

// A rehearsal preference must not follow a restored database to a public site.
function allowDifferentSizes(): bool {
    return getenv('CX_LOCAL_ONLY')==='1' && setting('allow_different_sizes')==='1';
}
function saveSizePolicy(bool $allow): void {
    ensure(!$allow || getenv('CX_LOCAL_ONLY')==='1','Different file sizes can only be accepted on a local installation.');
    configure('allow_different_sizes',$allow?'1':'0');
}
function operatorStorageChoices(string $kind): array {
    if (!isset(STORAGE[$kind])) return [];
    $choices=[];
    $default=getenv('CX_'.strtoupper($kind));
    if ($default) $choices[]=$default;
    $file=dataDir().'/storage.json';
    if (is_file($file)) {
        $map=json_decode(file_get_contents($file),true,16,JSON_THROW_ON_ERROR);
        foreach ($map[$kind]??[] as $path) if (is_string($path) && $path!=='') $choices[]=$path;
    }
    return array_values(array_unique($choices));
}
function storageChoices(string $kind): array {
    if (!isset(STORAGE[$kind])) return [];
    $choices=operatorStorageChoices($kind);
    if ($path=ForumRoot::selected($kind)) $choices[]=$path;
    return array_values(array_unique($choices));
}
function chosenRoot(string $kind): ?string {
    global $db;
    $choices=storageChoices($kind);
    $selected=isset($db)?setting('path_'.$kind):'';
    if ($selected==='') return $choices[0]??null;
    // A restored database cannot silently reauthorize a path on another host.
    return in_array($selected,$choices,true)?$selected:null;
}
function saveRoot(string $kind,string $path): void {
    ensure(isset(STORAGE[$kind]),'Unknown storage area.');
    ensure($path==='' || in_array($path,storageChoices($kind),true),'Choose a folder approved on this server.');
    $old=chosenRoot($kind);
    configure('path_'.$kind,$path);
    $new=chosenRoot($kind);
    if ($new!==$old && !(PHP_OS_FAMILY==='Windows' && $old && $new && strcasecmp($old,$new)===0)) {
        query('DELETE FROM media_sizes WHERE file IN (SELECT file FROM media WHERE root=?)',[$kind]);
        query("UPDATE media SET state='pending' WHERE root=?",[$kind]);
    }
}
function addStorage(string $kind,string $path): void {
    ensure(PHP_SAPI==='cli' && isset(STORAGE[$kind]),'Choose downloads, screenshots or uploads.');
    ensure($path!=='' && is_dir($path),'Folder is not available to the server.');
    $full=realpath($path);
    if (!$full && PHP_OS_FAMILY==='Windows' && str_starts_with($path,'\\\\') && !str_contains($path,'..')) $full=rtrim($path,'\\/');
    ensure($full && dirname($full)!==$full,'Specify an absolute media folder.');
    ensureNativeSeparation($full);
    foreach ([realpath(dataDir()),realpath(__DIR__)] as $private) {
        if (!$private) continue;
        $a=strtolower($private.DIRECTORY_SEPARATOR);$b=strtolower($full.DIRECTORY_SEPARATOR);
        ensure(!str_starts_with($a,$b) && !str_starts_with($b,$a),'Media must be separate from source code and private data.');
    }
    $file=dataDir().'/storage.json';
    $state=is_file($file)?json_decode(file_get_contents($file),true,16,JSON_THROW_ON_ERROR):[];
    $state[$kind]=array_values(array_unique([...($state[$kind]??[]),$full]));
    $json=json_encode($state,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    ensure(file_put_contents($file,$json,LOCK_EX)===strlen($json),'Cannot save folder configuration.');
    atomic(fn()=>saveRoot($kind,$full));
}
function storagePage(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    titleBar('File storage','<a class="btn soft" href="?p=admin">Administration</a>');
    echo '<div class="columns admin"><div class="stack"><section class="card pad"><h2>Uploads and download paths</h2>';
    echo '<p>Choose a server folder for each library. Files stay in place. Only members with access to the parent content can download them.</p>';
    echo form('storage').nativeStorageControls();
    foreach (STORAGE as $key=>$label) {
        $choices=storageChoices($key);
        $path=chosenRoot($key);
        echo '<label>'.esc($label).'<select name="'.$key.'">';
        if (!$choices) echo '<option value="">No path configured</option>';
        else foreach ($choices as $choice) echo options([$choice=>$choice],$path);
        echo '</select></label><small>'.($path?esc($path):'Add a folder on the server.').'</small>';
    }
    if (getenv('CX_LOCAL_ONLY')==='1') {
        echo box('allow_different_sizes','Use files even when their size differs from the backup',allowDifferentSizes());
        echo '<small>For this local installation only. Downloads use the actual file length. The original size and file stay unchanged. A size difference can also mean an incomplete copy. Stored checksums still apply.</small>';
    }
    echo '<button class="primary">Save paths</button></form></section>';
    postFormatControls();
    storageBudgetControls();
    echo '</div><aside class="stack"><section class="card pad"><h2>File status</h2><small>Listings use the last scan. Opening a file checks its current availability.</small>';
    if (allowDifferentSizes()) echo '<p class="muted">Size differences are reported here even when the files are available locally.</p>';
    foreach (rows('SELECT root,state,COUNT(*) n FROM media GROUP BY root,state') as $row) {
        echo '<div class="row stat"><span>'.esc(ucfirst($row['root']).' · '.$row['state']).'</span><b>'.number_format($row['n']).'</b></div>';
    }
    echo '</section><section class="card pad"><h2>Add another path</h2><p>On the server, run <code>php console.php storage downloads "PATH"</code>. Use <code>screenshots</code> or <code>uploads</code> for the other libraries.</p><p>Run <code>php console.php media</code> to recheck linked files.</p></section>';
    echo '<section class="card pad"><h2>Move imported files</h2><p>Use an empty, private destination folder. Preview a copy from the current library with <code>php console.php media-copy uploads DEST</code>. Append a profile name for SFTP over SSH, FTPS or FTP.</p>
        <p>After reviewing the plan, append <code>--apply</code>. Review any exceptions before selecting a new path. See <code>MEDIA-IMPORT.md</code> for setup.</p>
        <p><code>php console.php media-report</code> lists problems from the last scan. Keep this output private.</p></section></aside></div>';
}
