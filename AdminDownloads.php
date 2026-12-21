<?php
declare(strict_types=1);

require_once __DIR__.'/GroupAccess.php';
require_once __DIR__.'/DownloadApprovals.php';
require_once __DIR__.'/ExternalPackages.php';

const DOWNLOAD_AUDIENCES=['admin'=>'Administrators only','members'=>'Signed-in members','public'=>'Everyone'];

// The operator approves a downloads root. A web administrator may link a
// regular package beneath it, but cannot supply a root, URL or destination.
final class ManagedPackage {
    private static ?array $prepared=null;
    private const INVALID='Choose a regular package in the approved downloads folder.';
    private const CHANGED='The source file changed. Check the package and try again.';

    private static function inspect(string $relative): array {
        clearstatcache(true);
        ensure(!preg_match('~[\p{C}:\\\\%?#<>|*"]~u',$relative),self::INVALID);
        $root=mediaRoot('downloads');
        ensure($root && is_dir($root) && dirname($root)!==$root,'Configure a downloads folder in File storage first.');
        $base=nativePathKey($root);
        foreach ([__DIR__,dataDir(),...array_values(nativeStores())] as $protected) {
            $dir=realpath($protected);
            if ($dir) ensure(!str_starts_with($base,nativePathKey($dir)) && !str_starts_with(nativePathKey($dir),$base),self::INVALID);
        }
        $file=$root;
        foreach (explode('/',$relative) as $part) {
            ensure($part!=='' && trim($part,' .')===$part && strlen($part)<=255
                && !preg_match('/^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)/iD',$part),self::INVALID);
            $file.=DIRECTORY_SEPARATOR.$part;
            ensure(!is_link($file),self::INVALID);
        }
        $resolved=mediaPath('downloads',$relative);
        ensure($resolved && nativePathKey($resolved)===nativePathKey($file),self::INVALID);
        $entry=@lstat($resolved);
        ensure($entry && ($entry['mode']&0170000)===0100000 && $entry['nlink']===1 && $entry['size']>0,self::INVALID);
        return [$resolved,self::identity($entry)];
    }
    private static function identity(array $stat): array {
        return array_intersect_key($stat,array_flip(['dev','ino','size','mtime','ctime','nlink']));
    }
    private static function checkFormat(string $name,string $head): void {
        $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
        $valid=match($ext) {
            'zip'=>str_starts_with($head,"PK\x03\x04"),
            '7z'=>str_starts_with($head,"7z\xbc\xaf\x27\x1c"),
            'psd'=>str_starts_with($head,"8BPS\x00\x01"),
            'pdf'=>str_starts_with($head,'%PDF-'),
            'txt'=>(new finfo(FILEINFO_MIME_TYPE))->buffer($head)==='text/plain' && !str_contains($head,"\0"),
            'png','jpg','jpeg','gif','webp'=>(@getimagesizefromstring($head)['mime']??null)===postFileTypes(POST_FORMATS)[$ext],
            default=>false
        };
        ensure($valid && !preg_match('/\.(?:php\d*|phtml|phar|js|html?|svg|exe|cmd|bat|ps1|vbs|scr)\./i',$name),
            'Choose a supported package with matching file contents.');
    }

    // Read the source outside the write transaction. The normal file endpoint
    // verifies the same SHA-256 on every authorized download, including ranges.
    public static function prepare(string $relative): void {
        self::$prepared=null;
        if ($relative==='') return;
        [$path,$identity]=self::inspect($relative);
        $fp=@fopen($path,'rb');
        ensure($fp,self::INVALID);
        try {
            ensure(self::identity(fstat($fp))===$identity,self::CHANGED);
            $head=fread($fp,65536);
            ensure(is_string($head) && $head!=='',self::INVALID);
            self::checkFormat(basename($relative),$head);
            $hash=hash_init('sha256');
            hash_update($hash,$head);
            ensure(hash_update_stream($hash,$fp)+strlen($head)===$identity['size']
                && self::identity(fstat($fp))===$identity,self::CHANGED);
            self::$prepared=[$relative,$path,$identity,hash_final($hash)];
        } finally {fclose($fp);}
    }

    // Approval hashes the already-linked package before the transaction, then
    // compares the file identity again while the listing is locked for writing.
    public static function reviewIdentity(array $file,bool $verify): array {
        $relative=(string)$file['relative_path'];
        ensure($relative!=='' && $file['state']==='verified' && $file['sha256']
            && $file['expected']===$file['bytes'],'Verify the linked package before approval.',409);
        if ($verify) {
            self::prepare($relative);
            [,$path,$identity,$digest]=self::$prepared;
            self::$prepared=null;
            ensure(hash_equals($file['sha256'],$digest),self::CHANGED,409);
        } else [$path,$identity]=self::inspect($relative);
        ensure($identity['size']===$file['bytes'],self::CHANGED,409);
        return [$path,$identity];
    }

    public static function attach(int $id,string $relative): void {
        global $db;
        if ($relative==='') return;
        $prepared=self::$prepared;
        self::$prepared=null;
        ensure($db->inTransaction() && $prepared && $prepared[0]===$relative,self::CHANGED,409);
        [$path,$identity]=self::inspect($relative);
        ensure($path===$prepared[1] && $identity===$prepared[2],self::CHANGED,409);
        $sha=$prepared[3];
        // Never publish another listing's package through a second reference.
        ensure(!value("SELECT 1 FROM media WHERE root='downloads' AND relative_path=? COLLATE NOCASE LIMIT 1",[$relative])
            && !value('SELECT 1 FROM files f LEFT JOIN media m ON m.file=f.id
                WHERE f.download IS NOT NULL AND (m.sha256=? OR f.digest=?) LIMIT 1',[$sha,$sha]),
            'This package is already associated with a listing.');
        $file=add('files',['download'=>$id,'name'=>basename($relative),'bytes'=>$identity['size']]);
        add('media',['file'=>$file,'root'=>'downloads','relative_path'=>$relative,
            'expected'=>$identity['size'],'state'=>'verified','sha256'=>$sha]);
    }
}

function prepareManagedDownload(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    ManagedPackage::prepare(field('relative_path',1024,false));
}

// Higher ranks are more restrictive. Traverse the entire ancestry on writes,
// even when the immediately selected parent is itself public.
function downloadCategoryRank(array $categories,int $parent,int $editing=0): int {
    $seen=[$editing=>true];
    $rank=0;
    while ($parent) {
        ensure(isset($categories[$parent]) && !isset($seen[$parent]),'Choose an existing parent outside this category and its descendants.');
        $seen[$parent]=true;
        $rank=max($rank,match($categories[$parent]['access']) {'public'=>0,'members'=>1,default=>2});
        $parent=(int)$categories[$parent]['parent'];
    }
    return $rank;
}

// The base audience is only the first check. A category or any of its
// ancestors may also require membership of a selected group.
function downloadGroupRules(): array {
    $rules=[];
    foreach (rows('SELECT collection,team FROM collection_groups ORDER BY collection,team') as $row)
        $rules[$row['collection']][]=$row['team'];
    return $rules;
}
function downloadAudienceLabel(array $categories,array $rules,int $id): string {
    $rank=downloadCategoryRank($categories,$id);
    if ($rank===2) return 'Administrators';
    // downloadCategoryRank already verified that the path is complete and acyclic.
    for ($key=$id;$key;$key=(int)$categories[$key]['parent'])
        if (isset($rules[$key])) return 'Selected groups';
    return $rank===1?'Members':'Everyone';
}
function downloadEditKey(array $row,array $categories,array $rules): string {
    unset($row['hits'],$row['views']); // Visits and transfers must not invalidate an open editor.
    if (!isset($row['collection']) && isset($row['id'])) $row['_import']=setting('imported_catalog_'.$row['id']);
    if (isset($row['collection'])) {
        $row['_approval']=setting('download_review_'.$row['id']);
        $row['_external']=ExternalPackages::raw($row['id']);
        $row['_change']=value('SELECT revision FROM download_changes WHERE download=?',[$row['id']]);
        $row['_pin']=setting('download_pin_'.$row['id']);
        $row['_feature']=setting('download_feature_'.$row['id']);
        $row['_state']=setting('download_state_'.$row['id']);
        $row['_import']=setting('imported_catalog_'.$row['collection']);
    }
    // Include every available destination, since the selected category may
    // change in the editor. A parent move or changed group rule matters even
    // when the listing itself has not been edited.
    $choices=[];
    foreach ($categories as $key=>$item)
        $choices[$key]=[$item['name'],$item['parent'],$item['access'],$rules[$key]??[]];
    ksort($choices,SORT_NUMERIC);
    return hash_hmac('sha256',json_encode([$row,$choices],JSON_THROW_ON_ERROR),$_SESSION['csrf']);
}
function downloadCurrent(string $table,int $id): array {
    ensure(in_array($table,['collections','downloads'],true),'Unknown record.');
    $row=one("SELECT * FROM $table WHERE id=?",[$id]);
    ensure($row,'Download record not found.',404);
    return $row;
}
function downloadSelection(string $key,bool $optional=false): int {
    $raw=field($key,18,!$optional);
    if ($optional && ($raw==='' || $raw==='0')) return 0;
    ensure(preg_match('/^[1-9]\d*$/D',$raw),'Choose a category.');
    return (int)$raw;
}

// This is a visibility change only. Never rewrite the listing, move a file,
// change its audience, or mark a pending submission approved as a side effect.
function changeDownloadState(array $current,int $uid): string {
    $id=(int)$current['id'];
    $operation=field('operation',16);
    $events=['pin'=>'Pinned','unpin'=>'Unpinned','feature'=>'Featured','unfeature'=>'Unfeatured',
        'hide'=>'Hid','delete'=>'Moved to trash','restore'=>'Restored as hidden'];
    ensure(isset($events[$operation]),'Unknown download operation.',400);
    ensure(($current['hidden']===4)===($operation==='restore'),'Reload the download and review its status.',409);
    $reason='';
    if ($operation==='delete' || $operation==='restore' || $operation==='hide') {
        if ($operation==='delete') {
            ensure(field('confirmed',8,false)==='on','Confirm moving the download to trash.');
            $reason=' · '.preg_replace('/\s+/u',' ',field('reason',200));
        }
        if ($operation==='hide') ensure(!$current['hidden'] && !$current['paid'],'Only listed downloads can be hidden.',409);
        $hidden=$operation==='delete'?4:1;
        ensure(query('UPDATE downloads SET hidden=? WHERE id=? AND hidden=?',[$hidden,$id,$current['hidden']])->rowCount()===1,
            'This download changed. Reload before continuing.',409);
        // Retain the original review requirement, even across delete / restore.
        if ($current['hidden']===2) DownloadApprovals::saved($id,$uid,$hidden,$current,false);
    } else {
        ensure(!$current['hidden'] && !$current['paid'],'Only listed downloads can be promoted.',409);
        $key=(in_array($operation,['pin','unpin'],true)?'download_pin_':'download_feature_').$id;
        $enable=!str_starts_with($operation,'un');
        ensure((setting($key)==='1')!==$enable,'This download changed. Reload before continuing.',409);
        if ($enable) configure($key,'1');
        else query('DELETE FROM settings WHERE name=?',[$key]);
    }
    // A previous delete form must stay invalid after a restore and republish.
    configure('download_state_'.$id,bin2hex(random_bytes(16)));
    audit($uid,$events[$operation]." download #$id".$reason);
    $_SESSION['notice']=match($operation) {
        'delete'=>'Download moved to trash. Linked files were retained.',
        'restore'=>'Download restored as hidden. Review its audience before publishing.',
        'hide'=>'Download hidden.',default=>'Download placement updated.'
    };
    return $operation==='delete'?'?p=admin-downloads&filter=trash':'?p=admin-downloads&id='.$id;
}

function manageDownload(string $action,int $id,int $uid): string {
    global $admin,$me;
    ensure($admin && ($me['id']??null)===$uid,'Administrator access required.',403);
    ensure(in_array($action,['manage-download-category','manage-download-listing','manage-download-state'],true),'Unknown download operation.',400);
    $category=$action==='manage-download-category';
    $current=$id?downloadCurrent($category?'collections':'downloads',$id):null;
    $categories=array_column(rows('SELECT * FROM collections'),null,'id');
    if ($current || array_key_exists('revision',$_POST)) {
        $revision=downloadEditKey($current??[],$categories,downloadGroupRules());
        ensure(hash_equals($revision,field('revision',64,false)),
            'This record or the category audience changed. Reload and review access before saving.',409);
    }
    if ($category) {
        $name=field('name',120);
        $description=field('description',3000,false);
        $access=field('access',16);
        ensure(isset(DOWNLOAD_AUDIENCES[$access]),'Choose a valid category audience.');
        $parent=downloadSelection('parent',true);
        $minimum=downloadCategoryRank($categories,$parent,$id);
        $rank=match($access) {'public'=>0,'members'=>1,default=>2};
        ensure($rank>=$minimum,'This parent has a narrower audience. Choose the same or a more private audience.');
        if ($current) {
            if (setting('imported_catalog_'.$id)==='listings' && isset($_POST['release_packages'])) {
                ensure(isset($_POST['reviewed']),'Review package permissions before releasing the files.');
                configure('imported_catalog_'.$id,'reviewed');
                audit($uid,"Released imported files to the audience of category #$id");
            }
            if ($rank<downloadCategoryRank($categories,$id) || groupGatePath((int)$current['parent'])!==groupGatePath($parent))
                ensure(isset($_POST['reviewed']),'Confirm that you reviewed the wider audience for this category and its contents.');
            query('UPDATE collections SET name=?,description=?,parent=?,access=? WHERE id=?',
                [$name,$description,$parent?:null,$access,$id]);
        } else $id=add('collections',['name'=>$name,'description'=>$description,'access'=>$access,'parent'=>$parent?:null]);
        audit($uid,"Saved download category #$id ($access)");
        $_SESSION['notice']='Download category saved.';
        return '?p=admin-downloads&filter=categories';
    }

    if ($action==='manage-download-state') {
        ensure($current,'Download record not found.',404);
        return changeDownloadState($current,$uid);
    }
    ensure(($current['hidden']??0)!==4,'Restore this download before editing.',409);
    $collection=downloadSelection('collection');
    $rank=downloadCategoryRank($categories,$collection);
    $title=field('title',180);
    $version=field('version',100,false);
    $description=field('description',50000,false);
    $visibility=field('visibility',16);
    ensure(in_array($visibility,['hidden','listed'],true),'Choose a listing visibility.');
    ensure(!isset($_POST['paid']) && (empty($current['paid']) || $visibility==='hidden'),
        'Paid downloads must remain restricted.');
    $hidden=(int)($visibility==='hidden');
    $path=field('relative_path',1024,false);
    $external=ExternalPackages::edited($id);
    ensure($external==='' || empty($current['paid']),'Paid listings cannot link to external files.');
    if ($current && $collection!==$current['collection'] && setting('imported_catalog_'.$current['collection'])==='listings')
        ensure(isset($_POST['reviewed']),'Review imported package permissions before moving this listing.');
    if (!$hidden) {
        ensure($external!=='' || $path!=='' || ($id && value("SELECT 1 FROM files f LEFT JOIN media m ON m.file=f.id
            WHERE f.download=? AND (f.digest IS NOT NULL OR m.root='downloads') LIMIT 1",[$id])),
            'Link a package before listing this download.');
        if ($current && !$current['hidden'] && ($rank<downloadCategoryRank($categories,$current['collection'])
            || groupGatePath($current['collection'])!==groupGatePath($collection)))
            ensure(isset($_POST['reviewed']),'Confirm the wider audience before moving this download.');
    }
    if (!$hidden && DownloadApprovals::required($current)) $hidden=2;
    $now=time();
    if ($current) {
        query('UPDATE downloads SET collection=?,title=?,version=?,description=?,hidden=?,updated=? WHERE id=?',
            [$collection,$title,$version,$description,$hidden,$now,$id]);
    } else {
        $id=add('downloads',['collection'=>$collection,'title'=>$title,'version'=>$version,'description'=>$description,
            'author'=>$uid,'created'=>$now,'updated'=>$now,'hidden'=>$hidden]);
    }
    ManagedPackage::attach($id,$path);
    $externalChanged=ExternalPackages::save($id,$external);
    DownloadApprovals::saved($id,$uid,$hidden,$current,$path!=='' || $externalChanged);
    audit($uid,"Saved download #$id in category #$collection ($visibility)".($path!==''?' with a verified package':'').
        ($externalChanged?' · changed external package':''));
    $_SESSION['notice']=$hidden===2?'Download is awaiting approval.':'Download saved.';
    return '?p=admin-downloads&id='.$id;
}

function downloadCategoryLabels(array $categories,int $exclude=0): array {
    $labels=[];
    foreach ($categories as $id=>$row) {
        $parts=[];
        $seen=[$exclude=>true];
        while ($row) {
            if (isset($seen[$row['id']])) continue 2;
            $seen[$row['id']]=true;
            $parts[]=$row['name'];
            $row=$categories[(int)$row['parent']]??null;
        }
        $labels[$id]=implode(' / ',array_reverse($parts));
    }
    natcasesort($labels);
    return $labels;
}

function downloadAdminEditor(int $id,bool $category,array $categories): void {
    $row=$id?downloadCurrent($category?'collections':'downloads',$id):[];
    $trash=!$category && ($row['hidden']??0)===4;
    $back='?p=admin-downloads'.($category?'&amp;filter=categories':($trash?'&amp;filter=trash':''));
    $actions='<a class="btn soft" href="'.$back.'">'.cxHtml($category?'Back to categories':'Back to downloads').'</a>';
    if ($trash) {
        titleBar(cxText('Restore download'),$actions);
        echo '<section class="card pad stack"><h2>'.esc($row['title']).'</h2><p>'.
            cxHtml('This listing is in the trash. Restoring it keeps it hidden with its original files and review requirements.').
            '</p>'.form('manage-download-state',$id).'<input type="hidden" name="revision" value="'.
            downloadEditKey($row,$categories,downloadGroupRules()).'"><button class="primary" name="operation" value="restore">'.
            cxHtml('Restore as hidden').'</button></form></section>';
        return;
    }
    if (!$category && $id) $actions.='<a class="btn soft" href="?p=downloads&amp;id='.$id.'">'.cxHtml('View listing').'</a>';
    titleBar(cxText($category?($id?'Edit download category':'Add download category'):($id?'Edit download':'Add download')),$actions);
    if (!$category && !$categories) {
        echo '<section class="card pad"><h2>'.cxHtml('Create a category first').'</h2><p>'.cxHtml('Each listing inherits its category’s audience.').'</p><a class="btn primary" href="?p=admin-downloads&amp;edit=category">'.cxHtml('Add category').'</a></section>';
        return;
    }
    $choices=downloadCategoryLabels($categories,$category?$id:0);
    $rules=downloadGroupRules();
    foreach ($choices as $key=>$label)
        $choices[$key]=$label.' · '.cxText(downloadAudienceLabel($categories,$rules,$key));
    echo '<div class="columns admin"><section class="card pad">';
    echo form($category?'manage-download-category':'manage-download-listing',$id);
    $revision='<input type="hidden" name="revision" value="'.downloadEditKey($row,$categories,$rules).'">';
    echo $revision;
    if ($category) {
        echo input('name','Category name',$row['name']??'','text',120);
        echo '<label>'.cxHtml('Parent category').'<select name="parent">'.options([0=>cxText('Top level')]+$choices,$row['parent']??0).'</select></label>';
        echo '<label>'.cxHtml('Base audience').'<select name="access">'.options(array_map('cxText',DOWNLOAD_AUDIENCES),$row['access']??'admin').'</select></label>';
        if ($id && setting('imported_catalog_'.$id)==='listings')
            echo box('release_packages','Release files in this category to the selected audience',false).
                '<small>Imported listings and screenshots are visible. Packages require separate review. Check source download permissions first.</small>';
    } else {
        echo input('title','Title',$row['title']??'','text',180);
        echo input('version','Version',$row['version']??'','text',100,false);
        echo '<label>'.cxHtml('Category').'<select name="collection" required>'.options([''=>cxText('Choose a category')]+$choices,$row['collection']??'').'</select></label>';
        if (!empty($row['paid'])) echo '<input type="hidden" name="visibility" value="hidden"><p class="notice">'.cxHtml('This paid listing remains restricted to administrators.').'</p>';
        else echo '<label>'.cxHtml('Visibility').'<select name="visibility">'.options(array_map('cxText',['hidden'=>'Hidden from members and guests','listed'=>DownloadApprovals::required($row)?'Submit for approval':'Listed for the category audience']),
            ($row['hidden']??1)===1?'hidden':'listed').'</select></label>';
        if (($row['hidden']??1)===2) echo '<p class="notice">Awaiting approval. <a href="?p=approvals#pending-downloads">Review downloads</a></p>';
    }
    echo '<label>'.cxHtml('Description').'<textarea name="description" maxlength="'.($category?3000:50000).'" rows="7">'.esc($row['description']??'').'</textarea></label>';
    if (!$category) {
        if (empty($row['paid'])) ExternalPackages::editor($id);
        if (chosenRoot('downloads')) {
            echo input('relative_path',$id?'Link another package':'Link a package','','text',1024,false);
            echo '<small>'.cxHtml('Enter a relative path such as').' <code>releases/notes.zip</code>. '.cxHtml('Leave blank to keep all linked files unchanged.').'</small>';
        } else echo '<p class="notice">'.cxHtml('To link a package, choose an approved downloads folder in').' <a class="more" href="?p=storage">'.cxHtml('File storage').'</a>.</p>';
    }
    if ($id) echo box('reviewed',$category?'I reviewed affected listings and subcategories before widening access.':'I reviewed the new audience before moving this listing to a broader category.',false);
    echo '<button class="primary">'.cxHtml($category?'Save category':'Save download').'</button></form></section>';
    echo '<aside class="stack">';
    if (!$category && $id) {
        echo '<section class="card pad stack"><h2>'.cxHtml('Manage listing').'</h2>';
        $pinned=setting('download_pin_'.$id)==='1';
        $featured=setting('download_feature_'.$id)==='1';
        if (!$row['hidden'] && !$row['paid']) {
            echo '<small>'.cxHtml('Pins appear first in matching lists. Featured listings also appear in the Featured filter. These actions apply immediately to the saved listing.').'</small>';
            echo form('manage-download-state',$id,'row tools').$revision.
                '<button class="soft" name="operation" value="'.($pinned?'unpin':'pin').'">'.cxHtml($pinned?'Unpin':'Pin').'</button>'.
                '<button class="soft" name="operation" value="'.($featured?'unfeature':'feature').'">'.cxHtml($featured?'Unfeature':'Feature').'</button>'.
                '<button class="soft" name="operation" value="hide">'.cxHtml('Hide').'</button></form>';
        } elseif ($pinned || $featured) {
            echo '<p>'.cxHtml('Placement when published').' '.downloadBadges(['pinned'=>$pinned,'featured'=>$featured]).'</p>';
        }
        echo '<details><summary>'.cxHtml('Delete download').'</summary>'.form('manage-download-state',$id).$revision.
            '<p>'.cxHtml('The listing moves to the trash. Files and feedback stay in place. Only an administrator can restore it.').'</p>'.
            input('reason','Reason for deletion','','text',200).'<label class="check"><input type="checkbox" name="confirmed" required>'.
            cxHtml('I want to move this download to the trash.').'</label>'.
            '<button class="soft" name="operation" value="delete">'.cxHtml('Move to trash').'</button></form></details></section>';
    }
    if ($id) {
        $key=$category?$id:$row['collection'];
        echo '<section class="card pad"><h2>'.cxHtml('Current category audience').'</h2><p>'.cxHtml(downloadAudienceLabel($categories,$rules,$key)).
            '</p><a class="more" href="?p=group-access&amp;id='.$key.'">'.cxHtml('Review inherited group access').'</a></section>';
    }
    if ($category) {
        echo '<section class="card pad"><h2>'.cxHtml('Inherited access').'</h2><p>'.cxHtml('Choose an audience at least as restrictive as the parent. Changing a parent can affect every category beneath it.').'</p><p>'.cxHtml('Hidden and paid items stay private.').'</p></section>';
    } else {
        echo '<section class="card pad"><h2>'.cxHtml('Linked files').'</h2>';
        $files=$id?rows('SELECT f.name,f.bytes,m.state FROM files f LEFT JOIN media m ON m.file=f.id WHERE f.download=? ORDER BY f.id',[$id]):[];
        $external=ExternalPackages::read($id);
        if ($external) echo '<p>'.cxHtml('External download').' · '.esc($external['host']).'</p>';
        elseif (!$files) echo '<p class="muted">'.cxHtml('No files linked. Save a hidden draft or link a package.').'</p>';
        foreach ($files as $file) echo '<p>'.esc($file['name']).'<br><small>'.cxHtml('{count} bytes',['count'=>number_format($file['bytes'])]).' · '.esc($file['state']??cxText('Database')).'</small></p>';
        echo '</section><section class="card pad"><h2>'.cxHtml('Package checks').'</h2><p>'.cxHtml('Use ZIP, 7Z, PDF, TXT, PNG, JPEG, GIF, WebP or PSD files in the approved downloads folder.').'</p><p>'.cxHtml('Verify the contents before linking. CommunityEx reads each package to record its size and SHA-256 checksum. Files stay in place.').'</p></section>';
    }
    echo '</aside></div>';
}

function downloadAdminPage(int $id): void {
    global $admin,$offset;
    ensure($admin,'Administrator access required.',403);
    $categories=array_column(rows('SELECT * FROM collections ORDER BY name COLLATE NOCASE,id'),null,'id');
    $edit=param('edit');
    ensure(in_array($edit,['','category','listing'],true),'Unknown download editor.',404);
    if ($id || $edit!=='') {
        downloadAdminEditor($id,$edit==='category',$categories);
        return;
    }
    $filter=param('filter','all');
    $category=$filter==='categories';
    $labels=downloadCategoryLabels($categories);
    $rules=downloadGroupRules();
    $q=trim(param('q'));
    $selected=(int)param('category','0');
    $actions=$category?'<a class="btn primary" href="?p=admin-downloads&amp;edit=category">'.cxHtml('Add category').'</a><a class="btn soft" href="?p=admin-downloads">'.cxHtml('Manage downloads').'</a>':
        '<a class="btn primary" href="?p=admin-downloads&amp;edit=listing">'.cxHtml('Add download').'</a><a class="btn soft" href="?p=admin-downloads&amp;filter=categories">'.cxHtml('Categories').'</a><a class="btn soft" href="?p=downloads">'.cxHtml('View downloads').'</a>';
    $actions.='<a class="btn soft" href="?p=approvals#pending-downloads">'.cxHtml('Approvals').'</a>';
    titleBar(cxText($category?'Download categories':'Manage downloads'),$actions.'<a class="btn soft" href="?p=admin">'.cxHtml('Administration').'</a>');
    echo '<form class="tools filters" method="get"><input type="hidden" name="p" value="admin-downloads">';
    echo '<label class="grow">'.cxHtml('Search').'<input name="q" type="search" maxlength="250" value="'.esc($q).'"></label>';
    if ($category) {
        echo '<input type="hidden" name="filter" value="categories">';
        $sql=' FROM collections c WHERE instr(lower(c.name),lower(?))>0';
        $args=[$q];
        $columns='c.*,(SELECT count(*) FROM downloads d WHERE d.collection=c.id AND d.hidden<>4) total';
        $order='c.name COLLATE NOCASE,c.id';
    } else {
        ensure(!$selected || isset($categories[$selected]),'Unknown category.',404);
        $filters=['all'=>'All listings','listed'=>'Listed','pinned'=>'Pinned','featured'=>'Featured','pending'=>'Awaiting approval','hidden'=>'Hidden','paid'=>'Paid','unlinked'=>'No package','trash'=>'Trash'];
        ensure(isset($filters[$filter]),'Unknown download filter.',400);
        echo '<label>'.cxHtml('Category').'<select name="category">'.options([0=>cxText('All categories')]+$labels,$selected).'</select></label>';
        echo '<label>'.cxHtml('Visibility').'<select name="filter">'.options(array_map('cxText',$filters),$filter).'</select></label>';
        $sql=" FROM downloads d WHERE instr(lower(d.title || ' ' || coalesce(d.version,'')),lower(?))>0";
        $sql.=$filter==='trash'?' AND d.hidden=4':' AND d.hidden<>4';
        $args=[$q];
        if ($selected) {$sql.=' AND d.collection=?';$args[]=$selected;}
        $external=ExternalPackages::countSql();
        $packages="((SELECT count(*) FROM files f LEFT JOIN media m ON m.file=f.id WHERE f.download=d.id AND (f.digest IS NOT NULL OR m.root='downloads'))+$external)";
        $pin=downloadFlagSql('pin');
        $feature=downloadFlagSql('feature');
        $sql.=match($filter) {
            'pinned'=>" AND $pin=1",'featured'=>" AND $feature=1",
            'listed'=>' AND d.hidden=0 AND d.paid=0','pending'=>' AND d.hidden=2 AND d.paid=0','hidden'=>' AND d.hidden=1 AND d.paid=0',
            'paid'=>' AND d.paid=1','unlinked'=>' AND '.$packages.'=0',default=>''
        };
        $columns="d.id,d.collection,d.title,d.hidden,d.paid,d.hits,d.views,d.version,d.updated,$pin pinned,$feature featured,$packages total";
        $order='d.updated DESC,d.id DESC';
    }
    echo '<button class="primary">'.cxHtml('Filter').'</button><a class="btn soft" href="?p=admin-downloads'.($category?'&amp;filter=categories':'').'">'.cxHtml('Clear').'</a></form>';
    $count=(int)value('SELECT count(*)'.$sql,$args);
    $pages=pageCount($count);
    echo '<p class="muted">'.cxHtml($category?'{count} categories':'{count} listings',['count'=>number_format($count)]).'</p>';
    pagination($pages,'Top');
    echo '<div class="card list">';
    if (!$count) echo '<p class="empty">'.cxHtml($category?'No matching categories.':'No matching downloads.').'</p>';
    foreach (rows('SELECT '.$columns.$sql.' ORDER BY '.$order.' LIMIT '.PAGE.' OFFSET '.$offset,$args) as $row) {
        $url='?p=admin-downloads&amp;id='.$row['id'].($category?'&amp;edit=category':'');
        $cat=$category?$row['id']:$row['collection'];
        $audience=downloadAudienceLabel($categories,$rules,$cat);
        $status=$category?$audience:($row['paid']?'Paid · restricted':match($row['hidden']) {2=>'Awaiting approval',1=>'Hidden',default=>$audience});
        $title=$category?$labels[$cat]:$row['title'];
        $meta=$category?cxText('{count} listings',['count'=>number_format($row['total'])]):$labels[$cat].' · '.cxText('{count} packages',['count'=>number_format($row['total'])]).' · '.number_format($row['views']).' '.cxText((int)$row['views']===1?'view':'views').' · '.cxText('{count} downloads',['count'=>number_format($row['hits'])]);
        echo '<a class="line row" href="'.$url.'"><div class="grow"><b>'.esc($title).'</b> '.esc($row['version']??'').' <span class="badge">'.cxHtml($filter==='trash'?'Trash':$status).'</span>'.
            ($category?'':downloadBadges($row)).'<div class="muted">'.esc($meta).'</div></div><span class="more">'.cxHtml($filter==='trash'?'Restore':'Edit').'</span></a>';
    }
    echo '</div>';
    pagination($pages);
}
