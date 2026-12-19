# Migrating a self-hosted forum to CommunityEx

For CommunityEx 0.3.20, start with a **MySQL backup and a matching copy of the media folders**. CommunityEx reads the dump directly and stores the new forum in your selected database. SQLite is the installer default. You can rehearse on a local PC without installing MySQL or MariaDB. Keep the original forum and a tested, restorable backup until the migration is accepted.

**Check quotas before opening the forum.** SQL import previews list recognized group limits and rules needing review. Compare units, time windows and memberships in [Group limits](GROUP-LIMITS.md#import-group-quotas). For a previous import, [regenerate the snapshot and preview only the quotas](GROUP-LIMITS.md#existing-imports).

Choose **one core import method**. Use the separate [module review and import steps](#optional-module-imports) afterward. Each source has different coverage. A successful conversion can still leave unsupported records in the source backup.

- **Administration → Import forums** in the standard profile previews a trusted backup placed on the server. It works for all six sources below. Follow steps 1 and 2, then continue at step 4.
- **The command line** keeps a private snapshot and gives more detailed diagnostics. Use it for large forums, long conversions, REST capture or a restored Invision database. Follow steps 1 and 3, then continue at step 4.

| Source platform | Default table prefix | Scope in this release |
|---|---|---|
| Invision Community 4 | None | Forum data plus supported community applications, messages and file references |
| Invision Community 5 | None | Core forum data and selected community applications, messages and file references |
| Simple Machines Forum 2.x | `smf_` | Experimental core import, category hierarchy, subscriptions and supported attachments |
| MyBB 1.8 | `mybb_` | Experimental core import, subscriptions, reputation and supported attachments |
| phpBB 3.x | `phpbb_` | Experimental core import, bookmarks, global announcements and supported attachments |
| XenForo 2.x | `xf_` | Experimental core import, node hierarchy and secondary groups |

Each import targets **one empty installation**. There is no incremental merge or live synchronization. All imported forums begin with administrator-only access. Verify each audience, file and account policy before release. Standard imports omit passwords and staff roles. See [optional password migration](PASSWORD-IMPORT.md) for an additional operator step.

## 1. Prepare a private installation

If you are already running CommunityEx, follow the [upgrade procedure](UPGRADE.md) instead. The first connection from 0.3.5 upgrades earlier supported databases to schema 20. Even a check opens this connection. Take a backup using the installed release first.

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

In the wizard, enter the site title, owner display name and an owner email address different from any imported address. Confirm the private directory and review the settings before typing `yes`. Save the generated password privately. If you provide a password through the temporary environment variable `CX_PASSWORD`, clear it before starting the server. If you change the directory in the wizard, follow the printed instructions to update `CX_DATA` in the parent shell.

For an unattended installation, replace the setup command with the following command.

```sh
php console.php install owner@example.test "Site Owner" "Community rehearsal"
```

For browser setup, replace `php console.php setup` with `php console.php setup-web`. Serve the generated `public` folder, open `?p=setup` and enter the one-use key in the form within 30 minutes. Keep it out of URLs and logs. Finish the owner form in the same browser within 15 minutes. The `CX_LOCAL_ONLY=1` setting is for the loopback server in step 2. For a separate rehearsal host, restrict access at the server, use HTTPS and follow the [deployment notes](SECURITY.md).

The installer creates one administrator and closes registration. Keep the destination empty. Skip the demo and leave forums, groups, members, pages and events for the import. If you already have an empty installation, confirm its location and registration settings instead of running setup again.

Keep SQL dumps, snapshots, database files and media outside the repository and the `public` directory. Protect private messages and member information in every copy. Allow space for temporary SQLite tables, the converted snapshot and the new database. There is no need to copy source application code.

### Prepare the source backup

Use a UTF-8 (`utf8mb4`) logical database dump with ordinary `INSERT` statements and either table definitions or explicit column names. Plain `.sql` and gzip `.sql.gz` are supported. Extract a ZIP or multi-database archive privately and select the forum SQL file. Keep the calendar tables if you want events. Omit database routines, triggers, scheduled database jobs and custom delimiters.

A source administrator can create a dump with a command like this.

```sh
mysqldump --single-transaction --skip-triggers --hex-blob --complete-insert --default-character-set=utf8mb4 forum > /private/forum.sql
```

Check the actual table names in the export. A table named `ibf_core_members` uses the prefix `ibf_` including the underscore and the original case. The unprefixed name is `core_members`. Use the same principle for other platforms. Prefixes accept letters, digits and underscores. Keep the source version and all matching media folders with the backup.

## 2. Import from Administration

1. On the server, create a folder named `import-inbox` inside `CX_DATA`. Grant write access only to the operator. Place a **copy** of the backup directly inside it. Give PHP read access. The form lists server files and accepts no arbitrary paths or browser database uploads.
2. Choose a short filename such as `forum.sql` or `forum.sql.gz`. Start with an ASCII letter or digit and use letters, numbers, spaces, dots, underscores or hyphens. Use a regular nonempty file. Links and nested directories are excluded. The extension must match the file contents.
3. For local use, run the server command below in the configured shell. Open [the local installation](http://127.0.0.1:8080/), sign in as the owner and choose **Administration → Import forums**. On a private HTTPS host, use the installed site's address.

   ```sh
   php -S 127.0.0.1:8080 -t public router.php
   ```

4. Select **Source platform** and **Backup file**. Leave **Custom table prefix** blank for the default above. Enter a different prefix exactly as stored. For an unprefixed export from a platform that normally uses a prefix, leave the field blank and select **Use no prefix when blank**.
5. Choose **Run preview**. The importer validates relationships and rolls back imported records. Compare the counts with the source. Review **Skipped or needing review** and **SHA-256 checksums**. The backup hash covers the original bytes. The snapshot hash covers the manifest, which includes the collection hashes. Keep a separate record of this review.
6. In the same signed-in browser session, check the backup confirmation and choose **Apply private import** within 15 minutes. Applying rebuilds the snapshot and verifies both hashes before saving. A new preview replaces the old one. If the backup changed, the session expired or confirmation failed, start a new preview.
7. On success, review **Administration → Migration review**. Run the consistency check below from a second shell configured with the same `CX_DATA`. Remove the working backup from `import-inbox` once it is no longer needed. Keep the protected original separately. Continue at step 4.

   ```sh
   php console.php check
   ```

**If the backup is missing**, check the web server's `CX_DATA`, file permissions, filename and folder. **If validation fails**, check the platform, prefix, export format and required tables. The server needs enough time and space to stage a private copy and run the converter twice across preview and apply. After a timeout, inspect Migration review and the database counts before retrying. Use the CLI for detailed diagnostics or a conversion that exceeds web server timeouts.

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

All four map members, groups, nested forums, topics, posts, moderation flags and topic subscriptions. Boards start administrator-only. Missing visibility flags keep topics and posts hidden. Check `skipped` in `manifest.json`. Snapshots exclude private messages, passwords, custom permission rules and plug-ins. A [separate password import](PASSWORD-IMPORT.md) can accept compatible hashes for approved members from the original SQL or gzip file within seven days. The coverage below applies to both the admin and CLI importers. Tests use synthetic fixtures, so compare actual totals, permissions and sample files before release.

| Source | Additional coverage | What to check |
|---|---|---|
| Simple Machines Forum 2.x | Categories, opening-message subjects, additional groups, board subscriptions and approved post attachments | Category IDs in the snapshot start above the largest board ID. Group zero has no separate membership. Use an uploads folder containing files named `<id_attach>_<file_hash>` with a 40-character hexadecimal hash. For multiple storage folders, preserve each numbered folder under the uploads root. The snapshot retains the source folder number. Older filename formats are skipped. |
| MyBB 1.8 | Additional groups, reputation, forum subscriptions and approved post attachments | Use the original uploads tree so relative `attachname` paths resolve. Private drafts and moved-thread stubs are omitted. Unapproved and soft-deleted content stays hidden. |
| phpBB 3.x | Bookmarks, global announcements and non-orphaned post attachments | Point the uploads root at the folder containing the physical filenames. Verify guest attribution and the read-only global announcements forum. |
| XenForo 2.x | Node hierarchy and secondary groups | Review non-forum nodes converted to categories. Use a private copy of the standard attachment tree, including numeric subfolders. Check custom paths manually. |

For SMF and MyBB, check unactivated accounts, custom groups and bans. Account-specific ban records can keep a member blocked after the source ban has expired.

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

Sign in as the installer administrator. **Administration → Migration review** shows imported record counts, source group IDs, recorded forum access, download audiences and linked file status. Imported forum and download categories initially allow only administrators. Check each parent before opening a child.

### What Invision SQL imports make available

| Area | Mapped records | Review before release |
|---|---|---|
| Members and groups | Local IDs linked to source IDs, group membership, join and activity dates, reputation and account restrictions | Duplicate names receive a suffix. Invalid addresses and addresses already in use are omitted from the new login record. Imported members start unlisted and have no usable password. Staff privileges and sessions do not transfer. |
| Forums | Categories, nested forums, question areas, redirects and available source access metadata | Set audiences manually. Review group, password, club and special visibility rules. Source group numbers can differ from local IDs. |
| Topics and posts | Authors, guest labels, active and archived posts, dates, tags, views, locks, pins, visibility, matched solutions and available poll metadata | Text is converted to readable plain text. Check BBCode, embeds, inline images, internal links, moved topics and anonymous authors. Recognized polls enter review as historical results. Imported polls cannot accept new votes. |
| Reactions and subscriptions | Matched topic and forum follows and supported post reactions | The latest mapped reaction per member and post is shown. Inspect unmatched and repeated records. |
| Private messages | Conversations, replies and active recipient links when the necessary source flags are available | Deleted threads and conversations without verified participants remain sealed. Check active and banned flags, departure times, optional departure flags and conflicting entries against the original participant list before enabling access. Older exports may omit part of this history. Administrator status alone grants no inbox access. |
| Media and downloads | Matched attachments and custom photos, nested categories, listings, versions, counts, current packages and screenshots | Verify the files separately. Paid and hidden listings remain restricted. Commercial entitlements do not transfer. |
| [Avatars and signatures](PROFILE.md) | Imported photos use linked media. Supported signatures are private suggestions for the account owner. | Check direct image access and initials when a photo is missing. The member must save and publish a signature before it can appear publicly. |

### What arrives as a draft or disabled link

1. **Administration → Pages** shows administrator-only drafts. The converter extracts titles, addresses and readable text from supported page and widget fields. Dynamic templates and executable blocks are omitted. Complete any empty drafts, verify links, choose the audience and publish. Editing a page preserves earlier revisions. To use a page as the homepage, choose it under **Pages → Homepage** after publishing it to everyone. The forum directory remains available through **Forums**.
2. **Administration → Menus** lists disabled items with their original order and supported dropdown links. Review each label, parent and audience. Recognized destinations include pages, forums, topics, activity, members, Events, downloads and valid external HTTPS links. Replace entries marked **Needs a destination**. Enable the parent and its children, then choose the header navigation mode. Links to draft pages, inaccessible destinations and empty dropdowns stay hidden. Only one dropdown level is supported.
3. **Events → Drafts** lists imported events with usable start dates. Review time zones, all-day end dates, approval and audiences before publishing. Simple daily, weekly, monthly and yearly repeats support intervals and a final date. Unsupported rules produce a single draft occurrence with a review notice. Unknown time zones use UTC. Invalid start dates remain in private history only. Cover filenames are private review metadata. Check the calendar and **Upcoming Events** after publishing.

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

For new migrations from phpBB, SMF, MyBB or XenForo, review [optional password migration](PASSWORD-IMPORT.md) before choosing activation. All other imported members need a new password. Imported account activation is separate from new registrations. Keep email activation off during a rehearsal with real member addresses unless you intend to send mail.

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
