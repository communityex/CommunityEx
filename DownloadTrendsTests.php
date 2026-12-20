<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}

function downloadTrendsTests(string $dir): void {
    global $db;
    $old=$db??null;
    $site=$dir.'/download-trends';
    $library=$site.'/library';
    ensure(mkdir($library,0700,true) && mkdir($site.'/data',0700),'Cannot create download test site.');
    $restore=[];
    foreach (['CX_DATA'=>$site.'/data','CX_LOCAL_ONLY'=>'1','CX_HTTPS'=>null,'CX_SECURITY_PROFILE'=>null,
        'CX_DOWNLOADS'=>$library,'CX_SCREENSHOTS'=>$library,'CX_UPLOADS'=>$library] as $key=>$val) {
        $restore[$key]=getenv($key);
        putenv($val===null?$key:$key.'='.$val);
    }
    try {
        if (!is_file(__DIR__.'/public/index.php')) child(['build']);
        $db=connect(true);
        $public=add('collections',['name'=>'Resources','access'=>'public']);
        $private=add('collections',['name'=>'Team only','access'=>'members']);
        $child=add('collections',['name'=>'Inside team','access'=>'public','parent'=>$private]);
        $listing=static fn(string $title,int $hits,array $options=[])=>add('downloads',$options+[
            'collection'=>$public,'title'=>$title,'description'=>'Sample','hits'=>$hits,'created'=>1,'updated'=>1]);
        $file=static function(int $id,string $root='downloads',string $state='verified'): int {
            $file=add('files',['download'=>$id,'name'=>'note.txt','bytes'=>6]);
            add('media',['file'=>$file,'root'=>$root,'relative_path'=>'note.txt','expected'=>6,
                'state'=>$state,'sha256'=>hash('sha256','sample')]);
            return $file;
        };
        file_put_contents($library.'/note.txt','sample');
        $writer=add('users',['name'=>'Maker & Team','email'=>'maker@example.test','password'=>password_hash('Test-only password!',PASSWORD_DEFAULT),'joined'=>1,'listed'=>0]);
        $a=$listing('Sketch & map',1200,['author'=>$writer]);
        $b=$listing('Paper fold',300);
        $body=str_repeat('x',1048576).'tail';
        $stream=fopen('php://temp','w+b');
        fwrite($stream,$body);
        rewind($stream);
        $native=putObject('download',$a,'map.txt',$stream,strlen($body),hash('sha256',$body));
        rewind($stream);
        ob_start();
        try {
            ob_start();
            $sent=sendStream($stream,0,strlen($body)+1);
            ob_end_flush();
            check(!$sent && ob_get_length()===strlen($body),'a short stream is never a completed package');
            ob_clean();
            ob_start();
            $sent=sendChunks(hash('sha256',$body),0,strlen($body)+1);
            ob_end_flush();
            check(!$sent && ob_get_length()===strlen($body),'a short chunk sequence is never a completed package');
        } finally {ob_end_clean();}
        fclose($stream);
        $linked=$file($b);
        $shot=$file($b,'screenshots');
        $extra=$file($b,'uploads');
        $restricted=$listing('Limited resource',4000,['collection'=>$child]);
        $denied=[$file($restricted),$file($listing('Hidden resource',5000,['hidden'=>1])),
            $file($listing('Paid resource',7000,['paid'=>1]))];
        $file($listing('Screenshot only',8000),'screenshots');
        $file($listing('Old package',9000),'downloads','missing');
        $file($listing('Invalid package',9900),'downloads','hash mismatch');
        $scope=collectionsFor(null);
        $today=intdiv(time(),86400);
        $ranked=static fn(string $period)=>array_column(topDownloadItems($scope,$period,$today),'hits','id');
        check($ranked('all')===[$a=>1200,$b=>300] && $ranked('today')===[],'undated lifetime totals stay separate');
        check(array_column(topDownloadItems(collectionsFor(['role'=>'member']),'all',$today),'id')===[$restricted,$a,$b],
            'the audience of every ancestor applies to rankings');
        check(array_column(topDownloadItems(collectionsFor(['role'=>'admin']),'all',$today),'id')===[$restricted,$a,$b],
            'paid, hidden and unusable packages stay out even for staff');
        foreach ([0=>1,1=>2,6=>4,7=>8,29=>16,30=>32,364=>64,365=>128,-1=>256] as $ago=>$hits)
            add('download_daily',['download'=>$a,'day'=>$today-$ago,'hits'=>$hits]);
        query('INSERT INTO download_daily SELECT id,?,CASE WHEN id=? THEN 10 ELSE 999 END FROM downloads WHERE id<>?',
            [$today,$b,$a]);
        check($ranked('today')===[$b=>10,$a=>1] && $ranked('7')===[$b=>10,$a=>7],'today and seven UTC dates');
        check($ranked('30')===[$a=>31,$b=>10] && $ranked('365')===[$a=>127,$b=>10],'last 30 and 365 UTC dates include today only once');
        check($ranked('all')===[$a=>1200,$b=>300],'historical buckets never inflate lifetime totals');
        query('DELETE FROM download_daily');
        try {
            recordDownload($b,$linked,-1);
            check(false,'a rejected daily insert must abort');
        } catch (PDOException) {
            check($ranked('all')[$b]===300,'a failed daily write rolls back the lifetime change');
        }
        $catalog=$listing('Imported catalogue byline',800,['author'=>$writer]);
        foreach ([$catalog,$restricted] as $id)
            add('legacy',['kind'=>'downloads','local_id'=>$id,'source_id'=>(string)(130+$id),'original'=>'{}']);
        configure('imported_catalog_'.$public,'listings');
        configure('imported_catalog_'.$child,'listings');
        $rankedCatalog=topDownloadItems($scope,'all',$today);
        check(array_column($rankedCatalog,'id')===[$a,$catalog,$b] && $rankedCatalog[1]['listing_only']===1,
            'catalogue mode ranks imported listings in the current audience');
        check($rankedCatalog[2]['preview']===null && listingOnly($catalog),'catalogue mode withholds file previews');
        configure('imported_catalog_'.$public,'reviewed');
        check($ranked('all')===[$a=>1200,$b=>300],'reviewed listings require an available package');
        query("DELETE FROM legacy WHERE kind='downloads' AND local_id IN (?,?)",[$catalog,$restricted]);
        query('DELETE FROM downloads WHERE id=?',[$catalog]);
        configure('block_download_period','7');
        require_once __DIR__.'/Blocks.php';
        $layout=blockDefaults();
        foreach ($layout as $index=>$block) if ($block['kind']==='downloads') $layout[$index]['placement']='both';
        configure('sidebar_blocks',json_encode($layout,JSON_THROW_ON_ERROR));
        add('boards',['name'=>'Project notes','access'=>'public']);
        withServer($site,function(string $base) use($writer,$a,$b,$native,$linked,$shot,$extra,$denied,$library,$body) {
            $guest=new TestClient($base);
            $home=$guest->request();
            check(str_contains($home,'id="top-downloads"') && str_contains($home,'Last 7 days · UTC')
                && str_contains($home,'No downloads recorded for this period.'),'site default and empty period');
            foreach (downloadPeriodLabels() as $key=>$label)
                check(str_contains($home,'href="?p=home&amp;period='.$key.'#top-downloads" aria-label="'.$label.'"'),'period link '.$label);
            check(substr_count($home,'#top-downloads"')===5,'five period links');
            check(str_contains($guest->request('?p=board&id=1'),'href="?p=board&amp;id=1&amp;period=30#top-downloads"'),
                'forum sidebar preserves its board when a different period is selected');
            check(str_contains($guest->request('?p=home&period=invalid'),'Last 7 days · UTC'),'unsupported selections use the configured default');
            $all=$guest->request('?p=home&period=all');
            check(str_contains($all,'Sketch &amp; map') && str_contains($all,'1,200 downloads')
                && !str_contains($all,'Limited resource'),'visible lifetime totals include imported hits');
            foreach ([$all,$guest->request('?p=downloads'),$guest->request('?p=downloads&id='.$a)] as $page) {
                check(substr_count($page,'class="download-byline"')===1 && str_contains($page,'By Maker &amp; Team'),
                    'only identified authors receive escaped bylines');
                check(!str_contains($page,'maker@example.test') && !str_contains($page,'?p=member&amp;id='.$writer.'"'),
                    'unlisted download authors have no profile or email link');
            }
            check(!str_contains($guest->request('?p=downloads&id='.$b),'download-byline'),'no guessed author on an anonymous file');
            query('UPDATE users SET blocked=1 WHERE id=?',[$writer]);
            check(!str_contains($guest->request('?p=downloads&id='.$a),'Maker &amp; Team'),'blocked download authors are omitted');
            query('UPDATE users SET blocked=0 WHERE id=?',[$writer]);
            $url='?p=file&id=';
            foreach ($denied as $id) $guest->request($url.$id,null,404);
            foreach ([$linked,$native] as $id) {
                $head=curl_init($base.'/'.$url.$id);
                curl_setopt_array($head,[CURLOPT_NOBODY=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_PROXY=>'',CURLOPT_TIMEOUT=>10]);
                check(curl_exec($head)==='' && curl_getinfo($head,CURLINFO_RESPONSE_CODE)===200,'HEAD returns only package headers');
                $guest->request($url.$id,null,206,'0-');
                $guest->request($url.$id,null,416,'9000000-');
            }
            $guest->request($url.$shot);
            $guest->request($url.$extra);
            file_put_contents($library.'/note.txt','edited');
            $guest->request($url.$linked,null,404);
            check(value('SELECT count(*) FROM download_daily')===0,'ranges, HEAD, denied, invalid and non-package files do not count');
            file_put_contents($library.'/note.txt','sample');
            $before=intdiv(time(),86400);
            check($guest->request($url.$native)===$body,'native package streams every chunk unchanged');
            check($guest->request($url.$linked)==='sample' && $guest->request($url.$linked)==='sample','verified linked package bytes');
            check(value('SELECT hits FROM downloads WHERE id=?',[$a])===1201 && value('SELECT hits FROM downloads WHERE id=?',[$b])===302,
                'both types increment lifetime totals once per full response');
            $html=$guest->request('?p=home&period=7');
            check(str_contains($html,'Last 7 days · UTC') && str_contains($html,'2 downloads') && str_contains($html,'1 download<')
                && strpos($html,'Paper fold')<strpos($html,'Sketch &amp; map'),'today ranks by selected window with correct singular');
            check(value('SELECT SUM(hits) FROM download_daily')===3 &&
                value('SELECT COUNT(DISTINCT download) FROM download_daily WHERE day BETWEEN ? AND ?',[$before,intdiv(time(),86400)])===2,
                'daily statistics aggregate by listing');

            // A visitor may browse a listing even though transfer needs a group grant.
            $category=(int)value('SELECT collection FROM downloads WHERE id=?',[$a]);
            $group=add('teams',['name'=>'File readers']);
            add('membership',['user'=>$writer,'team'=>$group]);
            $details='?p=downloads&id='.$a;
            check(!str_contains($guest->request($details),'download-access'),'guest transfers need no prompt');
            configure('imported_catalog_'.$category,'listings');
            configure('source_packages_'.$category,'["invalid"]');
            check(!str_contains($guest->request($details),'next=download'),'unconfirmed package grants stay closed');
            configure('source_packages_'.$category,json_encode([$group]));
            configure('registration','closed');
            $html=$guest->request($details);
            $suffix='&amp;next=download&amp;id='.$a;
            check(str_contains($html,'?p=login'.$suffix) && !str_contains($html,'?p=register') &&
                !str_contains($html,'map.txt') && !str_contains($html,'?p=file&amp;id='.$native),'sign-in only when registration closed');
            $guest->request($url.$native,null,404);
            foreach (['Screenshot only','Invalid package','Old package'] as $name) {
                $item=value('SELECT id FROM downloads WHERE title=?',[$name]);
                check(!str_contains($guest->request('?p=downloads&id='.$item),'download-access'),'no misleading download prompt for '.$name);
            }
            configure('registration','open');
            configure('activation','direct');
            check(str_contains($guest->request($details),'?p=register'.$suffix),'registration offered when open');
            $hidden='name="return_download" value="'.$a.'"';
            $login=$guest->request('?p=login&next=download&id='.$a);
            check(str_contains($login,$hidden) && str_contains($login,'?p=register'.$suffix),'login preserves the listing');
            $other=new TestClient($base);
            $register=$other->request('?p=register&next=download&id='.$a);
            check(str_contains($register,$hidden) && str_contains($register,'?p=login'.$suffix),'registration preserves the listing');
            $other->action('register',['name'=>'File visitor','email'=>'file-visitor@example.test',
                'password'=>bin2hex(random_bytes(18)),'return_download'=>(string)$a]);
            check($other->location===$details,'new member returns to the listing');
            $html=$other->request($details);
            check(str_contains($html,'Downloads are restricted to eligible members.') &&
                !str_contains($html,'next=download') && !str_contains($html,'map.txt'),'new account receives no extra access');
            $other->request($url.$native,null,404);
            $guest->action('login',['email'=>'maker@example.test','password'=>'Test-only password!','return_download'=>(string)$a]);
            check($guest->location===$details,'sign-in returns to the listing without starting a transfer');
            $html=$guest->request($details);
            check(!str_contains($html,'download-access') && str_contains($html,'map.txt'),'authorized member sees the package');
            check($guest->request($url.$linked)==='sample','group-granted member can still transfer files');
            foreach (['//example.test','3&external=1','-1','0','3e2',['3']] as $bad)
                check(returnDownloadId($bad)===0,'only a local numeric listing destination is accepted');
        });
        verifyDatabase();
        echo "Download period and transfer checks passed.\n";
    } finally {
        $db=$old;
        foreach ($restore as $key=>$val) putenv($val===false?$key:$key.'='.$val);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    require_once __DIR__.'/tests.php';
    $dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cx-downloads-'.bin2hex(random_bytes(10));
    ensure(mkdir($dir,0700),'Cannot create test folder.');
    try {
        downloadTrendsTests($dir);
        echo "PASS $checks assertions.\n";
    } finally {clearTestDir($dir);}
}
