<?php
declare(strict_types=1);

/** Search labels only. Never index settings values, member data or page HTML. */
final class AdminSearch {
    // Routes come from the same menu shown to an unlocked administrator.
    private const TERMS=[
        'admin-members'=>'users accounts profiles roles suspend ban password reset administrator moderator',
        'chat-admin'=>'rooms direct messages slow mode voice notes microphone',
        'group-access'=>'member groups permissions downloads categories view read boards',
        'group-limits'=>'member groups quotas size attachment upload download number files posts private messages',
        'permission-analyzer'=>'permissions effective member access rights check troubleshoot',
        'promotions'=>'automatic member groups criteria',
        'admin-forums'=>'boards categories order add edit move read only',
        'admin-downloads'=>'file listings categories packages links versions',
        'gallery-review'=>'photos pictures approval moderation',
        'post-images'=>'attachment images media review',
        'appearance'=>'design theme library styles skins',
        'blocks'=>'widgets sidebar panels html',
        'layouts'=>'core page types page layouts edit blocks widgets sidebar intro heading content placement',
        'pages'=>'home homepage landing custom content',
        'menus'=>'navigation dropdown links',
        'events'=>'calendar schedule',
        'gallery'=>'gallery photos images',
        'clubs'=>'join membership groups',
        'blog-settings'=>'authors comments',
        'approvals'=>'moderation review posts replies downloads publish pending',
        'moderation'=>'warnings sanctions moderator',
        'feedback-review'=>'download reviews comments stars ratings',
        'achievement-admin'=>'badges points leaderboard',
        'commerce-admin'=>'shop commerce currency tax sales geoip',
        'commerce-products'=>'catalog imported products recurring plans',
        'commerce-plans'=>'subscription renewal recurring yearly annual monthly donation',
        'commerce-orders'=>'customers invoices transactions payments',
        'commerce-donations'=>'donation contributions',
        'general'=>'friendly urls readable links rewrite htaccess apache nginx seo search engines sitemap rss feeds structured data public site address social links maintenance sign in email username login time zone timezone posts per page online announcement',
        'addons'=>'plugins extensions packages',
        'languages'=>'translation localization locale',
        'security-review'=>'audit two step authentication mfa security',
        'privacy-admin'=>'gdpr ccpa export deletion erase consent requests',
        'tasks'=>'cron cronjob scheduled tasks automatic jobs web visits worker spam lists cleanup rss email updates shared method',
        'guard'=>'signup sign up captcha recaptcha turnstile cloudflare spamhaus abuse approval activation challenge bots',
        'email'=>'sender address mail delivery test',
        'posting-controls'=>'rate limits login search posting flood protection validation',
        'site-cache'=>'cache performance speed ttl',
        'crawlers'=>'robots txt indexing search engines ai bots gptbot chatgpt seo',
        'updates'=>'upgrade release github zip installer',
        'site-controls'=>'ip ban addresses networks youtube maps places videos embedded media',
        'storage'=>'attachment upload types file extensions paths folders downloads gallery media',
        'imports'=>'invision ips smf simple machines phpbb mybb xenforo database backup sql migrate',
        'rss-import'=>'automatic feeds refresh syndication topics',
        'admin-audit'=>'history changes actions audit log'
    ];
    // More precise targets for often requested controls that have stable anchors.
    private const TARGETS=[
        ['admin','community-settings','Community settings','site name title welcome text registration open close allow new accounts'],
        ['admin','php-safety','PHP capabilities','dangerous functions disable safety'],
        ['admin-forums','','Forum permissions','access matrix board groups guest member view read create topics reply'],
        ['appearance','customize','Customize theme','colors colours palette logo banner artwork font size avatar typography'],
        ['appearance','theme-import','Import theme','style design json'],
        ['guard','signup-notices','Signup notices','terms of use privacy policy acceptance registration'],
        ['general','social-sign-in','Social sign-in','login oauth google github facebook'],
        ['general','topic-locks','Auto-lock topics','automatic autolock close expiry expire scheduled inactivity inactive old posts replies days'],
        ['email','mail-transport','Delivery method','smtp tls host port mail server'],
        ['email','mail-design','Email design','branding layout html preview plain text template'],
        ['email','mail-updates','Email updates','alerts notifications subscribed topics'],
        ['email','mail-activation','Account messages','email registration confirmation password reset'],
        ['commerce-admin','payment-setup','Payment setup','gateway stripe paypal checkout'],
        ['commerce-admin','subscription-setup','Subscriptions','recurring billing'],
        ['chat-admin','call-setup','Call setup','voice calls webrtc turn relay direct audio'],
        ['site-controls','advertising','Advertising','ads banners adsense'],
        ['setup-guides','setup-server','Server basics','requirements php configuration hosting'],
        ['setup-guides','setup-services','Connected services','gateway oauth credentials configuration']
    ];

    public static function menuLink(string $route): string {
        return '?p='.$route.match($route){'gallery'=>'&filter=albums','events'=>'&filter=all',default=>''};
    }

    private static function normalize(string $value): string {
        return trim(preg_replace('/[^\pL\pN\pM]+/u',' ',mb_strtolower($value,'UTF-8')));
    }

    private static function results(string $input): array {
        global $admin;
        ensure($admin,'Administrator access required.',403);
        ensure(mb_strlen($input)<=80,'Search is too long.',400);
        $query=self::normalize($input);
        if (mb_strlen($query)<2) return [];
        $words=array_unique(explode(' ',$query));
        $matches=[];
        $restricted=Assurance::restricted();
        $entries=[];
        foreach (ADMIN_NAV as $section=>$items) foreach ($items as $route=>$label) {
            if ($restricted && $route==='imports') continue;
            $entries[]=[$route,'',$label,self::TERMS[$route]??'',$section];
        }
        foreach (self::TARGETS as [$route,$anchor,$title,$terms]) {
            if ($restricted && $anchor==='theme-import') continue;
            foreach (ADMIN_NAV as $items) if (isset($items[$route])) {
                $entries[]=[$route,$anchor,$title,$terms,$items[$route]];
                break;
            }
        }
        foreach ($entries as [$route,$anchor,$title,$terms,$section]) {
            $label=cxText($title);
            $name=self::normalize($label);
            $context=cxText($section);
            $index=self::normalize("$label $title $terms $context $section");
            foreach ($words as $word) if (!str_contains($index,$word)) continue 2;
            $score=match(true) {
                $name===$query=>5, str_starts_with($name,$query)=>4, str_contains($name,$query)=>3,
                str_contains(self::normalize("$title $terms"),$query)=>2, default=>1
            };
            $href=self::menuLink($route).($anchor!==''?'#'.$anchor:'');
            if (!isset($matches[$href]) || $matches[$href]['score']<$score)
                $matches[$href]=['score'=>$score,'item'=>compact('label','context','href')];
        }
        usort($matches,static fn($a,$b)=>$b['score']<=>$a['score']);
        return array_column(array_slice($matches,0,10),'item');
    }

    public static function respond(): never {
        global $admin;
        ensure($admin,'Administrator access required.',403);
        $results=self::results(param('settings_search'));
        session_write_close();
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: private, no-store');
        header('X-Robots-Tag: noindex, nofollow');
        echo json_encode(['results'=>$results],JSON_THROW_ON_ERROR|JSON_HEX_TAG);
        exit;
    }

    public static function toolbar(string $route): void {
        global $admin;
        ensure($admin,'Administrator access required.',403);
        $query=$route==='admin'?param('find_settings'):'';
        ?>
        <div class="admin-tools">
            <form role="search" aria-label="<?=cxHtml('Administration')?>" class="admin-finder" method="get" action="./" autocomplete="off">
                <input type="hidden" name="p" value="admin">
                <input type="search" name="find_settings" minlength="2" maxlength="80" required value="<?=esc($query)?>"
                    placeholder="<?=cxHtml('Search settings and tools')?>" aria-label="<?=cxHtml('Search settings and tools')?>">
                <button aria-label="<?=cxHtml('Search')?>"><?=icon('search',18)?></button>
                <div class="admin-hits card" hidden>
                    <div role="status" aria-live="polite"></div>
                    <div id="admin-matches" role="listbox" aria-label="<?=cxHtml('Search results')?>"></div>
                </div>
            </form>
            <?=actionBtn('admin-lock',0,'Lock administration','lock')?>
        </div>
        <?php
        // The same search remains usable with JavaScript off.
        if ($query==='') return;
        $list=self::results($query);
        echo '<section class="card pad admin-found"><h2>'.cxHtml('Search results').'</h2>';
        if (!$list) echo '<p>'.cxHtml('No matching settings.').'</p>';
        foreach ($list as $hit) echo '<a href="'.esc($hit['href']).'">'.esc($hit['label']).'<small>'.esc($hit['context']).'</small></a>';
        echo '</section>';
    }
}
