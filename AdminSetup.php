<?php
declare(strict_types=1);

// Instructions and internal GET links only. Leave live checks and operator
// overrides to each feature so this page never reads service credentials.
function adminSetupPage(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    titleBar(cxText('Setup guides'),'<a class="btn soft" href="?p=admin">'.cxHtml('Administration').'</a>');
    ?>
    <div class="setup-guides" lang="en">
    <p>Choose a task to find its settings. If a control is locked, expand the guide for your server operator. A hosting policy may keep a feature off.</p>
    <nav aria-label="Setup topics">
        <a href="#setup-server">Server basics</a>
        <a href="#setup-community">Community</a>
        <a href="#setup-services">Connected services</a>
        <a href="#setup-operations">Imports &amp; upkeep</a>
    </nav>

    <section id="setup-server" aria-labelledby="setup-server-title">
        <h2 id="setup-server-title">Server basics</h2>
        <div class="card">
            <details>
                <summary>PHP settings for the website and scheduled jobs</summary>
                <ol>
                    <li>In your hosting panel or service manager, open environment settings for this site’s PHP service. Add each required variable by name. Keep secret values in private service settings, away from public files, command history and support reports.</li>
                    <li>Give scheduled jobs the same absolute <code>CX_DATA</code> directory as the website and the variables each job needs. A terminal setting alone does not configure web PHP. Reload the affected processes after changes.</li>
                    <li>From the folder containing <code>console.php</code>, use <code>php -v</code> and <code>php --ini</code> to check the command-line version and configuration. Use 64-bit PHP 8.3 or later. Run <code>php console.php check</code> and compare the counts with the dashboard. Recheck the feature’s status in administration.</li>
                </ol>
                <p><a href="?p=admin#php-safety">PHP capabilities</a> · <a href="?p=security-review">Security review</a></p>
            </details>
            <details>
                <summary>Public address, friendly URLs, RSS and sitemap</summary>
                <p>In General settings, enter the full HTTPS address including any installation folder under Search engines. This enables the public feed and sitemap when the site is open.</p>
                <p>Choose whether to describe public discussions in structured data and how much text search results may show. Use <a href="?p=crawlers">AI crawler preferences</a> to download rules. Merge them with your host’s existing robots.txt after checking each path. Keep authentication on private sites.</p>
                <p>Leave readable links off while you download the Apache or Nginx rules. Back up the current configuration, merge the rules for this installation, validate and reload. Open the forums test page from General settings. Enable readable links only after it shows <strong>Friendly URL check passed.</strong></p>
                <p><a href="?p=general">General settings</a></p>
            </details>
            <details>
                <summary>Attachment folders, imported files and upload limits</summary>
                <p>File storage controls new post attachments, accepted formats and storage budgets. Set member allowances under Group limits. Keep all previous folders available for existing posts.</p>
                <p>To add a folder, create a private writable directory separate from the application, data directory and imported media. Run <code>php console.php native-storage ALIAS "PATH"</code> using a new lowercase alias and the absolute directory path. Select the alias in File storage.</p>
                <p>For old media, give the site read-only access. Set <code>CX_FORUM_ROOT</code> for the import worker and web service before previewing an import, or approve individual libraries using the instructions in File storage.</p>
                <p><a href="?p=storage">File storage</a> · <a href="?p=group-limits">Group limits</a></p>
            </details>
        </div>
    </section>

    <section id="setup-community" aria-labelledby="setup-community-title">
        <h2 id="setup-community-title">Community</h2>
        <div class="card">
            <details>
                <summary>Registration, CAPTCHA and signup notices</summary>
                <p>Keep registration closed on the dashboard while choosing activation, spam checks and any required acceptance of your terms. For a CAPTCHA, set the selected provider’s secret on the server. Enter its public site key and any required hostname under Registration &amp; spam.</p>
                <p>Test registration in a private browser window before requiring a challenge at sign-in. Keep this administrator session open during the test.</p>
                <p><a href="?p=guard">Registration &amp; spam</a> · <a href="?p=guard#signup-notices">Signup notices</a> · <a href="?p=admin">Open or close registration</a></p>
            </details>
            <details>
                <summary>Member access, publishing approvals and flood control</summary>
                <p>Review the forum and its parent categories, then use the permission analyzer to check a member’s effective access. Set approval rules and posting limits separately. Test with a guest and an ordinary member.</p>
                <p><a href="?p=group-access">Group access</a> · <a href="?p=permission-analyzer">Permission analyzer</a> · <a href="?p=approvals">Publishing approvals</a> · <a href="?p=posting-controls">Search &amp; flood control</a></p>
            </details>
            <details>
                <summary>Homepage, themes, menus and languages</summary>
                <p>Publish a public page before choosing it as your homepage under Pages. Add the forums to your menu and check navigation while signed out. Choose a default theme and which languages visitors can select.</p>
                <p><a href="?p=pages">Pages</a> · <a href="?p=menus">Menus</a> · <a href="?p=appearance">Themes</a> · <a href="?p=languages">Languages</a></p>
            </details>
        </div>
    </section>

    <section id="setup-services" aria-labelledby="setup-services-title">
        <h2 id="setup-services-title">Connected services</h2>
        <div class="card">
            <details>
                <summary>Email delivery, activation and notifications</summary>
                <p>Choose the sender and delivery method. Check local readiness, then send yourself a test and confirm receipt before requiring email confirmation. The server controls SMTP credentials. Digests and imported account activation need separate scheduled jobs.</p>
                <p><a href="?p=email#mail-transport">Delivery method</a> · <a href="?p=email#mail-updates">Email updates</a> · <a href="?p=email#mail-activation">Account messages</a></p>
            </details>
            <details>
                <summary>Social sign-in with Google, GitHub or Facebook</summary>
                <p>Save the public HTTPS address. Back up the database and run <code>php console.php social-setup</code> once if prompted. Register each callback URL shown under Social sign-in with the provider. Follow <code>SOCIAL-LOGIN.md</code> to supply its credentials privately, then enable and test the provider.</p>
                <p><a href="?p=general#social-sign-in">Social sign-in</a></p>
            </details>
            <details>
                <summary>Payments, sales tax and subscriptions</summary>
                <p>Set up Stripe or PayPal in test mode first. Follow the checklist for each provider in Store settings, including its webhook. Confirm a test order, tax calculation if applicable and delivery of the signed event before accepting live payments.</p>
                <p><a href="?p=commerce-admin#payment-setup">Payment setup</a> · <a href="?p=commerce-admin#subscription-setup">Subscriptions</a> · <a href="?p=commerce-products">Products</a></p>
            </details>
            <details>
                <summary>Chat, voice calls and TURN</summary>
                <p>Choose who can use chat, then enable direct chats and calls. The forum HTTPS relay uses the existing site. TURN needs a configured relay. Direct calls can reveal network addresses to participants. Review the notice and test with two browsers.</p>
                <p><a href="?p=chat-admin">Chat settings</a> · <a href="?p=chat-admin#call-setup">Call setup</a></p>
            </details>
            <details>
                <summary>Sponsored blocks and Google AdSense</summary>
                <p>Use a sponsor block for your own promotion. For AdSense, review consent requirements and provider setup first. Enter a numeric ad slot in a block and check its audience and placement while signed out.</p>
                <p><a href="?p=site-controls#advertising">Advertising</a> · <a href="?p=blocks">Blocks</a> · <a href="?p=privacy-admin">Privacy &amp; requests</a></p>
            </details>
        </div>
    </section>

    <section id="setup-operations" aria-labelledby="setup-operations-title">
        <h2 id="setup-operations-title">Imports &amp; upkeep</h2>
        <div class="card">
            <details>
                <summary>Import a forum and its media</summary>
                <p>Start with a private, empty destination and a verified backup. From the installation folder, run <code>php import-worker.php --watch</code> as the site account. Leave it running through preview and import.</p>
                <p>In Import forums, select a trusted dump and file source. Preview first. Compare platform, prefix, counts, skipped records, permissions and file paths before applying. After the import, open Migration review and test private boards, attachments and sign-in before opening the site.</p>
                <p><a href="?p=imports">Import forums</a> · <a href="?p=storage">Check file paths</a></p>
            </details>
            <details>
                <summary>Backups, updates and recovery</summary>
                <p>Pause traffic and scheduled jobs. For SQLite, use <code>php console.php backup FILE</code> with a new private filename outside every web root. For MySQL, MariaDB or PostgreSQL, use the database server’s backup tools. Preserve the matching software, private data, keys and media. Verify a restore on an isolated copy.</p>
                <p>Software updates can use GitHub or a verified release ZIP and may change the database. If in-place updates are unavailable, follow the server procedure in <code>UPGRADE.md</code>. Run <code>php console.php check</code> and verify sign-in and permissions before reopening.</p>
                <p><a href="?p=general">Maintenance mode</a> · <a href="?p=updates">Software updates</a></p>
            </details>
            <details>
                <summary>Schedule email, RSS, upload cleanup and signup list refreshes</summary>
                <p>Open <a href="?p=tasks">Scheduled tasks</a> to choose web visits, a cron job or both. Enable each task on that page and save once. For cron, run <code>php console.php tasks</code> every five minutes.</p>
                <p>The individual commands below are for separate workers. Avoid scheduling the same task twice. Imported account activation always runs separately. Use absolute paths and review the output privately.</p>
                <ul>
                    <li><code>php console.php activation-mail</code> every minute for imported accounts with <code>CX_IMPORT_ACTIVATION=1</code>.</li>
                    <li><code>php console.php notification-mail</code> every five minutes for opted-in members with <code>CX_NOTIFICATION_MAIL=1</code>.</li>
                    <li><code>php console.php rss-refresh</code> every five minutes for approved sources in <code>rss-sources.json</code> under <code>CX_DATA</code>. The first run may publish existing entries.</li>
                    <li><code>php console.php abuse-refresh</code> daily after reviewing the Spamhaus terms and enabling the DROP lists.</li>
                </ul>
                <p><a href="?p=email">Email settings</a> · <a href="?p=rss-import">Import RSS</a> · <a href="?p=guard">Registration network lists</a></p>
            </details>
        </div>
    </section>
    </div>
    <?php
}
