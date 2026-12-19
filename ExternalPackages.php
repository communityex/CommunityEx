<?php
declare(strict_types=1);

// A listing may have one administrator-maintained external package in addition
// to local files. Never probe the URL or accept a destination from a click.
final class ExternalPackages {
    private const PREFIX='download_external_';
    private const INVALID='Use a public HTTPS file URL without credentials, fragments or a custom port.';
    private const MISSING='External download unavailable. Open the listing and try again.';

    public static function enabled(): bool {
        return !defined('HOSTED_GAME') && !defined('HOSTED_PATH') && !function_exists('previewListingEligible');
    }

    // The catalogue asks only whether a link exists. Keep the address out of
    // listing queries, search results, feed data, add-on hooks and statistics.
    public static function countSql(): string {
        global $db;
        if (!self::enabled()) return '0';
        $prefix=self::PREFIX;
        $key=isMysql($db)?"CONCAT('$prefix',d.id)":"('$prefix' || CAST(d.id AS TEXT))";
        return "(SELECT COUNT(*) FROM settings ep WHERE ep.name=$key)";
    }

    public static function raw(int $id): string {
        return $id && self::enabled()?setting(self::PREFIX.$id):'';
    }

    private static function host(string $url): ?string {
        // Match the authority separately so browser parsing cannot reinterpret
        // the displayed host through userinfo, backslashes or escapes.
        if (strlen($url)>2048 || !preg_match('~\Ahttps://([a-z0-9.-]+)(?::443)?(?:[/?][a-z0-9._!$&\'()*+,;=:@%/?\x7e-]*)?\z~i',$url,$m)
            || preg_match('/%(?![0-9a-f]{2})/i',$url)
            || preg_match('/[\p{C}\\\\]/u',rawurldecode($url))!==0) return null;
        $host=strtolower($m[1]);
        if (!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.[a-z]{2,63}$/D',$host)
            || preg_match('/(?:^|\.)(?:xn--|localhost(?:\.|$))/',$host)
            || preg_match('/\.(?:local|localdomain|lan|home|internal|intranet|corp|arpa|test|onion|invalid|example)$/D',$host)
            || preg_match('/(?:^|\.)(?:nip\.io|sslip\.io|localtest\.me|lvh\.me)$/D',$host)) return null;
        return $host;
    }

    public static function read(int $id): ?array {
        $raw=self::raw($id);
        if ($raw==='') return null;
        $item=json_decode($raw,true,4);
        if (!is_array($item) || !is_string($item['url']??null) || !($host=self::host($item['url']))
            || !array_key_exists('bytes',$item) || ($item['bytes']!==null && (!is_int($item['bytes']) || $item['bytes']<1))) return null;
        return ['url'=>$item['url'],'bytes'=>$item['bytes'],'host'=>$host];
    }

    public static function edited(int $id): string {
        if (!array_key_exists('external_url',$_POST) && !array_key_exists('external_bytes',$_POST)) {
            $raw=self::raw($id);
            ensure($raw==='' || self::read($id),'Review the external package before saving.',409);
            return $raw;
        }
        ensure(self::enabled(),'External packages are unavailable.',403);
        $url=field('external_url',2048,false);
        $size=field('external_bytes',18,false);
        ensure($url===($_POST['external_url']??''),self::INVALID);
        if ($url==='') {
            ensure($size==='','Clear the size when removing an external URL.');
            return '';
        }
        ensure(self::host($url),self::INVALID);
        ensure($size==='' || preg_match('/^[1-9][0-9]{0,17}$/D',$size),'Use a positive whole number of bytes or leave the size blank.');
        return json_encode(['url'=>$url,'bytes'=>$size===''?null:(int)$size],JSON_THROW_ON_ERROR);
    }

    public static function save(int $id,string $raw): bool {
        global $db,$admin;
        if ($raw===self::raw($id)) return false;
        ensure($admin && $db->inTransaction() && self::enabled(),'Administrator access required.',403);
        if ($raw==='') query('DELETE FROM settings WHERE name=?',[self::PREFIX.$id]);
        else configure(self::PREFIX.$id,$raw);
        return true;
    }

    public static function editor(int $id): void {
        if (!self::enabled()) return;
        $item=self::read($id);
        if (!$item && self::raw($id)!=='') echo '<p class="notice">'.cxHtml('Invalid external link. Replace it or clear both fields.').'</p>';
        echo '<fieldset><legend>'.cxHtml('External download').'</legend>'.
            input('external_url','External file URL (HTTPS)',$item['url']??'','url',2048,false).
            input('external_bytes','External file size in bytes',(string)($item['bytes']??''),'text',18,false).
            '<small>'.cxHtml('Use a stable link without secrets. Anyone who follows it can share it. The other server controls the file and who can access it.').'</small>'.
            '<small>'.cxHtml('Each click counts as a download. Members with transfer limits need a size and are charged that many bytes per click. Clear both fields to remove the link.').'</small></fieldset>';
    }

    // A signed link binds the exact package and viewer to the displayed host.
    // An older page must not silently redirect to a new destination.
    private static function signature(int $id,array $item,int $expiry): string {
        global $me;
        ensure(session_status()===PHP_SESSION_ACTIVE && session_id()!=='',self::MISSING,404);
        $_SESSION['external_secret']??=bin2hex(random_bytes(32));
        $context=['external',session_id(),$id,$item,$me['id']??0,$expiry];
        return hash_hmac('sha256',json_encode($context,JSON_THROW_ON_ERROR),$_SESSION['external_secret']);
    }

    public static function render(array $listing): void {
        $id=$listing['id'];
        if ($listing['hidden'] || $listing['paid'] || !($item=self::read($id)) || setting('download_review_'.$id)!=='') return;
        $expiry=time()+1800;
        $link='?p=downloads&amp;id='.$id.'&amp;external='.$expiry.'.'.self::signature($id,$item,$expiry);
        echo '<div class="filelist"><a class="btn primary" rel="external nofollow noopener noreferrer" href="'.$link.'">'.
            cxHtml('External download').' · <bdi>'.esc($item['host']).'</bdi></a> <small>'.
            ($item['bytes']===null?cxHtml('Size unknown'):cxHtml('{count} bytes',['count'=>number_format($item['bytes'])])).
            ' · '.cxHtml('Opens another site. External downloads count clicks.').'</small></div>';
    }

    public static function redirect(int $id,string $token): never {
        ensure(self::enabled() && $_SERVER['REQUEST_METHOD']==='GET' && !isset($_SERVER['HTTP_RANGE'])
            && !str_contains(strtolower(($_SERVER['HTTP_PURPOSE']??'').' '.($_SERVER['HTTP_SEC_PURPOSE']??'')),'prefetch')
            && preg_match('/^(\d{10})\.([a-f0-9]{64})$/D',$token,$m)
            && (int)$m[1]>time() && (int)$m[1]<=time()+1800,self::MISSING,404);
        $url=atomic(static function() use ($id,$m): string {
            global $me;
            refreshViewer();
            Assurance::gate('downloads',false);
            maintenanceGate('downloads');
            $row=one('SELECT collection FROM downloads WHERE id=? AND hidden=0 AND paid=0',[$id]);
            $item=self::read($id);
            ensure($row && $item && hash_equals(self::signature($id,$item,(int)$m[1]),$m[2])
                && setting('download_review_'.$id)==='' && isset(collectionsFor($me)[$row['collection']]),self::MISSING,404);
            if ($me) reserveListingUsage($me['id'],$id,$item['bytes']);
            // A redirect confirms a click only. The server never receives the
            // remote response and cannot measure completed transfers.
            query('UPDATE downloads SET hits=hits+1 WHERE id=?',[$id]);
            recordDownloadDay($id,intdiv(time(),86400));
            recordMemberTransfer($id,true);
            return $item['url'];
        });
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        header('Location: '.$url,true,302);
        exit;
    }
}
