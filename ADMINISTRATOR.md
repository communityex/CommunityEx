# CommunityEx 0.3.44 administrator guide

**Start with registration closed.** Configure sign-in, test the audiences for your content and verify a backup before inviting members. The menu names below use the English interface.

For a quick tour, run `php showcase.php` from the release directory on your own computer. The [local demo](SHOWCASE.md) provides a temporary member login and fictional discussions. To explore administrator tools, use the normal installer with a separate empty data directory and your own administrator account.

On a new practice site, select **Include demo content** during installation to exercise these tools using fictional members, sample files, events and posts. This keeps your chosen administrator and title. Sample content is visible to guests and persists. Registration starts closed. Leave the option off for migrations and empty production forums.

## Check your server before installing

Run `php console.php requirements sqlite` in the release directory. Substitute `mysql`, `mariadb` or `pgsql` for a server database. Exit code zero means that PHP and the chosen driver passed. A missing optional module affects only its listed features. This check uses no credentials. Server connectivity, database version and permissions are validated during setup.

In the browser, verify the single-use setup key, choose a database and expand **PHP modules and optional features**. If the results differ from the console, check the PHP version and extensions selected in your hosting panel. Use `php --ini` to locate the CLI configuration. Enable the required extensions for each runtime and reload web PHP if needed. Recheck before entering credentials. On shared hosting ask the provider to enable any unavailable modules.

## Open and lock Administration

1. Sign in to the forum with an administrator account. Complete two-step sign-in if enrolled.
2. Choose **Administration** and enter the **same forum password** again. Select **Open administration**. While the panel is locked, your forum session still shows email addresses on accessible profiles and download history on accessible files.
3. Administration opens for **20 minutes**. Save your work before that window ends. If a form expires, reopen Administration and reload the form before resubmitting.
4. Choose **Lock administration** when finished. This keeps your forum session active. **Sign out** before leaving a shared device.

The administrator controls community settings in the browser. The server operator manages PHP, private files, service credentials, scheduled commands and recovery. Run commands from the directory containing `console.php`. Set the same absolute `CX_DATA` directory for the web server, console and jobs.

## Find settings and setup guides

Type two or more characters in **Search settings and tools**. Try *forum permissions*, *SMTP*, *theme* or *voice*. Use the arrow keys and Enter to open a result, or Escape to close the list. Submit the form to search with JavaScript disabled. The search uses setting names and keywords and never reads saved credentials, member records or values.

Open **Setup guides** on the dashboard or under **Configuration**. At your forum root, `?p=setup-guides` opens the same index after administrator sign-in. Expand a task to see the instructions and links to its controls. The four groups cover server basics, community settings, connected services, and imports and upkeep.

If a feature needs server setup, give the operator the names of the missing variables. Use the hosting panel or service manager to set them for this site's PHP service and for any job that needs them. Reload those processes and refresh the settings page. A configured value can still be wrong. Verify the feature on a test site before opening it to members.

| Task | What to change in Administration | What the operator supplies |
| --- | --- | --- |
| [Send mail](MAIL.md) | In **Email settings**, choose PHP mail, SMTP with STARTTLS or SMTP over TLS. Save the sender and send a test to your administrator address. | A working host mail service or SMTP relay, including any credentials. `CX_MAIL_TRANSPORT` and `CX_MAIL_FROM` override the corresponding choices. |
| [Send digests](NOTIFICATIONS.md) | In **Email settings → Email updates**, pause or resume delivery without clearing subscriptions. Members choose updates and verify their own mailbox. | Set `CX_NOTIFICATION_MAIL=1` for the website and worker. Use the same public HTTPS address and [schedule the worker](#schedule-jobs-and-verify-delivery). Registration and imported activation have separate controls. |
| [Take payments](COMMERCE.md) | Open **Commerce → Store settings → Hosted payments** for Stripe, PayPal, sales tax and subscription checks. Review available modes and webhook instructions. Control new subscription enrollment under **Manage plans**. | Provider keys, webhook settings, HTTPS and PHP cURL. Verify a sandbox checkout and the signed event before accepting payments. |
| Show a country estimate | In **Store settings → Country estimate**, show or hide the cart hint. Checkout uses the billing address for tax. | Set `CX_COMMERCE_GEOIP=1` and configure a trusted server GeoIP module to supply `GEOIP_COUNTRY_CODE` after proxy resolution. |
| [Show advertisements](BLOCKS.md) | In **IP blocks & embeds → Advertising** (`?p=site-controls#advertising`), enter the public AdSense publisher ID, `ca-pub-` followed by 16 digits. Add a separate 10-digit slot under **Blocks**. Clear the saved publisher ID to stop ads when the field is editable. | An optional `CX_ADSENSE_PUBLISHER` override locks the field. Empty or invalid overrides disable ads. A trusted consent service must separately grant permission on each eligible request. |

For a direct promotion, create a sponsor block. For AdSense, [check consent and privacy signals](SECURITY.md#external-services-and-public-content) as a signed-out visitor on an HTTPS home page or public forum listing. Neither the publisher ID nor an active slot grants consent.

## Speed up everyday browsing

Open **Administration → Configuration → Caching**. Confirm that the web server loads PHP OPcache. For busy sites, try a one-minute refresh interval for each counter, then compare the forum index when signed out and signed in. Use **Clear statistics cache** after a restore. Read the [caching guide](CACHING.md) before adding indexes on existing databases.

## Search and AI discovery

Open **General settings → Search engines**. Set the public HTTPS installation URL, choose the structured data and preview settings, and check a public discussion and a members-only one as separate visitors. **Configuration → AI crawler preferences** produces a file to review and merge at the host root. Saving the form alone leaves deployed crawler rules unchanged. See the [discovery guide](URLS.md#search-previews-and-ai-discovery).

## Review PHP and enable friendly URLs

After enabling [readable paths](URLS.md#readable-paths), try a download category and a gallery album as a guest. Restricted items keep numeric identifiers. Changing a download or blog category applies the filter automatically when JavaScript is enabled. Search and sort options can stay in the query string.

1. Unlock **Administration** and check **Overview** for a PHP warning. Review the named functions with your hosting provider. Some tools depend on them. Check the [PHP safety guide](PHP-SAFETY.md) before changing the web runtime. Leave other sites and command-line jobs on their existing settings while you test.
2. In **General settings → Friendly URLs**, keep readable links off until your server passes the routing test. Download the file for your web server. Confirm that its installation path matches your public URL.
3. Back up the current server rules. For Apache, merge the supplied rules into the generated public directory’s `.htaccess` file when your host allows overrides. For Nginx, have the server operator merge the snippet into the matching site configuration. Follow the [server-specific instructions](URLS.md). A download leaves your hosting settings unchanged.
4. Open the forums test page. Look for **Friendly URL check passed** before enabling readable links. Save, then check a public topic, its next page and a restricted forum. If a link fails, return to `?p=general` at the installation root, turn readable links off and restore the previous rules.

## Choose your starting point

**New site.** Check the [PHP requirements and installer instructions](README.md#install-communityex). Use 64-bit PHP 8.3 or later. [Prepare the database](#prepare-the-database) before starting. Keep data and sessions on private, unsynchronized local storage and expose only `public/` over HTTPS.

- Run `php console.php setup` for guided setup. For server databases, set `CX_DB_PASSWORD` in the terminal environment first. Choose an engine and confirm the connection details. Save the generated administrator password privately. See [unattended installation](README.md#unattended-terminal-setup) for automated provisioning.
- For browser setup, run `php console.php setup-web` instead. Open `?p=setup`, enter the single-use key within 30 minutes and finish the database and owner form within 15 minutes. Supply the database password in that form. Keep the key and passwords out of URLs and logs.
- For a migration, leave the installation empty. Use an email address you control. The web importer asks how to handle a matching address in the source.

**Software updates.** Your signed-in forum account can see and dismiss update notices before you unlock administration. Under **Configuration → Software updates**, review the current stable release or choose **Check GitHub now**. Clear the daily check option to pause automatic checks. **Hide this release** suppresses just that version for your account. Choose **Show this release again** in Software updates to restore the notice. The next version appears automatically. Before installing from GitHub or a named ZIP, stop other jobs, verify a full backup and confirm the administrator password. Read [setup, offline verification and recovery](UPGRADE.md#update-from-github-or-a-zip) first. Updates can migrate your database. The notice alone never starts installation.

**Existing CommunityEx site.** Follow [Upgrade and rollback](UPGRADE.md). Pause traffic and stop workers. Back up SQLite with the installed release using `php console.php backup FILE` and a new private filename. Use [native backup tools](UPGRADE.md#server-database-snapshot) for a server database. Preserve the matching code, configuration, keys and external media separately. Rehearse on a restored copy before upgrading the real site.

For a manual upgrade, set `CX_DATA` to the existing private directory. From the unpacked 0.3.44 release, run `php console.php upgrade-existing --backup-confirmed` and then `php console.php check`. The first command checks for exclusive access and builds the web assets before preparing schema 24 and chat storage. If the upload form warns that a ZIP exceeds the PHP limits, choose installation from GitHub or use the console. Verify that existing discussions and [download feedback](FEEDBACK.md) remain accessible to the right people. Skip the fresh installer and core import.

**Moving from another platform.** Rehearse one complete [forum migration](MIGRATION.md) in an isolated installation with outgoing mail disabled. SQL imports need `pdo_sqlite` and space for local staging even when writing to a server database. Keep the source database separate and read-only. Invision add-ons cannot run here. The importer does not convert plugin code. Identify which functions you still need, find or commission a [native package](ADDONS.md) and arrange separate data mapping where necessary.

1. Keep registration closed. Start the [background worker](MIGRATION.md#start-the-import-worker) with `php import-worker.php --watch` in a second terminal, using the web service account and the same software directory and `CX_DATA`. Leave it running through both passes. A scheduled `--once` run every minute is another option.
2. In **Configuration → Import forums**, leave **Source platform** on **Detect automatically** and the prefix blank. [Upload or stage](MIGRATION.md#select-a-backup) a trusted `.sql` or `.sql.gz` dump, or a `.tar.gz` or `.tgz` containing plain SQL dumps. Under **File source**, let the worker match [approved folders](FORUM-ROOT.md) or choose a specific root. Use existing files in place or [copy independent libraries](MEDIA-IMPORT.md). Choose **Import database only** to skip files. Ask the operator to approve [nearby folders or alternate storage](FORUM-ROOT.md#media-outside-the-forum-root) before the preview.
3. For an Invision SQL backup, [the complete job](MIGRATION.md#one-job-for-invision-4-and-5) can include modules, permissions, theme branding and feedback together. Decide separately whether to restore free-file access, eligible sign-ins and verified staff roles. Select **Run preview** and compare the detected software, version, prefix, counts, skipped records, checksums and proposed paths. For multiple matches, select the platform and prefix explicitly or provide a single dump. If prompted to confirm an Invision version, choose 4 or 5 from your source records. If your email matches one eligible Invision member, choose **Link my account and history** to retain the installer password and use the original name, groups, posts and private messages. With sign-in and staff migration selected, a verified source administrator can instead use the original password and sign in again after import. Otherwise keep the accounts separate. Check submitted header links and items held for review in the updated preview. Confirm your separate backup and choose **Apply private import** within one hour of the completed preview. Open **Migration review** and run `php console.php check`. Check restored access as a guest and a member. For imports with navigation enabled, check public pages and download listings. In **Download categories**, review each category’s file permissions before releasing packages to the selected audience. The original paid and hidden listings stay restricted.
4. Verify mailbox ownership, bans and group access before activating accounts. Password and staff transfer start off. The full Invision option retains eligible hashes until changed or revoked. Use [verified recovery](MIGRATION.md#6-verify-accounts-and-rehearse-release) for unsupported formats and uncertain identities. The separate [operator password bridge](PASSWORD-IMPORT.md) covers selected compatible formats for seven days from import. Keep keys in the service environment and never request a member’s plaintext password.

**Check the imported site.** Leave **Advanced settings** collapsed for a standard preview. For Invision, the preview lists supported designs and the proposed default, open calendar events, drafts and eligible feedback. Check **Appearance**, **Events → Past events** and the **Reviews** and **Comments** tabs on a download. The imported default is the only theme offered after activation. To offer another, use **Themes → Manage theme → Offer to members**. Selecting a linked display name opens the profile. Unlisted profiles stay hidden from other members. A guest name, an anonymous contribution or a name without a verified account ID does not identify an account. Author activity cards use the directory audience and only link topics the viewer can read. Full private profiles stay private. Under **General settings**, choose the audience for imported display names. The full account list is under **Manage members** after administrator authentication. The online summary counts activity on this installation. Old sessions never appear as connected visitors.

**If administration locks during import**, reopen **Import forums** or **Migration review**. Confirming your password returns you directly to the requested page. If the forum session has also ended, sign in as the same administrator first.

- During upload, select the unchanged file with the same name in the same browser profile within 24 hours of its last accepted piece. Resuming after a reload requires browser storage.
- After queuing a preview or import, check **Import forums** for the result. The worker can keep running while you are away. [Check interrupted jobs](MIGRATION.md#recover-an-interrupted-job) before retrying.

### Find and configure add-ons

Open **Administration → Configuration → Add-ons**. Search by package name or use **Placement** to find everything that can appear on a page. Filter by **Status** to see available, installed or enabled packages. Review each package, install it, save its settings and enable it. Check the page as a guest and as a member. See [add-on setup](ADDONS.md) for sponsor schedules, the Donate panel, member presence and post formatting.

### Manage forum permissions

1. In **Administration → Forums** choose **Permissions** beside a forum. Check the parent audiences and any staff-only posting restriction first.
2. Set who can read the forum. For discussion and question boards, also set who can start topics, reply, add files and get files. The last two apply to forum attachments. The Downloads library has its own rules.
3. Choose **Selected groups** for any column you want to control using checkboxes. Choose at least one group in that column. Membership in any checked group qualifies, subject to the parent forums and the read audience. **Original rule** removes the local action override and restores the imported decision where available. On a new board the original rule permits member posting and lets readers get files.
4. Use **Find groups** or **Checked only** to narrow a long list. Filtering preserves selections. Check the count of groups hidden by filters before you continue.
5. Enter a member number to compare that person's reading access with a guest's. Choose **Review changes** to see current and proposed access, including parent restrictions. Use **Keep editing** to adjust the draft or **Apply permissions** to save. Reviews expire after ten minutes. Reopen the page if the forum tree, groups or permissions changed.
6. Use **Check member access** to inspect the result. Test as a guest and a member with the intended groups. Limits, review requirements, locked topics and account restrictions still apply. A staff account with administration unlocked can have wider access than its ordinary forum session.

### Edit page layouts and menus

On a supported page, open the account menu and select **Edit page**. Confirm your administrator session if prompted. The editor stays on the left as you scroll on a wide screen. On narrow screens the toolbar sits along the bottom. On a built-in page, changes to its layout apply to every page of that type.

On a custom page, edit the title and article directly. Use **Write** for visual formatting, **Source** for the underlying text or **Preview** to check the result. **Save page** creates a revision and keeps the page address and audience unchanged. **Done** closes the editor. Select **Layout and blocks** to work on the surrounding layout.

Scroll to a page block and drag **Move** above or below another block. You can also press **Move** and choose a destination in the editor, or use the arrows to move one place. Moving a block saves its order immediately. Press Escape before dropping to cancel. **Page settings** includes the heading, sidebar position and controls for hidden or scheduled blocks.

To place a new block, select **Add block** in the layout editor and drag a block type onto the page. A highlighted gap shows where it will go. You can also select a type and then its destination by tapping or using the keyboard. Dropping a new block opens a private preview. Change its title or content and check the result in place. On a phone, choose **Preview** and **Edit block** to switch views. Select the audience, enable the block when ready and choose **Create block**. Cancel discards the new block.

In **Publishing**, open [Page layouts](BLOCKS.md) to manage headings, introductions, visible sections and blocks for each core page type. **Pages** also has a **Layout** link for each custom page. **Blocks** manages the shared forum sidebar and bottom blocks. Use the drag handles to reorder items or move a block between positions. New blocks start hidden until you enable them.

Open **Publishing → Menus** to drag your own or imported links into and out of dropdowns. A dropdown moves with its links and stays at the top level. Drops save immediately. Use **Edit** for the parent, numeric position and audience. If a move would reveal a hidden link, review the link's audience in the editor. Standard navigation remains automatic. Choose a navigation mode that includes custom links to show the changes.

### Edit a theme

Switch between the saved and edited previews to compare a change without losing it. Expand the change list to check individual values before saving.

In **Administration → Themes**, make a private copy before experimenting with a live design. Select **Edit**, then **Customize** under **Colors & typography**. You can enter a hexadecimal color even if your browser lacks a color picker. Compare forum and topic layouts in light and dark modes at phone and desktop widths. Adjust font size, line height, button and avatar corners, page width, card corners and row spacing. Clear a dimension to inherit the layout value.

**Undo** and **Redo** apply to unsaved palette edits. **Restore saved** returns to the saved values. The sample uses saved artwork. Save the copy and preview it on the full site to check newly uploaded artwork and real content. Check contrast in both modes before offering a theme to members. Server validation still applies with JavaScript disabled.

### Import phpBB and MyBB themes

In **Import forums**, supply the SQL backup and original forum folder. In **Advanced settings**, leave **Use the original default theme when available** unchecked to review designs privately under **Themes**. Check the proposed default and the number of designs in the preview before applying. Only activate the default if you want it offered to members.

- For phpBB, include the active styles and their parent folders under `styles/` with their stylesheets and local logos. A database backup alone lacks the style files. Check the preview for missing parent records or artwork.
- For MyBB, include the theme and stylesheet tables, the original `images` folder for logos and `uploads/avatars` for uploaded member pictures. Group-restricted themes are skipped.
- Check colours, contrast, branding and spacing on a phone and desktop. Supported settings become editable CommunityEx designs. A MyBB child can use the nearest available public parent’s global stylesheet. Recreate custom templates, external stylesheets and plug-in behaviour separately. The importer does not execute templates, scripts or remote stylesheets.
- Review poll results under **Polls** and check permissions as a guest and as a member before opening any boards.

### Import Simple Machines Forum 2.0 or 2.1

Select the original forum folder, including `Themes`, `attachments`, `gallery` and `downloads` where available. In **Advanced settings**, choose which add-ons to include and whether to activate the guest theme. CommunityEx converts supported colours, layout, logos and banners into editable designs. A database alone may supply only a theme name.

- **Board permissions** start off. With the worker running, select **Restore verified SMF board access and posting permissions** to preview guest access, group access, topics and replies. Applying opens eligible public boards immediately. If post-count permissions are enabled or records are incomplete, import privately and configure access manually. Check mixed memberships separately.
- **SimplePortal** automatically displays eligible guest-visible link lists and arcade titles at the bottom of the home page without further approval. Edit or disable them in **Blocks**. Restricted blocks, draft pages and menus stay private. Game executables and plug-in code do not transfer.
- **Downloads System** stages categories, listings, verified local packages and feedback. **Gallery** needs PHP GD to convert eligible local images. Review category and album audiences before sharing. Board permissions are separate.
- **Accounts** require verified recovery unless an operator uses the [temporary password bridge](PASSWORD-IMPORT.md) for eligible SMF 2.1 bcrypt accounts. The web importer does not transfer SMF passwords or private messages.

### Optional tools after migration

On SQLite 3.43+ with FTS5, run `php console.php search-index build` to speed up post searches. Changes update the index automatically. Use `php console.php search-index remove` to restore standard search.

To display a public illustration you have permission to reuse, run `php console.php mirror-image URL FILE SHA256` with the exact original HTTPS or legacy HTTP image URL, a reviewed local JPEG, PNG, GIF or WebP file up to 4 MiB and its lowercase SHA-256 checksum. CommunityEx stores a private copy and displays it on matching posts. It never fetches the URL. If you confirm that a linked image is gone, you can put the lowercase SHA-256 hash of the exact URL on its own line in `linked-images/unavailable.txt` under the private data directory. The post shows an unavailable image label. A verified local copy takes precedence.

## Prepare the database

SQLite is the default for new sites. Choose MySQL, MariaDB or PostgreSQL explicitly if preferred. Keep a dedicated private `CX_DATA` directory for every site, including those using a database server.

**SQLite.** Enable `pdo_sqlite` with JSON functions and `RETURNING`. Accept the default engine at setup. PHP needs write access in `CX_DATA` for `community.sqlite` and its journal files. Existing installations continue to use that file when upgraded.

**Server databases.** Prepare a dedicated forum login. Both interactive installers let you choose an empty existing database or create a new one. SQLite creates its own file. Use ASCII letters, digits and underscores in the database name, up to 64 characters or 63 for PostgreSQL. Use a database username of 1–32 ASCII letters, digits, underscores, periods or hyphens. Give it a unique password. Use this login for tables and the running forum. Keep server administrator credentials separate.

**Automatic creation.** Choose **Create a new database** in the browser. If required, enter the one-time server login (`root`, `postgres` or a delegated account) and its password over HTTPS or on loopback. Check the host and port carefully. Leave both fields blank if the forum login can create this database. In the terminal wizard, set `CX_DB_CREATOR_PASSWORD` privately before setup and confirm the server login when prompted. Enter `same` to use the forum login instead. Clear temporary environment variables when finished. Setup saves only the forum login in the private configuration.

- **MySQL and MariaDB** require creation privileges for the requested name. Arrange the forum login’s schema privileges in advance. Setup issues no user creation or grant commands.
- **PostgreSQL** creates a UTF8 database from `template0`. The creator connects to `postgres` and needs `CREATEDB` and the ability to assign ownership to the existing forum role. See [PostgreSQL database creation](https://www.postgresql.org/docs/current/sql-createdatabase.html).
- An existing name stops creation. Setup never drops an existing database. If creation succeeds and table setup fails, inspect the new database before retrying.

| Engine | Before setup | After setup |
| --- | --- | --- |
| MySQL 8.0.30+ (8.4 recommended) or MariaDB 11.4+ | Enable `pdo_mysql`. Select the matching engine. Use InnoDB with `utf8mb4`. Provide table read/write privileges plus `CREATE`, `INDEX`, `REFERENCES` and `TRIGGER` on this database. | Restrict the application account to `SELECT`, `INSERT`, `UPDATE` and `DELETE` on this database. The trigger definer must retain `TRIGGER` and the table privileges used by the triggers. By default that definer is the setup account. |
| PostgreSQL 16+ | Enable `pdo_pgsql`. Use UTF8. An owner role needs `CONNECT`, `USAGE` and `CREATE` on the appropriate database and `public` schema, with permission to create tables, indexes, PL/pgSQL functions and triggers. Restrict schema creation rights to trusted roles. | Use a separate runtime role with `CONNECT` on the database, schema `USAGE`, table read/write privileges, sequence `USAGE` and execution rights for the required functions. Keep ownership with the schema owner. |

If the server blocks trigger creation, ask the database administrator to review its binary logging and privilege policies. Keep global server settings intact. See the [MySQL trigger rules](https://dev.mysql.com/doc/refman/8.4/en/create-trigger.html), [MariaDB trigger rules](https://mariadb.com/docs/server/server-usage/triggers-events/triggers/create-trigger) and [PostgreSQL privileges](https://www.postgresql.org/docs/16/ddl-priv.html).

### Connect and verify

1. For remote connections, set `CX_DB_CA` in the installing PHP process to an absolute path to a trusted CA file. Use the hostname on the certificate and keep the file readable by web, CLI and worker processes. Only `127.0.0.1`, `::1` and `localhost` allow setup without a CA file.
2. Run one installer. A failed server setup can leave tables behind. Preserve the destination for inspection and retry with a fresh empty database after correcting the cause.
3. Protect `CX_DATA/database.json` with filesystem permissions. It contains the server credentials and the site identifier paired with the database. Limit access to the operator and necessary service accounts. Clear installation secrets from the process environment. If switching to a runtime account, update only `user` and `password` in the private file while the site and jobs are stopped. Preserve the site identifier.
4. Run `php console.php check` with the runtime credentials. Verify sign-in, administration unlock and a test write in an isolated rehearsal before opening access. Back up the database and matching private configuration together.

Each installation uses one of `database.json` and `community.sqlite`. Keep them in separate directories. Changing `CX_DB_DRIVER` does not move data. If the database is unavailable, check the selected directory, server, credentials and certificate before trying again. Never rerun setup to repair a connection.

## Choose interface languages

Open **Configuration → Languages** in Administration. Enable the languages you want, choose one of them as the default and save. The header globe opens the language picker. A single enabled language hides the picker.

If your site has a saved list, enable **Polski**, **Türkçe**, **日本語** and **Português (Brasil)** individually after upgrading. A saved browser choice takes priority over automatic matching. The [language guide](LANGUAGES.md) covers regional matching and what remains in the original language.

## Configure sign-in and registration

To **require email for every sign-in**, open **Configuration → General settings → Sign in with**, select **Email address** and save. Test in another browser session before closing the working one. Check that the email works and a display name alone fails. **Username** uses the current display name. **Email address or username** accepts either when the match is unambiguous.

Mailbox confirmation is a separate decision. Configure **Email settings** and send a test to your administrator mailbox. Check receipt. In **Registration & spam → Activation**, choose **Confirm email with a code**, **Administrator approval** or **Immediate access**. Review spam filters and [daily publishing limits](PUBLISHING.md). Configure the production signup challenge and verify it on your host before enabling **Allow new accounts** in **Overview**.

Enroll administrators in two-step sign-in and protect recovery codes. Review **Security review**, **Search & flood control** and **Activity log**. Follow the [security guide](SECURITY.md) before switching profiles or changing network controls.

### Set signup notices and approval

In **Configuration → Registration & spam**, open **Signup notices**. The privacy notice and terms have separate display choices. Use a link, a collapsed section, an expanded section or hide the item on the form. Applicants can read the published text before registering. Links open in a new tab.

- Use **Privacy & requests → Public privacy notice** to describe the operator, contact method and data practices. The optional signup introduction appears above the notice. Hiding the signup notice leaves the public privacy page available.
- Enter the community’s terms of use as plain text. Hidden terms stay private until you select another display style and save.
- Select **Require acknowledgement** for privacy or **Require acceptance** for terms, or both. Each required checkbox starts clear. To hide a notice, first clear its requirement. Choose **Save signup notices**. Check the result in a separate signed-out session.
- Use **New accounts → Activation** to choose immediate access, email confirmation or administrator approval. These controls are independent of the notice checkboxes. For administrator approval, review **Applications** before accepting a new member.

CommunityEx checks required responses when the form is submitted. Applicants who still have an older form open should reload it. A pending application keeps the version accepted when submitted. Changing a notice does not ask existing members to sign again. Keep private, dated copies of published notices. The activity log records required responses, time, revision numbers and a content fingerprint when membership is created. It does not keep a full copy of every notice. Acknowledging the privacy notice does not opt anyone into email or advertising.

### Attachments on new topics and replies

### Help a member who cannot post or download

1. Unlock **Administration → Community → Members** and open the member. Choose [Permission analyzer](PERMISSION-ANALYZER.md). Select the forum and download category in question. Check the guest result too when public browsing is intended.
2. Check parent visibility first. Compare group assignments, posting restrictions and remaining allowances. An exhausted limit may explain a failure even when the member has permission to see the item.
3. Review [group promotions](PROMOTIONS.md) before enabling any rules. Joining a secondary group may open private areas or add restrictions. Test on a staging copy first and keep an administrator in control of access decisions.
4. In **Configuration → Search & flood control**, choose whether [similar topics](SIMILAR-TOPICS.md) appear under discussions and whether authors can check for matches before posting.

For a [password-protected Invision board](MIGRATION.md#password-protected-invision-boards), compare the source group IDs exempt from the board password with the groups that could already read it. Test a group on both lists and a group on just one. CommunityEx leaves permissions from earlier imports in place until you review and change them.

### Review imported quotas

In **Import forums**, review the preview counts for explicit limits and groups requiring review. After applying, check each flagged group in **Group limits**. Compare an ordinary member’s primary and secondary groups. Confirm per-file and combined attachment sizes, daily posts and new topics, and download slots and transfer allowances. Older imports need a separate [quota review](GROUP-LIMITS.md#existing-imports).

Weekly limits start on Monday and monthly limits start on the first, at 00:00 UTC. Download retries share a listing slot, but every authorized byte counts toward transfer volume. Enter zero to block an activity or leave the allowance empty to inherit. A minimum post requirement works in the other direction. The highest applicable threshold wins.

### Choose where post attachments go

In either interactive installer, **Private files** creates `CX_DATA/attachments` outside the public directory. Accept the default to use this path. Under **Administration → File storage → New post attachments**, change the destination for future files. Keep old folders available. Database files and earlier flat folders remain readable. The scripted `install EMAIL` command retains its historical SQL default.

| Choice | Setup |
| --- | --- |
| Private files | Back up `CX_DATA/attachments` with the database. The web worker must be able to create subdirectories. |
| Custom private folder | In the terminal wizard choose `folder` and enter an existing absolute directory. Before browser setup, run `php console.php native-storage posts "/mnt/community/posts"` with the same `CX_DATA` and select `posts`. Keep it separate from the source, web, data and imported media directories. |
| Database | Choose `database` in the terminal or **Database** in the browser. Include file bytes in the database backup. |
| Protected web folder | Use only after completing the web server checks below. |

New filesystem uploads go into UTC month folders such as `monthly_2026_12` under generated filenames. Bytes are unencrypted. CommunityEx checks permissions and the file digest and supplies the safe display name for downloads. The default private and protected web folders also require a 30-minute key bound to the viewer’s session, file and action. Reload the topic to renew a link. Share a link to the topic. Imported media and existing external folder aliases retain their usual permission checks.

**Protected web folder.** Block all HTTP requests to `public/attachments` on every host, proxy and alias before enabling the option. For Apache 2.4, adapt this directory to the actual installation.

```apache
<Directory "/srv/community/public/attachments">
    Require all denied
</Directory>
```

For nginx at the domain root, use `location ^~ /attachments/ { return 404; }` and adapt the prefix for a subdirectory. On IIS deny the segment in server request filtering. Test a harmless file inside a nested month directory. Confirm direct requests return 403 or 404, remove the test file and empty subdirectories, then set `CX_PROTECTED_WEB=1` for the installer and web workers. Choose `protected-web` during setup. Retest after every server change. Preserve the folder and its guard files separately when replacing the public tree. If you cannot guarantee denial, use the private default.

Run `php console.php media --hash` after a restore. The post attachment choice leaves gallery, avatar, voice, package and imported media storage unchanged.

### Configure post attachments

Open **Administration → Group limits**, select a group and choose **View group**. In **Forum attachments**, set the limits below and save. A blank field inherits the other groups' choices. The smallest explicit value for each field applies. Enter zero to block new post attachments. Existing files remain accessible under their normal permissions.

| Control | Inherited default | What it limits |
| --- | --- | --- |
| Files per post | 5 | Up to 20 files on a new topic or reply |
| MiB per file | 5 | Up to 5 MiB for each attachment |
| Stored forum attachments per member in MiB | No additional group cap | Total bytes on that member's posts, including posts awaiting approval |
| Daily uploads | Site allowance | Per-account uploads across supported features until midnight UTC |

Example — Allow a new member two files per reply, 1 MiB each, 4 MiB per day and 15 MiB retained. Enter 2, 1 and 15 in **Forum attachments** and 4 in the daily upload field. The next day restores the daily allowance. It leaves the stored files counted against the 15 MiB limit.

Use **File storage** to select permitted formats, private storage and site budgets. The default selection of five files at 5 MiB each totals 25 MiB. A group can have more files and a larger combined allowance. PHP, the web server, the per-file limit and available storage still govern each request. If a file fails validation, the entire submission is rejected. Re-select the files before trying again. The same limits apply with JavaScript disabled.

### Browsing and downloads

The first unfiltered Downloads page shows highlights when a visitor can see at least six free files. Feature a file to include it in the first section. Pinning keeps it near the top of the complete list, including when a visitor sorts by name or download count. Only published ratings count. Empty highlights are omitted. The public sandbox has a separate layout for its small collection.

Visitors can choose 10, 20 or 40 results on forum boards, Activity, search and Downloads. With JavaScript, listing filters update as you select them. Language and theme preferences save when changed. Some pages with specialized scripts need a reload. When a draft is present, the new preference can take effect on the next page. Administrative changes and purchases still need confirmation.

### Attach files and preview images

Paste a screenshot directly in the message field or click a supported thumbnail to enlarge it. Use the arrow keys to compare images and Escape to close. Large or unsupported images keep a file badge. Each split transfer shows progress per file and for the whole batch. The download, avatar and gallery forms also allow clearing the selected file before submission.

Choose **Reply** beside the discussion title to return to your draft, or select text in a post and use **Quote**. Open the keyboard icon in the editor for shortcuts. Ctrl+/ or Command+/ opens the same guide. Choose **Attach a file** or drop files into the editor. The browser builds image thumbnails locally. A topic or reply starts uploading only when the author submits. Wait for confirmation before leaving. Cancel a transfer to keep editing. Retry starts a fresh transfer.

In a topic list, select the date to jump to the latest visible post. To share an individual post, use the link icon beside its number. If your browser blocks clipboard access, select and copy the address shown. A shared link still requires access to the forum.

With JavaScript, the topic editor can send files in parts of up to 512 KiB. A completed attachment must still fit the group, format, storage and daily limits. The browser falls back to a regular form where possible, including without JavaScript. Set `CX_UPLOAD_CHUNKS=0` in the web worker environment to require regular form transfers. Reload your PHP workers after changes.

- Enable PHP file uploads and give the forum private data directory room for temporary files. A transfer needs at least 64 KiB per file part plus 16 KiB of room for form fields. The final text and poll must fit a separate request. Check web server and proxy limits separately.
- A member can have one active batch at a time. Starting a new batch replaces the old one. Incomplete batches expire after 30 minutes. Each transfer checks for expired files. Schedule `php console.php upload-clean` to remove abandoned parts even when the site is quiet. Pending parts have a combined ceiling of 512 MiB and 512 files per installation. Exclude `upload-parts/` from media backups.
- Parts count toward request flood controls. On a host with very small limits, increase the request size before allowing large batches. A server refusal can happen before PHP runs. Confirm the resulting post and retry only if it did not arrive.
- Avatar, gallery, download submission, RSS and theme forms show upload progress in supported browsers. They use a single request and retain their own validation and size limits.

For the full default allowance in one request, configure PHP with `file_uploads=On`, `upload_max_filesize=5M`, `post_max_size=26M` and `max_file_uploads=21`. The extra file slot lets the application detect selections above its 20-file ceiling. Give the server and proxy at least 26 MiB per request, keep the temporary upload directory private and writable by PHP, and verify the effective limits through a test post. Consider other forms such as theme imports before lowering shared server limits. Smaller host limits can restrict the picker or prevent a request from reaching PHP.

### Publish member blogs

Open **Blog settings** and choose the readership, writers and comment policy. To let members publish immediately, allow member writers, turn off review for member entries and changes, and select **Publish member comments immediately**. Check category permissions before widening readership. Imported entries remain staged for administrator review.

The built-in menu shows **More → Blogs**. With a custom menu, add a **Blogs** item in navigation. **Blog writers** lists writers with public profiles and entries the reader can see. A writer can open a published entry and choose **Use as my blog introduction**. Its title and opening lines appear on their blog. Returning the entry to draft removes the public introduction. See [Blogs](BLOGS.md).

### Review posts and downloads

Open **Moderation → Publishing approvals** and choose **Approval settings**. New topics, replies, post edits and download submissions each default to **Publish immediately**. Change any of them to **Require approval**. Only an administrator with an unlocked administration session can decide. Administrators can publish their own forum posts directly. The downloads rule also applies when listing an item through download management.

1. In **Community → Group limits**, select a group and save its publishing rules. If primary and secondary groups disagree, approval wins.
2. In **Community → Members**, open a member and set individual exceptions. An explicit choice here takes priority over every group. Choose the inherited option to remove it. These choices leave forum permissions, upload limits and category access intact.
3. Open **Publishing approvals** to check pending content. Approve or decline each item. A held edit temporarily hides the edited post or listing. Declining keeps it hidden. Changing the policy leaves pending items in the queue.
4. To accept new member packages, explicitly enable **Allow members to submit download files**. Choose a review policy first. Signed-in members with upload permission can use **Downloads → Submit a download** in categories they can access. Each submission uses one file up to 5 MiB, the configured attachment formats, daily allowances and storage budget. Files stay in private database storage. Verify the contents before publishing. A successful file type check cannot establish that a file is safe.

### Choose a verification challenge

1. Open **Configuration → Registration & spam → Verification challenge** and expand Cloudflare Turnstile, Google reCAPTCHA v2 Checkbox or hCaptcha. Ask the operator to [configure the matching private secret](SECURITY.md#verification-challenges) in web PHP and enable cURL.
2. Enter the public site key and, for Turnstile or Google, the exact forum hostname. Server overrides lock the corresponding fields. Choose the provider. **Automatic** allows a challenge-free preview on the built-in loopback server. On a hosted site, select a configured provider or explicitly choose **Off**.
3. Leave **Also require a challenge at sign-in** unchecked for registration-only screening. Select **Save safeguards** and check the effective status. If the provider is unavailable, expand its setup instructions to see which settings are missing.
4. Try a signup with a separate browser session on a test site. Verify that an incomplete challenge prevents submission. If you also enable a sign-in challenge, confirm both member and administrator accounts can log in before closing your current session.

### Screen registrations by IP address

To refresh Spamhaus DROP, choose a method for that task on the [scheduling page](#schedule-jobs-and-verify-delivery).

Under **Configuration → Registration & spam**, optionally enable the [registration IP lists](ABUSE-LISTS.md). Both start off. The operator can provide `CX_DATA/signup-deny.txt` or schedule Spamhaus DROP updates. Verify the client address behind any proxy, save your choices and review the list status and refusal counts. Exceptions apply only to the two lists. Sign-in, site-wide IP blocks and the general spam filter retain their own settings.

## Social registration and sign-in

Back up your installation. Run `php console.php social-setup` and save the public HTTPS address. Under **General settings → Social sign-in**, register the exact callback URL with Google, Facebook or GitHub. Have the operator set its private secret, enter only the public client or app ID in the panel and enable the provider. A server override, active provider, linked account or pending registration can lock the ID. Follow the [sign-in guide](SOCIAL-LOGIN.md) and [provider instructions](PROVIDERS.md) before changing an existing application.

Existing members can connect or disconnect a provider with a local password in **Account settings**. New members complete your usual signup process. Local-only, restricted and browser-password-protected installations hide provider setup and sign-in. Sharing has separate controls.

## Social links and sharing

In **General settings → Social links and sharing**, expand **Community profile links**. Enter the public HTTPS address for each community account. Use **Other HTTPS profile** and **Other profile name** for a service such as Mastodon. Omit tracking parameters. Clear a field to remove the link.

1. Under **Search engines**, set **Public site address** to the HTTPS address including its installation folder. Enable the sharing services you want. A visitor opens the service by clicking a link. CommunityEx sends only the canonical page address in the link and loads no social scripts.
2. Enable rich previews to include Open Graph and social card metadata. For an image, place a public JPG, PNG or WebP in your site's public files and enter a relative path such as `images/share.jpg`. Check it in a signed-out browser. External services may cache previews after a page changes.
3. Check a public topic, a published page and a private discussion. Only public home, forum, topic, page and published native blog entry views qualify. Member profiles, private areas, hidden topics and administrative screens do not offer sharing. Sharing and preview tags stay off in maintenance, restricted mode, local-only installations and authenticated previews.

## Enable and moderate chat

[Chat](CHAT.md) and direct conversations start off. Fresh installations include the tables. Upgrading sites should follow the [backup and storage steps](UPGRADE.md) first.

1. Open **Administration → Community → Chat**. Review **General** under **Manage rooms**. Every signed-in member can read it. Use **New room** for a separate staff or group audience. The audience is fixed at creation and new group members can see retained history.
2. Choose your retention period and slow mode. The defaults are 30 days and two seconds between messages for ordinary members. A zero retention period keeps history indefinitely. Review the consequences of a shorter window before scheduling cleanup.
3. Select **Enable member chat** and **Save settings**. Use **Open chat** to try the room. Check a guest, an ordinary member, a moderator and a member outside a restricted group in separate sessions. Verify that removing the group membership revokes access on refresh.
4. Optionally select **Allow direct chats between members**. Participants must be eligible listed members. Direct chats share daily conversation and message allowances with the inbox. Either participant can block the conversation. Staff tools cannot open another person's direct chat.
5. Open a shared room to review reports, pin a message, lock the room or mute a member across chat. Unlocking Administration grants access to all shared rooms. Moderators need group membership for group rooms. Deleting a message also removes its reports and reactions. Preserve required records first.

Under **Administration → Publishing → Menus**, add a **Chat** item or select **Include the More menu with custom navigation** and choose **Apply navigation**. With custom links only, this option adds the available built-in destinations to **More**. The chat link appears for signed-in members while chat is enabled.

## Voice

Open **Administration → Community → Chat**. Enable [voice notes](VOICE-NOTES.md) for stored recordings up to 30 seconds. For [live calls](VOICE-CALLS.md), enable direct chats and calls, then choose the forum HTTPS relay, [TURN only](TURN.md) or direct connections. Confirm the privacy notice and test with two browsers. Calls and recordings start disabled.

Use the call diagnostics at `?p=chat-admin#call-setup` to review TURN requirements. Ask your operator to configure the relay URL, shared secret and any required public relay addresses in the web service environment. Keep the secret private. Verify a call across two different networks after setup. Local checks cannot confirm that the relay is reachable.

## Manage add-ons

**Only install reviewed PHP.** Each package runs with the forum's access to the database and files. Ask the server operator to approve and stage new packages outside the web root. All fifteen [bundled add-ons](ADDONS.md) start off.

- [Search window](ADDONS.md#search-window) limits the optional SQLite index. Back up first and run `php console.php search-index refresh` after changing the window.
- [Member reminders](ADDONS.md#member-reminders) requires separate member consent. Use **Review invitations** on the dashboard and run `php console.php member-reminders` to check the queue. Delivery requires the explicit `--send` option.
- [Notification control](ADDONS.md#notification-control) sets rules for the selected audience. Check **Account settings → Forum notifications** as a member in that audience. A locked setting shows who controls it. Administrators can turn off individual digest categories. Sending email still requires each member’s verified opt-in.
- [Member flags](ADDONS.md#member-flags) lets members select and remove their own flag. Check the directory as a guest and as a member.

1. Open **Administration → Configuration → Add-ons**. Check **Package details** before choosing **Install**. A package can run PHP during installation, updates and removal. A newly installed package remains disabled.
2. Under **Settings**, choose the audience, order and options before enabling it. Start with administrators or a test group. Lower order numbers appear first. Check the intended pages with a member and a guest.
3. For announcements try **Notice board**. **Open questions** lists discussions awaiting a first reply. **Event clock** shows the next visible event and **Reading time** estimates how long a post takes. **Community goal** counts contributions toward a target. Give it a signed-in audience to let members participate. **Community pulse** shows a week of public activity under **More**.
4. **Disable** keeps stored data. To upgrade, disable dependent packages first, have the operator replace the package with a reviewed higher version and refresh PHP's cache, then select **Update**. Check the options and enable dependencies first. **Uninstall** permanently removes the package's managed settings and stored data. The files remain on disk.

Use **Pause all add-ons** to suspend packages without changing their individual settings. For recovery, the operator can set `CX_ADDONS_OFF=1` and reload the web workers and apply the setting to scheduled tasks. The restricted profile also pauses packages. Consult [package recovery](ADDONS.md#recovery) before resuming.

### Check an imported calendar and catalogue

Open a public event while signed out. A discussion link appears only if its destination is available to that reader. Use **Administration → Embedded content** to offer click-to-load YouTube players. You can also choose this during an Invision import. A visitor must press the player button before the browser contacts YouTube.

Look for **By** on download details, listings and Top Downloads. The displayed name belongs to the submitter. Profile links follow profile visibility. Anonymous files and blocked authors have no byline. The Listing only badge in Top Downloads means visitors can view the listing while package delivery remains restricted. The sidebar omits thumbnails for these listings. Approved screenshots can still appear on the detail page.

Check the first navigation link if the original store had a Donate category. An imported public Donate entry can show a read-only list of eligible one-time contribution names. Disable its menu entry to hide the information page. Configure a campaign and review store access separately before accepting contributions.

### Set up a donation goal

Open **Store → Donate settings**. Choose **New goal** to accept one-time contributions in an amount the member chooses. Enter a title and currency. A target is optional. Review the store audience and publish the goal when ready. To display it on a page, choose **Edit page → Add block → Donation goal**. If the block type is missing, create a goal first. The page, block and store must all allow the viewer to see it.

A member confirms a request, staff confirm the order and the member returns to **Orders** for payment. Check settlement before completing a manual order. Only eligible completed orders add to the opening balance. See [donation setup and reporting](DONATIONS.md).

If you imported commerce history, check closed goals for missing names, currency and opening totals before publishing. The upgrade can recover these goals from retained history without another import. Review any suggested amounts and subscriptions separately.

Open **Commerce → Products** and choose **Recurring plans** to review monthly and yearly offers. Select a row to open its plan editor. Use **Catalog imports** to narrow the list to imported items. A [full Invision import](COMMERCE-IMPORT.md) keeps the original category name even when every offer in the category renews. Listing a plan does not enable payments or transfer existing subscriptions.

## Set audiences and publish

In **Administration → Appearance → Optional header links**, set **Support text** and **Support heading link** to make the heart and caption one link. A matching imported donation category leads to the local page with all available choices. The one-time and yearly buttons lead to individual offers. Check the links using a guest session after changing store visibility. The same panel accepts up to three website names and HTTPS addresses. The header keeps them together on narrow screens. To restore a missing link after a previous import, edit the affected themes here without importing the database again.

| Task | Where to work | What to verify |
| --- | --- | --- |
| Create a category and discussion board | **Community → Forums** | Check parent and child audiences, read-only status and who can reply. |
| Assign groups | **Group access**, then **Members** | Review every forum, download category, page and menu the new membership could reveal. |
| Limit use | **Group limits** | Blank inherits, zero blocks the activity and the smallest applicable allowance wins. See [group limits](GROUP-LIMITS.md). |
| Publish pages | **Publishing → Pages**, then **Menus** | Set the page audience separately from navigation. Choose a published public page under **Homepage** or keep the forum directory. |
| Change the layout | **Themes** and **Blocks** | Check desktop and narrow screens. Review [HTML blocks](BLOCKS.md) and verify custom blocks are visible to the intended audience. |
| Manage media | **Configuration → File storage**, then **Community → Downloads** | Approve private storage roots, allowed formats and [budgets](STORAGE-BUDGETS.md). Run `php console.php media --hash` to check linked media. |

**Test direct links.** Use separate sessions for a guest, an ordinary member and a member of the selected group. Open a restricted board, topic, page and download directly. Confirm only the intended accounts can read or download them. Remove the test membership, sign in again and repeat. Test posting and moderation separately.

### Navigation

Use **Navigation menus** to choose standard links, custom links or both. Custom-only navigation replaces the standard links as soon as a visitor can see any custom item. Check the audience of each dropdown and each child as a guest. **More** skips destinations already present in visible custom links. Long menus move to a dedicated row under the header. On phones and narrow screens, select **Menu** and expand each group. Escape closes a group first, then the menu.

Menu transitions follow each visitor’s reduced motion preference. When checking a theme, try a narrow screen and keyboard navigation with reduced motion enabled.

### External downloads

In **Manage downloads**, edit a listing and enter a stable **External file URL (HTTPS)**. Enter the file size in bytes for members with transfer limits. Save and check the displayed host as a member. Clear both fields to remove the link. A listing can offer one external URL alongside local files.

Use a public DNS name and standard HTTPS port. Omit credentials, fragments, signed secrets and private hostnames. The forum checks the listing and audience again on each click. Only published, free listings qualify. Each click counts toward downloads and applicable member limits, including the declared bytes even if the remote transfer fails. A member with a byte limit cannot proceed without a declared size. Readers can copy and share the final URL. The other server controls access and file contents. CommunityEx does not fetch, scan or verify that file.

For files that need forum access controls, see [Media import and recovery](MEDIA-IMPORT.md). The operator configures transfers outside the browser. Check the scan report and permissions before changing the active library.

## Manage topics and downloads

Open **Moderator tools** on a topic to pin it above ordinary topics, mark it as featured, or hide it. The **Featured** filter under **Activity** shows public and permitted featured discussions. A feature flag never grants access. A moderator can only manage a topic they can access.

### Schedule a topic lock

In **General settings → Auto-lock topics**, enter the number of days a forum topic can go without a new visible post. Set it to **0** to turn the rule off. The change applies immediately to current and imported topics that use the site default. Older discussions, including pinned ones, can close as soon as you save. Each visible reply restarts this timer. Hiding the latest post moves the starting point back to the preceding visible post.

Open **Moderator tools → Schedule lock** on a topic. If your administrator session is locked, choose **Schedule lock** beside the topic title and confirm your password. The same topic reopens with the scheduling form expanded. You can also set a schedule while creating a topic with administration unlocked.

- **Lock after** sets a fixed deadline from when you save, in minutes, hours, days or weeks.
- **Lock on a date** uses the community time zone shown in the form. Replies do not postpone either fixed deadline.
- **Never auto-lock** keeps the topic exempt from the site rule.
- **Use site default** removes the override. Check the current inactivity limit before saving.

A lock keeps the topic readable. Members can no longer reply, edit or vote. Staff retain their usual posting permissions. Moderators can still lock or unlock manually. Unlocking an expired topic clears its deadline and exempts it if the default would close it again immediately. A future deadline survives a manual lock and unlock. Unlock a manually locked topic before adjusting its schedule. No cron job is required.

An unlocked administrator can choose **Delete topic**, confirm and move an entire discussion to **Trash**. Its URL and file links stop working. In that forum choose **Trash → Restore as hidden**, review the conversation and use **Restore** to publish again. Resolve pending replies before removing the topic. The separate permanent removal process still enforces retention rules.

Open **Administration → Downloads** and choose a listing to pin, feature, hide or move it to the trash. Give a reason and confirm deletion. Restore the listing from **Trash**, then check its category, approval status and visibility before publishing. Pinning controls sort order. The featured filter works alongside search and category selection.

These controls also apply to imports. Trash retains the source mapping, replies and files. It does not erase personal data or remove original files. Importers use explicit supported source fields and leave unsupported flags unset. Check audience and approval rules before promoting an imported item.

### Follow an open conversation

The current conversation checks for replies every 6 seconds. Topics check every 10 seconds for members and every 25 seconds for guests. Background tabs pause and network failures slow the checks. New replies appear in place. Readers on an earlier page can choose **Show new replies** or **Show new messages** to jump to the latest page. Approval rules and attachment limits apply as usual. The editor keeps your text if submission fails. If the site cannot confirm delivery, check for your reply before sending again. With JavaScript disabled, the standard submit and page navigation still work.

## Run the community

- **Overview** links to work awaiting review. Check applications, reports, gallery submissions, updates, comments, orders and privacy requests. Verify requesters before [export](PRIVACY-EXPORT.md) or [erasure](PRIVACY-ERASURE.md).
- **Members** lets you assign the Moderator role, block an account, set a timed ban or revoke sessions. Access changes sign the member out and cancel pending activation codes. Use **Reports** to investigate content and [Case history](MODERATION.md) to document decisions. Case notes stay private. Use **Issue a notice** for the message the member should see.
- **Commerce** starts closed. Create a hidden product, verify price, currency, stock and fulfillment, then review the audience. Test checkout, signed payment notifications and cancellations in a sandbox. Reconcile payment status before delivery. Configure [Stripe and subscriptions](COMMERCE.md), [PayPal](PAYPAL.md) and [donations](DONATIONS.md) separately. [Imported history](COMMERCE-IMPORT.md) excludes recurring subscriptions and payment credentials.

## Schedule jobs and verify delivery

Open **Administration → Configuration → [Scheduled tasks](TASKS.md)**. Under **Run tasks using**, select **Web visits**, **Cron job** (the initial choice) or **Web visits and cron**. All four tasks start **Off**. Select **Use shared method** for each job you want to run, or choose a different method for an individual job. Select **Save schedules** once. Return to this page to check the last attempt and last success.

If any job uses cron, [set up the worker on the server](TASKS.md#choose-how-to-run). Use cron for reliable timing on quiet sites. The web and command-line workers need the same configuration. Keep service opt-ins separate. Hosts that supply only local lists manage their own schedules.

Configure [mail](MAIL.md) for both PHP environments. Try each enabled command on an isolated installation with synthetic records and controlled recipients or sources. Use absolute paths and a low-privilege account. Keep worker output private.

| Command | When to enable | Check |
| --- | --- | --- |
| `php console.php chat-prune` | After preparing [chat storage](CHAT.md) and reviewing preservation requirements | Run daily. Check the removed message count. Cleanup still applies when chat is turned off. |
| `php console.php addon-tasks` | A reviewed package declares scheduled tasks | Check the intervals under **Package details**. Use a single worker and monitor failures. |
| `php console.php activation-mail` | Imported account activation with `CX_IMPORT_ACTIVATION=1` | Start with a one-minute schedule so codes arrive before expiry. |
| `php console.php notification-mail` | [Opt-in digests](NOTIFICATIONS.md) with `CX_NOTIFICATION_MAIL=1` | Try every five minutes. Review failures and confirm a verified subscriber receives the digest. |
| `php console.php rss-refresh` | [Scheduled feeds](RSS-SCHEDULES.md) after operator approval and forum selection | Check **Import RSS** for results. The first run can publish existing entries under the approving administrator’s name. |
| `php console.php tasks` | [Scheduled tasks](TASKS.md) | Run every five minutes for all tasks using cron. Remove individual schedules for the same jobs. |
| `php console.php abuse-refresh` | [Spamhaus DROP](ABUSE-LISTS.md#use-spamhaus-drop) enabled for new registrations | Run daily, at most once an hour. Review **Registration & spam** for status. CommunityEx skips this source if the cache is missing or older than 72 hours. |

## Recover safely

If checks fail, keep traffic and jobs paused. Restore the verified snapshot into a clean private directory with matching code, keys, configuration and media. Use fresh sessions. Compare counts, confirm administrator access and repeat the audience tests. Reconcile any intervening orders and external activity before reopening. Follow the [recovery procedure](UPGRADE.md) for database sidecars and rollback checks.

## Monitoring busy periods

Check request duration, server errors, database lock waits and available memory together. Use HEAD for basic health checks without advancing topic and message read markers. Use a separate guest session for full page checks. Keep normal request limits in place. Verify the nightly reset on a disposable copy if you operate a resettable demonstration.

## Member profiles and download totals

Imported avatars load on demand from the approved uploads folder. A changed photo size is allowed for an avatar preview. Stored checksums and image limits still apply. Supported monthly profile covers appear on full profiles and follow the avatar switch. No media scan is necessary. A missing cover leaves the normal header, and a missing avatar falls back to initials.

Members can open **Account settings** from the forum menu. A signed-in administrator can see the address on an accessible profile without unlocking Administration. Account management still requires the separate administrator sign-in. Holders of moderator and ordinary member accounts cannot see another member’s address. [Profile visibility and activity](PROFILE.md) explains which items appear.

**Views** counts visits to the first detail page of a visible listing. **Downloads** counts the transfers and external link handoffs recorded by the downloads module. A handoff cannot confirm that a third-party server delivered a complete file. Neither figure counts distinct visitors.

## File pages and download history

On an imported listing with an available file restricted to specific groups, guests can choose **Sign in** to check access. **Create an account** appears when registration is available. After sign-in, the member returns to the listing and can choose a file if eligible. Signing up alone grants no additional download rights. A member outside the permitted groups sees a restriction notice.

If the prompt is missing, check whether the listing has a file as well as screenshots. Review the linked file status and the category’s imported group permissions. Listings with only screenshots, unavailable files or unconfirmed grants do not offer sign-in for that download.

Use **Reply** below a review or comment to join that discussion. Replies wait in **Review feedback** with a link to the parent context. Approving a reply leaves the rating unchanged. Hiding a parent hides all replies below it. See [download feedback](FEEDBACK.md) for import rules.

If older download comments by the linked installer show **Guest**, use the [owner name repair](FEEDBACK.md#restore-missing-owner-names) to preview verified matches. The **Download author** badge identifies a named contribution by the file owner. Only confirmed replies link to a parent.

On download pages, **All** and **Comments** show the oldest entries first. **Reviews** puts recent ratings first. Independent comments use the same alignment for everyone, including the file owner.

Select **Downloads** to return to all files. Select a category in the trail to browse it. On a file page, the side panel shows views, downloads, version and last update. Administrators signed in to the forum also see **Download history** on files they can view. It lists member counts, most recent activity, external redirects and the aggregate number of guest or unlinked transfers. A server response does not prove a file was saved. Guest downloads never identify a person. The separate sign-in still protects the administration panel.

Tell members before enabling downloads. Schedule `php console.php download-prune` daily with the same private data directory as the forum. By default, names expire after 30 days and physical removal depends on this job. If you select **Import matched download history** in a full Invision migration, the system retains matched receipts and new activity beyond 30 days. The pruning job skips that installation. Review your retention policy before choosing this. Apply your own retention policy to backups too. The privacy export includes recent receipts, and account erasure removes them.
