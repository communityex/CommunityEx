<?php
declare(strict_types=1);

const STORAGE=['downloads'=>'Download packages','screenshots'=>'Download screenshots','uploads'=>'Forum uploads'];

// A rehearsal preference must not follow a restored database to a public site.
function allowDifferentSizes(): bool {
    return getenv('CX_LOCAL_ONLY')==='1' && setting('allow_different_sizes')==='1';
}
function saveSizePolicy(bool $allow): void {
    ensure(!$allow || getenv('CX_LOCAL_ONLY')==='1','Different file sizes can only be accepted on a local installation.');
    configure('allow_different_sizes',$allow?'1':'0');
}
function storageChoices(string $kind): array {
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
