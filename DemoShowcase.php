<?php
declare(strict_types=1);

// Loaded only by the local demo builder and loopback router. Pages, menus,
// theme choices, discussions and downloads use the ordinary CommunityEx data.
final class DemoShowcase {
    private const REPO='https://github.com/communityex/CommunityEx';
    private const GUIDES=[
        'communityex-welcome'=>'Welcome to CommunityEx',
        'communityex-install'=>'Install CommunityEx',
        'communityex-migrate'=>'Import a forum',
        'communityex-docs'=>'Documentation',
        'communityex-download'=>'Download CommunityEx'
    ];

    public static function releaseUrl(): string {
        return self::REPO.'/releases/download/v'.VERSION.'/CommunityEx-'.VERSION.'.zip';
    }

    // Run once in the same transaction as the rest of the sample data.
    public static function seed(): void {
        global $db;
        ensure(PHP_SAPI==='cli' && $db->inTransaction(),'Create the demo with its command-line builder.');
        require_once __DIR__.'/ThemePalette.php';
        // The stock palette is Iris. The demo layers Exchange over it only
        // while the visitor has "Site default" selected.
        query("UPDATE themes SET name='Iris' WHERE id=1");
        query("UPDATE themes SET name='Harbor',palette=?,revision=revision+1 WHERE id=2",
            [json_encode(checkedPalette(palettePresets()['Harbor']),JSON_THROW_ON_ERROR)]);
        configure('default_theme','1');

        $titles=self::GUIDES+['projects'=>'Share a project','meetups'=>'Host a meetup'];
        $pages=[];
        foreach (self::documents() as $slug=>$body) {
            $copy=['title'=>$titles[$slug],'slug'=>$slug,'body'=>$body,'updated'=>time()];
            $id=add('site_pages',$copy+['state'=>'published','access'=>'public']);
            add('page_versions',$copy+['page'=>$id,'revision'=>1]);
            $pages[$slug]=(string)$id;
        }
        $position=0;
        $link=static function(string $label,string $kind,string $target='',?int $parent=null) use (&$position): int {
            return add('menu_items',['label'=>$label,'kind'=>$kind,'target'=>$target,'parent'=>$parent,
                'enabled'=>1,'access'=>'public','position'=>++$position]);
        };
        foreach (['forums'=>'Forums','activity'=>'Activity','members'=>'Members','calendar'=>'Events','gallery'=>'Gallery'] as $kind=>$label)
            $link($label,$kind);
        $guides=$link('Guides','dropdown');
        foreach (['communityex-welcome','communityex-install','communityex-migrate','communityex-docs','projects','meetups'] as $slug)
            $link((isset(self::GUIDES[$slug])?'':'Sample · ').$titles[$slug],'page',$pages[$slug],$guides);
        $downloads=$link('Downloads','dropdown');
        $link('CommunityEx '.VERSION,'page',$pages['communityex-download'],$downloads);
        $link('All downloads','downloads','',$downloads);
        $link('Earlier releases ↗','external',self::REPO.'/releases',$downloads);
        configure('navigation','custom');
    }

    // Keep the guide text in the native page format. No raw HTML, untrusted
    // templates or remote content is needed to read these pages offline.
    private static function documents(): array {
        $repo=self::REPO;
        $zip=self::releaseUrl();
        return [
            'communityex-welcome'=><<<TEXT
What would the first topic on your forum be? Sign in as **Visitor** with the password shown in the terminal, open a discussion and try posting a reply. Use the theme picker at the bottom of the page to see the same discussion in a different design.

# What’s demo data?
The member profiles, conversations, events, photos and example files are fictional. This copy runs on your computer. Each time you start the demo you get a fresh forum. Use sample text and keep personal details out of your posts.

The official CommunityEx download is the real software. The installation guide explains how to start with an empty forum. If you already run one, the import guide shows how to try a migration on a separate installation.

If something catches you out, [tell us on GitHub]($repo/issues). Include a few steps to reproduce it and leave out private data and login details.
TEXT,
            'communityex-install'=><<<TEXT
Start on your computer with SQLite. You’ll need 64-bit PHP 8.3 or later with Argon2id, PDO SQLite, mbstring, DOM, fileinfo, filter, session and zlib.

# 1. Get the software
[Download the ZIP]($zip) and extract it to an empty folder. Open a new terminal in the folder containing `console.php`.

# 2. Run the installer
Check your PHP version and extensions, then start setup.
```
php -v
php -m
php console.php setup
```
Enter a site title and owner email. Choose SQLite for a local test, or select MySQL, MariaDB or PostgreSQL. For a practice forum, choose **Include demo content**. For a migration, keep the destination empty. Keep your data folder outside the web root and save the generated password privately.

# 3. Open the site
Follow the installer’s instructions for `CX_DATA`. In the same terminal, run the local test server.
```
php -S 127.0.0.1:8080 -t public router.php
```
Visit `http://127.0.0.1:8080/` in your browser. If you plan to import a community, leave the new forum empty. For a live site, read the [full installation instructions]($repo#install-communityex).
TEXT,
            'communityex-migrate'=><<<TEXT
Use a separate, empty installation for imports. CommunityEx includes tools for Invision Community 4 and 5, phpBB, Simple Machines Forum, MyBB and XenForo.

1. **Back up the original.** Keep a database export and a matching copy of the forum files. Test that you can restore both before you begin.
2. **Rehearse the import privately.** Sign in to administration on the empty installation and open Imports. Select the database backup and supply the forum root for media. Review the proposed platform, paths and owner account match.
3. **Check the results.** Compare counts, visibility, sign-ins and media. Test restricted boards as a guest, a member and a moderator. Review anything the importer could not match before opening registration.

Support varies by source version, extensions and stored password format. Read the [import instructions for each platform]($repo#import-a-forum).
TEXT,
            'communityex-docs'=><<<TEXT
Start with the installation or import guide. These project resources open on GitHub.

- [Administrator manual]($repo/blob/main/ADMINISTRATOR.md) · Configure your site, member groups, moderation and storage.
- [Developer manual]($repo/blob/main/DEVELOPER.md) · Set up a development copy, run tests and extend CommunityEx.
- [Voice chat]($repo/blob/main/VOICE-CALLS.md) · Explore private calls, direct connections and relay options.
- [Upgrades]($repo/blob/main/UPGRADE.md) · Prepare a backup and update the software and database.
- [Security]($repo/blob/main/SECURITY.md) · Review safeguards and report security concerns privately.

[Source code]($repo) · [Report a bug]($repo/issues)

Keep private databases, member details and passwords out of public reports.
TEXT,
            'communityex-download'=><<<TEXT
CommunityEx is free, self-hosted PHP forum software released under the MIT license. The ZIP includes the installer, forum software and manuals.

# Verify your copy
Calculate the SHA-256 digest of the ZIP and compare it with the [published checksum]($zip.sha256) before installing.

[Latest release on GitHub]($repo/releases/latest) · [Earlier releases]($repo/releases)

# Updating an existing site?
Back up your software, database and uploads, then follow the [upgrade guide]($repo/blob/main/UPGRADE.md).
TEXT,
            'projects'=><<<'TEXT'
Tell the community what you’re making. A photo of your first attempt can be as useful as a picture of the finished project.

# Start a build log
1. Open a new topic and give it a descriptive title.
2. Describe the idea, materials and one thing you’re trying to figure out.
3. Add progress notes as replies so everyone can follow along.

**Example** · I’m building a tiny arcade cabinet. I’ve cut a cardboard panel and I’m testing the joystick position before I drill the wood. How far apart would you put the buttons?
TEXT,
            'meetups'=><<<'TEXT'
An event page gives everyone a place to check the time and see what to bring. The events in this demo are fictional.

# Plan a project night
1. Pick a date, time and time zone. Describe who the session is for.
2. Allow time for a short demonstration and questions.
3. Invite people to share a photo or a sketch in the discussion afterwards.

**Example** · Bring a small project that taught you something. We’ll take turns showing one detail we’d change on the next build.
TEXT
        ];
    }

    // Only the demo router installs this decorator. Let streams and API
    // responses pass through untouched, including large attachment transfers.
    public static function start(): void {
        if (PHP_SAPI!=='cli-server' || !in_array($_SERVER['REQUEST_METHOD'],['GET','POST'],true)) return;
        if (in_array($_GET['p']??'',[
            'art','block-html','chat-poll','chat-audio','event-cover','file','gallery-file',
            'preview','profile-cover','rss','signature-image','sitemap','theme-css'
        ],true)) return;
        ob_start(self::decorate(...));
    }

    private static function decorate(string $html): string {
        global $route,$id;
        if (!isset($route) || !str_starts_with($html,'<!doctype html>') || !str_contains($html,'<footer class="wrap row">')) return $html;
        foreach (headers_list() as $header) {
            if (stripos($header,'Content-Type:')===0 && stripos($header,'text/html')===false) return $html;
        }
        // Inspect only the native picker in the footer. Never change the
        // visitor's stored theme or access the database to determine a choice.
        [$body,$footer]=explode('<footer class="wrap row">',$html,2);
        if (str_contains($footer,'<select name="choice"><option value="0" selected>'))
            $body=str_replace('<html lang=','<html data-exchange lang=',$body);
        $footer=str_replace(' · Iris</option>',' · Exchange</option>',$footer);
        $body=str_replace(['"mark.svg"','"/mark.svg"','</head>','<header>'],[
            '"/cx-exchange.svg"','"/cx-exchange.svg"','<link rel="stylesheet" href="/cx-exchange.css"></head>',
            '<div class="demo-banner"><strong>Interactive demo</strong><span>Demo data · Local copy</span>'.
            '<span>Use sample text and keep personal details out of posts.</span></div><header>'
        ],$body);
        $slug=$route==='page'?param('slug'):'';
        $section=match($route) {
            'home','board','topic','new','edit'=>'home','member'=>'members','album','photo'=>'gallery',
            'events','members','activity','gallery'=>$route,default=>''
        };
        if ($section!=='') {
            $link='<a href="'.esc(FriendlyUrls::location('?p='.$section)).'"';
            $body=preg_replace_callback('~<nav class="row tabs".*?</nav>~s',
                static fn($m)=>str_replace($link.'>',$link.' aria-current="page">',$m[0]),$body,1)??$body;
        }
        if ($route==='home') $body=self::home($body);
        elseif (isset(self::GUIDES[$slug])) $body=self::guide($body,$slug);
        elseif ($route==='downloads' && !$id) $body=self::catalog($body);
        else {
            $example=match($route) {
                'gallery','album','photo'=>'The gallery contains sample photos and albums.',
                'events'=>'These events are fictional. No meetups are scheduled.',
                'members','member'=>'These profiles belong to fictional community members.',
                'topic','board','activity','search'=>'These discussions include sample posts.',
                'pages'=>'The project guides are real. The two community examples use fictional projects.',
                'page'=>'This page shows how a community can publish its own content.',
                'downloads'=>$id===4?'':'This is a sample file. <a href="'.self::guideUrl('download').'">Get CommunityEx</a>',
                default=>''
            };
            $notice=$example!==''?'<p class="ex-sample"><b class="ex-badge">Demo data</b> '.$example.'</p>':'';
            if ($route==='pages') $notice.=self::resources();
            if ($route==='login') $notice='<p class="notice">Sign in as <b>Visitor</b> using the password shown in the demo terminal.</p>';
            if ($route==='downloads' && $id===4) $notice='<p class="ex-sample"><b class="ex-badge ex-official">Official release</b> '.
                '<a href="'.self::guideUrl('download').'">Installation and verification</a> · '.self::checksum().'</p>';
            if ($notice!=='') {
                $main='<main class="wrap" id="main">';
                $body=str_replace($main,$main.$notice,$body);
            }
        }
        return $body.'<footer class="wrap row" id="ex-choose">'.$footer;
    }

    private static function guideUrl(string $name): string {
        return esc(FriendlyUrls::location('?p=page&slug=communityex-'.$name));
    }
    private static function byline(): string {
        return '<span class="ex-author"><img src="/cx-exchange.svg" alt="" width="23" height="23">By <b>CommunityEx</b></span>';
    }
    private static function download(): string {
        return '<a class="ex-get" href="'.esc(self::releaseUrl()).'" rel="noreferrer">'.
            '<svg width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 15v5h16v-5"/></svg>'.
            'Download v'.esc(VERSION).'</a>';
    }
    private static function checksum(): string {
        return '<a class="ex-text" href="'.esc(self::releaseUrl()).'.sha256" rel="noreferrer">SHA-256</a>';
    }
    private static function resources(): string {
        $html='<nav class="ex-resources" aria-label="CommunityEx resources">';
        foreach ([
            ['book','install','Installation','Set up your first forum'],
            ['layers','migrate','Import guide','Move an existing community'],
            ['code','docs','Documentation','Admin and developer manuals']
        ] as [$icon,$name,$title,$description]) {
            $html.='<a href="'.self::guideUrl($name).'"><span class="ex-tool">'.icon($icon,21).'</span>'.
                '<span><b>'.$title.'</b><small>'.$description.'</small></span>'.icon('next',16).'</a>';
        }
        return $html.'</nav>';
    }
    private static function home(string $html): string {
        $hero='<section class="hero ex-hero" aria-labelledby="ex-title"><div>'.
            '<span class="ex-meta">Free &amp; open source <i></i> PHP 8.3+</span>'.
            '<h1 id="ex-title">Community<span>Ex</span></h1>'.
            '<p>Run your own forum with discussions, downloads, events and built-in voice chat.</p>'.
            '<div class="ex-actions">'.self::download().'<a class="ex-git" href="'.self::REPO.'" rel="noreferrer">'.
            icon('code',19).'GitHub <span aria-hidden="true">↗</span></a></div></div></section>';
        // Retain the forum's own actions and visibility checks. Midnight
        // includes its actions in the skyline, so preserve that banner.
        $html=preg_replace_callback('~<section class="(hero|skyline)">.*?</section>~s',
            static fn($m)=>($m[1]==='hero'?$hero:$m[0]).self::resources(),$html,1)??$html;
        $html=preg_replace('~(<div class="row toolbar"><h2>[^<]+)</h2>~u',
            '$1<span class="ex-flag">Sample discussions</span></h2>',$html,1)??$html;
        $welcome=self::guideUrl('welcome');
        $intro='<article class="card ex-intro"><div class="ex-meta">Start here</div>'.
            '<h3><a href="'.$welcome.'">Welcome to CommunityEx</a></h3>'.self::byline().
            '<p>What would the first topic on your forum be? Try posting it here, see how it looks in a different theme, or take a look around before you start.</p>'.
            '<a class="more" href="'.esc(FriendlyUrls::location('?p=topic&id=17')).'">Read the welcome post '.icon('next',15).'</a></article>';
        $columns='<div class="columns"><div class="stack">';
        $html=str_replace($columns,$columns.$intro,$html);
        $try='<section class="card ex-try"><h2>'.icon('chat').'Try the demo</h2><p>Meet fictional members and join a sample discussion. '.
            (empty($GLOBALS['me'])?'Sign in as <b>Visitor</b> with the password shown in the terminal.':'Your posts stay in this local copy.').
            '</p><a href="#ex-choose">Change the theme '.icon('down',15).'</a></section>';
        return preg_replace_callback('~<aside class="stack"[^>]*>~',static fn($m)=>$m[0].$try,$html,1)??$html;
    }

    private static function guide(string $html,string $slug): string {
        $side='<aside class="card pad"><h2>Project links</h2>';
        foreach (self::GUIDES as $key=>$name) {
            $href=esc(FriendlyUrls::location('?p=page&slug='.$key));
            $side.='<a href="'.$href.'"'.($key===$slug?' aria-current="page"':'').'>'.$name.icon('next',15).'</a>';
        }
        $side.='<a href="'.esc(FriendlyUrls::location('?p=home')).'">Try the forum '.icon('next',15).'</a></aside>';
        $label=match ($slug) {
            'communityex-welcome'=>'Start here','communityex-download'=>'Official release',default=>'CommunityEx guides'
        };
        $intro=self::byline();
        if ($slug==='communityex-download') $intro.='<div class="ex-actions">'.self::download().self::checksum().'</div>';
        if ($slug==='communityex-welcome') $intro.='<div><a href="'.esc(FriendlyUrls::location('?p=topic&id=17')).'">Open the welcome discussion →</a></div>';
        return str_replace(['<article class="card pad narrow editorial">','<div class="body">','</article>'],[
            '<div class="ex-docs"><article class="card pad"><div class="ex-meta">'.$label.'</div>',
            $intro.'<div class="body">','</article>'.$side.'</div>'
        ],$html);
    }

    private static function catalog(string $html): string {
        $release=esc(FriendlyUrls::location('?p=downloads&id=4'));
        // Keep filters, file access and ordering native. Only decorate
        // listings returned to this viewer, including filtered searches.
        return preg_replace_callback('~<a class="file-title" href="([^"]+)">[^<]*</a></b> [^<]*~',
            static function($m) use ($release) {
                if ($m[1]!==$release) return $m[0].' <span class="ex-badge">Demo data</span>';
                return $m[0].' <span class="ex-badge ex-official">Official release</span>'.
                    '<div class="ex-actions">'.self::download().self::checksum().'</div>';
            },$html)??$html;
    }
}
