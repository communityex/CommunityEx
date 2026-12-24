# Migrating a self-hosted forum to CommunityEx

The full theme import can keep up to three distinct website links in source order, alongside the support heading and donation buttons. It reads plain labels and accessible image descriptions for HTTPS site roots. Check the result under **Appearance → Optional header links**. Custom scripts and templates stay out of the imported header.

For the CommunityEx 0.3.42 release, start with a **MySQL backup and a matching copy of the media folders**. CommunityEx reads the dump directly and stores the new forum in your selected database. SQLite is the installer default. You can rehearse on a local PC without installing MySQL or MariaDB. Keep the original forum and a tested, restorable backup until the migration is accepted.

**Post formatting.** Check a discussion containing quotations, lists, embedded video and code during rehearsal. New conversions preserve supported quote blocks and remove indentation introduced by HTML formatting. Compare the original and destination before switching. An upgrade leaves previously imported posts unchanged. Rehearse a fresh import in an empty installation to compare conversion results.

**Logo captions.** A theme may supply a short logo caption as literal text in a stylesheet or custom header. The importer maps a single supported caption to **Logo caption** under Appearance. It skips conflicting values, generated expressions and embedded markup. Compare the header on a phone and desktop after import.

**When your email matches the installer account.** Choose **Link my account and history** to keep your installer password and administrator role while restoring the original display name, group memberships, posts and private conversations. Check the match before linking. Keep the accounts separate if the source record belongs to someone else. A group name alone does not grant administrator access. The admin panel still requires its own sign-in.

**Group numbers.** New imports keep source group IDs when they are available and within the database safety limits. If an ID is reserved or too large, the importer assigns a free number and uses the saved mapping for permissions, memberships and limits. Upgrading a site does not renumber existing groups.

**Check quotas before opening the forum.** SQL import previews list recognized group limits and rules needing review. Compare units, time windows and memberships in [Group limits](GROUP-LIMITS.md#import-group-quotas). For a previous import, [regenerate the snapshot and preview only the quotas](GROUP-LIMITS.md#existing-imports).

Choose **one core import method**. For a supported Invision SQL backup, the [complete job](#one-job-for-invision-4-and-5) can process modules in one transaction. Use the [individual module instructions](#optional-module-imports) for other workflows or items held for review. Each source has different coverage. A successful conversion can still leave unsupported records in the source backup.

- **Administration → Import forums** in the standard profile accepts resumable browser uploads and server files, with a background worker for preview and apply. It works for all six sources below. Follow steps 1 and 2, then continue at step 4.
- **The command line** keeps a private snapshot and gives more detailed diagnostics. Use it for large forums, long conversions, REST capture or a restored Invision database. Follow steps 1 and 3, then continue at step 4.

| Source platform | Default table prefix | Import coverage |
|---|---|---|
| Invision Community 4 | None | Forum data plus supported community applications, messages and file references |
| Invision Community 5 | None | Core forum data and selected community applications, messages and file references |
| Simple Machines Forum 2.x | `smf_` | Core import, categories, subscriptions, attachments and [optional SMF modules](ADMINISTRATOR.md#import-simple-machines-forum-20-or-21) |
| MyBB 1.8 | `mybb_` | Experimental core import, subscriptions, reputation and supported attachments |
| phpBB 3.x | `phpbb_` | Experimental core import, bookmarks, polls, style conversion, global announcements and supported attachments |
| XenForo 2.x | `xf_` | Experimental core import, node hierarchy and secondary groups |

Each import targets **one empty installation**. There is no incremental merge or live synchronization. Forums begin with administrator-only access. Restoring supported permissions can make some areas visible immediately. Verify each audience, file and account policy before opening the installation. Password and staff transfer are off by default. [Compare sign-in options](PASSWORD-IMPORT.md).

## 1. Prepare a private installation

For an existing CommunityEx site, follow the [upgrade procedure](UPGRADE.md). Back up with the installed release before opening the database with new code. Even a check can start an SQLite migration. CommunityEx 0.3.42 uses schema 22. A software upgrade keeps the existing forum and does not require a new import.

Rehearse migrations in an isolated **standard** installation. Keep registration closed and outbound email disabled. The [restricted profile](SECURITY.md#standard-and-restricted-profiles) blocks browser setup and import routes and requires an enrolled second factor at sign-in. Prepare and verify the administrator’s access before selecting that profile.

Run commands from the project directory using the [PHP requirements in the README](README.md). Use a separate private `CX_DATA` folder on a local, unsynchronized disk for each rehearsal. The command line, web server and any background workers must use the same directory. Replace the example paths with absolute paths on the host. Choose one of the following shells.

**Linux or macOS**

```sh
export CX_DATA=/private/community-rehearsal
export CX_LOCAL_ONLY=1
php console.php setup
```

**Windows PowerShell**

```powershell
$env:CX_DATA = 'C:\CommunityData\rehearsal'
$env:CX_LOCAL_ONLY = '1'
php console.php setup
```

In the wizard, enter the site title, owner display name and an email address you control. Confirm the private directory and review the settings before typing `yes`. Save the generated password privately. If you provide a password through the temporary environment variable `CX_PASSWORD`, clear it before starting the server. If you change the directory in the wizard, follow the printed instructions to update `CX_DATA` in the parent shell.

For an unattended installation, replace the setup command with the following command.

```sh
php console.php install owner@example.test "Site Owner" "Community rehearsal"
```

For browser setup, replace `php console.php setup` with `php console.php setup-web`. Serve the generated `public` folder, open `?p=setup` and enter the one-use key in the form within 30 minutes. Keep it out of URLs and logs. Finish the owner form in the same browser within 15 minutes. The `CX_LOCAL_ONLY=1` setting is for the loopback server in step 2. For a separate rehearsal host, restrict access at the server, use HTTPS and follow the [deployment notes](SECURITY.md).

The installer creates one administrator and closes registration. Keep the destination empty. Skip the demo and leave forums, groups, members, pages and events for the import. If you already have an empty installation, confirm its location and registration settings instead of running setup again.

Keep SQL dumps, snapshots, database files and media outside the repository and the `public` directory. Protect private messages and member information in every copy. Allow space for temporary SQLite tables, the converted snapshot and the new database. There is no need to copy source application code.

### Prepare the source backup

Use a UTF-8 (`utf8mb4`) logical database dump with ordinary `INSERT` statements and either table definitions or explicit column names. Plain `.sql` and gzip `.sql.gz` are supported. Administration also accepts a tar.gz archive of SQL dumps. Keep the calendar tables if you want events. Omit database routines, triggers, scheduled database jobs and custom delimiters.

A source administrator can create a dump with a command like this.

```sh
mysqldump --single-transaction --skip-triggers --hex-blob --complete-insert --default-character-set=utf8mb4 forum > /private/forum.sql
```

Check the actual table names in the export. A table named `ibf_core_members` uses the prefix `ibf_` including the underscore and the original case. The unprefixed name is `core_members`. Use the same principle for other platforms. Prefixes accept letters, digits and underscores. Keep the source version and all matching media folders with the backup.

## 2. Import from Administration

### Start the import worker

Use the **standard** profile on an empty installation with only the installer administrator. Keep registration closed. In a separate terminal, run the following from the application directory. Leave it running through preview and apply.

```sh
php import-worker.php --watch
```

Use the same build, `CX_DATA`, database configuration and filesystem permissions as the web process. Run as the same unprivileged service account. Check the CLI PHP configuration for the destination driver, `pdo_sqlite` for staging and `zlib` for compressed backups. Keep `CX_DATA` private and writable on local disk. Allow space for the backup, expanded data, snapshot, database and transaction files. Give both processes read access to any approved media.

The worker takes one job at a time. For a scheduled worker, run `php import-worker.php --once` every minute instead. It handles one pending job and exits. A queued job must start within 15 minutes. Running jobs can take longer. AJAX requests submit work and report progress while the CLI handles conversion, validation and the final transaction. Host memory, disk, database and process limits still apply. If you cannot run a worker, use the [command-line workflow](#3-import-from-the-command-line) on a private machine.

### Select a backup

In **Administration → Import forums**, keep **Source platform** on **Detect automatically** and leave **Table prefix** blank for the first attempt. Use a trusted UTF-8 MySQL or MariaDB dump. There are two ways to supply it.

- **Browser upload.** Use JavaScript over HTTPS or loopback. Selecting a file starts a local fingerprint check and transfer in small pieces. Keep the tab open until the completed file appears under **Backup file**. **Pause** and **Resume** keep the accepted pieces. **Cancel upload** discards a partial transfer. After a disconnect, sign back in as the same administrator in the same browser profile on the same site. Select the unchanged file with the same name within 24 hours of the last accepted piece. Resuming across reloads needs browser storage. If the saved transfer expired, start again.
- **Server inbox.** Place a copy directly in `CX_DATA/import-inbox/` outside the web root. Grant the service account read access. Use a regular file such as `forum.sql.gz` with a short name beginning with an ASCII letter or digit. Use letters, digits, spaces, dots, underscores or hyphens. Reload the form and choose **Backup file**. This also works for backups larger than the browser budget. Without JavaScript, select an inbox file, submit preview or apply and refresh **Import forums** for status. Both forms use the same worker.

Both methods accept `.sql` and `.sql.gz`. For several complete database dumps, supply **one** `.tar.gz` or `.tgz` containing plain `.sql` files and optional directories. Use ordinary tar entries with relative paths. Exclude links, media, nested archives and split dump fragments. Keep within 256 SQL files and 32 GiB expanded. For ZIP or other layouts, privately extract and select the intended SQL file. The command-line converters take one dump at a time.

The worker looks for one set of forum tables with a common prefix in a single SQL file. It checks each archive member separately. The table names identify Invision, SMF, MyBB, phpBB or XenForo. For Invision, include the `core_applications` table so the worker can identify version 4 or 5 from the forums application record. When it cannot establish a single version, check your source records and select the correct Invision version manually.

If detection finds several matches, choose the platform and enter the exact prefix, or select **Use no prefix when blank** for unprefixed tables. If two dumps still match, supply only the intended file. For no matches, verify that the export contains the forum tables and their data. A table prefix can include the trailing underscore, as in `ibf_`. Verify the detected source on the review screen before applying.

### Browser upload limits

On 64-bit PHP the default shared browser budget is 8 GiB. Set `CX_IMPORT_UPLOAD_BYTES` in the web service environment to a decimal byte count, for example `17179869184` for 16 GiB, or `0` to disable browser uploads. When free space can be measured, the upload check leaves at least 64 MiB free. Reserve additional space for conversion. Finished browser uploads count until removed from the inbox. Partial transfers reserve their full size. Up to 16 partial transfers can coexist. A new upload clears expired partials. Each administrator can make 24 start requests in ten minutes.

Each request carries at most 4 MiB of file data, further limited by positive PHP `upload_max_filesize` and `post_max_size` settings with 8 KiB reserved for form overhead in the latter. HTTP 413 reduces the part size down to 4 KiB. Enable `file_uploads` and allow at least one file per request. Use the inbox if the proxy or PHP cannot accept even a small part. Keep public posting limits unchanged.

### Preview events, downloads and donations

- **Calendar** preserves recognized YouTube links. **Enable click-to-load YouTube players on this site** also affects posts and downloads. Local-only imports preselect it when there is no existing preference. Leaving it unchecked preserves the site setting. Loading a player sends the visitor’s IP address and site origin to YouTube.
- **Discussion links** are rebuilt from imported topic IDs for the current reader. Page numbers are bounded by the available posts. A missing or inaccessible discussion receives no local link.
- **Download authors** follow the original submitter through the member mapping, including a linked installer account. Anonymous submitters remain anonymous.
- **Donate** can appear as the first imported public link even while checkout is closed. The full import can restore eligible public products and simple recurring offers from a top-level store category. Original product buttons link to the matching details. New checkout requires a supported local gateway. Existing mandates, payment credentials and subscriptions stay out. See [donations](DONATIONS.md) for campaign settings.

### One job for Invision 4 and 5

Use a fresh private installation with registration closed, an original trusted SQL backup and the [import worker](#start-the-import-worker). Select **Import the complete community in one job** in **Administration → Import forums**. Choose one approved root to use existing media. A read-only mount and a separate writable directory for new uploads keep the two file stores independent. External file copies finish outside the database transaction.

The complete job selects supported source permissions, public menu items, pages, calendars, approved feedback, member directory rules, portraits and the default design. Use the individual advanced options instead when you want a smaller import. YouTube remains a separate site preference.

Review three additional choices before continuing.

- **Free files** allows signed-in members to download only where the mapped source group passes the required category permissions. Missing, conflicting or unclear grants keep packages restricted. Check free, hidden and paid listings separately.
- **Member sign-ins** saves compatible password hashes in eligible accounts. Keep the backup private. A later source password change or revocation cannot change the copy. Use the latest trusted snapshot and check source restrictions again before switching.
- **Staff roles** requires member sign-ins. Only verified, unrestricted group grants can restore administrative or moderation access. Review every restored privileged account.

If the installer email matches an existing member, keep the two profiles separate or link the history to your installer. With both sign-in and staff transfer enabled, an eligible full administrator can explicitly choose the original forum password. This replaces the installer password and ends the current sign-in. Keep an independent recovery route.

A complete import restores the internal privacy policy when available. Review it under **Privacy → Public privacy notice**. The import records no new consent. Profile sign-in dates use the latest valid login record. Activity is labeled separately when a sign-in date is missing.

Choose **Run preview**. Check counts and the original hostnames of imported links, especially donation and store destinations. Links can lead to an existing external checkout even while local payment services remain disabled. Review the module report. Supported moderation history, status updates, achievements, CMS records, blogs, aggregate download history and commerce records are included when corresponding data is available. A module marked **Held for review** needs inspection. Gallery files have their own review. Dynamic templates, secrets, session cookies and recurring billing instructions stay out.

Approve the rehearsal only after checking the backup. Applying repeats validation and checks the source, design, modules and selected options. An unexpected database error rolls back the operation. Compare totals, access and representative pages before changing traffic. Keep the old installation recoverable. Changes made on either site after the snapshot do not synchronize.

### Review Invision import options

Open **Advanced settings** only if you want to override the defaults. Choose whether to activate the [converted default design](THEME-BACKUP.md), restore [approved reviews and comments](FEEDBACK.md) and publish approved events from open calendars. Local-only rehearsals also preselect supported forum rights, navigation, public pages, directory names and author cards. Review each option before applying. Restored listings can be browsed separately from downloading their files. Public author cards require readable posts and show a metadata-free image of at most 320 pixels when GD is available. Confirm the display-name audience separately. With **Match display names** selected, CommunityEx checks view and search permissions on standard Invision guest group 2 and member group 3. Review the proposed audience carefully if you customized those groups or restricted search modules. Unclaimed records show names only for unblocked members of visible primary groups whose names contain no @ sign. With a public directory and sign-in migration, eligible accounts in visible groups can have public profiles. Check profile visibility before opening the site. Member contact addresses stay private. Check the counts before you apply. A public calendar needs both global read permissions, a confirmed non-club calendar, an approved event and a recognized schedule. Ambiguous data stays in drafts. Private forums and download categories retain their access checks.

Imported download descriptions use HTML paragraphs, explicit breaks, lists, supported emphasis and safe web links. Source indentation does not add blank lines. Compare embedded media separately with the [media guide](MEDIA-IMPORT.md). Source images and embedded frames are never executed as HTML.

### Preview, apply and verify

1. Under **File source**, choose automatic detection, one [approved original forum root](FORUM-ROOT.md), remote profiles or database only. For a mounted folder, choose to keep the files in place or make a copy. The worker compares database storage hints and file samples with approved folders. For media outside that directory, have the operator [approve sibling names or export directory constants](FORUM-ROOT.md#media-outside-the-forum-root) before previewing. Source PHP files are never read.
2. Choose **Run preview**. The worker builds a private snapshot, tests relationships and rolls back the rehearsal. Once queued, you can leave the page and return to **Import forums** with the same administrator account. A matching administrator email requires a choice. With one eligible Invision match, linking normally keeps your login, password and administrator privileges and attaches the original name, posts, groups and private conversations. If you keep the accounts separate, the imported profile loses the duplicate email and has no login. Ambiguous, ineligible and unsupported matches cannot be linked. The worker repeats the preview before accepting the final approval.
3. Compare the software, version, prefix, counts, skipped records, group rules, media paths and SHA-256 checksums against your source. Keep a private record. The source hash covers the supplied backup. The snapshot hash covers the manifest and its collection hashes.
4. Confirm your backup and choose **Apply private import** within one hour of preview completion. A new preview replaces the previous one. The worker rebuilds the snapshot and checks both hashes and the media plan before saving. Rehearse again if anything changed.
5. Open **Administration → Migration review** and run `php console.php check`. Remove verified working copies from the private inbox when no longer needed. Retain a separate recovery backup. Continue at [step 4](#4-connect-uploads-and-downloads).

### Recover an interrupted job

An administration unlock lasts 20 minutes. If it expires, choose **Reopen Import forums** or visit `?p=imports` from the site root. Enter your administrator password to return directly to the import screen. Opening `?p=migration` and unlocking returns to **Migration review**. If the forum session has also ended, sign in as the same administrator first.

For a partial upload, [select the same file again](#select-a-backup). For an already submitted preview or import, choose **Refresh status** and check the result before sending anything again. A background tab or temporary database lock can delay progress updates while the worker continues. A completed import offers **Review imported content**. After the one-hour review window, run a new preview before applying.

If a job stays queued, check **Worker connected**, CLI permissions, the service environment and available space. Restart the worker after an interruption. It checks the saved import digest to recognize an already committed apply. Otherwise it marks interrupted work failed and requires a fresh preview. Check **Migration review**, database counts and `php console.php check` before retrying. Restore a verified empty installation if the destination is inconsistent. Keep queue files intact during recovery.

Before changing builds, let work finish and stop the worker. Creating an empty `CX_DATA/import-jobs/stop` file asks it to exit between jobs. Remove the marker before restarting. Inspect leftover staging directories only after confirming that no job is active.

## 3. Import from the command line

Choose one conversion command below. Give each conversion a new, previously nonexistent private output directory. Discard incomplete snapshots after a failed conversion. Use the same snapshot for preview and apply.

### Invision 4 or 5 from an SQL dump

Use the command matching the source version. Replace `ibf_` with the table prefix in the dump. Omit the last argument for unprefixed tables.

```sh
php console.php mysql 4 /private/forum.sql /private/snapshot ibf_
php console.php mysql 5 /private/forum.sql.gz /private/snapshot ibf_
```

The reader parses selected tables and columns without executing SQL from the dump. Localized names use the language with the most entries unless you set `CX_LANGUAGE_ID` before conversion. Inspect `inventory.json` for table counts, `unmappedTables` and any `review` counts. Compare these with the original database, especially if you used add-ons.

### Invision from a restored local database

This optional path needs `pdo_mysql`. Restore a copy on the same computer and provide a dedicated read-only account through `CX_MYSQL_DATABASE`, `CX_MYSQL_USER` and `CX_MYSQL_PASSWORD`. The adapter opens a read-only consistent snapshot on `127.0.0.1`, using `CX_MYSQL_PORT` or port 3306. Clear credentials from the environment afterward.

```sh
php console.php mysql 5 "@mysql" /private/snapshot ibf_
```

### Invision from the REST API

Enable PHP cURL. Set `CX_API_KEY` to a short-lived key with the required GET permissions. Supply your HTTPS API root without embedded credentials. The client uses HTTP Basic authentication and refuses redirects. Revoke the key after capture.

```sh
php console.php capture 5 https://forum.example.org/api /private/snapshot
php console.php capture 4 https://forum.example.org/api /private/snapshot --messages
```

Capture requests groups, members, forums, topics and posts. `--messages` also requests conversations and replies and requires permission to read them. Check pagination, totals and participant details against the source. This path has no separate collection for media files, Pages, navigation, calendars, Downloads or source access rules. Use the SQL path when those matter.

### Simple Machines Forum, MyBB, phpBB and XenForo

These **experimental** adapters accept plain or gzip-compressed SQL dumps. The last argument is the table prefix. Omit it to use the default shown. For unprefixed tables, pass an explicit empty string as the final argument in a shell that preserves empty arguments, or use the admin checkbox in step 2. Each command below is an alternative.

```sh
php console.php other smf /private/smf.sql.gz /private/snapshot smf_
php console.php other mybb /private/mybb.sql /private/snapshot mybb_
php console.php other phpbb /private/phpbb.sql /private/snapshot phpbb_
php console.php other xenforo /private/xf.sql /private/snapshot xf_
```

All four map members, groups, nested forums, topics, posts, moderation flags and topic subscriptions. Boards start administrator-only unless you explicitly restore verified SMF board permissions. Missing visibility flags keep topics and posts hidden. Check `skipped` in `manifest.json`. Snapshots exclude private messages, passwords and executable plug-in code. Rebuild custom permissions outside the supported SMF rules. A [separate password import](PASSWORD-IMPORT.md) can accept compatible hashes for approved members from the original SQL or gzip file within seven days. The command-line converter covers the core forum. Use the administration worker for the optional SMF modules and permission mapping. See the [import test results](README.md#what-was-reviewed-and-what-worked). Compare actual totals, permissions and files before opening your site.

All four adapters retain supported signature text as a private draft. Members review and save it in their own profile. Simple Machines can supply the last sign-in time. A last visit or last activity timestamp alone does not establish a successful login. Supported XenForo post bookmarks become saved topics. Several saved posts in one topic collapse to a single record. Bookmark notes, deleted posts and redirect targets are excluded.

| Source | Additional coverage | What to check |
|---|---|---|
| Simple Machines Forum 2.x | Categories, opening-message subjects, additional groups, board subscriptions, historical poll results and approved post attachments | Category IDs in the snapshot start above the largest board ID. Group zero has no separate membership. Use an uploads folder containing files named `<id_attach>_<file_hash>.dat` on SMF 2.1 or `<id_attach>_<file_hash>` on older versions with a 40-character hexadecimal hash. For multiple storage folders, preserve each numbered folder under the uploads root. The snapshot retains the source folder number. If the database identifies SMF 2.0 and the file hash is empty, the importer also recognizes common legacy ASCII filenames. Preserve the originals and review any skipped names. |
| MyBB 1.8 | Additional groups, reputation, subscriptions, polls, plain topic prefixes as tags, theme settings, uploaded avatars and approved post attachments | Use the original uploads tree so relative `attachname` paths resolve. Prefix templates and ambiguous prefix IDs are skipped. Private drafts and moved-thread stubs are omitted. Unapproved and soft-deleted content stays hidden. |
| phpBB 3.x | Bookmarks, subscriptions, polls, style settings, global announcements and non-orphaned post attachments. Bot accounts are skipped. | Point the uploads root at the folder containing the physical filenames. Verify guest attribution and the read-only global announcements forum. |
| XenForo 2.x | Node hierarchy, secondary groups, forum watches and saved topics | Review non-forum nodes converted to categories. Use a private copy of the standard attachment tree, including numeric subfolders. Check custom paths manually. |

For SMF 2.0 and 2.1, preserve the forum root and its Themes, gallery, downloads and attachments folders. In Administration, select the [SMF options](ADMINISTRATOR.md#import-simple-machines-forum-20-or-21) you need. Verify public and private boards with separate guest and member sessions. Check the bottom of the home page for eligible public SimplePortal blocks. Review stored download and gallery permissions separately.

For [phpBB and MyBB themes](ADMINISTRATOR.md#import-phpbb-and-mybb-themes), provide the source forum folder in the web importer. Keep its structure intact. A media-only folder can omit branding. Keep the phpBB and MyBB boards private until you have mapped and verified permissions. Rehearse in a fresh installation. Updating the software does not replay a previous import.

Supported SMF, phpBB and MyBB poll results are staged for administrator review. Check the question, choices and totals in Administration under Polls. Voter identities, individual ballots and polls with hidden results are excluded.

For SMF and MyBB, check unactivated accounts, custom groups and bans. Account-specific ban records can keep a member blocked after the source ban has expired.

When SMF board access is imported, a group with mixed primary and secondary membership may produce a separate **Verified SMF primary group** team. Only eligible members with a verified single primary group receive that team's board grants. Check accounts with additional groups and any inherited restrictions before opening the site. For phpBB and MyBB, review board permissions in CommunityEx before making imported boards public.

### Preview, apply and check the CLI snapshot

```sh
php console.php import /private/snapshot
```

Preview runs the import inside a transaction and rolls it back. Inspect the row totals and review counts. If a required file, checksum, reference or relationship is invalid, fix the export and convert into a new directory. Mounted media needs a separate scan in step 4.

When the totals and warnings are understood, apply that same snapshot once.

```sh
php console.php import /private/snapshot --apply
php console.php check
```

The loader verifies file hashes and counts, relationships, forum and download hierarchies, and topic and post consistency. A failed transaction rolls back. Repeating an applied manifest returns `already imported`. A different manifest requires a fresh installation. Keep the snapshot, reports and original backup private.

### Review imported posts and community directories

For imported HTML posts, check paragraph spacing, code blocks and links against the original. Original markup remains private. A matching, unedited post can recover its trailing internal article link if the destination is mapped and readable. Missing mappings stay as plain text. Earlier imports keep their saved text.

Imported [clubs](CLUBS.md) start archived. Check the directory as an administrator, review memberships and reopen individual clubs with the intended audience. Under **Manage achievements**, the [historical leaderboard](ACHIEVEMENTS.md) lists imported totals privately. Public rankings recalculate from eligible public activity. The local preview option does not publish member profiles.

## 4. Connect uploads and downloads

If you supplied [one forum root](FORUM-ROOT.md) in Administration, verify the linked folders before configuring any manual overrides. The files stay in place. Use the steps below for missing or separately located libraries.

Start with [Media import](MEDIA-IMPORT.md) for platform-specific layouts, private read-only mounts, local copies, remote transfer profiles and a file-by-file report. Older imports retain their existing links. Rehearse a fresh import to compare mappings before replacing anything.

SQL imports link to files in place. Give the PHP process read access to dedicated media folders on a local disk or mounted NAS. Keep the relative directory layout. Never use a share root containing unrelated files, application code, keys or backups. The web server should expose only `public`.

| Library | Environment variable | Folder contents |
|---|---|---|
| `uploads` | `CX_UPLOADS` | Forum and message attachments, custom profile photos and other matched uploads |
| `downloads` | `CX_DOWNLOADS` | Current download packages |
| `screenshots` | `CX_SCREENSHOTS` | Download screenshots |

Set these variables in the CLI and web environment, or use the storage command to approve and select folders on this server. This example uses a mounted share.

```sh
php console.php storage uploads "/mnt/community/uploads"
php console.php storage downloads "/mnt/community/downloads"
php console.php storage screenshots "/mnt/community/screenshots"
php console.php media
```

Windows also accepts quoted UNC paths. The account running PHP must be able to read the share.

```powershell
php console.php storage downloads "\\server\share\community\downloads"
php console.php media
```

The storage command records approved paths in `storage.json` under `CX_DATA`. In **Administration → File storage**, choose an approved folder for each library and save. A changed root resets its scan status to pending. Rescan after changing paths or replacing files. A restored database cannot authorize a new server path on its own.

### Understand the scan

- `php console.php media` checks file paths and sizes. It also verifies previously recorded checksums. Check **File status** for missing, empty, size-mismatched and hash-mismatched files.
- `php console.php media --hash` reads eligible files and records SHA-256 fingerprints. A first scan establishes a baseline. Compare it with a trusted source checksum when available. A full scan over a NAS can take hours.
- Strict size matching is the default. For a private rehearsal with `CX_LOCAL_ONLY=1`, **File storage → Use files even when their size differs from the backup** permits a different nonzero length. Downloads use the actual length. The recorded source size and the original files stay unchanged. Size mismatches remain visible in the report. Stored hashes still apply, and missing, empty or hash-mismatched files remain unavailable.
- Check for incomplete copies before allowing different sizes. Clear that option and rerun the scan before release. The exception is ignored outside local-only mode.

File listings use the last scan when a saved size is available. A file can still appear in a listing while the share is offline or after the file changes. Opening a download or preview checks the current file, its parent record's permissions and any stored checksum. Linked files support byte ranges and stay on the media share.

### Choose storage for new post attachments

Review [storage budgets](STORAGE-BUDGETS.md) and leave sufficient headroom for gallery renditions, thumbnails and future attachments. New interactive installations use [private monthly folders](ADMINISTRATOR.md#choose-where-post-attachments-go). Upgrades keep their current destination. To write future post attachments to a separate folder, create a dedicated writable directory outside the application, `CX_DATA` and every imported media folder. Keep the original libraries read-only. Approve the new folder from the server command line.

```sh
php console.php native-storage posts "/mnt/community/new-posts"
```

Use an alias of up to 32 characters, starting with a lowercase letter and continuing with lowercase letters, digits, hyphens or underscores. The names `database`, `protected-web` and `local` are reserved. You can also set `CX_ATTACHMENT_DIR` in both environments to approve a directory under the alias `local`.

In **Administration → File storage → New post attachments**, choose the approved alias and save. Approval alone leaves the default unchanged. Switching storage only affects future uploads. Keep previous aliases and folders available. An unavailable selected folder prevents new uploads until access is restored or a different destination is selected. Explicitly embedded snapshot attachments stay in the destination database.

Files in the new folder use random storage names. Each upload, download and preview checks its SHA-256 digest. The `media` command also verifies these files and reports them under `attachments`. The local size exception applies only to imported media. Back up the writable folders and `native-storage.json` under `CX_DATA` separately from the database.

## 5. Review imported content

If the local server is not already running, start it from the configured shell after import and media checks.

```sh
php -S 127.0.0.1:8080 -t public router.php
```

Sign in as the installer administrator. **Administration → Migration review** shows imported record counts, source group IDs, recorded forum access, download audiences and linked file status. Imported forum and download categories start with administrator access. Restoring supported permissions can open some areas immediately. Check each parent before opening a child.

### Password-protected Invision boards

On a new Invision 4 or 5 SQL import, **Restore supported forum permissions** can restore access to a password-protected discussion board for groups that Invision explicitly exempted from its password. CommunityEx maps numeric source group IDs to local groups. It never copies the board password.

The same group must already have view and read permissions. For example, if groups 4 and 6 could read a board and groups 6 and 8 were exempt, only group 6 qualifies. Members also need access through every parent forum. A missing, malformed or wildcard exemption list grants no access. Guests stay excluded. Starting topics and replying each require their own permissions.

Test the board with an exempt member, an ordinary member and a guest. Check direct topic links as well as the forum index. An upgrade leaves earlier imports unchanged. Review those permissions separately in **Administration → Community → Forums** against the original group IDs and rights.

### What Invision SQL imports make available

| Area | Mapped records | Review before release |
|---|---|---|
| Members and groups | Local IDs linked to source IDs, group membership, join and activity dates, reputation and account restrictions | Duplicate names receive a suffix. Invalid addresses and addresses already in use are omitted from the new login record. The default import keeps accounts unlisted and locked. The complete job offers explicit sign-in and role choices. Active sessions never transfer. |
| Forums | Categories, nested forums, question areas, redirects and available source access metadata | Verify any restored audiences. Review group, password, club and special visibility rules. Source group numbers can differ from local IDs. |
| Topics and posts | Authors, guest labels, active and archived posts, dates, tags, views, locks, pins, visibility, matched solutions and available poll metadata | Text is converted to readable plain text. Check BBCode, embeds, inline images, internal links, moved topics and anonymous authors. Recognized polls enter review as historical results. Imported polls cannot accept new votes. |
| Reactions and subscriptions | Matched topic and forum follows and supported post reactions | The latest mapped reaction per member and post is shown. Inspect unmatched and repeated records. |
| Private messages | Conversations, replies and active recipient links when the necessary source flags are available | Deleted threads and conversations without verified participants remain sealed. Check active and banned flags, departure times, optional departure flags and conflicting entries against the original participant list before enabling access. Older exports may omit part of this history. Administrator status alone grants no inbox access. |
| Media and downloads | Matched attachments and custom photos, nested categories, listings, versions, counts, current packages and screenshots | Verify the files separately. Paid and hidden listings remain restricted. Commercial entitlements do not transfer. |
| [Avatars and signatures](PROFILE.md) | Imported photos use linked media. Supported signatures are private suggestions for the account owner. | Check direct image access and initials when a photo is missing. The member must save and publish a signature before it can appear publicly. |

### What arrives as a draft or disabled link

1. **Administration → Pages** shows administrator-only drafts. The converter extracts titles, addresses and readable text from supported page and widget fields. Dynamic templates and executable blocks are omitted. Complete any empty drafts, verify links, choose the audience and publish. Editing a page preserves earlier revisions. To use a page as the homepage, choose it under **Pages → Homepage** after publishing it to everyone. The forum directory remains available through **Forums**.
2. **Administration → Menus** lists disabled items with their original order and supported dropdown links. Review each label, parent and audience. Recognized destinations include pages, forums, topics, activity, members, Events, downloads and valid external HTTPS links. Replace entries marked **Needs a destination**. Enable the parent and its children, then choose the header navigation mode. Links to draft pages, inaccessible destinations and empty dropdowns stay hidden. Only one dropdown level is supported.
3. **Events → Drafts** lists unpublished events with usable start dates. **Past events** lists completed events and series. Supported SMF and non-private MyBB events begin as drafts. Review time zones, all-day end dates, approval and audiences before publishing. Simple daily, weekly, monthly and yearly repeats support intervals and a final date. Unsupported rules produce a single draft occurrence with a review notice. Unknown time zones use UTC. Invalid start dates remain in private history only. Cover filenames are private review metadata. Check the calendar and **Upcoming Events** after publishing.

Recreate custom sidebar content under **Administration → Publishing → Blocks**. [Safe HTML](BLOCKS.md#safe-html) accepts a limited set of tags. Review [Raw HTML](BLOCKS.md#raw-html) separately for external resources. Source templates and scripts stay outside the migration.

The forum directory only ranks accessible downloads with eligible packages. Paid and hidden items are excluded. Check public statistics separately from migration totals. Leaderboard scores use guest-visible contributions and exclude blocked, unlisted and statistics-private accounts.

### Optional module imports

Use the same private `CX_DATA` as the main migration. Back up the destination before each module. The commands below preview their own work. Inspect the totals, skipped rows, author mappings, source permissions and representative records. To apply one reviewed preview, repeat **that command** with `--apply` as its final argument. Keep the source file unchanged between runs. Applying one module does not validate the others.

#### From existing migration records

New SQL imports automatically stage supported clubs, feedback and historical polls when the corresponding history or poll metadata is present. The first three commands below can also process an existing imported database. The fourth creates a separate private moderation review area.

```sh
php console.php clubs-import
php console.php feedback-import
php console.php polls-import
php console.php moderation-import
```

| Area | Initial state | Review before opening access |
|---|---|---|
| [Clubs](CLUBS.md) | Private and archived | Review each membership and board association. A source membership does not grant forum access. |
| [Comments and reviews](FEEDBACK.md) | Pending or hidden | Check the parent download or event, rating, attribution and any author response before approval. |
| Historical polls | Pending | Inspect the question, choices and totals. Administrators can release read-only results or hide them. Original ballots stay private. |
| [Moderation](MODERATION.md) | Administrator-only cases | Check unmapped accounts and unlinked reports. No historical warning is delivered to a member. The command does not apply old bans or penalties. |

#### From a local Invision SQL backup

These commands read a **local** `.sql` or `.sql.gz` file using supported source tables. The examples use version 5 and the prefix `ibf_`. Substitute `4` for a version 4 source, change the prefix if necessary or omit it when there is none. For Gallery, supply its dedicated image directory before the prefix. Use the same community as the core migration so the source member IDs match. A REST capture alone does not provide the required SQL tables.

```sh
php console.php cms-import 5 /private/forum.sql.gz ibf_
php console.php blog-import 5 /private/forum.sql.gz ibf_
php console.php gallery-import 5 /private/forum.sql.gz /private/gallery-images ibf_
php console.php commerce-import 5 /private/forum.sql.gz ibf_
php console.php achievements-import 5 /private/forum.sql.gz ibf_
php console.php status-import 5 /private/forum.sql.gz ibf_
```

| Area | Result and review |
|---|---|
| [Custom content databases](CMS-IMPORT.md) | Supported approved article text becomes administrator-only draft pages. Review each page body, audience and destination before publishing. |
| [Blogs](BLOGS.md) | Locked administrator categories, entries and comments awaiting review. Review authors and source visibility, then approve entries and comments separately. |
| [Gallery](GALLERY-IMPORT.md) | Archived administrator albums with member uploads off. Use a read-only local copy of the image tree and enable GD. Review every image before restoring the album and widening its audience. Source sharing rules do not transfer. |
| [Commerce](COMMERCE-IMPORT.md) | Hidden one-time products with blank live prices and zero membership days. Review inventory, currency, source restrictions and price references. Add `--history` for private financial records. |
| [Achievements](ACHIEVEMENTS.md) | Hidden rank and badge definitions with private historical point totals and awards. Review definitions before enabling them. Imported totals do not contribute to public rankings. |
| [Member updates](STATUSES.md) | Approved source updates and replies with supported mappings become separate private drafts. Review the original profile and author, publish parents before replies, and confirm lock settings. |

The blog and commerce transfers accept one source per destination. Restore the pre-module backup before trying another source. Keep the original SQL, media and approval evidence until review is complete. [Courses](COURSES.md) support native authoring, enrollment and quizzes. This release has no automatic course transfer.

#### Private Commerce history

To retain historic customer and payment records, append `--history` after the optional table prefix. The same command imports eligible products or adds history to an earlier catalog from the same file. New SQL snapshots check the uncompressed SQL fingerprint and prefix against the forum import. Use the same source for older snapshots as well.

```sh
php console.php commerce-import 5 /private/forum.sql.gz ibf_ --history
```

Review the counts of excluded products, unmatched accounts, conflicting invoice links and refunds needing review. Add `--apply` last to save the transfer. Under **Commerce → Imported history**, reconcile settled invoices, payments and refunds separately by currency. These can represent the same sale. Customer links require a matching source member mapping and consistent email addresses. Anonymous donations omit donor and invoice links.

The [archive](COMMERCE-IMPORT.md) can retain settled totals from past payments. It excludes recurring subscriptions, billing agreements, API keys, card data and access grants. No import initiates charges or changes the original provider account. Restrict access to the archive and review your retention and [privacy procedures](PRIVACY.md).

#### Daily download totals

After importing Invision 4 or 5 download listings, you can supply the matching local `.sql` or `.sql.gz` file to populate [Top Downloads](BLOCKS.md) by UTC date. This separate CLI step also works on an upgraded installation with the original download mappings. It requires the source `downloads_downloads` log. A REST snapshot, a restored database connection or lifetime totals alone cannot supply this history.

Preview first. Use the original major version and table prefix, omitting `ibf_` for unprefixed tables.

```sh
php console.php download-history 5 /private/forum.sql.gz ibf_
```

Compare `source_rows`, `invalid_rows`, `future_rows`, `unmapped_hits` and `mapped_hits` with the source. Review `mapped_downloads` and `daily_totals`. Missing listings, conflicting source mappings, invalid IDs and invalid or future timestamps do not contribute. The importer uses only the source file number (`dfid`) and Unix timestamp (`dtime`) for counts. It keeps one total per mapped listing and UTC day. Separate downloads in the same second count separately. No downloader identities or addresses are staged.

After review, take a backup and apply the same input.

```sh
php console.php download-history 5 /private/forum.sql.gz ibf_ --apply
php console.php check
```

The import adds the reviewed baseline to any daily counts already recorded by CommunityEx and leaves all-time counts unchanged. A retained log may cover only part of the listing's lifetime. Repeating an equivalent baseline adds nothing. A different baseline or changed mapping is refused after a successful import. Use the pre-import backup to rehearse corrections. There is no incremental synchronization.

### Private history and exclusions

The private `legacy` table links source records to local IDs. `history` retains selected fields from supplemental tables, including warnings, reports, profile fields, poll votes, clubs, attachment associations, download versions and reviews, calendar records and event comments. This archive contains sensitive information and covers only selected columns. Keep the complete source backup.

Plug-ins, dynamic CMS applications, existing payment arrangements, subscription billing, external sign-in and mail integrations require separate work. Configure [Stripe Checkout and recurring plans](COMMERCE.md), [PayPal](PAYPAL.md) and [donation campaigns](DONATIONS.md) separately. Historical donations do not count toward a new campaign. Leave real payment credentials and [scheduled RSS publication](RSS-SCHEDULES.md) disabled during rehearsals. Review unsupported navigation targets manually. A successful validation only checks the converted data. Compare the source inventory with the destination and identify any missing tables, custom permissions, add-ons and media before accepting the result.

## 6. Verify accounts and rehearse release

### Activate imported accounts

For new migrations from Invision 4 or 5 SQL backups, phpBB, SMF, MyBB or XenForo, review [optional password migration](PASSWORD-IMPORT.md) before choosing activation. All other imported members need a new password. Imported account activation is separate from new registrations. Keep email activation off during a rehearsal with real member addresses unless you intend to send mail.

**Manual activation** works without email delivery. Run `php console.php accounts` privately to find **local** user IDs. Verify identity, contact details, restrictions and group access first.

1. If `needs_email` is true, independently verify a unique address for that person. Set `CX_VERIFIED_EMAIL` temporarily, run `php console.php recover-email ID` and clear the variable. This is limited to unblocked imported members who have neither a usable login address nor an enrolled second factor. The command clears any old password and pending activation codes. It leaves the original import record unchanged. Accounts that already have a valid address skip this step.
2. For an eligible unblocked account, supply a new password through the temporary `CX_PASSWORD` environment variable, run `php console.php password ID` and clear the variable. Never place passwords in command arguments. Existing sessions for that account are invalidated.
3. Confirm the member can sign in with the selected [sign-in identifier](SECURITY.md#sign-in-identifiers) and new password. Email is the default. Username sign-in uses the local display name, including any suffix added for duplicate names. Check access to the intended forums.

**Optional email activation** is for the standard profile. Leave it disabled until you have checked ownership and authorization. It requires [working mail delivery](MAIL.md). Set `CX_IMPORT_ACTIVATION=1` and the same mail configuration for both the web server and CLI worker. Set the worker's `CX_DATA` to the same installation. Schedule the following command frequently enough to deliver codes within 15 minutes of the request. A once-per-minute schedule is a useful starting point.

```sh
php console.php activation-mail
```

The worker processes up to 50 queued requests per run. Monitor delivery errors. Eligible members choose **Activate your imported account** on the sign-in page, enter their original email address, then enter the 10-digit code in the same browser and set a password of at least 15 characters. Codes expire 15 minutes after the request. Members sign in with the new password afterward.

The email route requires a unique matching imported address, an unblocked member account and no existing password or two-step setup. Duplicate addresses, detected staff accounts, bans and pending validation require manual review. For custom privileged groups, use `php console.php groups` and set `CX_ACTIVATION_REVIEW_GROUPS` to their comma-separated local IDs in both environments. An unknown or invalid group ID disables email activation. The confirmation page deliberately gives the same response for unknown and ineligible addresses. See [security and deployment notes](SECURITY.md) for account management and backups.

### Review privacy and deployment controls

- Imported follows do not enroll anyone in [email updates](NOTIFICATIONS.md). Keep `CX_NOTIFICATION_MAIL` unset and the notification worker stopped during rehearsal. Review the public site address before enabling delivery.
- [Search](SEARCH.md) for a known imported phrase across all accessible forums and then within one forum. Repeat with an account outside the intended audience. Verify that hidden topics and hidden post text stay out of results. Clear [cached guest totals](CACHING.md) after a restore.
- Configure [privacy notices and operator requests](PRIVACY.md) for this installation. Recheck listed profiles, public statistics, imported status drafts, administrator-only records, message participants and membership visibility. Preserve historical data only where appropriate under the site’s retention process.
- Use [verified private exports](PRIVACY-EXPORT.md) for reviewed access requests. Review the [account anonymization guide](PRIVACY-ERASURE.md) separately for deletion cases. Importing historical content does not resolve outstanding requests.
- If TLS terminates at a proxy, pass a trusted client address as `REMOTE_ADDR` and block direct access to the origin. Review [traffic limits and proxy setup](SECURITY.md#tls-and-reverse-proxies) using both the browser and a realistic workload. Test uploads and downloads with the actual storage service identity.
- For a restricted deployment, enroll every active account with a password in two-step sign-in before switching. Protect `CX_AUDIT_KEY` outside the database. Complete the [restricted deployment checks](SECURITY.md#prepare-for-a-restricted-deployment), verify the audit chain and preserve a separate checkpoint.

### Check access and prepare a rollback

- Compare totals and sample the oldest and newest discussions, non-English text, restricted forums and file downloads.
- Test guest, member, group, moderator and administrator access separately. Check denied direct links as well as visible menus. Test private messages with an intended recipient and an unrelated account.
- Verify pages, dropdowns, member profiles, historical polls, approved feedback, events, gallery previews and downloads at more than one screen size. Check that drafts and private histories stay hidden. An archived forum topic can still be read by its forum audience. Verify the intended audience and check that replies are disabled.
- Back up the database to a new private file with `php console.php backup /private/rehearsal.sqlite`. Preserve linked media, native attachment folders, path configuration, encryption keys and any separate audit checkpoints and keys. Test a restore in isolation.

For the final transfer, pause source writes and take a new matched database and media snapshot. Repeat the import on a fresh installation, reapply the reviewed settings and edits, and repeat the access checks. Keep the original site available for rollback until the new installation is accepted.

## Snapshot format for adapter authors

`manifest.json` uses format `1`, a nonempty `source`, a numeric `version` and a `files` object. Invision uses version `4` or `5`. Other source and version pairs are `phpbb` with `3`, `xenforo` and `smf` with `2`, and `mybb` with `1`. Each file entry records `rows` and `sha256` for a UTF-8 `collection.jsonl` file containing one JSON object per line.

Required collections are `groups`, `members`, `forums`, `topics` and `posts`. Optional collections are `reactions`, `follows`, `boardFollows`, `bookmarks`, `attachments`, `conversations`, `messages`, `participants`, `collections`, `downloads`, `media`, `sitePages`, `menuItems` and `history`. Calendar events are derived from `calendar_events` rows in `history`.

For embedded post attachments provide a unique numeric ID, post ID, display name, path relative to the snapshot's `files` directory and SHA-256 checksum. Use `media` for externally mounted files. See the synthetic fixtures in [tests.php](tests.php), [AdapterTests.php](AdapterTests.php), [ContentProjectionTests.php](ContentProjectionTests.php) and [EventsTests.php](EventsTests.php).

### Download prices

Supply the complete downloads table. A purchasable flag alone does not establish a price. The SQL importer checks the cost, linked store product, renewal term and currency amounts. Zero-price templates can remain free. It holds uncertain records for review. Check category rights and package access before releasing files. Existing entries are never repriced automatically by a software update.
