<?php
declare(strict_types=1);

/** A member provides a single upload. Filesystem paths remain an operator feature. */
final class MemberPackages {
    private static function enabled(): bool {
        global $me;
        return $me && !defined('HOSTED_GAME') && setting('member_packages','0')==='1'
            && postFormats() && memberGroupLimits((int)$me['id'])['upload_mib']!==0;
    }

    public static function link(array $collections): string {
        if (!$collections || !self::enabled()) return '';
        return '<a class="btn primary" href="?p=submit-download">'.cxHtml('Submit a download').'</a>';
    }

    public static function page(): void {
        global $me;
        ensure(self::enabled() && ($categories=collectionsFor($me)),'Download submissions are closed.',403);
        titleBar('Submit a download','<a href="?p=downloads">'.cxHtml('Downloads').'</a>');
        $choices=[''=>'Choose a category'];
        foreach ($categories as $id=>$cat) $choices[$id]=$cat['name'].' (#'.$id.')';
        $approval=ApprovalPolicy::required('downloads',member());
        $accept='.'.implode(',.',array_keys(postFileTypes(postFormats())));
        echo '<section class="card pad stack narrow"><p>'.cxHtml($approval?'An administrator will review your submission before publication.':
            'Your download will be published immediately to the selected category.').'</p>'.form('submit-download').
            input('title','Title','','text',180).input('version','Version','','text',100,false).
            '<label>'.cxHtml('Category').'<select name="collection" required>'.options($choices,'').'</select></label>'.
            '<label>'.cxHtml('Description').'<textarea name="body" rows="8" maxlength="50000" required></textarea></label>'.
            '<label>'.cxHtml('File').'<input type="file" name="package" required accept="'.esc($accept).'"></label>'.
            '<small>Up to 5 MiB · '.esc(str_replace(',',', ',$accept)).'. Upload only files you have permission to share.</small>'.
            '<button class="primary">'.cxHtml('Submit a download').'</button></form></section>';
    }

    public static function submit(): string {
        global $me,$db;
        $uid=member();
        ensure(self::enabled() && $db->inTransaction(),'Download submissions are closed.',403);
        $collection=field('collection',16);
        ensure(ctype_digit($collection) && isset(collectionsFor($me)[$collection]),'Category unavailable.',403);
        ensure(!isset($_POST['relative_path']) && !isset($_POST['paid']) && !isset($_POST['visibility']),'Only a new, free upload can be submitted.');
        $title=postInputText('title','title',180);
        $version=postInputText('version','version',100);
        $description=postInputText('body','description',50000,true);
        postVisibleText($title,'title');
        postVisibleText($description,'description');
        ensure(!value('SELECT 1 FROM downloads WHERE author=? AND title=? AND created>=?',[$uid,$title,time()-300]),
            'You recently submitted this title. Check your submission before trying again.',409);
        $f=$_FILES['package']??null;
        ensure(count($_FILES)===1 && is_array($f) && ($f['error']??null)===UPLOAD_ERR_OK && is_string($f['name']) &&
            is_string($f['tmp_name']) && is_uploaded_file($f['tmp_name']) && $f['size']>0 && $f['size']<=NATIVE_LIMIT,
            'Choose one supported file up to 5 MiB.');
        ensure(mb_check_encoding($f['name'],'UTF-8') && !preg_match('/\p{C}/u',$f['name']),'Invalid file name.');
        $name=nativeDisplayName($f['name']);
        $bytes=file_get_contents($f['tmp_name'],false,null,0,NATIVE_LIMIT+1);
        ensure(is_string($bytes) && strlen($bytes)===$f['size'],'Could not read the complete download.');
        checkPostFile($name,$bytes,postFileTypes(postFormats()),$f['tmp_name']);
        $digest=hash('sha256',$bytes);
        $extra=value('SELECT 1 FROM objects WHERE digest=?',[$digest])?0:strlen($bytes);
        chargeMemberUpload($uid,strlen($bytes),$extra);
        $pending=ApprovalPolicy::required('downloads',$uid);
        $id=add('downloads',compact('collection','title','version','description')+
            ['author'=>$uid,'created'=>time(),'updated'=>time(),'hidden'=>$pending?2:0]);
        $stream=fopen($f['tmp_name'],'rb');
        ensure($stream,'Cannot read upload.');
        try {putObject('download',$id,$name,$stream,strlen($bytes),$digest);}
        finally {fclose($stream);}
        if ($pending) {
            require_once __DIR__.'/DownloadApprovals.php';
            DownloadApprovals::pending($id,$uid);
            $_SESSION['notice']='Your download is awaiting administrator approval.';
            return '?p=downloads';
        }
        $_SESSION['notice']='Download published.';
        return '?p=downloads&id='.$id;
    }
}
