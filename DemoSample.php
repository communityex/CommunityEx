<?php
declare(strict_types=1);

/**
 * Populate an empty CommunityEx installation with fictional public content.
 * The installer already created the owner inside an unpublished transaction.
 * The standalone showcase starts empty and creates its Visitor login later.
 */
function demoSample(PDO $db,bool $install=false): void {
    ensure(($GLOBALS['db']??null)===$db && ($install || PHP_SAPI==='cli'),'Invalid demo context.');
    if ($install) {
        ensure($db->inTransaction() && !DatabaseConfig::installed(dataDir())
            && setting('registration')==='closed' && (int)value('SELECT COUNT(*) FROM users')===1
            && value("SELECT 1 FROM users WHERE role='admin'"),'Sample content requires a new installation.');
    }
    if (!$db->inTransaction()) {
        atomic(static fn()=>demoSample($db));
        return;
    }
    if (!$install) ensure(!value('SELECT 1 FROM users LIMIT 1'),'The demo needs a fresh installation.');
    foreach (['boards','collections','events','gallery_albums'] as $table) {
        ensure(!value("SELECT 1 FROM $table LIMIT 1"),'The demo needs a fresh installation.');
    }

    $now=time();
    // Only display names, bios and relative join dates. The database defaults
    // leave each profile with no email, no password and no staff privileges.
    $people=[
        ['Mira North','Printmaker and part-time cyclist.'],
        ['Rowan Hill','I collect old tools and try to put them back to work.'],
        ['Bea Moreno','Photographer with a soft spot for coastlines.'],
        ['Ash Patel','I help run a small repair workshop.'],
        ['Will Drake','I mend chairs and look after the tool library.'],
        ['Sam Brook','I take a different route to work every Friday, camera in hand.'],
        ['Theo Parks','Learning to draw the trees on my street.'],
        ['Eli Blue','I make tiny prints in a very small studio.'],
        ['Nadia Lin','I take pictures of ordinary things in unexpected colors.'],
        ['Em Pierce','My sketchbook has more ideas than my workshop has space.'],
        ['Jo Finch','Weekend bookbinder. Still experimenting with paper.'],
        ['Kit Gray','I take my photo studio on the train.'],
        ['CommunityEx','Free, open-source forum software. Welcome to the CommunityEx demo.']
    ];
    $users=[];
    foreach ($people as $index=>[$name,$bio]) {
        $first=explode(' ',$name)[0];
        if ($install && value('SELECT 1 FROM users WHERE name=?',[$name])) $name.=' (sample)';
        $users[$first]=add('users',['name'=>$name,'bio'=>$bio,'joined'=>$now-(365-24*$index)*86400]);
    }

    $sections=[
        'Welcome'=>[
            ['Introductions','Meet the people behind the projects.','coffee'],
            ['Community news','Workshop changes, announcements and useful links.','announce']
        ],
        'The workshop'=>[
            ['Projects in progress','Share a build, post a milestone or ask for feedback.','tool'],
            ['Ask the community','Get help with a tricky detail from someone who’s been there.','help','questions'],
            ['Photography & design','Composition, lighting, typography and the stories behind them.','layers']
        ],
        'Around the community'=>[
            ['Meetups & events','Plan a get-together and share notes from the last one.','globe'],
            ['Ideas for the forum','Suggest a feature or help us improve this space.','heart'],
            ['The lounge','Books, music and everyday conversation.','chat']
        ]
    ];
    $forums=[];
    foreach ($sections as $section=>$rooms) {
        $parent=add('boards',['name'=>$section,'position'=>count($forums),'kind'=>'category','access'=>'public']);
        foreach ($rooms as $room) {
            [$name,$description,$icon]=$room;
            $forums[$name]=add('boards',compact('parent','name','description','icon')+[
                'kind'=>$room[3]??'discussions','position'=>count($forums),'access'=>'public'
            ]);
        }
    }

    // Each conversation has an opening post, a reply and a follow-up.
    $conversations=[
        ['Projects in progress','Mira','Will','A folding workbench for a very small balcony',
            'The top folds down to 14 cm. I finally have room to carry a cup of coffee past it. What finish would you use outdoors?',
            'A matte exterior finish worked well for mine. Test a small offcut first.',
            'I kept the cutout from the little shelf underneath. That should do nicely.'],
        ['Introductions','Rowan','Sam','What are you making this week?',
            'I’m carving a set of rubber stamps for my niece. I’d love to hear what’s on everyone else’s table.',
            'A book of street photographs from my walk to work.',
            'If you need a stamp for the title page, I have some rubber left over.'],
        ['Photography & design','Bea','Theo','How I photographed a whole collection with one window',
            'A white card opposite the window softened the shadows. I marked the camera position with tape so I could come back after lunch.',
            'Did the changing light cause problems?',
            'I saved the afternoon for close-ups so the difference felt intentional.'],
        ['Ask the community','Ash','Eli','Keeping a sketchbook flat while scanning',
            'Has anyone found a way to keep a thick binding open without damaging it?',
            'I photograph each page separately with a stack of paper under the thinner half.',
            'Tried it this morning. Even the corners are sharp now.'],
        ['Meetups & events','Will','Nadia','Saturday repair café planning thread',
            'The library has offered us the back room again. We have tables for sewing, books and small furniture. Who can cover the welcome desk?',
            'I can do the first hour and bring name badges.',
            'I’ll take the next shift.'],
        ['Community news','Sam','Em','New templates in Downloads',
            'There are three new text templates for documenting a project, a photo session and an event. Try one and tell us what you’d change.',
            'The materials list saved me a second trip to the store.',
            'I’d add a space for what surprised you.'],
        ['The lounge','Theo','Jo','Which book has stayed on your desk?',
            'I keep returning to a little pocket guide to local trees. It’s full of pressed leaves now.',
            'A dictionary of color combinations. I reach for it even when I’m just wrapping a present.',
            'That sounds perfect for choosing a palette for my leaf drawings.'],
        ['Projects in progress','Eli','Kit','From broken drawer to portable print studio',
            'I kept the brass handle and used the dividers to separate the inks. The lid doubles as a drying rack.',
            'Where do you store the rollers?',
            'They hang from two hooks on the inside of the lid.'],
        ['Photography & design','Nadia','Mira','A month of photographing just one color',
            'I chose yellow. I thought I’d run out of subjects after a few days, but I keep spotting new ones.',
            'Did you include warm streetlights?',
            'Yes. A late bus in the rain became my favorite shot.'],
        ['Ideas for the forum','Em','Rowan','Could we have a monthly project roundup?',
            'A short thread collecting finished pieces would make it easier to revisit things from the workshop.',
            'I’d like to see the first sketch beside each finished project.',
            'Let’s try that at the next project roundup.'],
        ['Introductions','Jo','Bea','Hello from a weekend bookbinder',
            'My first notebook had the pages sewn in upside down. The second is going much better.',
            'Welcome! What paper are you using?',
            'Recycled drawing paper. It folds beautifully.'],
        ['Ask the community','Kit','Ash','Choosing a portable backdrop for product photos',
            'I need something that rolls up small enough to take on the train.',
            'A matte paper roll in a poster tube has worked well for me.',
            'I tried some leftover wallpaper on the reverse side. That worked too.'],
        ['Meetups & events','Mira','Will','Notes from the neighborhood photo walk',
            'We walked two blocks in ninety minutes. Door knockers and old shop signs kept slowing us down.',
            'We should do the same route again at dusk.',
            'I’ll bring the printed map next time.'],
        ['Community news','Rowan','Sam','Welcome to the community',
            'Start with an introduction or browse the latest discussions. The project planner in Downloads can help you outline your first build.',
            'The materials list helped me get my first thread ready.',
            'Glad to hear it. We’d love to see how the build goes.'],
        ['Ideas for the forum','Bea','Theo','A space for unfinished ideas',
            'Would anyone be interested in a thread for projects that stalled? A fresh pair of eyes could help.',
            'I have a shelf full of those. Count me in.',
            'How about starting with one specific question per idea?'],
        ['The lounge','Ash','Eli','What is the best thing you found secondhand?',
            'A set of wooden type blocks in a biscuit tin. The letter R is missing.',
            'A tiny table with a drawer full of maps.',
            'I’d be tempted to print one of those maps on the tabletop.']
    ];
    $topics=[];
    foreach ($conversations as $index=>[$room,$starter,$guest,$title,$opening,$reply,$followUp]) {
        $updated=$now-300-780*$index*$index;
        $created=$updated-6300;
        $author=$users[$starter];
        $topic=add('topics',compact('title','author','created','updated')+[
            'board'=>$forums[$room],'views'=>567-19*$index,'pinned'=>(int)($title==='Welcome to the community')
        ]);
        $topics[$title]=$topic;
        add('posts',compact('topic','author','created')+['body'=>$opening]);
        add('posts',['topic'=>$topic,'author'=>$users[$guest],'created'=>$created+3850,'body'=>$reply]);
        add('posts',compact('topic','author')+['created'=>$updated,'body'=>$followUp]);
    }

    $welcome=<<<'TEXT'
If you opened a forum today, what would you put in the very first topic?

Welcome to CommunityEx! You can run this free, open-source forum on your own server, with your own design and your own rules.

Try a reply here, or introduce yourself with a topic about something you’re working on. If you’re moving an existing community, which forum software are you using and what would you like to bring across?

This demo runs locally. The sample profiles, conversations and events are fictional. Your terminal shows the sign-in details for the test account. Each fresh run starts over, so please leave out personal details and save anything you want to keep elsewhere.

To start your own forum, look for the CommunityEx ZIP in Downloads and the installation and import guides on the home page.
TEXT;
    if ($install) {
        $welcome=<<<'TEXT'
This is a sample discussion. The profiles, replies, calendar events and download templates were created during installation.

Try posting a reply or opening a new topic in Introductions. In Administration you can set forum permissions, choose a theme and decide whether to open registration.

Your changes persist. Use an empty installation for a forum migration.
TEXT;
    }
    $topic=add('topics',['board'=>$forums['Introductions'],'author'=>$users['CommunityEx'],
        'title'=>'Welcome to CommunityEx','created'=>$now,'updated'=>$now]);
    add('posts',['topic'=>$topic,'author'=>$users['CommunityEx'],'body'=>$welcome,'created'=>$now]);

    // Relative dates keep new installations current. Weekly repeats keep the
    // repair café on Saturdays even when the month changes.
    $today=(new DateTimeImmutable('@'.$now))->setTime(0,0);
    $events=[
        ['Mira','Open studio evening','Bring a work in progress for a friendly review.',
            $today->modify('+2 days')->setTime(18,0),'weekly',2],
        ['Rowan','Neighborhood photo walk','Meet by the library steps. Any camera is welcome.',
            $today->modify('+5 days')->setTime(16,0),'weekly',2],
        ['Bea','Saturday repair café','Bring one small item to repair and a notebook.',
            $today->modify('+5 days')->modify('next Saturday')->setTime(10,0),'weekly',4],
        ['Ash','Monthly project roundup','Share a finished project and one thing you learned.',
            $today->modify('+14 days')->setTime(16,0),'monthly',1]
    ];
    foreach ($events as [$host,$title,$body,$start,$recurrence,$repeat]) {
        $starts=$start->getTimestamp();
        add('events',compact('title','body','starts','recurrence')+[
            'author'=>$users[$host],'ends'=>$starts+5400,'timezone'=>'UTC','repeat_every'=>$repeat,
            'access'=>'public','hidden'=>0,'updated'=>$now
        ]);
    }

    $store=static function(string $kind,int $owner,string $name,string $bytes): int {
        $stream=fopen('php://memory','w+b');
        ensure($stream,'Cannot open the sample file buffer.');
        try {
            ensure(fwrite($stream,$bytes)===strlen($bytes) && rewind($stream),'Cannot prepare the sample file.');
            return putObject($kind,$owner,$name,$stream,strlen($bytes),hash('sha256',$bytes));
        } finally {fclose($stream);}
    };
    $templates=[
        ['Mira','Project planner','your next project',151,"Goal\nMaterials\nDimensions\nMilestones\nLessons learned"],
        ['Rowan','Photo session notes','your next shoot',109,"Location\nLight\nLens\nCamera settings\nSelected frames\nPrinting notes"],
        ['Bea','Meetup checklist','your next community gathering',67,"Venue\nAccess\nWelcome desk\nSupplies\nSchedule\nFollow-up"]
    ];
    $topic=$topics['New templates in Downloads'];
    $published=(int)value('SELECT created FROM topics WHERE id=?',[$topic]);
    foreach ($templates as [$creator,$title,$purpose,$hits,$fields]) {
        $collection=add('collections',['name'=>$title,'access'=>'public']);
        $id=add('downloads',compact('collection','title','topic','hits')+[
            'description'=>"Sample text template for $purpose.",'author'=>$users[$creator],
            'created'=>$published,'updated'=>$published,'version'=>'1.0'
        ]);
        $store('download',$id,strtolower(str_replace(' ','-',$title)).'.txt',"$title\n\n$fields\n");
    }

    require_once __DIR__.'/Gallery.php';
    if (galleryGdReady()) {
        require_once __DIR__.'/DemoArt.php';
        if ($install) GalleryWriter::installSamples();
        else demoAlbums();
        foreach (array_values($users) as $index=>$member) {
            $file=$store('avatar',$member,'avatar.png',demoSampleAvatar($index));
            add('profile_identity',['member'=>$member,'avatar_file'=>$file,'avatar_override'=>1]);
        }
    }
    verifyDatabase();
}

// Tiny block prints in the same style as the gallery, generated entirely offline.
function demoSampleAvatar(int $index): string {
    $palettes=[
        [0xffb092,0xab3959,0x542756],[0x84e0cc,0x13828c,0x16455c],
        [0xffd686,0xea7050,0x723256],[0x9ab8ff,0x5862af,0x2c295e],
        [0xfac98d,0xa14b43,0x412343],[0xa6ddf9,0x477dca,0x253966]
    ];
    [$sky,$far,$near]=$palettes[$index%count($palettes)];
    $canvas=imagecreatetruecolor(256,256);
    if ($index===12) {
        // A speech bubble for the CommunityEx welcome post.
        imagefill($canvas,0,0,0x4747e6);
        imagefilledellipse($canvas,128,118,164,134,0xffffff);
        imagefilledpolygon($canvas,[84,151,77,205,137,168],0xffffff);
        imagefilledrectangle($canvas,85,97,171,109,0x4747e6);
        imagefilledrectangle($canvas,85,124,143,136,0x4747e6);
    } else {
        imagefill($canvas,0,0,$sky);
        $x=$index%2?93:163;
        imagefilledellipse($canvas,$x,92,94,94,0xfff5d5);
        if ($index>=6) {
            imagefilledellipse($canvas,$x+19,75,81,81,$sky);
            imagefilledellipse($canvas,256-$x,75,15,15,0xfff5d5);
        }
        imagefilledpolygon($canvas,[0,159,256-$x,86,256,188,256,256,0,256],$far);
        imagefilledpolygon($canvas,[0,210,$x,132,256,179,256,256,0,256],$near);
    }
    return galleryRendition($canvas,128,false)[0];
}
