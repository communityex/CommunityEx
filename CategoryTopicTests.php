<?php
declare(strict_types=1);
// Exercise the page renderer offline with a category that used to permit posts.
if (PHP_SAPI!=='cli' || realpath($_SERVER['SCRIPT_FILENAME'])!==__FILE__) exit;
require __DIR__.'/tests.php';
foreach (['Views','Addons','Seo','FriendlyUrls','PostApprovals','SiteControls','AdminSession'] as $unit)
    require_once __DIR__.'/'.$unit.'.php';

function board(int $id): array {
    global $boards;
    ensure(isset($boards[$id]),'Forum not found.',404);
    return $boards[$id];
}
function param(string $key,string $fallback=''): string {return $_GET[$key]??$fallback;}
function categoryPage(int $id,int $number=1): string {
    global $boards,$scope,$page,$offset,$route;
    $boards=accessible(null);
    $scope=implode(',',array_keys($boards));
    $route='board';$page=$number;$offset=0;
    $_GET=['p'=>'board','id'=>(string)$id];
    ob_start();
    try {
        topicsPage($route,$id,board($id)['name']);
        return ob_get_contents();
    } finally {ob_end_clean();}
}

$dir=sys_get_temp_dir().'/cx-category-'.bin2hex(random_bytes(10));
ensure(mkdir($dir,0700),'Cannot create test directory.');
putenv('CX_DATA='.$dir);
putenv('CX_DB_DRIVER=sqlite');
putenv('CX_LOCAL_ONLY=1');
try {
    $db=connect(true);
    $me=null;$staff=$admin=false;
    $category=add('boards',['kind'=>'category','name'=>'Container','access'=>'public']);
    add('boards',['name'=>'Child board','access'=>'public','parent'=>$category]);
    $private=add('boards',['kind'=>'category','name'=>'Restricted','access'=>'admin']);
    $seed=static function(int $board,string $title,int $date,bool $hidden=false,bool $archive=false): void {
        $topic=add('topics',compact('board','title')+['created'=>$date,'updated'=>$date,
            'archived'=>(int)$archive,'hidden'=>(int)$hidden]);
        add('posts',['topic'=>$topic,'body'=>'Example','created'=>$date]);
    };
    $seed($private,'Other category',1);
    $seed($category,'Hidden topic',2,true);
    $html=categoryPage($category);
    check(str_contains($html,'Child board') && !str_contains($html,'No topics found')
        && !str_contains($html,'Hidden topic'),'empty category shows only children');
    rejects(fn()=>categoryPage($private),'Forum not found');
    $seed($category,'Earlier discussion',3,false,true);
    for ($n=0;$n<PAGE;$n++) $seed($category,'More recent '.$n,4+$n);
    $html=categoryPage($category);
    check(str_contains($html,'Child board') && str_contains($html,'More recent 0')
        && str_contains($html,'rel="next"') && !str_contains($html,'Earlier discussion'),'visible direct topics paginate after children');
    check(!isset(boardChoices()[$category]) && !str_contains($html,'Hidden topic')
        && !str_contains($html,'Other category'),'no new posting permissions or hidden topic leaks');
    $last=categoryPage($category,2);
    check(str_contains($last,'Earlier discussion') && str_contains($last,'rel="prev"')
        && !str_contains($last,'More recent') && !str_contains($last,'Hidden topic'),'archived topics reachable on the correct page');
    verifyDatabase();
    echo "PASS $checks category topic checks.\n";
} finally {
    $db=null;
    clearTestDir($dir);
}
