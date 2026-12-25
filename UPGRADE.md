# Upgrading CommunityEx to 0.3.44

**Take the recovery snapshot with the currently installed release.** The first database connection from newer code can upgrade the database, even during `check`, `backup` or an import preview. Keep traffic and jobs stopped until a single operator has completed the upgrade.

## First upgrade from older releases

Releases through 0.3.18 predate the update screen. Use a verified release asset for the first upgrade. This procedure also works when PHP has read-only access to the installed source.

1. Read the compatibility table below. Pause traffic and all jobs. Use the installed release to back up the database, private data, third-party packages, media, configuration and current source. Verify a restore before continuing.
2. Obtain `CommunityEx-0.3.44.zip` and its checksum from [GitHub releases](https://github.com/communityex/CommunityEx/releases) or the maintainer. Verify the digest against a trusted copy. Extract the package into a fresh directory outside the old tree. Keep the original tree intact.
3. Set `CX_DATA` to the absolute path of the existing private directory. Use the same database and credentials. Run the commands below from the new source directory. The first command requires exclusive access. It checks PHP and the selected database driver and builds public assets before migrating any records. If it reports a busy site, stop other requests and workers and retry. Older releases can lack this lock, so keep traffic paused even when the check passes.

```sh
php console.php upgrade-existing --backup-confirmed
php console.php check
```

4. Restore custom add-ons after compatibility review. Preserve any protected web storage and server rules. Point the web server at the new `public/` directory. Refresh PHP’s opcode cache, check a sign-in and open a forum before resuming jobs. Keep the old version with the matching database backup.

## Update from GitHub or a ZIP

Signed-in administrators see available releases while browsing the forum. The server checks GitHub at most once per day automatically. With JavaScript enabled, a forum visit can start a check after the page loads. The dashboard and **Configuration → Software updates** can also start checks. Reviewing or installing an upgrade requires a separate administrator sign-in. **Check GitHub now** refreshes it manually. The server sends a request to GitHub for public release metadata. It sends no forum accounts, topics or database settings. Disable daily checks in the panel or set `CX_UPDATE_OFFLINE=1` to block online release requests altogether. **Hide this release** applies only to the current administrator and version. Re-enable it in Software updates. A newer release appears again.

1. Read the release notes. Verify your backups, including a native database snapshot on MySQL, MariaDB and PostgreSQL. Pause work queues, timers, imports and other requests. Allow only the upgrading administrator through your maintenance page. Confirm that you have room for two release trees, public assets and any SQLite snapshot.
2. Choose **Install from GitHub** to fetch the current stable release, or upload the named `CommunityEx-X.Y.Z.zip` release asset and enter its version. Only newer stable versions qualify. The maximum ZIP size is 16 MiB. The upload form shows the current PHP limits. If a release is too large, use GitHub installation or the console. A proxy can impose a lower limit. The automatic GitHub source archives have a different layout.
3. Confirm a verified backup, re-enter the administrator password and start the update. Stay on the page and avoid parallel requests. Check the installed version and test accounts, files, add-ons and a new post before reopening. Reload workers if opcode caching requires it.

**Host requirements.** Web upgrades require PHP Zip, process creation via `proc_open`, a writable installation and private data directory, and `CX_PHP_CLI` set to the absolute PHP CLI executable on Apache or FPM. Online use also requires cURL and a trusted CA bundle. Keep the web service account read-only on hosts that deploy through a separate operator. Use the console there. Restricted security mode and hosted demos exclude in-place updates.

**Console.** Substitute a published version for `X.Y.Z`. Use one installation command after the check.

```sh
php console.php update-check
php console.php upgrade-github X.Y.Z --backup-confirmed
php console.php upgrade X.Y.Z "/private/CommunityEx-X.Y.Z.zip" --backup-confirmed
```

**Windows CLI.** PHP for Windows can lock its main script while it runs. Use the following form for Windows upgrades, including from 0.3.31. Loading the console with `-r` lets the updater replace `console.php`. From the installed directory in PowerShell, after the same backup and verification steps, choose one command.

```powershell
php -r "require 'console.php';" -- upgrade-github 0.3.44 --backup-confirmed
php -r "require 'console.php';" -- upgrade 0.3.44 "C:\private\CommunityEx-0.3.44.zip" --backup-confirmed
```

If an earlier attempt reported a file lock, check the recovery instructions below and confirm the original installation is intact before retrying.

**Trust and offline updates.** Online checks use HTTPS and the SHA-256 digest of the asset on the official CommunityEx GitHub repository. GitHub downloads also verify the published checksum file. A manual ZIP can use the release digest on GitHub or a trusted operator pin. For offline use, verify the digest independently, then set `CX_UPDATE_OFFLINE=1` and `CX_UPGRADE_PIN=X.Y.Z:` followed immediately by the 64 lowercase hexadecimal digest characters. Set these in the installing PHP process. Remove the pin after use. The web form cannot supply its own trusted hash. The updater does not verify an independent code signature.

**Failure and recovery.** Updates check the current and incoming `ReleaseFiles.json`, reject local modifications to managed files and leave custom files and external media in place. Site requests and console jobs participate in an installation lock. Staging uses `CX_DATA/upgrades`. Keep `recovery-…/source`, `plan.json` and the optional SQLite `before.sqlite` private. The updater attempts file rollback and SQLite restoration after an error. A failed database migration on a server engine, failed recovery or interrupted run may leave `CX_DATA/.cx-maintenance` in place. Keep traffic stopped. Verify or restore a consistent database, settings, media and code using the recovery instructions below. Clear the marker only after restoring the matching installation and stopping any installer process. Check integrity, refresh caches and test access before reopening. Retain a verified recovery copy according to site policy.

## Compatibility

**SQLite remains the default.** CommunityEx 0.3.44 uses schema 24 on SQLite, MySQL, MariaDB and PostgreSQL. Check SQLite’s `PRAGMA user_version` or the server database’s `cx_install.schema_version` on a backup before upgrading. Changing `CX_DB_DRIVER` or pointing setup at another directory does not convert an installed database. Preserve the original `CX_DATA` path during an upgrade.

| Starting point | Core schema | Upgrade path |
| --- | --- | --- |
| 0.1.0 or 0.2.0 | 8 | Upgrade directly to 0.3.44 using the existing database. |
| Earlier development database | 1–7 or 9–15 | The migrator recognizes these numbers. Rehearse against a copy and check for divergent development schemas. |
| 0.3.0 | 16 | Upgrade directly to schema 24 with 0.3.44. Existing manual orders remain manual. |
| 0.3.1 | 17 | Upgrade directly to schema 24 with 0.3.44. Existing follows stay in place. |
| 0.3.2 or 0.3.3 | 18 | Upgrade directly to schema 24 with 0.3.44. |
| 0.3.4 | 19 | Upgrade directly to schema 24 with 0.3.44. Preserve existing keys and sign-in settings. |
| 0.3.5 or 0.3.6 | 20 | Upgrade the existing SQLite database to schema 24. Confirm the administrator password again on entering Administration. |
| 0.3.7 through 0.3.24 | 20 | Keep your database and private configuration. The upgrade applies schemas 21 through 24 in sequence. |
| Published 0.3.25 or 0.3.26 | 21 | Move directly to schema 24. For a manual upgrade, run `php console.php upgrade-existing --backup-confirmed` in the new tree after verifying the backup. |
| 0.3.27 through 0.3.42 | 22 | Upgrade to schema 24. Review any recovered donation goals before publishing them. |
| 0.3.43 | 23 | Upgrade to schema 24. Automatic topic locking starts off. |
| 0.3.44 | 24 | Already current. Verify the database, public assets and site configuration. |
| Unknown, zero or newer than 24 | Outside this build's range | Stop. Identify the originating release and check the supported range in its `Database.php`. |

The schema number is independent of the application version. Schemas 9–10 add the gallery and upload accounting. Schemas 11–12 add clubs, blogs, courses, feedback, commerce, achievements and participation. Schemas 13–16 add privacy cases, profile updates, assurance records and moderation cases respectively. An upgrade creates structures. Transferring optional legacy content is a separate decision.

**Schema 17** adds daily download counts, hosted payment attempts, timed account bans, network blocks, event venues, post image moderation, RSS duplicate tracking, feed schedules, download subscriptions, download group permissions and [group usage limits](GROUP-LIMITS.md). It preserves existing lifetime download counts and permanent account blocks. Historical daily counts require the [optional log import](MIGRATION.md#daily-download-totals). No Stripe charges or external feed polling start during migration.

**Schema 18** adds `notification_mail` for email preferences and verification, and `notification_edits` to track the latest change to each download. Database triggers clear a member's email preferences and verification when their email address, role, blocked state or sign-in version changes. [Email updates](NOTIFICATIONS.md) are off by default. An upgrade does not enroll existing subscribers or schedule a worker.

**Schema 19** adds the original backup identity, optional encrypted credentials and triggers that revoke pending sign-ins on account changes. Existing users and passwords stay as they are. Old imports without a backup fingerprint remain on verified recovery.

**Schema 20** adds member profile settings, Stripe subscription records, PayPal order processing, a private Commerce archive and donation campaigns. The migration keeps existing orders and sign-in credentials intact. It does not import purchases, enroll subscribers, initiate payments or publish signatures.

**Schema 21** adds `users.last_login` and `downloads.views` with zero defaults, plus the private `download_receipts` table. Existing password and download records are preserved. An unknown login appears as “Not recorded”. Server upgrades from schema 20 require permission to alter both tables. Use a maintenance window and the confirmed command above. MySQL and MariaDB may commit each change independently. After an interruption at schema 20, the upgrade can recognize an empty receipt table with the expected columns, indexes and constraints. It stops if the table differs or contains records. Keep any existing records intact and investigate a failed operation before retrying. Keep the site offline until verification succeeds. Restore the matching application and database together if rollback is necessary.

**Schema 22** adds `feedback_replies` for download comments and reviews. It uses retained import history to link unambiguous quotes to earlier comments on the same download. Text, ratings and approval decisions stay intact. For a server database, arrange permission to create the table, indexes and foreign keys during the upgrade. Check access to the new table with the limited runtime account before reopening. The upgrade does not require a new forum import.

**Schema 23** adds `donation_goals` and `donation_gifts` for [standalone donations](DONATIONS.md). The migration restores supported goals from retained commerce history as closed drafts. Check titles and opening balances before publishing. Existing product campaigns and subscriptions stay separate. Allow the upgrade account to create tables, indexes and foreign keys. Verify the runtime account has access to both new tables.

**Schema 24** adds a signed, 64-bit `topics.lock_at` column. Keep traffic paused while the database updates the topics table. New and existing discussions inherit the site policy, which defaults to off. Existing manual locks stay in place. If you use the **Open questions** add-on, review and update it to 1.1.0 in Administration to resume it after the package changes.

## Review 0.3.44 defaults

Open the account menu on a supported page as an administrator and choose **Edit page**. Check that a draft block previews in the right position, then cancel it. Existing layouts remain in place until you change them. Confirm that guests cannot see the editing controls.

[Scheduled tasks](TASKS.md) start off. Existing command-line jobs continue to run. Remove duplicate cron entries before moving a task to the shared scheduler. Verify your web root has the updated app.js file.

The [board password exemption rules for the complete community import](MIGRATION.md) apply to new imports. For an earlier import, compare existing group permissions with the source separately. Leave the original import in place.

Visit an imported download with a public listing and member-only files while signed out. Use **Sign in** to return to the same listing. Check the result with an eligible member and a member outside the permitted groups.

Existing post attachment settings remain unchanged. Preserve `CX_DATA/attachments` and every custom folder. If using protected web storage, copy `public/attachments` including guard files to the new release and verify direct requests remain denied before switching. A release ZIP contains no uploaded files. [Storage instructions](ADMINISTRATOR.md#choose-where-post-attachments-go).

### Group membership and suggestions

The [permission analyzer](PERMISSION-ANALYZER.md) requires administrator authentication. No [promotion rules](PROMOTIONS.md) run on upgrade. Review the proposed membership changes before enabling a rule or scheduling the CLI job. Rebuild assets to deploy `similar-topics.js`. [Similar topics](SIMILAR-TOPICS.md) can be switched off in Search & flood control.

### Group quota imports

Existing policies stay unchanged. For a previous SQL import, see [quota recovery](GROUP-LIMITS.md#existing-imports). Existing snapshots may lack quota fields. A new import should use the current converter. Review changed limits and group permissions on a private copy before applying them.

### Member chat and native packages

[Chat](CHAT.md) and direct conversations start off on new installations. The upgrade prepares chat storage without enabling chat. Review existing room access before reopening. If chat tables still need preparation on a current database, use `php console.php chat-setup` with the intended `CX_DATA` and permission to create tables and indexes. MySQL and MariaDB can commit schema changes before a later operation fails.

[Add-ons](ADDONS.md) use the existing settings table. Deploy the `addons/` tree outside the web root alongside the PHP files. Keep every package identical on each worker and preserve the original package files with the recovery set. Bundled packages start off. Review local PHP separately before re-enabling it after a restore. Set `CX_ADDONS_OFF=1` on the workers during recovery to prevent package execution.

### Other optional features

The forum needs its approved uploads folder for imported avatars and profile covers. Optional [provider sign-in](SOCIAL-LOGIN.md) adds a separate table only after an operator runs `php console.php social-setup`. Back up before that step. No provider is enabled automatically. Keep the optional table with your database backups.

### Attachments introduced in 0.3.12

The new topic and reply forms now allow five attachments of up to 5 MiB each by default. Check [group limits and PHP configuration](GROUP-LIMITS.md) before reopening the site. Set **Files per post** to 1 for groups that should keep the earlier single-file limit. Deploy both editor assets with the PHP files. Existing file permissions, allowed formats and daily allowances remain in effect.

Signup starts with the existing collapsed privacy notice and no required responses. Terms remain hidden until configured. Publishing defaults to immediate and member package submissions are off. [Configure notices and approvals](ADMINISTRATOR.md#set-signup-notices-and-approval) before reopening registration. Do not mix old and new workers. Earlier builds do not understand pending publication states or versioned signup receipts. For rollback restore the matching private snapshot and source together.

The administration dashboard can flag [PHP functions for review](PHP-SAFETY.md). The existing server configuration stays in effect. If your friendly URLs work, keep your current rules. New installations can download [server configuration examples](URLS.md) from General settings. The upgrade does not install or activate them.

[Password migration](PASSWORD-IMPORT.md) starts disabled. Replace all application files and rebuild the public assets together. Include the four language catalogs. Existing forum and topic IDs stay the same.

- **General settings → Sign in with** starts with email addresses. To allow usernames, check the [identifier rules](SECURITY.md#sign-in-identifiers) and verify access in a separate browser session.
- [Avatars and signatures](PROFILE.md) start enabled under **Manage members**. Review public profile visibility, image formats and upload budgets. Members must review and publish any imported signature themselves.
- The forum directory remains the default homepage. Use **Pages → Homepage** to select a published public page. Existing text blocks keep post formatting. Review the [HTML options](BLOCKS.md#safe-html) before enabling external content.
- [Stripe subscription sales](COMMERCE.md#recurring-subscriptions), [PayPal](PAYPAL.md) and [donation campaigns](DONATIONS.md) require separate setup. Existing Stripe order settings still apply. Keep production credentials out of rehearsals.
- English is the default [interface language](LANGUAGES.md), with all eleven options available and browser matching off. Enable just one language to hide the picker.
- [Who’s online](SECURITY.md#online-visibility) initially shows eligible members and an aggregate guest session count. Review the visibility mode, activity window and your privacy notice before reopening.
- Sites using [friendly URLs](URLS.md) gain readable title segments on eligible public forum and topic links. Check an existing numeric bookmark, a renamed topic, a private topic and the canonical address. Verify the sitemap and feeds if the public address is set.

## Schedule the maintenance window

- Name an operator and a rollback decision maker. Agree on maximum downtime, acceptable data loss and the latest safe time to start recovery. Allow for copying external files, verification and a complete restore.
- Use patched 64-bit PHP 8.3 or later with the [required extensions](README.md#install-communityex). Check the selected PDO driver in both CLI and web configurations. Keep `pdo_sqlite` for SQLite sites and SQL import staging. Preserve the crypto provider used for two-step sign-in. Enable GD for avatar uploads, gallery processing and logo conversion. Payment integrations need cURL.
- Stage the full release in a fresh directory. Keep the old release intact. Record the web root, rewrite rules, job definitions, environment and filesystem permissions. Only `public/` should be web accessible.
- Set `CX_DATA` explicitly for both PHP environments. Confirm the directory contains the intended `community.sqlite` or the matching server configuration `database.json`. Check this especially if the old installation used its source-relative `data/` folder. Keep active data and session files on private, unsynchronized local storage. Allow free space for snapshots, a restored copy, temporary files and database logs.
- Announce the outage. For each consistent snapshot, serve a maintenance page at the web server, drain running PHP requests, stop schedulers including `activation-mail`, `notification-mail`, `rss-refresh`, `chat-prune` and `addon-tasks` where configured and stop writes to associated media. The forum's maintenance setting still permits some requests. On installations already using Stripe, resolve outstanding hosted sessions and reconcile webhook delivery before taking the snapshot.

## Create a recovery set

Use the **old release directory** with the original environment. Run `php console.php check` and save its counts privately. Choose an existing, access-controlled backup directory outside all web roots and a new filename for every run. Substitute local paths in these examples. Follow the section for your engine and then [complete the recovery set](#complete-the-recovery-set).

### SQLite snapshot

The console backup command supports SQLite only.

~~~sh
php console.php backup /private/recovery/before.sqlite
~~~

The backup uses SQLite `VACUUM INTO` and captures committed database contents, including committed changes in the write-ahead log (WAL). A copy of a live `community.sqlite` alone can lose committed data. Never detach, discard or mix its `-wal` and `-shm` files. Discard an interrupted snapshot and retry with a new filename.

If the SQLite CLI is available, check the standalone snapshot without opening it in the new application.

~~~sh
sqlite3 -readonly /private/recovery/before.sqlite "PRAGMA user_version; PRAGMA integrity_check; PRAGMA foreign_key_check;"
~~~

Expect the original schema number, `ok` and no foreign-key rows. Stop on any discrepancy.

### Server database snapshot

Use the engine's own tools with a dedicated backup account. Run the matching command below on the database host with protected client credentials and the correct connection settings. The examples assume the database is named `communityex`. For remote clients configure verified TLS separately. Keep passwords out of command arguments. Stop on any error, including warnings about missing privileges or omitted objects.

For [MySQL](https://dev.mysql.com/doc/refman/8.4/en/mysqldump.html) or [MariaDB](https://mariadb.com/docs/server/clients-and-utilities/backup-restore-and-import-clients/mariadb-dump), preserve the InnoDB data, binary content and triggers. Use one of these commands for an application-level snapshot. Follow your database administrator's separate recovery plan for replication and server-wide state.

~~~sh
mysqldump --single-transaction --triggers --hex-blob --no-tablespaces --set-gtid-purged=OFF --skip-add-drop-table --result-file=/private/recovery/mysql.sql communityex
mariadb-dump --single-transaction --triggers --hex-blob --skip-add-drop-table --result-file=/private/recovery/mariadb.sql communityex
~~~

For [PostgreSQL](https://www.postgresql.org/docs/16/app-pgdump.html), create a custom archive including functions, sequences and triggers. Record required roles and grants separately.

~~~sh
pg_dump --format=custom --file=/private/recovery/postgresql.dump communityex
~~~

For rehearsal, prepare a new empty database called `cx_restore` on an isolated server running the same engine. Check the destination hostname and database first. Have the administrator provision suitable roles, including trigger definers and function owners. Use only the matching restore command in a POSIX shell. [PostgreSQL restore](https://www.postgresql.org/docs/16/app-pgrestore.html) stops on the first error.

~~~sh
mysql cx_restore < /private/recovery/mysql.sql
mariadb cx_restore < /private/recovery/mariadb.sql
pg_restore --exit-on-error --dbname=cx_restore /private/recovery/postgresql.dump
~~~

Verify the exit status, restored objects and runtime permissions. In a separate private `CX_DATA` directory, restore a copy of `database.json` and update only the connection details to use the isolated database. Preserve the engine and `site` value paired with the restored `cx_install` row. Confirm the rehearsal environment cannot contact production before running any application code.

### Complete the recovery set

- Preserve the matching release and configuration, `storage.json`, `native-storage.json` and any environment-defined storage paths. Include the private `database.json` and trusted CA file for a server database. Protect the configuration as a password. The snapshot includes media stored in the database. Separately copy linked uploads, screenshots, downloads and every native attachment folder, including retired locations still serving files.
- Protect `two-step.key`, `privacy-confirmation.key` when present and any externally managed secrets such as `CX_AUDIT_KEY`. Keep key recovery material under separate access controls. For existing sealed history, record the result of `php console.php audit-verify` independently of the database.
- Encrypt backups, keep a second protected copy and verify a SHA-256 manifest after transfer. Record the cutoff time, release, schema, retention deadline and any holds. Restrict access to backups as strictly as the running site.

## Rehearse before cutover

1. For SQLite, restore a **copy** of the verified snapshot as `community.sqlite` in a new private directory without old sidecars. For a server database, use the isolated restore and private directory prepared above. Restore matching keys and configuration, preserving the rehearsal connection details. Use a separate session store. Block outbound mail, external services and public access. Keep jobs stopped. Map every alias and environment path to isolated copies before any storage operation.
2. Point `CX_DATA` at that directory and run `php console.php check` from the old release. Compare counts and test administrator recovery. Preserve the original snapshot unchanged.
3. In the new release directory, verify `CX_DATA` again and run the commands below. The confirmed upgrade handles the core database migration, prepares chat storage and builds web assets. A later check can fail **after** migration commits. Keep the site offline on error and investigate using a copy.

~~~sh
php console.php upgrade-existing --backup-confirmed
php console.php check
~~~

4. Confirm schema 24 and compare users, boards, topics, posts, files, messages, reactions and existing orders with the baseline. Review storage selections. Run `php console.php media --hash` only after verifying the paths. This scan updates media status and can take considerable time. Resolve unexpected missing files, size differences or hash failures. The local size exception does not carry over to a hosted installation. Open **Administration → Community → Chat** and verify the intended room access and chat settings. Check download comments and reply visibility with a guest and a member account. Check **Configuration → Add-ons** for package diagnostics and verify the new assets load.
5. Time the rollback procedure below on a separate restored copy. Adjust the maintenance window to the measured times. For production, repeat the freeze, create a **new** recovery set and perform the rehearsed upgrade on the production database. Keep rehearsal changes out of production.

Never run `setup`, `setup-web`, `install`, `demo` or a fresh core `import` as an upgrade. Never force `user_version`, apply individual SQL files or allow mixed releases to access one database.

## Optional post-import tools

Use these only on a community already populated from the corresponding source. See `MIGRATION.md` and `php console.php help`. Preview one module at a time. Record the source hash, prefix and counts, review skips and audience mappings, and back up before applying. Append `--apply` last to the same command after confirming the input is unchanged. A preview does not reserve the source or guarantee safe repeated application.

| Input | Preview commands or arguments after `php console.php` |
| --- | --- |
| Preserved local import history | `clubs-import`, `polls-import`, `feedback-import` or `moderation-import` |
| Download comments from a complete community import | Review [missing owner names](FEEDBACK.md#restore-missing-owner-names) with `feedback-authors`. Use `feedback-format` only for an older text conversion. |
| Matching private SQL dump | Use `blog-import`, `cms-import`, `status-import`, `achievements-import` or `download-history` followed by `VERSION FILE [PREFIX]` |
| Matching store dump for a complete community import | `commerce-import VERSION FILE [PREFIX] [--history]` for hidden one-time products and an optional [private financial archive](COMMERCE-IMPORT.md) |
| Theme settings and optional local artwork | `theme-backup VERSION FILE [PREFIX] [--logos DIRECTORY]` |
| Gallery plus matching local media | `gallery-import VERSION FILE MEDIA_DIR [PREFIX]` |

Use source version `4` or `5` and a trusted `.sql` or `.sql.gz` file. Omit optional arguments or supply their values without brackets. For example, preview private drafts with `php console.php cms-import 5 /private/source/forum.sql`. Check existing staged items first. Inspect each module's permissions and publication state before enabling it.

After a core migration, use `--history` only if the operator intends to retain private financial records. Keep the original SQL file and prefix. A matching earlier catalog can receive history without replacing local edits. The archive excludes recurring subscriptions, API keys and payment methods. Review unresolved member and invoice links before reopening.

Review `STORAGE-BUDGETS.md` even when skipping optional imports. The upgrade counts stored media and starts a daily allowance of 50 MiB per account. Existing or imported objects can exceed the initial 10 GiB community allowance and prevent new uploads. Linked files are excluded. Set either allowance to zero to disable that limit.

## Reopen or roll back

Review [search and posting limits](SEARCH.md), [site controls](SITE-CONTROLS.md) and [sidebar blocks](BLOCKS.md). Clear any [cached guest totals](CACHING.md) after restoring data. Keep `CX_NOTIFICATION_MAIL` unset in rehearsal. Test the public site address, XML links, parent forum permissions, IP rules and post image access. Keep live Stripe and PayPal credentials, advertising consent and external feed schedules out of a test copy. If those services were already in use, preserve operator configuration including `CX_DATA/rss-sources.json` separately and reconcile payment and publication records before restarting jobs.

Before reopening, switch the web root to the new `public/` and restart PHP workers behind the maintenance page. Test as a guest, member, moderator and administrator. Check two-step sign-in, blocked accounts, posting, private message pagination, attachments, navigation, theme assets and direct file requests. Confirm private, hidden and paid material stays restricted. Use synthetic writes in rehearsal. For sealed history, verify against the saved `SEQUENCE:SEAL` with `php console.php audit-verify SEQUENCE:SEAL`. For the restricted profile, require `php console.php security-check` to pass.

If checks pass, take a new recovery snapshot, reopen access and resume reviewed jobs. Monitor errors, failed sign-ins, delivery queues, media failures and disk usage. Keep the previous recovery set protected through the agreed rollback window and applicable retention period. Before enabling chat, review who can see each room and the 30-day retention default. Schedule `php console.php chat-prune` daily after checking holds. Disabling chat alone does not stop that job.

**Roll back on inconsistent data, broken access controls, failed administrator recovery or an exceeded time budget.**

1. Stop all access and writers again. Preserve the failed database and sidecars together, logs and related files under restricted access. Identify any writes accepted after the cutoff. There is no automatic merge.
2. Restore the pre-upgrade snapshot into a fresh private directory as above. Restore its matching code, assets, media, paths, keys and configuration. Restart workers with a clean session store. Do not reuse setup keys or resume pending mail automatically.
3. Reconcile post-cutoff moderation, membership, order and credential changes. A database restore cannot undo provider payments or stop renewals. Check outstanding subscriptions, captures, refunds and webhook deliveries before reopening checkout. A restore can revive revoked access, old recovery codes or erased personal data. Keep an independent protected record of holds, erasures and corrections. Reapply approved decisions, invalidate stale access and review queued activations and email preferences before reopening. If the older release cannot enforce a decision, keep affected access closed pending resolution. Follow `PRIVACY-ERASURE.md` for applicable case workflows.
4. Run the old release's `check`, compare counts, verify files and repeat access tests. Reopen only after documenting unresolved write loss and obtaining the recovery decision.
