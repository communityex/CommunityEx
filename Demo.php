<?php
declare(strict_types=1);
function seedDemo(): void {
    ensure(!value('SELECT COUNT(*) FROM boards') && value('SELECT COUNT(*) FROM users')===1,'Demo requires a blank installation.');
    $now=time();
    $users=[];
    foreach (['Maya Chen','Eli Walker','Nora Kim','Finn Park','Sam Reed','Aya Patel','Theo Moss','Iris Bell','Leon Day','Robin Wells','Alex Hale','Kit Lane'] as $i=>$name) {
        $users[]=add('users',['name'=>$name,'joined'=>$now-86400*(360-21*$i),'bio'=>'Sample community member.','seen'=>$now-$i*3800]);
    }
    $rooms=[
        'Community'=>[
            ['Announcements','News, release notes and updates from the team.','announce',['A new home for our community','The spring update is here','Welcome to the community']],
            ['Introductions','Say hello and meet the people behind the usernames.','heart',['Hello from Edinburgh!','A maker from Copenhagen','What brought you here?']],
            ['General discussion','Share what’s on your mind with the community.','chat',['What are you working on this week?','The little things on your desk','How do you plan your weekends?','Show us your workspace']],
        ],
        'Projects & support'=>[
            ['Showcase','Finished projects, work in progress and creative experiments.','rocket',['My first mini arcade cabinet','From pencil sketch to prototype','Rebuilding a classic controller']],
            ['Help & support','Ask a question or help someone find an answer.','help',['How can I follow a topic?','Finding a saved discussion','How to format a code block']],
            ['Ideas & feedback','Suggest a feature and help shape this space.','layers',['A monthly build challenge','Could we start a book club?','Ideas for the next meetup']]
        ]
    ];
    $copy=[
        'A new home for our community'=>'We’ve brought announcements, projects and support together. Introduce yourself or share something you’ve made. What would you like to see in our first community event?',
        'Hello from Edinburgh!'=>'I’m new here. I spend rainy days restoring old arcade cabinets, and I’ve just started sketching a two-player build. Who else is working on one?',
        'What are you working on this week?'=>'I’m designing a modular shelf for a growing controller collection. Tell us about the project that’s taking up your weekend.',
        'My first mini arcade cabinet'=>'The buttons finally arrived. I used a paper template for spacing, drilled a test panel and then fitted the joystick. Next up is the marquee. Any tips for diffusing the light?',
        'How can I follow a topic?'=>'I want to keep track of replies to a build log. Where do I turn on notifications for a single discussion?',
        'A monthly build challenge'=>'Let’s try a small project every month. For the first round, how about making something useful out of spare parts?'
    ];
    $replies=['Count me in. I’ll share a few pictures when I’ve finished the first version.','I tried something similar last summer. Testing with cardboard first saved me a lot of time.','I like the idea of keeping a log as you go. What would you do differently next time?','Thanks for sharing this with us!','Could we make this a regular thread?'];
    $n=0;
    foreach ($rooms as $section=>$items) {
        $parent=add('boards',['name'=>$section,'kind'=>'category','access'=>'public']);
        foreach ($items as [$name,$desc,$icon,$titles]) {
            $board=add('boards',['name'=>$name,'description'=>$desc,'icon'=>$icon,'parent'=>$parent,'access'=>'public','readonly'=>(int)($n===0)]);
            foreach ($titles as $j=>$title) {
                $age=[1320,2880,240,540,5040,10200][$n]+$j*126000;
                $count=2+(($n*7+3*$j)%9);
                $author=$users[($n*2+$j)%12];
                $start=$now-$age-$count*3600;
                $id=add('topics',['title'=>$title,'author'=>$author,'board'=>$board,'created'=>$start,'updated'=>$now-$age,'views'=>($count+4)*19,'pinned'=>(int)($n===0&&!$j),'tags'=>['News','Welcome','Chat','Builds','Help','Ideas'][$n]]);
                for ($k=0;$k<=$count;$k++) {
                    $body=$k ? $replies[($j+$k)%5] : ($copy[$title]??"Let’s talk about “{$title}”. Share your experiences, questions or suggestions below.");
                    if ($n===4 && !$j && $k) $body='Open the topic and choose Follow. New replies will appear in your notifications.';
                    add('posts',['topic'=>$id,'author'=>$k?$users[($n*3+$k+$j)%12]:$author,'created'=>$start+$k*3600,'body'=>$body]);
                }
            }
            $n++;
        }
    }
    require_once __DIR__.'/DemoArt.php';
    demoAlbums();
    configure('registration','open');
    configure('demo','1');
    verifyDatabase();
}
