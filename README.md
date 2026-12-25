# <img src="https://avatars.githubusercontent.com/u/370858280?s=160&amp;v=4" width="64" height="64" align="middle" alt=""> CommunityEx

**Free, open-source, self-hosted PHP forum software · 0.3.44**

<img src="https://avatars.githubusercontent.com/u/86566682?s=64&amp;v=4" width="28" height="28" align="middle" alt=""> Maintained by [communityex-dev](https://github.com/communityex-dev)

[Administrator manual](ADMINISTRATOR.md) · [Developer manual](DEVELOPER.md) · [Try the public demo](https://communityex.org/) · [Download the latest release](https://communityex.org/pages/communityex-download/) · [Languages](#languages) · [Install](#install-communityex) · [Upgrade](UPGRADE.md) · [Import a forum](#import-a-forum) · [Security](SECURITY.md) · [Review and testing](#what-was-reviewed-and-what-worked)

CommunityEx brings discussions, private messages, [member chat](CHAT.md), events, downloads and publishing together on a site you host. [Social registration and sign-in](SOCIAL-LOGIN.md) support Google, Facebook and GitHub as optional providers. **SQLite is the default**, so you can run a forum without installing a database server. MySQL, MariaDB and PostgreSQL are also available.

CommunityEx is a new project with a shorter production track record and fewer third-party add-ons than established forums.

**Built-in voice chat.** Members can record and preview a [voice note](VOICE-NOTES.md) before sending it, or start a [live one-to-one call](VOICE-CALLS.md) right inside a direct chat. Your forum can relay calls over HTTPS so callers don’t see each other’s IP addresses. Administrators can also choose a [TURN relay](TURN.md) or direct connections. Voice notes and calls are optional and start off.

**Search the community.** [Search](SEARCH.md) finds published pages and free download listings alongside discussions. Choose a forum or topic filter to narrow the results to conversations.

**Edit a page in place.** Administrators can open **Edit page** from the account menu, format an article or drag a block onto the page. Preview new blocks privately before saving. Set a [layout for a whole page type](BLOCKS.md#edit-a-built-in-page-type) or customize one page.

**Explore downloads.** The [public catalog](https://communityex.org/downloads/) includes the current release and labeled examples. Larger catalogs can highlight featured, recent, highly rated and popular files. Compare download totals by period or narrow the list by category.

**Pick up where you left off.** Sign in from a discussion, search or download to return to that view. Change a browsing filter to update the results in place. Back and Forward revisit earlier filters. Standard forms also work with JavaScript disabled.

**Live conversations.** Post replies and receive updates in topics and private conversations without reloading the page. New replies slide into place. Keep reading or writing and use the new replies button to catch up. The transitions respect your device’s reduced motion preference.

CommunityEx is independent software inspired by established forums. We built the software and its import tools from scratch without reverse engineering. Product names identify migration sources and test coverage. CommunityEx has no affiliation with or endorsement from those vendors.

**Vibe coded with Codex by an experienced developer. Any developer can play.**

The public demo is a shared sandbox with sample content and limited features. Use a new nickname and a unique password. Keep personal information and real backups out of the demo. Each signed-in visitor can attach one JPEG, PNG or WebP image up to 2 MiB per reset. Visitor accounts, images, posts, replies and sessions reset every day at 00:00 UTC.

### Run the demo on your computer

Extract the [release ZIP](https://github.com/communityex/CommunityEx/releases/latest) or clone this repository. From the project folder, run one command with 64-bit PHP 8.3+ and PDO SQLite.

```sh
php showcase.php
```

Visit [127.0.0.1:8080](http://127.0.0.1:8080/). Open **Introductions → Welcome to CommunityEx**, try the guides, search Downloads or sign in as **Visitor** with the temporary password printed in your terminal. Each run creates a fresh sample in a separate directory. See [the local demo guide](SHOWCASE.md) for required extensions, reset behavior and differences from the hosted sample.

## Forum migration

A community with ten years of forum activity is running on CommunityEx after a single import.

Migration rehearsals have included a **version 4.5.4.2** backup for the [complete community importer](#import-a-forum) and fresh installations of **phpBB 3.3.20**, **Simple Machines Forum 2.1.8** and **MyBB 1.8.41**. XenForo 2.x coverage uses synthetic exports.

[Try an import](#import-a-forum) on a private, empty installation using a copy of your backup. Compare topic and post counts, open a few attachments and check which forums guests and members can see.

If you [report an issue](https://github.com/communityex/CommunityEx/issues/new), include both software versions and a reproducible example. **Never post database backups, member data, passwords or license keys.**

## Planning a migration

Rehearse on a private copy before switching your domain. Check which features your [source format](#import-a-forum) supports, then try these tools.

| Try this | How it works in CommunityEx |
| --- | --- |
| [Rehearse the import](#import-a-forum) | Preview the conversion, review what was staged and check forum permissions before opening the new site. Preserve the original forum and uploads separately. |
| [Keep group allowances](GROUP-LIMITS.md#import-group-quotas) | Preview post limits, retained attachment space, download counts and transfer caps. Inspect exceptions by group and check how primary and secondary memberships interact. |
| [Review recurring offers](COMMERCE-IMPORT.md) | Find imported monthly and yearly offers in **Commerce → Products**, including categories that contain only recurring plans. Select an offer to edit its plan. Existing billing agreements stay with the original provider. |
| [Explain a member’s access](PERMISSION-ANALYZER.md) | Choose a guest or member, forum and download category. Review which settings affect access before changing a group. |
| [Automate group membership](PROMOTIONS.md) | Preview an optional membership rule, then run it manually or schedule it on your server. |
| [Find similar topics](SIMILAR-TOPICS.md) | Offer related discussions under a topic and let members check for earlier answers while composing. Matching stays on your installation. |
| [Choose where to host](#install-communityex) | Start on SQLite or install directly on MySQL, MariaDB or PostgreSQL. The same application supports all four. |
| [Choose how voice travels](VOICE-CALLS.md) | Relay one-to-one calls through your existing HTTPS host, require TURN, or offer direct connections with a warning for both participants. [Voice notes](VOICE-NOTES.md) have a separate switch. |
| [Extend the forum](ADDONS.md) | Start with fifteen packages, add a localized page, react to published posts or run scheduled tasks. [Build and inspect packages](ADDON-TOOLS.md) from the command line. |
| [Control each rollout](PUBLISHING.md) | Set approval rules by site, group or individual member. Test what members see before opening the community. |

Themes and add-ons use different APIs. Theme import transfers supported design data. Plugins and add-ons from other platforms require native implementations. CommunityEx never loads their PHP code.

## Features

| Area | Capabilities |
| --- | --- |
| Forums | Discussion boards, expandable quick replies, [attachment previews and split transfers](ADMINISTRATOR.md#attach-files-and-preview-images), visual post editor, polls, accepted answers, [filtered forum search](SEARCH.md) and optional topic and YouTube cards |
| Members | [Member profiles, avatars and signatures](PROFILE.md), private messaging, online member lists, forum and topic alerts, download subscriptions, [optional email digests](NOTIFICATIONS.md), [profile updates](STATUSES.md), [ranks and badges](ACHIEVEMENTS.md) |
| [Chat](CHAT.md) | Member, group and staff rooms, optional direct chats, [voice notes](VOICE-NOTES.md), [one-to-one voice calls](VOICE-CALLS.md), unread counts, replies, reactions, history search, pins, reports, mutes and retention controls |
| [Add-ons](ADDONS.md) | Install trusted native packages, choose audiences and display order, configure options and manage versions and dependencies |
| Navigation | Drag-and-drop menu ordering and [dropdown menus](ADMINISTRATOR.md#navigation) with smooth transitions that respect your device’s reduced motion setting |
| Publishing | [On-page editing and block previews](ADMINISTRATOR.md#edit-page-layouts-and-menus), a [custom homepage](#choose-a-homepage), [member blogs and searchable writer directory](BLOGS.md), [clubs](CLUBS.md), events with venue links and [free courses](COURSES.md) |
| Discovery | [Readable URLs, discussion structured data, AI crawler preferences, RSS and XML sitemaps](URLS.md), [feed uploads](RssImport.md) and [scheduled feed refresh](RSS-SCHEDULES.md) |
| Media | Galleries, moderated post images, versioned downloads, UTC download rankings, [reviews and comments](FEEDBACK.md) |
| Publishing | [Pin, feature, hide or recover topics and downloads](ADMINISTRATOR.md#manage-topics-and-downloads), including imported content. Configure [branded email with a plain-text alternative](MAIL.md). |
| Store | [Manual orders, Stripe Checkout and Stripe Tax](COMMERCE.md), [PayPal](PAYPAL.md), fixed-term memberships, [recurring Stripe subscriptions](COMMERCE.md#recurring-subscriptions) and [standalone donation goals, progress blocks and campaigns](DONATIONS.md) |
| Administration | [Eleven interface language options](LANGUAGES.md), [sign-in options](SECURITY.md#sign-in-identifiers), [settings search](ADMINISTRATOR.md#find-settings-and-setup-guides), review queues, [live theme previews](ADMINISTRATOR.md#edit-a-theme), [forum permission matrix](ADMINISTRATOR.md#manage-forum-permissions), [sidebar blocks and HTML](BLOCKS.md), [site controls](SITE-CONTROLS.md), member permissions, [group limits](GROUP-LIMITS.md), [publishing limits](PUBLISHING.md) and [moderation](MODERATION.md) |

### Try the fifteen bundled add-ons

Open **Administration → Configuration → Add-ons**. Select **Install**, review **Settings** and choose **Enable**. Each package starts off. Use the [add-on guide](ADDONS.md) for setup and the native PHP API.

| Package | What it adds |
| --- | --- |
| [Search window](ADDONS.md#search-window) | Limit the optional SQLite full-text index to recent posts. Older discussions stay searchable. |
| [Member reminders](ADDONS.md#member-reminders) | Review opt-in invitations for inactive members before sending a small batch. |
| [Notification control](ADDONS.md#notification-control) | Let members choose alerts for followed topics, forums and private messages. Set rules by audience and restrict digest categories. |
| [Member flags](ADDONS.md#member-flags) | Let members choose a flag to share on profiles and posts. Show popular choices in the sidebar. |
| Campaign progress | Show your Donate goal in the sidebar and review settled order counts by payment method in administration. |
| Sponsor rotation | Schedule two sponsor messages, choose their placement and audience, and set how often each appears. |
| Formatting kit | Arrange BBCode shortcuts for quick replies and full posts. Add highlights, keyboard keys, spoilers and custom tags. |
| Member presence | Mark recently active members on avatars, respecting the site’s activity and profile visibility rules. |
| Notice board | Schedule a forum or topic announcement with an optional HTTPS link. |
| Open questions | Help visitors find readable discussions awaiting their first reply. |
| Event clock | Count down to the next visible event, including recurring events. |
| Reading time | Estimate how long a post takes to read at a chosen speed. |
| Community goal | Track a shared target with one contribution per member every 24 hours. |
| [Support details](ADDON-FIELDS.md) | Choose a platform, record a software version and filter the forum search by either field. |
| Community pulse | See seven days of public activity and the latest visible contribution on a localized page. |

### Open a chat room

New installations include chat storage. In **Administration → Community → Chat**, review the General room and the 30-day retention default, select **Enable member chat** and save. Direct chats have their own switch. Both start off. [Chat setup](CHAT.md) covers group access, moderation, cleanup and upgrading.

## Languages

Members and guests can choose **English, German, Spanish, French, Italian, Dutch, Portuguese, Polish, Turkish, Japanese or Brazilian Portuguese**. Use the globe in the header to reach the language picker. Each browser remembers its choice for that site.

In **Administration → Configuration → Languages**, choose which languages to offer, set a default and optionally use the browser’s preferred language. Untranslated labels fall back to English. Member posts stay in their original language. See the [language guide](LANGUAGES.md) for coverage and configuration.

Choose **Português (Brasil)** for the Brazilian interface. **Português** remains available separately. Upgrades keep any language list an administrator already saved.

## Install CommunityEx

Run `php console.php requirements` before setup. It checks PHP, required modules, SQLite and optional features without creating a site. For a server database, append `mysql`, `mariadb` or `pgsql`. The browser installer repeats the checks for web PHP after you verify the setup key. Select a database to see which driver it needs.

Use **64-bit PHP 8.3 or later** with current security updates, Argon2id, PDO, mbstring, DOM, fileinfo, filter, session and zlib. No Composer or Node build is required. Enable the PDO driver for your choice in both web and command-line PHP.

| Database | Setup choice | PHP driver | Preparation |
| --- | --- | --- | --- |
| **SQLite** | `sqlite` (default) | `pdo_sqlite` | Local storage and SQLite with JSON functions and `RETURNING` support |
| MySQL 8.0.30+ (8.4 recommended) | `mysql` | `pdo_mysql` | Empty database with InnoDB and `utf8mb4` |
| MariaDB 11.4+ | `mariadb` | `pdo_mysql` | Empty database with InnoDB and `utf8mb4` |
| PostgreSQL 16+ | `pgsql` | `pdo_pgsql` | Empty UTF8 database with a private `public` schema |

**The easiest setup** uses SQLite and stores post attachments as unencrypted files under `CX_DATA/attachments/monthly_YYYY_MM`. Keep the private data folder outside your web root and include it in backups. The [storage guide](ADMINISTRATOR.md#choose-where-post-attachments-go) covers custom paths, protected web folders and the database option.

Both interactive installers can **create the database** or use an existing empty one. Prepare the forum login first. If it cannot create databases, enter a one-time server login when prompted. The installer keeps only the forum credentials. [Check the required privileges](ADMINISTRATOR.md#prepare-the-database).

For SQLite, accept the default choice in either wizard. If you prefer a database server, [prepare a dedicated account](ADMINISTRATOR.md#prepare-the-database) with permission to create the schema and triggers. Remote connections require verified TLS. SQL imports also need `pdo_sqlite` to stage source data locally, regardless of the destination.

| Optional PHP support | Used for |
| --- | --- |
| cURL | GitHub release checks, REST capture, CAPTCHA checks, Stripe and PayPal, scheduled feed retrieval, registration IP list updates and HTTP tests |
| GD with JPEG and PNG | Avatar uploads, gallery processing, sample artwork, post image previews and local logo conversion |
| Zip and XMLReader | Release ZIP verification and ZIP and XML design imports. Zip also enables inspected ZIP attachments |
| Sodium or OpenSSL | Two-step enrollment and [optional password migration](PASSWORD-IMPORT.md) |
| PDO MySQL | Reading a restored source database for a complete community import when using a different destination engine |

Extract a release or clone this repository. Open a terminal in the directory containing `console.php`. Run `php -v` and `php -m` to check your PHP installation. Choose one setup method for a **new installation**. Each creates one administrator and starts with registration closed.

**Want a working forum to explore as administrator?** Choose **Include demo content** during setup. You keep the site name and administrator you choose. CommunityEx adds fictional members, 17 topics, 49 posts, events and downloadable templates. GD enables generated profile pictures and gallery art. These records persist and can appear to guests. Leave this choice off for an empty site or a migration. [Compare the demo options](SHOWCASE.md).

### Guided terminal setup

For a one-time creator login, put its password in `CX_DB_CREATOR_PASSWORD` and optionally set `CX_DB_CREATOR` in the installer process. Clear both after setup. For a server database, supply `CX_DB_PASSWORD` in the process environment before starting. For a remote host, also set `CX_DB_CA` to the absolute path of the trusted CA certificate on the application host. Skip both for SQLite.

```sh
php console.php setup
```

Enter the site title, owner name, sign-in email and private data directory. Choose the database engine and confirm any connection details. Use an email you control. If the web importer finds it in a backup, it asks you to choose how to handle the match. Type `folder` to choose a custom attachment directory or `database` to store post files in SQL. Confirm with `yes` and save the generated administrator password privately. Follow the printed instructions to clear temporary secrets and set `CX_DATA` in your shell. Start a local preview in the same shell.

```sh
php -S 127.0.0.1:8080 -t public router.php
```

Open [your local installation](http://127.0.0.1:8080/) and sign in.

### Unattended terminal setup

The scripted install command keeps its existing behavior. Supply an empty database for server engines. Post attachments start in SQL. Use **Administration → File storage** to choose private files for future uploads.

Run `php console.php install EMAIL [NAME] [SITE] [--with-demo]` with your own values, omitting the brackets. Quote names containing spaces. Append `--with-demo` only for sample content. Supply passwords through your deployment system's secret store and clear them from the environment after setup. Keep them out of shell arguments and build logs.

| Environment variable | Purpose or default |
| --- | --- |
| `CX_DATA` | Private absolute directory used by PHP, the console and jobs. Defaults to `data/` beside the source |
| `CX_DB_DRIVER` | `sqlite` (default), `mysql`, `mariadb` or `pgsql` |
| `CX_DB_HOST` and `CX_DB_PORT` | `127.0.0.1` and `3306`, or `5432` for PostgreSQL |
| `CX_DB_NAME` and `CX_DB_USER` | Both default to `communityex` |
| `CX_DB_PASSWORD` | Required for a server database |
| `CX_DB_CA` | Trusted CA file for database TLS, required for remote hosts |
| `CX_PASSWORD` | Optional administrator password. If omitted, the command prints a generated password once |

For SQLite, omit all `CX_DB_*` variables. For MySQL, set `export CX_DB_DRIVER=mysql` in a POSIX shell or `$env:CX_DB_DRIVER = 'mysql'` in PowerShell and supply the server connection settings above. Substitute `mariadb` or `pgsql` for the other engines.

### Browser setup

Set `CX_DATA` to a private absolute directory or use the default `data/` beside the source. Run both commands in the same environment.

```sh
php console.php setup-web
php -S 127.0.0.1:8080 -t public router.php
```

Open [the local installer](http://127.0.0.1:8080/?p=setup) or use `?p=setup` on your HTTPS site. Enter the single-use key from the terminal within 30 minutes. Keep it out of URLs and logs. Complete the form within 15 minutes in the same browser. Choose the engine and enter the database credentials for a server installation. The form does not read `CX_DB_PASSWORD`. Set `CX_DB_CA` in the web service environment before connecting to a remote database. Choose a separate, unique administrator password of at least 15 characters.

### Choose your next step

- **Start fresh.** Create a category and a discussion board in Administration. Check both audiences. Parent restrictions apply to child boards.
- **Migrate.** Leave the site empty and registration closed. Continue with [Import a forum](#import-a-forum).
- **Explore locally.** Run `php console.php demo` on a separate blank installation. It adds sample discussions and opens registration.

Keep `CX_DATA` and sessions on private, unsynchronized local storage outside the web root. Use the same directory for web, CLI and scheduled jobs. Reserve the built-in PHP server for loopback testing. On a server, configure HTTPS and expose **only `public/`**. Follow the [deployment checklist](SECURITY.md) before opening access.

### Open administration

Sign in to the forum with an administrator account and select **Administration**. Confirm your current password to open an independent 20-minute administration session. Use **Lock administration** when you finish. You stay signed in as a forum member. You can require email addresses under **Administration → General settings → Sign in with → Email address**.

Use [**Scheduled tasks**](TASKS.md) to run spam-list refreshes, temporary upload cleanup, RSS imports and notification email through cron, site visits or both. The schedules start off and share one clock per job.

Open [**Setup guides**](ADMINISTRATOR.md#find-settings-and-setup-guides) on the dashboard or under **Configuration**. Each guide links to the relevant controls and explains any server steps, from friendly URLs and attachment folders to backups, scheduled jobs and upgrades. Service panels identify missing prerequisites for email, CAPTCHA, social sign-in, payments and [TURN calls](TURN.md). Keep private keys and passwords in the server environment.

## Upgrade an existing installation

**Administration → Configuration → Software updates** shows the installed version and checks for a newer stable release. Hide a notice for your own account, install from GitHub or upload the named release ZIP. The installer verifies the download, prepares recovery files, runs database upgrades and checks core record counts. Only an unlocked administrator who confirms a backup and enters their password can start a web upgrade. Checks never install software automatically.

**Coming from an older release?** You can upgrade directly from the [supported versions](UPGRADE.md#compatibility). For 0.3.18 and earlier, follow the [one-time manual upgrade](UPGRADE.md#first-upgrade-from-older-releases). Starting with 0.3.19, you can also [install a verified ZIP or update from GitHub](UPGRADE.md#update-from-github-or-a-zip). Keep your existing database and uploads. You do not need to import the forum again.

**Back up with the installed release before connecting newer code.** Pause traffic and jobs. For SQLite, run `php console.php backup /private/before.sqlite` with a new private filename. For a server database, use the [native backup and restore tools](UPGRADE.md#server-database-snapshot). Save external media, configuration, keys and the matching code separately. Rehearse a restore. Even the first SQLite connection from a newer release can change the database.

CommunityEx 0.3.44 uses schema 24 for [automatic topic locking](ADMINISTRATOR.md#manage-topics-and-downloads). CommunityEx 0.3.43 introduced standalone donation goals in schema 23. Releases 0.3.27 through 0.3.42 use schema 22. The published 0.3.25 and 0.3.26 packages use schema 21. For a manual upgrade, set `CX_DATA` to your existing private directory. From the new release run `php console.php upgrade-existing --backup-confirmed`, then `php console.php check`. Keep the existing database driver and skip the fresh installer and core import. See [Upgrade and rollback](UPGRADE.md) for checks before reopening.

Schedule `php console.php download-prune` daily for the default 30-day retention. Full-history imports explicitly retain member receipts.

## Import a forum

Start with one empty installation, a trusted UTF-8 MySQL or MariaDB backup and matching media. The [migration guide](MIGRATION.md) covers source preparation, Windows and Linux paths, CLI options, account recovery and cutover. A core import transfers one snapshot. Incremental synchronization and merging into an active forum are unsupported.

**Complete community import.** For the version 4 and 5 SQL backups listed below, open **Administration → Import forums**, choose **Import the complete community in one job** and select the original forum folder or a file source. The private worker rehearses the import, including supported modules, forum permissions, calendar entries, navigation, the default design and download feedback. Review header link destinations and every item held for review. Package access, sign-ins and staff privileges have separate opt-ins.

| Source | Coverage |
| --- | --- |
| Invision Community 4 and 5 | [SQL backup or restored local database](MIGRATION.md). Members, groups, nested forums, topics, posts, reactions, follows, supported private conversations, download listings and file references. Pages start as drafts and menu items start disabled. The web preview can convert supported themes, restore approved download feedback and publish approved events on open calendars. **REST API** imports cover groups, members, forums, topics and posts. Optional `--messages` requires additional access. Use SQL for media references, Downloads, Pages, events and source permissions. |
| Simple Machines Forum 2.x | Core forum data, subscriptions, calendar drafts and attachments. [SMF options](ADMINISTRATOR.md#import-simple-machines-forum-20-or-21) include verified board permissions, theme settings, Downloads System, Gallery and SimplePortal blocks. |
| MyBB 1.8 | Experimental core import, subscriptions, reputation, poll results, theme settings, uploaded avatars, non-private calendar drafts and supported post attachments |
| phpBB 3.x | Experimental core import, bookmarks, board subscriptions, global announcements, poll results, style settings and supported post attachments. Bot accounts are excluded. |
| XenForo 2.x | Experimental core import, nodes, secondary groups, forum watches and saved topics. Supported post attachments from standard storage layouts. |

The experimental adapters cover members, groups, boards, topics, posts, moderation flags and topic subscriptions. Private messages and plug-in code stay out of these snapshots. The SMF importer can restore supported board permissions when explicitly selected. Review other custom permissions separately. Accounts start without usable passwords or staff privileges unless an eligible migration option is explicitly selected.

**Group quota imports** use SQL data. The preview shows how many groups have limits and which rules need review. The complete community import covers supported posting and messaging caps, attachment space, daily, weekly and monthly download counts, transfer volume and minimum posts. [Review coverage for each platform](GROUP-LIMITS.md#import-group-quotas) and [update a previous SQL import](GROUP-LIMITS.md#existing-imports). Usage history starts fresh.

**Plugins from other platforms require a native implementation.** Recreate the required behavior independently with the [native add-on API](ADDONS.md#build-a-package). Where a feature has its own data, plan a separate migration and verify its permissions before enabling it.

**Sign-in migration** has two paths. Only the complete community job can retain compatible hashes directly in the new account database. For a time-limited alternative across all supported sources, use the separate [operator procedure](PASSWORD-IMPORT.md). It needs the original backup and a list of reviewed source IDs. One-time credentials are encrypted for up to seven days. Standard MyBB 1.8 credentials also receive an Argon2id wrapper before storage. The first successful sign-in upgrades the password to Argon2id. Unsupported formats, passwords below current policy and privileged accounts need verified recovery.

### Preview and apply

**For imports through Administration**, run `php import-worker.php --watch` from the software directory in a second terminal. Use the same service account, build, database and private `CX_DATA` as the website. Keep registration closed. The [worker and upload guide](MIGRATION.md#2-import-from-administration) covers scheduling, browser limits and recovery.

1. Open **Import forums**. Leave **Source platform** on **Detect automatically** and the table prefix blank. Upload a `.sql` or `.sql.gz` backup in resumable chunks, or select a file staged in `CX_DATA/import-inbox/`. A `.tar.gz` or `.tgz` containing several plain SQL dumps also works when exactly one forum matches.
2. Under **File source**, let CommunityEx find the [approved forum folder](FORUM-ROOT.md), choose a specific folder, select remote profiles or defer media. Folder imports can use files in place or create independent copies. Remote imports always download copies. Operators can [approve sibling folders and alternate storage](FORUM-ROOT.md#media-outside-the-forum-root) without providing source PHP files.
3. For the complete community import, **Advanced settings** lets you override [theme](THEME-BACKUP.md), calendar and [download feedback](FEEDBACK.md) options. Choose **Run preview**. If an email matches the installer login, review the account choice. Linking one eligible source account keeps the installer password and brings over its display name, group memberships, posts and private conversations. Verify the detected product, version, prefix, counts, skipped records, checksums and folders. If detection is ambiguous, choose the platform and prefix explicitly or supply only the intended dump. Confirm **Apply private import** within one hour of a successful preview.

The worker performs both passes outside the web request. If administration locks, reopen **Import forums** or **Migration review** and confirm your password to return directly to that page. Check the job status before submitting again.

**From the command line**, run the converters directly. This complete community import uses a version 5 SQL backup with an `ibf_` prefix. Replace the paths and prefix, or omit the prefix for unprefixed tables. Choose a new snapshot directory.

```sh
php console.php mysql 5 /private/forum.sql.gz /private/snapshot ibf_
php console.php import /private/snapshot
```

Compare the preview with the source. Check `inventory.json` for unmapped tables. When satisfied, apply that same snapshot once.

```sh
php console.php import /private/snapshot --apply
php console.php check
```

Use `mysql 4` for a version 4 SQL backup, `mysql 5 "@mysql"` for a restored version 5 database, `capture` for REST or `other` with `smf`, `mybb`, `phpbb` or `xenforo`. See `php console.php help` for the argument order. Core SQL imports have no fixed dump-size or record-count ceiling. Disk space, memory, timeouts, supported layouts and individual field limits still matter.

### Bring over your files

A SQL backup usually contains file references. Keep a matching copy of the original files. [The media guide](MEDIA-IMPORT.md) explains which folders to keep, how to connect a private share and how to copy referenced files from local storage, SFTP over SSH, explicit or implicit FTPS, or an isolated FTP source. Preview the copy before writing any files. Review missing or mismatched files before publishing.

For files that should stay on another server, administrators can add an [external HTTPS download](ADMINISTRATOR.md#external-downloads). The listing identifies the other host. The forum checks access and records each click. The other server controls the file.

### Additional tools for the complete community import

New SQL imports stage supported clubs, feedback and historical poll results for review. The tools below use data from the core import or the matching original backup. Run each command without `--apply` to preview it. Compare counts and skipped items, back up, then append `--apply` to the same command. Some transfers run only once per destination.

| Input | Commands after `php console.php` | Result |
| --- | --- | --- |
| Existing imported data | `clubs-import`, `feedback-import`, `polls-import` | Archived clubs, moderated feedback and read-only poll results |
| Imported warning and report history | `moderation-import` | Private administrator cases without automatic penalties or notices |
| Version, SQL file and optional prefix | `blog-import`, `cms-import`, `status-import` | Unpublished blog entries, [custom database articles](CMS-IMPORT.md) as draft pages and private profile updates |
| Version, SQL file and optional prefix | `achievements-import` | Hidden ranks, badges and private point totals |
| Version, SQL file, optional prefix and optional `--history` | `commerce-import` | Hidden one-time products. Add `--history` for [private customer, invoice, transaction, purchase and donation history](COMMERCE-IMPORT.md). Supported donation goals start closed for review. Recurring subscriptions, API keys and paid access are excluded. |
| Version, SQL file and optional prefix | `download-history` | One baseline of daily UTC totals for mapped download listings. Lifetime counts stay intact. |
| Version, SQL file, dedicated local image folder and optional prefix | `gallery-import` | [Experimental gallery transfer](GALLERY-IMPORT.md) into archived administrator-only albums. Re-encoded still images lose original metadata and animation. |
| Version, SQL file, optional prefix and optional `--logos DIRECTORY` | `theme-backup` | [Supported design settings and local logos](THEME-BACKUP.md) for private review |

Use `4` or `5` for the source version. Version 5 ZIP, XML, JSON or CSS design exports can also be reviewed under **Administration → Appearance**. The converter maps recognized settings and artwork. Original templates, scripts, arbitrary stylesheets and exact layouts do not transfer.

To populate the dated **Top Downloads** rankings, preview the matching log after the core import. Review the [daily download totals](MIGRATION.md#daily-download-totals), including skipped rows, before running the second command.

```sh
php console.php download-history 5 /private/forum.sql.gz ibf_
php console.php download-history 5 /private/forum.sql.gz ibf_ --apply
```

### Connect media and verify access

Use dedicated read-only media folders on disk or a mounted NAS. Preserve relative paths. Keep backups and unrelated files separate.

```sh
php console.php storage uploads /private/media/uploads
php console.php storage downloads /private/media/downloads
php console.php storage screenshots /private/media/screenshots
php console.php media --hash
```

Review **Administration → Migration review** and file status. Review the proposed guest, group and administrator access rules before applying. Restoring public download listings leaves package files restricted until you approve the category. Check every parent audience, private message participant, hidden record and paid listing. Compare older posts, formatting, internal links and add-ons with the original. Test direct links as a guest, member, moderator and administrator.

Imported members outside the optional sign-in migration need verified recovery and a new password. Choose manual recovery or explicitly enable [imported account activation](SECURITY.md#identity-and-access) with a configured mail worker. Keep delivery off during rehearsals. Retain the original forum and media until you have tested access and rollback.

## Operate your site

- Configure [signup notices and terms](ADMINISTRATOR.md#set-signup-notices-and-approval), separate required responses and the account approval workflow.
- Set [publishing approvals](ADMINISTRATOR.md#review-posts-and-downloads) for the site, groups and individual members. Topics, replies, edits and downloads publish immediately by default. Member file submissions are opt-in.

- Choose the site default and available [interface languages](LANGUAGES.md). Members and guests can choose a language in the footer.
- Review [PHP function warnings](PHP-SAFETY.md) in the administrator overview. Test any changes with the server operator.
- Download [friendly URL configuration](URLS.md) for Apache or Nginx under **Administration → General settings → Friendly URLs**. Install the rules and test routing before enabling readable links. Downloads, blog entries, their categories, albums, photos and listed clubs can use the same readable titles as discussions.
- Set the time zone, topic page size, announcements and [Who’s online](SECURITY.md#online-visibility) under **General settings**. Test [friendly URLs, the sitemap and RSS](URLS.md) before sharing links.
- Under **General settings → Sign in with**, keep email sign-in or allow usernames, alone or alongside email. A username is the member’s display name. Test administrator access before announcing a change. Registration and recovery still use email.
- Review [avatar and signature settings](PROFILE.md) under **Manage members**. Imported signatures stay private until members choose to publish them.
- Set search defaults, post lengths and limits on searches, publishing and sign-in attempts under [Search & flood control](SEARCH.md).
- Check the dashboard for applications, reports, privacy requests and orders. Choose PHP mail or an available SMTP method in [Email settings](MAIL.md). Once the server enables [email updates](NOTIFICATIONS.md), you can pause and resume delivery without changing member preferences.
- Use [Caching](CACHING.md) to set independent refresh intervals for guest member statistics and public forum totals. Both start off. The same page shows the web PHP OPcache setting and how to check database indexes.
- Configure [site controls](SITE-CONTROLS.md) and [sidebar blocks](BLOCKS.md). Set a public HTTPS address to publish a sitemap and RSS feeds. Use **Administration → Import RSS** for [feed uploads](RssImport.md). For trusted sources, configure [automatic refresh](RSS-SCHEDULES.md) and schedule `php console.php rss-refresh`.
- Under **IP blocks & embeds → Advertising** (`?p=site-controls#advertising`), set a public AdSense publisher ID and create a separate [ad slot or sponsor block](BLOCKS.md). The server can override the ID with `CX_ADSENSE_PUBLISHER`. Network advertising still requires trusted consent for each eligible request.
- Check [TURN requirements](TURN.md) at `?p=chat-admin#call-setup` before choosing a relay. The shared secret stays on the server.
- The [store](COMMERCE.md) starts closed. Use **Store settings** to check Stripe, [PayPal](PAYPAL.md), sales tax and [subscription](COMMERCE.md#recurring-subscriptions) setup. You can hide the country estimate when the host supplies GeoIP. Manual orders and [donation campaigns](DONATIONS.md) have separate controls. Test checkout and webhook delivery in a sandbox.
- Configure [email delivery](MAIL.md), registration approval, spam controls and two-step sign-in before admitting members. Choose [Cloudflare Turnstile, Google reCAPTCHA v2 Checkbox or hCaptcha](SECURITY.md#verification-challenges) for registration and optionally for sign-in.
- Optionally screen new registrations against a [private IP list or a public feed](ABUSE-LISTS.md). Both start off. Checks run locally, with no applicant address sent to the list provider.
- To offer social registration and sign-in, [prepare provider storage](SOCIAL-LOGIN.md) and enter the public [client or app ID](PROVIDERS.md) under **General settings → Social sign-in**. Members can connect existing accounts under **Account settings**. The local password remains available.
- In **General settings → Social links and sharing**, choose profile links, sharing buttons and preview cards. Public HTTPS sites can share guest-readable topics, forums, pages and published native blog entries using their configured site address. The controls start off. No third-party widgets are loaded.
- Members can attach multiple files to topics and replies. [Group limits](GROUP-LIMITS.md) control the file count, size, daily allowance and stored space per member. The default is five files of up to 5 MiB each.
- Select permitted formats and [upload allowances](STORAGE-BUDGETS.md) under **File storage**. Both interactive installers keep new post attachments in private monthly folders by default. [Choose a location](ADMINISTRATOR.md#choose-where-post-attachments-go) or select database storage. To use a separate writable folder, run `php console.php native-storage posts PATH` and select the alias in Administration.
- Use [Group limits](GROUP-LIMITS.md) for uploads, daily publishing allowances and download counts or bytes per day, week and month. Leave fields blank to inherit existing limits.
- Publish a [privacy notice](PRIVACY.md) and define who reviews requests. [Private exports](PRIVACY-EXPORT.md) need review before delivery. [Account anonymization](PRIVACY-ERASURE.md) removes the member’s chat contributions and retains forum posts and inbox messages.

### Choose a homepage

In **Pages → Homepage**, choose the forum directory or a published public page with content. Select **Save homepage** and check the result as a guest. The directory returns automatically if the page becomes private or unpublished. **Forums** still opens the directory and its sidebar.

Under **Administration → Publishing → Blocks**, use [Safe HTML](BLOCKS.md#safe-html) for formatted text and HTTPS links. [Raw HTML](BLOCKS.md#raw-html) displays trusted layouts in a sandboxed frame. Check external images and stylesheets before making a block visible.

## What was reviewed and what worked

### Reading performance and search controls

The homepage now looks up recent discussions within each permitted board on MySQL and MariaDB. On a local MySQL 8.4 test forum with 150,000 posts and eight signed-in readers, median homepage response time fell from 696 ms to 96 ms. This was a warm PHP 8.3 test with the public count caches enabled. The [developer guide](DEVELOPER.md#testing-concurrent-reads) explains the workload and limits of the comparison.

The [caching guide](CACHING.md) explains optional forum totals and guest statistics caches. On one local SQLite test forum with 200,000 posts, median guest activity-page time fell from 107–109 ms to 12–13 ms across two runs. Guest forum index times went from 102–118 ms to 47–54 ms with the new count caches off, and 14 ms with both enabled for 60 seconds. Single-topic timings were mixed. These were warm requests on loopback with PHP 8.5.14 and OPcache. Hosting conditions and workload affect results.

See [search](SEARCH.md) for optional SQLite indexing. The General settings panel offers structured data for eligible public discussions and separate crawler preferences for search and AI training. These controls start off. Review visibility and the generated rules before deploying them.

### Import and interface checks for 0.3.33

We expanded three fictional forums and imported 3,186 members, 6,115 topics, 121,527 posts and 1,730 post attachments. The checks covered phpBB 3.3.20, Simple Machines Forum 2.1.8 and MyBB 1.8.41. We checked board permissions, attachment delivery and supported theme settings. We also tested the SMF importer against simulated add-on tables with 2,520 downloads and 890 gallery images. Third-party modifications can use different schemas.

Chromium and WebKit checks covered pages from 320 to 1,440 pixels wide, including the editor, member directory, downloads, clubs, blogs and gallery. We also checked the installer, administrator navigation and visibility of restricted files. These local tests used synthetic data. Rehearse your own import and check access before opening registration.

### Real forum import checks for 0.3.29

On Windows with PHP 8.5.14, the application suite passed 20,742 assertions. A separate suite passed 439 security checks. These are project tests. They do not establish regulatory compliance or cover every configuration.

We tested copies of existing communities and compared the results with the source data. These figures describe the backups we used. Check your own permissions, counts and media before switching sites.

| Source | What we verified | Limits of this test |
| --- | --- | --- |
| [Complete community import](#import-a-forum), version 4.5.4.2 | 47,708 member records, 73 forums, 190,849 posts, 2,322 download listings and 242 events. The importer mapped five theme records. | The test copy excluded original passwords, private messages and billing. Some source media was missing. One source topic row had no corresponding destination topic. |
| [Complete community import](#import-a-forum), version 5 | The migration covered over 65,000 member records, 24,400 topics and 208,000 posts, plus downloads, events and theme settings. We checked guest and restricted areas separately. | The site used linked media. This rehearsal did not verify every file. Custom extensions, branding and access policies need site-specific comparison. |
| Simple Machines Forum 2.0.15 | A separate historical backup yielded 498 members, 1,234 topics and 30,172 posts. | The structural comparison covered forum records. It did not establish coverage for every add-on. |
| Simple Machines Forum 2.0.19 | We tested an archived community with attachments, polls, themes, downloads, gallery albums and SimplePortal content. | Remote images need an accessible original or a matching local copy. The web import excludes legacy passwords. |
| Simple Machines Forum 2.1.8 | We upgraded a separate copy of the older forum in SMF and imported it again. CommunityEx imported 505 member records, 1,233 topics and 30,181 posts. Both sites showed guests 22 boards, 362 topics and 6,220 posts. | This comparison used a guest view and a separate test owner. It excluded original logins and private messages. |

The SMF media check matched **3,610 attachments** and **187 of 188 download files**. Two attachment files were missing and two were empty. The gallery contained 228 photos across 45 albums. See the [SMF import options](ADMINISTRATOR.md#import-simple-machines-forum-20-or-21) and [migration checklist](MIGRATION.md).

We also restored 177 linked images from a local archive. All 185 placements visible to guests rendered in the test copy. The other 12 remained restricted. When the original host has disappeared and there is no copy, the importer cannot recover the image from its URL alone. The [administrator manual](ADMINISTRATOR.md#optional-tools-after-migration) covers local copies and missing links.


### Import checks for 0.3.26

On PHP 8.3, 94 migration checks passed against version 4 and 5 fixtures for the complete community import. They covered access rules, member sign-ins, store offers, download history, review authors and privacy notices. A separate SQLite run passed 129 chat checks. The import tests used test credentials for checkout and made no live charges. Back up your files and database before trying the importer on your own site.

A private rehearsal of the complete community import used a version 5.1.1 backup. Tests also used real backups, fresh forum installations and synthetic fixtures as described above. Windows testing with PHP 8.5 covered installation, imports, rollback, member and administrator workflows, private conversations, file permissions and moderation. Earlier layout checks used Chromium at widths from 320 to 1440 pixels and included editor testing in Brave. Browser coverage varies by feature.

The 0.3.2 suite included synthetic checks for forum search permissions, post validation, sign-in and publishing limits, administrator review queues, guest statistics caching and opt-in email delivery. Notification tests capture messages in memory. Earlier tests covered a schema 16 upgrade, UTC download history, reader-specific topic cards, site controls and local HTTP requests. Stripe Checkout and Stripe Tax tests used simulated provider responses and signed test events. No live charges were made. Provider configuration, real webhook delivery and tax treatment still require operator verification.

### Import checks for 0.3.25

Synthetic SQL backups covered all six source formats. Tests checked the import preview, ownership, supported password transfers, one-time activation and exclusion of credential material from portable snapshots. The version 4.7 test used a generated dump. Rehearse on a private copy of your own database before opening registration.

### Prior import rehearsals

Two complete community imports from version 5 backups checked the original submitter IDs for 2,375 downloads, guest permissions, one-time donation labels and calendar rendering. Both preserved 243 events, including nine administrator drafts. The player-enabled run rendered 164 YouTube references as click-to-load controls. The other kept the links. A missing discussion has no local destination. Check external video availability and custom menu entries on your own installation.

### Import checks for 0.3.23

Fresh installations of phpBB 3.3.20, Simple Machines Forum 2.1.8 and MyBB 1.8.41 supplied 276 fictional members, 268 topics, 3,394 posts, 90 post attachments and 25 eligible polls. The rehearsals checked SQL exports, resumed uploads, automatic detection, rollback, moderation, subscriptions, access controls and file contents. We checked each custom design on the forum index and a topic in Chromium at 320, 390 and 1,440 pixels. Theme conversion covers supported style values and local artwork. Custom templates and plug-ins need separate work. See the [theme guide](ADMINISTRATOR.md#import-phpbb-and-mybb-themes).

A separate version 5 rehearsal covered download reviews, comments, author responses, theme selection, the member directory and events. XenForo 2.x coverage uses synthetic SQL and attachment fixtures. Rehearse your own version and add-ons on an isolated copy before going live.

### Release checks for 0.3.20

Synthetic imports covered all six source formats. Local file servers exercised SFTP passwords and keys, both FTPS modes and explicit FTP opt-in. The checks included incorrect host fingerprints, untrusted certificates, missing and changed files, repeated copies and preservation of existing destinations. Separate HTTP tests covered external download permissions and transfer limits. These checks do not certify custom storage layouts or third-party hosts.

### Release checks for 0.3.19

Isolated installations from 0.3.4, 0.3.17 and 0.3.18 passed the first-upgrade procedure. The updater tests covered archive verification, administrator permissions, backup confirmation, dismissal of a release notice, a simulated schema change and rollback after a failed migration. An administrator uploaded a pinned test build on SQLite, MySQL, MariaDB and PostgreSQL. Core record checks passed on all four. Server database restoration still depends on the operator’s snapshot. A separate read-only check fetched a real GitHub release and verified the asset and its checksum.

### Release checks for 0.3.18

The installer and permission tests covered a private monthly folder, optional database storage, per-session downloads, denied direct routes, restored filenames and files from older installations. Browser setup created fresh MySQL, MariaDB and PostgreSQL databases in 247 checks with separate logins. Existing database names were refused. Test the server rule independently before using protected web storage.

The forum workflow passed 947 checks on SQLite, 969 each on MySQL and MariaDB and 977 on PostgreSQL. These included creating and editing topics with Support details, permission-aware search and switching the package off. Moderation tests checked that held fields stay private until approval. The security flow passed 439 checks. These are targeted engineering tests for the tested configurations.

### Release checks for 0.3.17

The [post upload suite](UploadChunksTests.php) passed 156 assertions with a 256 KiB PHP file limit and a 512 KiB request limit. It verified byte-for-byte delivery across multiple requests, stale-session rejection, quota enforcement, rollback and temporary-file cleanup. The separate security suite passed 439 checks. Database integration passed 887 checks on SQLite, 909 each on MySQL and MariaDB and 917 on PostgreSQL.

Headless Chromium trials at 320 and 1280 pixels covered quick replies, local image previews, cancellation, retry, regular form fallback, avatars, galleries, member downloads, RSS imports and theme review. [Configure uploads](ADMINISTRATOR.md#attach-files-and-preview-images) for your web server.

### Release checks for 0.3.16

The Windows regression run with PHP 8.5.14 and GD passed 17,505 assertions. The separate SQLite security suite passed 439 checks. The database runs covered topic suggestions and promotion grants and reversals among 877 checks on SQLite, 899 on MySQL, 899 on MariaDB and 907 on PostgreSQL.

Headless Chromium checks at 320, 390 and 1366 pixels covered the permission analyzer, promotion previews and similar topics. An explicit lookup kept the draft body and files on the device. Review each target group before enabling a promotion. The analyzer cannot predict every item-specific access decision.

### Release checks for 0.3.15

The quota import suite exercises version 4 and 5 SQL backups, the experimental forum adapters, import previews and rollbacks, repeated imports, stale admin forms, overlapping memberships, calendar resets and partial downloads. The [database suite](MysqlTests.php) verifies imported limits on four engines. The [quota recovery tests](GroupLimitBackfillTests.php) check source identity, mapping failures and preservation of stricter settings.

The Windows integration runs with PHP 8.5.14 and GD passed 838 checks on SQLite, 860 on MySQL, 860 on MariaDB and 868 on PostgreSQL. Each engine also passed 129 chat checks. The separate SQLite security suite passed 439 checks. These results cover the tested configurations. They do not establish production readiness or regulatory compliance for another installation.

### Release checks for 0.3.14

An earlier PHP 8.5.14 regression run with GD passed 16,520 assertions on Windows. The security flow suite passed 439 checks. Additional suites checked extension lifecycle changes, package integrity, audience restrictions, chat access, stale credentials, voice-note validation, call consent and invalidation. These are development checks, not an independent audit or certification.

| Local database | Installation and forum HTTP checks | Chat backend checks |
| --- | ---: | ---: |
| SQLite | 834 | 129 |
| MySQL 8.4.13 | 856 | 129 |
| MariaDB 11.4.14 | 856 | 129 |
| PostgreSQL 18.7 | 864 | 129 |

Two isolated Chromium sessions used synthetic microphones to exercise voice notes, a host-relayed call and a direct call. Browser checks included viewports from 320 to 1,366 pixels. [TURN](TURN.md) tests used simulated relay responses. Test your own TURN credentials, real microphones, mobile browsers and networks before opening calls to members. No build has been verified across every operating system, browser, provider or regulatory environment.

### Database tests for 0.3.13

Each of the four database options was installed through the browser, the interactive terminal and the unattended installer. SQLite is preselected. The [integration suite](MysqlTests.php) ran on fresh local installations with real database servers and HTTP sessions.

| Engine tested | Checks passed |
| --- | ---: |
| SQLite via PHP 8.5.14 | 513 |
| MySQL 8.4.13 | 535 |
| MariaDB 11.4.14 | 535 |
| PostgreSQL 18.7 | 543 |

These runs covered import preview and commit, sign-in, administrator authentication, posting, search, moderation, permissions, multi-file attachments, group quotas, failed submission rollback, blog publication, writer discovery, profile privacy and manual orders. Optional social sign-in tests covered new registrations, explicit linking, account restrictions, provider disconnection and invalid callbacks with synthetic responses. Real provider consent and application credentials were outside this run. The [PostgreSQL tests](PgWritesTests.php) also checked transaction visibility across two connections, generated IDs, large binary values, constraints and rollback. The counts differ because each driver has specific tests. The 0.3.7 PostgreSQL 18.7 run also passed 12 loopback TLS checks, including certificate authority and hostname rejection. PostgreSQL 16 and 17 and connections to remote database hosts were outside this test run. See the [developer manual](DEVELOPER.md) to repeat the checks on your host.

On PHP 8.5.14 for Windows with GD, 0.3.13 passed over 16,300 assertions and 439 additional security checks. Extra tests exercised signup acknowledgements, administrator-only decisions, member and group rules, pending file privacy and publishing on all four database engines. The suite also checks notification delivery after delayed approval. These included checks of the PHP capability warning with selected functions disabled, the administrator unlock requirement for downloads, and Apache and Nginx templates for root and subfolder installations. HTTP tests emulated routing with the PHP development server. Validate the actual configuration on your web server before enabling friendly URLs. Tests covered separate administration sign-in, timeouts, permission changes, session rotation and locking. Both manuals passed their version and local link checks. Registration tests covered cached IPv4 and IPv6 lists, exceptions, provider selection, hostname checks and rejection when verification fails. CAPTCHA tests used simulated provider responses. Verify your own production keys and hostnames before opening registration. The suite also covers sign-in policy, avatar and signature controls, homepage selection, HTML blocks, private commerce imports, donation campaigns and payment reconciliation. Stripe and PayPal tests use simulated responses and synthetic events. Verify credentials, webhook delivery, renewals, cancellations, refunds and taxes in your own sandbox before accepting real payments.

The [regulatory engineering review](REGULATORY-REVIEW.md) maps selected controls and gaps to FDA 21 CFR Part 11, EU GMP Annex 11, UK MHRA GxP guidance, US banking guidance, EU and UK GDPR and California CCPA/CPRA. It covers restricted access, selected audit records and privacy workflows. CommunityEx has no regulated electronic-signature workflow. The review provides no certification or assurance of compliance. No agency has validated the release as part of this work. Arrange independent security and deployment reviews before production use.

## License

CommunityEx is available under the [MIT License](LICENSE). You may use, modify and redistribute it, including commercially, subject to the license terms. Keep the copyright and permission notice with copies and substantial portions. The license applies to CommunityEx. You are responsible for the rights to any themes, feeds, member content, files or other material you import.

## Test and contribute

Run these commands in an isolated checkout with PHP cURL, `proc_open` and the extensions for the features you want to exercise. The tests use disposable databases, synthetic records and local HTTP servers.

```sh
php console.php build
php ShowcaseTests.php
php tests.php
php SecurityFlowTests.php
php AddonTests.php
php ChatTests.php
php MysqlTests.php --sqlite
php ManualChecks.php
```

Start with [Forum.php](Forum.php) for routing, [Actions.php](Actions.php) for writes and [Database.php](Database.php) for persistence and access checks. Include a small synthetic regression test with changes. Keep private data and credentials out of issues and pull requests. [Report security concerns privately](SECURITY.md#reporting).
