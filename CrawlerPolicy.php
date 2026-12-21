<?php
declare(strict_types=1);
require_once __DIR__.'/Seo.php';
require_once __DIR__.'/FriendlyUrls.php';

// Operator-managed fragments only. No public route, web-root writes, network
// lookups or access decisions based on a claimed crawler identity.
final class CrawlerPolicy {
    private const AGENTS=[
        'OAI-SearchBot'=>'Search results in ChatGPT.',
        'GPTBot'=>'Crawling for possible use in training OpenAI models.',
        'Google-Extended'=>'Google’s control for supported AI training and grounding outside Google Search. This choice leaves Google Search inclusion and ranking unchanged.'
    ];
    private const CHOICES=['inherit'=>'Inherit existing rules','allow'=>'Allow','disallow'=>'Disallow'];

    private static function valid(mixed $values): bool {
        if (!is_array($values) || count($values)!==count(self::AGENTS)) return false;
        foreach (self::AGENTS as $name=>$_) {
            if (!is_string($values[$name]??null) || !isset(self::CHOICES[$values[$name]])) return false;
        }
        return true;
    }

    private static function choices(): array {
        $values=json_decode(setting('crawler_policy'),true,4);
        return self::valid($values)?$values:array_fill_keys(array_keys(self::AGENTS),'inherit');
    }

    // A bad or stale site address must never silently expand a subfolder to /.
    private static function path(): string {
        $base=seoSiteUrl();
        if ($base==='') return '';
        try {$mount=FriendlyUrls::installationPath($_SERVER);}
        catch (Problem) {return '';}
        return parse_url($base,PHP_URL_PATH)===$mount?$mount:'';
    }

    public static function save(): string {
        global $admin,$me,$db;
        ensure($admin && !empty($me['id']) && $db->inTransaction(),'Administrator access required.',403);
        $values=$_POST['crawler']??null;
        ensure(self::valid($values),'Choose one preference for each crawler.');
        configure('crawler_policy',json_encode($values,JSON_THROW_ON_ERROR));
        audit($me['id'],'Saved crawler preferences');
        $_SESSION['notice']='Preferences saved. Update your host’s robots.txt to publish any changes.';
        return '?p=crawlers';
    }

    private static function fragment(array $values,string $path): string {
        if ($path==='') return '';
        $groups=[];
        foreach (self::AGENTS as $name=>$_) {
            $choice=$values[$name];
            if ($choice==='inherit') continue;
            $rule=$choice==='allow'?'Allow':'Disallow';
            $groups[]="User-agent: $name\n$rule: $path";
        }
        return $groups?"# CommunityEx - merge with the existing rules for these agents.\n".implode("\n\n",$groups)."\n":'';
    }

    public static function download(): never {
        global $admin;
        ensure($admin,'Administrator access required.',403);
        ensure(in_array($_SERVER['REQUEST_METHOD']??'',['GET','HEAD'],true),'Method not allowed.',405);
        ensure(($_GET['download']??null)==='1' && ($_GET['p']??'')==='crawlers' && count($_GET)===2,'Unknown download.',404);
        $body=self::fragment(self::choices(),self::path());
        ensure($body!=='','Check your public site address and save at least one explicit crawler rule.',409);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Disposition: attachment; filename="robots.txt"');
        header('Cache-Control: private, no-store');
        header('X-Robots-Tag: noindex, nofollow');
        if ($_SERVER['REQUEST_METHOD']==='GET') echo $body;
        exit;
    }

    public static function page(): void {
        global $admin;
        ensure($admin,'Administrator access required.',403);
        $values=self::choices();
        $path=self::path();
        $body=self::fragment($values,$path);
        titleBar(cxText('Search and AI crawlers'));
        ?>
        <div class="stack">
            <section class="card pad stack">
                <p><?=cxHtml('Choose which services may use public forum pages. Inherit leaves that service out of this download. Saved preferences take effect after you publish the rules on your host.')?></p>
                <?=form('crawler-settings')?>
                <?php foreach (self::AGENTS as $name=>$help): ?>
                    <label><?=esc($name)?>
                        <select name="crawler[<?=esc($name)?>]" required><?=options(array_map('cxText',self::CHOICES),$values[$name])?></select>
                        <small><?=cxHtml($help)?></small>
                    </label>
                <?php endforeach; ?>
                <button class="primary"><?=cxHtml('Save preferences')?></button></form>
            </section>
            <section class="card pad stack">
                <h2><?=cxHtml('Saved robots.txt preview')?></h2>
                <?php if ($path===''): ?>
                    <p class="notice"><?=cxHtml('Set the public HTTPS address in General settings. Its folder must match the installed forum path.')?> <a href="?p=general"><?=cxHtml('General settings')?></a></p>
                <?php elseif ($body===''): ?>
                    <p><?=cxHtml('All choices inherit existing rules. To revert an earlier change, remove those specific rules from the host file.')?></p>
                <?php else: ?>
                    <pre dir="ltr"><code><?=esc($body)?></code></pre>
                    <div><a class="btn soft" href="?p=crawlers&amp;download=1" download><?=cxHtml('Download robots.txt')?></a></div>
                <?php endif; ?>
                <h2><?=cxHtml('Publish on the host')?></h2>
                <ol>
                    <li><?=cxHtml('Back up the existing /robots.txt at the root of the HTTPS host, even if the forum uses a subfolder.')?></li>
                    <li><?=cxHtml('Merge each rule into its matching user-agent group. Preserve unrelated paths and sitemaps. Named groups can override the wildcard group, so carry over any restrictions that still apply. Remove conflicting older rules.')?></li>
                    <li><?=cxHtml('Publish the merged text and check /robots.txt on the same host and port. Crawlers may cache earlier rules.')?></li>
                </ol>
                <p><?=cxHtml('Anyone can read robots.txt. Keep private paths out of the file. Crawlers may ignore these preferences. Protect private areas with authentication and forum permissions.')?></p>
            </section>
        </div>
        <?php
    }
}
