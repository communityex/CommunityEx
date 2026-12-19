<?php
declare(strict_types=1);

// Only these formats may be enabled. Accept lists, admin settings and server
// checks share a single registry. Existing and imported files are unaffected.
const POST_FORMATS=[
    'png'=>['PNG','image/png',['png']],
    'jpeg'=>['JPEG','image/jpeg',['jpg','jpeg']],
    'webp'=>['WebP','image/webp',['webp']],
    'txt'=>['TXT','text/plain',['txt']],
    'pdf'=>['PDF','application/pdf',['pdf']],
    'gif'=>['GIF','image/gif',['gif']],
    'zip'=>['ZIP','application/zip',['zip']]
];
const POST_FORMAT_DEFAULTS='png,jpeg,webp,txt,pdf';

function postFormats(): array {
    $saved=explode(',',setting('attachment_types',POST_FORMAT_DEFAULTS));
    $selected=array_intersect_key(POST_FORMATS,array_flip($saved));
    if (!class_exists(ZipArchive::class) || count($selected)===1) unset($selected['zip']);
    return $selected;
}

function postFileTypes(array $formats): array {
    $types=[];
    foreach ($formats as [$label,$mime,$extensions]) {
        foreach ($extensions as $extension) $types[$extension]=$mime;
    }
    return $types;
}

function savePostFormats(int $admin): string {
    $requested=$_POST['types']??[];
    ensure(is_array($requested) && array_is_list($requested) && count($requested)<=count(POST_FORMATS),'Invalid attachment selections.');
    $types=[];
    foreach ($requested as $key) {
        ensure(is_string($key) && isset(POST_FORMATS[$key]) && !isset($types[$key]),'Choose only supported attachment types.');
        $types[$key]=true;
    }
    if (isset($types['zip'])) {
        ensure(class_exists(ZipArchive::class),'Enable the PHP ZIP extension before allowing archives.');
        ensure(count($types)>1,'Choose at least one permitted file type for ZIP contents.');
    }
    $keys=implode(',',array_keys(array_intersect_key(POST_FORMATS,$types)));
    configure('attachment_types',$keys);
    audit($admin,$types?'Changed permitted post attachments to '.$keys:'Disabled new post attachments');
    $_SESSION['notice']=$types?'Permitted attachment types saved.':'New post attachments are disabled.';
    return '?p=storage#attachments';
}

function postFormatControls(): void {
    $selected=postFormats();
    $zip=class_exists(ZipArchive::class);
    ?>
    <section id="attachments" class="card pad">
    <h2>Permitted file types</h2>
    <p>Choose which files members and staff can attach to new topics and replies. Clear every box to disable attachments. Existing files stay available to their original audience.</p>
    <?=form('upload-types')?>
    <?php foreach (POST_FORMATS as $name=>[$label,$mime,$extensions]):?>
        <label class="check"><input type="checkbox" name="types[]" value="<?=$name?>"<?=isset($selected[$name])?' checked':''?><?=$name==='zip' && !$zip?' disabled':''?>>
        <?=$label?> <small>.<?=implode(', .',$extensions)?></small></label>
    <?php endforeach;?>
    <?php if (!$zip):?><small>Enable the PHP ZIP extension to allow archives.</small><?php endif;?>
    <small>The default is five files per post, up to 5 MiB each. <a href="?p=group-limits">Group limits</a> control file count, size and allowances. Your server may set a smaller limit. ZIP contents must use the formats selected above. Encrypted and nested archives are refused. ZIPs can hold up to 128 entries and 20 MiB of uncompressed data.</small>
    <small>File checks verify format and size. Review uploads from unfamiliar sources before opening them.</small>
    <button class="primary">Save file types</button></form></section>
    <?php
}

function checkPostFile(string $name,string $bytes,array $types,?string $uploadPath=null): void {
    $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
    $expected=$types[$ext]??null;
    ensure($expected && !preg_match('/\.(?:php\d*|phtml|pht|phar|asp[x]?|jsp|html?|svg|js|exe|msi|dll|com|bat|cmd|scr|vbs|ps1|sh|zip)\./i',$name),
        'Unsupported attachment type. Choose a permitted file.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    ensure($mime===$expected,'The file contents do not match the extension.');
    if (str_starts_with($mime,'image/')) {
        $info=@getimagesizefromstring($bytes);
        ensure($info && ($info['mime']??null)===$mime && $info[0]>0 && $info[1]>0 && $info[0]*$info[1]<=40000000,
            'Use a valid image up to 40 megapixels.');
    } elseif ($ext==='txt') {
        ensure(mb_check_encoding($bytes,'UTF-8') && !str_contains($bytes,"\0"),'Choose a UTF-8 plain text file.');
    } elseif ($ext==='pdf') {
        ensure(str_starts_with($bytes,'%PDF-') && str_ends_with(rtrim($bytes),'%%EOF'),'Choose a complete PDF file.');
    } elseif ($ext==='zip') {
        // Open only PHP's uploaded file or the currently locked staging file.
        ensure($uploadPath!==null && (is_uploaded_file($uploadPath) ||
            (class_exists(UploadChunks::class,false) && UploadChunks::stagedArchive($uploadPath))) &&
            hash_file('sha256',$uploadPath)===hash('sha256',$bytes),
            'Cannot verify this ZIP upload.');
        unset($types['zip']);
        checkPostArchive($uploadPath,$types);
    }
}

// Read members by index into bounded memory. Never extract user archives to
// disk, follow links or allow a ZIP to carry a file forbidden on its own.
function checkPostArchive(string $path,array $types): void {
    $zip=new ZipArchive();
    ensure(@$zip->open($path,ZipArchive::RDONLY|ZipArchive::CHECKCONS)===true,'Cannot read this ZIP archive.');
    try {
        ensure($zip->numFiles<=128,'Use a ZIP with at most 128 entries.');
        $seen=[];
        $total=0;
        for ($i=0;$i<$zip->numFiles;$i++) {
            $entry=$zip->statIndex($i);
            ensure($entry && ($entry['encryption_method']??-1)===0 && in_array($entry['comp_method'],[0,8],true),
                'Use an unencrypted ZIP with standard compression.');
            $dir=str_ends_with($entry['name'],'/');
            $name=$dir?substr($entry['name'],0,-1):$entry['name'];
            $key=mb_strtolower($name);
            ensure(strlen($name)<=300 && !isset($seen[$key]) && mb_check_encoding($name,'UTF-8'),'Invalid or duplicate ZIP filename.');
            $seen[$key]=true;
            foreach (explode('/',$name) as $segment) {
                ensure($segment!=='' && !preg_match('/^[. ]|[. ]$|[\p{C}<>:"\\\\|?*]|^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)/iuD',$segment),
                    'Invalid ZIP path.');
            }
            ensure($zip->getExternalAttributesIndex($i,$os,$attributes) && ($os!==ZipArchive::OPSYS_UNIX ||
                in_array(($attributes>>16)&0170000,[0,$dir?0040000:0100000],true)),'ZIP links and special entries are unsupported.');
            $size=$entry['size'];
            ensure($dir?$size===0:($size>0 && $size<=NATIVE_LIMIT),'Each ZIP file must contain data and fit within 5 MiB.');
            if ($dir) continue;
            $total+=$size;
            ensure($total<=20*1024*1024,'Use an archive up to 20 MiB uncompressed.');
            ensure(isset($types[strtolower(pathinfo($name,PATHINFO_EXTENSION))]),'The ZIP contains a file type that is not permitted.');
            $stream=@$zip->getStreamIndex($i);
            ensure($stream,'Cannot read a ZIP entry.');
            try {$data=@stream_get_contents($stream,$size+1);}
            finally {fclose($stream);}
            ensure(is_string($data) && strlen($data)===$size && crc32($data)===$entry['crc'],'A ZIP entry is damaged.');
            checkPostFile(basename($name),$data,$types);
        }
        ensure($total>0,'Choose a ZIP containing files.');
    } finally {$zip->close();}
}
