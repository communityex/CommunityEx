<?php
declare(strict_types=1);

// Run with php PostWriteTests.php. No network or on-disk installation needed.
if (PHP_SAPI!=='cli' || realpath($_SERVER['SCRIPT_FILENAME']??'')!==__FILE__) return;
require_once __DIR__.'/Database.php';
require_once __DIR__.'/Actions.php';
require_once __DIR__.'/Accounts.php';

if (!function_exists('member')) {
    function member(): int {return (int)$GLOBALS['me']['id'];}
}
$db=connect(true,':memory:');
$now=time();
$staff=$admin=false;
$me=['id'=>1,'name'=>'Test writer','joined'=>$now];
add('users',$me);
add('users',['name'=>'Other member','joined'=>1]);
add('boards',['name'=>'Test board','access'=>'public']);
add('topics',['board'=>1,'author'=>2,'title'=>'Example','created'=>$now,'updated'=>$now]);
$declined=static function(callable $action): void {
    try {$action();}
    catch (Problem $e) {
        if ($e->getCode()===422 && str_contains($e->getMessage(),'declined')) return;
        throw $e;
    }
    throw new RuntimeException('Expected a spam refusal.');
};
$insert=static function(string $body,int $author=1,int $hidden=0,int $age=0) use($now): int {
    return add('posts',['topic'=>1,'author'=>$author,'body'=>$body,'created'=>$now-$age,'hidden'=>$hidden]);
};

// Reproduce the same ordering without timing the operating system. Both forms
// pass preflight before the other session commits its matching submission.
$_POST=['board'=>'1','title'=>'An example title','body'=>"Another  SIMULTANEOUS\nsubmission from a member"];
screenPost('create');
screenPost('reply');
$insert('Another simultaneous submission from a member');
foreach (['create','reply'] as $action) {
    $declined(static fn()=>atomic(static fn()=>change($action,1)));
    ensure((int)value('SELECT COUNT(*) FROM topics')===1 && (int)value('SELECT COUNT(*) FROM posts')===1,
        'Duplicate submission changed the records.');
}
$declined(static fn()=>screenPost('reply'));
$_POST['body']='short message';
$insert($_POST['body']);
screenPost('reply');
$_POST['body']='A long reply by another member should pass.';
$insert($_POST['body'],2);
screenPost('reply');
$insert($_POST['body'],1,0,400);
screenPost('reply');
$insert($_POST['body']);
$declined(static fn()=>screenPost('reply'));
configure('spam','off');
screenPost('reply');
configure('spam','on');
$staff=true;
screenPost('reply');
$staff=false;

configure('first_links','0');
$_POST['body']='See https://docs.example.test/guide for more details.';
$insert('Hidden contributions do not qualify.',1,1);
$declined(static fn()=>screenPost('reply'));
$insert('Fifth visible post.');
screenPost('reply');
configure('blocked_links','example.test');
$declined(static fn()=>screenPost('reply'));
$_POST['body']='I wrote example.test as ordinary text.';
screenPost('reply');
// An opening post approved later must still advance the topic timestamp and
// notify a board follower, even though the immediate creation path skips it.
add('board_follows',['board'=>1,'user'=>2]);
$delayed=add('topics',['board'=>1,'author'=>1,'title'=>'Delayed','created'=>$now-30,'updated'=>$now-30]);
$published=add('posts',['topic'=>$delayed,'author'=>1,'body'=>'Accepted opening post.','created'=>$now]);
atomic(static fn()=>PostApprovals::publish($published,$delayed,1,1));
ensure((int)value('SELECT updated FROM topics WHERE id=?',[$delayed])===$now,'Delayed approval lost its timestamp.');
ensure((int)value('SELECT COUNT(*) FROM alerts WHERE user=2 AND post=?',[$published])===1,'Board follower alert missing.');
echo "Passed posting race, normalization, author, cutoff, staff, link and delayed approval checks.\n";
