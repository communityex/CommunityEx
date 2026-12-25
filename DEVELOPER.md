# CommunityEx developer manual

**CommunityEx 0.3.44 release** · [Administrator manual](ADMINISTRATOR.md) · [Install](README.md#install-communityex) · [Security](SECURITY.md)

Run `php showcase.php --check` to build and validate the [sample forum](SHOWCASE.md) without listening on a port. [DemoSample.php](DemoSample.php) seeds the fictional discussions and [DemoShowcase.php](DemoShowcase.php) adds the project guides and Exchange design. The loopback router and its assets are independent of the production entry point.

When changing [interface translations](LANGUAGES.md), keep catalog columns aligned with `UiLanguage::NAMES` and preserve interpolation tokens. Run `php tests.php` to check each picker choice, regional matching, translated editor labels and the unchanged member content. The regional identifier `pt-BR` must survive both the cookie and the HTML language attribute.

The import worker binds platform, source and snapshot checksums, media selection and any account decision to a preview. A matching owner address requires an explicit choice and a fresh rollback preview. Keep the account decision, access restoration and navigation tests in *AdminImportTests.php* aligned with the web form. File discovery operates on operator-approved roots. Media transfers run after commit. Test partial transfers separately from SQL rollback. Review direct file access independently of navigation visibility.

Use this guide to set up a disposable forum, trace a request, add a feature and test a release. Start with synthetic accounts and sample posts. Keep production backups, runtime directories, service keys and user uploads outside the checkout.

## Run a development copy

Use a patched 64-bit PHP 8.3 or later build. Test the oldest supported PHP minor release as well as the current release. For SQLite, start transactions through PDO and call reserveSqliteWriter before reading data that will inform a write. Check the [extension list](README.md#install-communityex) and run `php -m` with the same binary you use for the CLI. The tests also need cURL, local loopback access and `proc_open`. Install GD to cover image processing. No package build step is required.

In a clean checkout, set `CX_DATA` to a new, private, writable directory. Use `export CX_DATA=/absolute/path/to/scratch` in a POSIX shell or `$env:CX_DATA = 'C:\dev\scratch'` in PowerShell. Pick a directory that is empty and is outside the web root. Unset any production service configuration in the test shell.

For a local development copy, enable `pdo_sqlite` and accept the default SQLite option. For a server installation, [prepare an empty database](ADMINISTRATOR.md#prepare-the-database) and load the [connection variables](README.md#unattended-terminal-setup) from a private test environment. Choose `mysql`, `mariadb` or `pgsql`. Keep credentials out of source files, command arguments and test output.

```sh
php console.php setup
php console.php demo
php console.php check
php -S 127.0.0.1:8080 -t public router.php
```

The setup wizard creates the administrator. The optional demo command seeds a blank forum and opens registration. Visit [the loopback server](http://127.0.0.1:8080/). Use a second browser profile as an ordinary member. For hosted installations, serve only the generated `public/` directory over HTTPS.

## Follow a request

| Start here | Responsibility |
| --- | --- |
| [console.php](console.php) and [router.php](router.php) | Build the public entry point and assets, run commands and route local requests. |
| [Forum.php](Forum.php) | Start the session, apply traffic and access policy, dispatch reads and writes, handle responses and failures. |
| [FriendlyUrls.php](FriendlyUrls.php) | Map readable routes and generate local redirects. Preserve query-string routes for sites without rewriting. [ReadableUrls.php](ReadableUrls.php) batches title lookups by record type. Use guest access checks for slugs even on an administrator page. Run `php FriendlyUrlTests.php` after changing routes. |
| [Database.php](Database.php) | Open the installed database, migrate older SQLite schemas, evaluate permissions and provide parameterized query and transaction helpers. |
| [DatabaseConfig.php](DatabaseConfig.php) | Validate connection settings, provision an empty destination, publish private state and check the database identity. |
| [MysqlConnection.php](MysqlConnection.php), [MysqlWrites.php](MysqlWrites.php) and [PgConnection.php](PgConnection.php) | Adapt application queries for MySQL, MariaDB and PostgreSQL while keeping values bound to parameters. |
| [Views.php](Views.php) and [Administration.php](Administration.php) | Resolve titles, render screens, build forms and map administration navigation. |
| [Actions.php](Actions.php) and [AdminSession.php](AdminSession.php) | Authenticate, renew sessions, verify administrative access and dispatch changes. |
| [Assurance.php](Assurance.php) | Apply restricted-mode controls and record configured security events. |

To trace **General settings**, follow `?p=general` from the title map and rendering switch to [GeneralSettings.php](GeneralSettings.php). The form posts the action `general-settings`. Find its dispatch in [Actions.php](Actions.php), follow the server-side checks, then read the save and redirect paths. A request can be made without first loading a page. Enforce authorization wherever data is read or changed.

## Trace an import

The theme importer keeps the heading URL in `support_page_url`, separate from the two product URLs. `supportBar()` resolves the category through the visible imported donation menu. Older imports can recover the heading destination from a mapped offer. Run `php InvisionMigrationTests.php` to check both source versions and the older theme data.

Follow the [operator setup](MIGRATION.md#2-import-from-administration) with an isolated empty site and synthetic SQL. Run `php import-worker.php --watch` in a separate process, or invoke `php import-worker.php --once` after submitting each stage for a deterministic test.

- [import.js](import.js) fingerprints the file locally, remembers a transfer ID and sends bounded pieces. [ImportUpload.php](ImportUpload.php) checks ownership, account version, CSRF token, budget, part hash and offset. Exercise interrupted transfers, duplicate pieces, conflicting offsets, quota exhaustion and the server inbox alternative.
- [ImportJobs.php](ImportJobs.php) serializes a single job in `CX_DATA/import-jobs/current.json`. Keep state transitions short under the state lock. The independent worker lock covers the CLI process. Browser submissions enqueue preview or apply, including submissions without JavaScript. Test status polling after reconnecting, queued expiry, replaced tickets and worker recovery before and after commit.
- [AdminSession.php](AdminSession.php) preserves the internal `imports` and `migration` destinations across an administrator unlock. Verify both routes after expiry, including a stale CSRF token from another tab. After a tab resumes, wake the existing status poll. Respect `Retry-After` for SQLite locks. A reconnect must never replay a preview or apply request.
- [AdminImports.php](AdminImports.php) checks the empty destination and administrator and stages a private copy. [ImportArchive.php](ImportArchive.php) considers each SQL stream separately. In `auto` mode it requires exactly one matching family and prefix, returning `[prefix, fileCount, family]`. Explicit platform selection returns `[prefix, fileCount]`. A null prefix requests discovery and an empty string forces unprefixed tables. [Backup.php](Backup.php) checks the Invision forums application version. Test ambiguous signatures, missing versions, overlapping prefixes and malformed archives. Never execute the supplied SQL.
- [ForumTheme.php](ForumTheme.php) converts selected local style values and raster logos for phpBB and MyBB and shares the projection and save logic with [SmfTheme.php](SmfTheme.php). Keep preview and apply tied to the same source files. The full suite runs [ForumThemeTests.php](ForumThemeTests.php) and [AdapterTests.php](AdapterTests.php) for design visibility, local paths, rollback, poll associations and malformed source data. Test active designs on both the forum index and a topic at desktop and phone widths.
- [ThemeBackup.php](ThemeBackup.php) consumes the same SQL stream and hashes the converted artwork before writing. [Import.php](Import.php) runs the selected design, calendar and feedback projections within the import transaction. Test with `php AdminImportTests.php`, `php FeedbackTests.php`, `php ActiveUsersTests.php` and `php PhpBBLiveTests.php`. Run the full suite before shipping changes.
- [ImportMediaHints.php](ImportMediaHints.php) extracts selected storage hints from database rows. [ForumRoot.php](ForumRoot.php) compares them and sampled files against operator-approved candidates, including [siblings and exported directory constants](FORUM-ROOT.md#media-outside-the-forum-root). An old host path cannot add filesystem permissions. Never read or execute the source application's PHP. Test missing samples, ties, approval removal and a changed plan between passes. The media configuration and imported records must commit together.

Include the [single-root cases](ForumRootTests.php) alongside [transfer](ImportUploadTests.php), [archive](ImportArchiveTests.php), [queue](ImportJobsTests.php) and [administration](AdminImportTests.php) tests.

### Test SMF permissions and content

[OtherForums.php](OtherForums.php) feeds the same SQL stream to selected readers. Keep preview and apply inside the migration transaction. Run `php SmfBoardRightsTests.php` for SMF 2.0 and 2.1. The opt-in [board reader](SmfBoardRights.php) checks ancestors, explicit denies, profiles and the 2.1 visibility table. It maps primary group zero separately from post ranks and writes local team IDs to `source_board_writes`. Keep ambiguous grants closed and test guest, member and restricted access separately.

Exercise [themes](SmfThemeTests.php), [downloads](SmfDownloadsTests.php), [gallery](SmfGalleryTests.php) and [SimplePortal](SmfPagesTests.php) with synthetic files. Convert static design attributes only. Sanitized lists with verified guest access appear at the bottom automatically. Keep other portal content, albums and download categories private. [SmfLegacyLogin.php](SmfLegacyLogin.php) is a local-only 2.0.19 helper outside the web importer. Use the [operator bridge](PASSWORD-IMPORT.md) for supported 2.1 credentials.

Run `php tests.php` for the [search-index checks](SearchIndexTests.php). Compare indexed results with standard search, including hidden posts and restricted boards. SQLite can index Unicode searches from three code points. Shorter searches use the fallback. For `mirror-image`, [LinkedImages.php](LinkedImages.php) maps the exact URL to a verified local copy. Test checksum rejection and access after a post is hidden or its link removed.

### Verify import rendering

For a password-protected Invision discussion board, use `Source::overrideGroups()` to validate `password_override`. Intersect explicit numeric group IDs with eligible source groups that already have view and read rights. Map surviving IDs to local groups. Preserve parent visibility and evaluate topic and reply grants separately. Test empty, malformed and wildcard exemptions, an unmapped group, an exempt group without read access and a reader without an exemption. Keep the board password out of snapshots. Upgrades leave previously imported permissions intact.

Compare the download submitter ID to the original member ID through the two legacy mappings. Local IDs can differ after an owner merge. The catalogue resolves current display names in batches. Render author IDs with `profileName()` or `personLink()`. File cards use separate links for titles and authors. Never infer identity from a display name.

Use a calendar fixture with a paged topic, an embedded topic, a missing topic and a YouTube URL. Test permissions as a guest, change the event and check that the old markup stays inactive. Test the player option at preview and apply. A preview must roll back all setting changes.

Use a store menu with a nonstandard category number and compare it with an ordinary category. Only a recognized donation label should map to Donate. The informational page uses approved labels and cannot create an order. Run the content projection, donation, download trends, embed and admin import tests after changes.

## Permissions and administration tests

The forum editor in [ForumPermissions.php](ForumPermissions.php) uses the existing read grants and saves separate action overrides in `forum_permissions`. [Database.php](Database.php) computes them after ancestor checks, falling back to imported posting decisions. Use the same result for the permission analyzer, forms, uploads, media and direct responses. [ForumPermissionsTests.php](ForumPermissionsTests.php) covers stale decisions and secondary groups. [AttachmentRightsTests.php](AttachmentRightsTests.php) covers direct and staged attachments, edits and revocation.

[AdminSearch.php](AdminSearch.php) maps the unlocked administration menu and a small keyword catalog to safe links. Add a stable anchor for a specific control. Never search actual settings, secret values or member data. Run [AdminSearchTests.php](AdminSearchTests.php) through the main suite. [ThemePalette.php](ThemePalette.php) validates numeric style values on the server. Check visual previews, fallback form submission and generated CSS together when changing those controls.

## Administrator diagnostics and server rules

[Setup guides](AdminSetup.php) at `?p=setup-guides` is a read-only index. [Administration.php](Administration.php) registers the route in Configuration and links it from the dashboard. [AdminSession.php](AdminSession.php) permits the exact destination after password confirmation. [Views.php](Views.php) dispatches it. Keep the administrator check in the page handler and link only to internal settings pages. Avoid reading credentials, running a worker or contacting a provider while rendering help. Run `php AdminSetupTests.php` to check the menu, links, privilege boundaries and grant expiry with a read-only fixture.

Keep setup checks consistent with the code that uses the setting. Validate administrative changes on the server even if the input was hidden or disabled. Respect environment overrides and reject invalid submissions before changing saved values. Test with synthetic secrets and verify they never appear in HTML, audit events or saved settings.

| Feature | Where to follow the setting | What to verify |
| --- | --- | --- |
| Delivery and notifications | [EmailSettings.php](EmailSettings.php) and [NotificationMail.php](NotificationMail.php) | An explicit `CX_MAIL_TRANSPORT` overrides the saved method. Relay addresses and credentials stay server-controlled. The worker checks its opt-in and the administrator pause before claiming work. Exercise [delivery](EmailSettingsTests.php) and [opt-in](NotificationMailTests.php) with simulated transports. |
| Advertising | [SiteControls.php](SiteControls.php) at `?p=site-controls#advertising` and [Ads.php](Ads.php) | The saved public publisher ID is used only when `CX_ADSENSE_PUBLISHER` is unset. Invalid overrides disable network ads. Retain the trusted per-request consent check, guest audience and privacy signals. Run [site control tests](SiteControlsTests.php). |
| Calls | [ChatViews.php](ChatViews.php) at `?p=chat-admin#call-setup` and [TurnRelay.php](TurnRelay.php) | Show missing requirements without disclosing the relay secret. [Relay tests](TurnRelayTests.php) should cover invalid configuration and rejection of unapproved candidates. Verify connectivity separately. |
| Commerce | [Commerce.php](Commerce.php), [CommerceLocation.php](CommerceLocation.php) and [Subscriptions.php](Subscriptions.php) | Report local capability and configuration status without disclosing provider values. Keep the cart country hint conditional on `CX_COMMERCE_GEOIP=1` and independent of checkout tax. Run [commerce tests](CommerceTests.php). |

Keep [PHP capability checks](PhpSafety.php) read-only and limited to an unlocked administrator session. The report describes the PHP process handling the web request. A separate CLI process can load a different configuration. Never include credentials, environment dumps or private filesystem paths in alerts.

[Routing downloads](RoutingDownloads.php) generate configuration text for an administrator to review. Keep downloads behind the same authorization as General settings. Treat path input as untrusted. Avoid copying request headers or submitted configuration into server directives. Test a root installation and a nested installation with the normal routing probe before enabling readable URLs. See [friendly URL setup](URLS.md) and [PHP deployment checks](PHP-SAFETY.md).

## Build a native add-on

Start with the [package example](ADDONS.md#build-a-package) and [dispatcher](Addons.php). A package lives in `addons/package-id/` outside `public/`. The manifest declares the API version, supported releases, settings, dependencies, hooks and actions. The PHP entry point returns closures keyed by the declared operation. Keep package files read-only to the web worker.

- Render permitted data only. Escape every label and value and recheck access before looking up a related record. Never assume that a visitor who can see a widget can see every item it references.
- Use `AddonContext::button()` for member actions. Recheck ownership and permissions for the target in the write transaction. Reserve `get()` and `put()` for small package values. Keep personal information and credentials out of this storage.
- Use the `member.settings` hook for an account preference. For a form with inputs, call `$ctx->formStart('choose')` with a declared action. The optional second and third arguments set the numeric target and CSS class. The helper returns an empty string for guests. The opening form includes the CSRF token, target, package, operation and revision. Add the controls and a closing `</form>`. Validate submitted values inside the action callback and derive ownership from the signed-in member. See [Member flags](addons/member-flags/addon.php).
- The reserved settings key `am:<package-id>:<positive-member-id>` holds a small per-member preference. Account erasure removes that member's entries and uninstall removes the package's entries. Keep secrets and contact details out of preferences. For consent-based features, implement revocation and check the current preference again at delivery.
- Review each release of the PHP and its dependencies. The fingerprint detects changes. A package has the same privileges as the forum process. Test with `CX_ADDONS_OFF=1` and with restricted mode to verify recovery without package callbacks.

The [CLI tools](ADDON-TOOLS.md) can scaffold and validate a package in a development checkout. Use `php console.php addon-create my-community` for a new package and `php console.php addon-validate my-community` after editing it. Build a new archive outside the web root with `php console.php addon-build my-community /private/my-community.zip` and review it with `php console.php addon-inspect /private/my-community.zip`. Enable the PHP tokenizer for code checks and ZIP support for archives. Inspection reads package bytes without running the PHP. See the [implementation](AddonTools.php) and [packaging tests](AddonToolsTests.php).

Declare lifecycle callbacks when installing, upgrading or uninstalling package data. Increment the package data schema when the stored format changes, provide an upgrade handler and rehearse restoration. Test publication events, optional pages and scheduled tasks separately. The operator runs `php console.php addon-tasks` to process due work. Make tasks safe to retry and never assume a signed-in browser or access to a member's session.

Add-ons from other forum platforms need a native implementation. The importer does not convert plugin code. Implement equivalent behavior independently against the native API. For data migration, document each source field and target, remap member and group identifiers, preview skipped records and test rollback against a disposable database. Leave unmapped private content inaccessible.

## Page layouts and ordering

Register a public page type in `PageLayouts.php` and resolve it explicitly in `pageLayoutType()` when a route has more than one view. `Views.php` renders the slots around the authorized view. Custom pages use their numeric ID. A single layout is stored as a revisioned JSON setting. Keep viewer-specific block output out of shared caches. Sensitive and administrative routes have no page layout.

`PageLayoutAdmin.php` and `Content.php` share pointer controls in `app.js`. A drop submits the complete ordered set of IDs for each slot under the existing administrator, CSRF and transaction checks. The server reloads content and audiences independently. Run `php PageLayoutTests.php` to exercise editing, visibility, stale saves, menu ordering and fallback behavior.

A new block has no saved position until creation. `pageLayoutPreview()` in `PageLayouts.php` checks administrator access and the current revision, validates the draft through `pageLayoutInput()` and returns private, non-cacheable JSON. Use `pageLayoutBlockHtml()` for the preview and published markup. Test cancelling a draft, switching a filtered listing to another layout, saving from a stale tab and retrying after an interrupted save. Check the guest view independently.

## Standalone donation goals

Schema 24 adds `topics.lock_at`. [TopicLocks.php](TopicLocks.php) interprets zero as the site inactivity rule, -1 as exempt and a positive value as a UTC deadline. The database `locked` flag retains manual and imported locks. Use `topic()` for the effective state, including when authorizing writes under the existing transaction. For lists, load the policy once and pass the same time and policy to `TopicLocks::locked()` for every row. Run `php TopicLockTests.php` to exercise permissions, time zones, moderation and expiry.

Schema 23 adds `donation_goals` and `donation_gifts`. `DatabaseConfig::installDonationGoals()` calls `restoreDonationGoals()` to recover missing closed goals from the private commerce archive. Only gifts matching the source goal and currency contribute to its opening balance. Repeating the restoration leaves existing goals intact.

`donationGive()` in `Donations.php` links a one-time order to a goal using a unique request key. Keep the signed review, amount validation and replay checks together. `donationGoalTotal()` includes the opening amount and completed manual orders or matching paid live transactions. A donation block must still pass the store and goal checks in `donationGoalCard()`. Run `php DonationTests.php`, `php CommerceImportTests.php` and `php PageLayoutTests.php` after changes. Verify payment provider behavior separately in a sandbox.

## Test navigation and the store catalog

Check navigation with touch, a mouse and a keyboard. Open a second menu before the first transition ends and verify that only the active menu accepts input. Repeat with `prefers-reduced-motion: reduce` and confirm that the same controls work without motion.

The [complete migration fixtures](InvisionMigrationTests.php) exercise categories that contain only recurring plans. Keep the numeric source category ID separate from its display label. Product and plan IDs can overlap, so verify that each catalog row opens the correct editor.

## Test filtered listings and sign-in returns

Keep read-only filters in a GET form with class `filters` and the current `p` field. The client limits automatic updates to recognized listings. The normal PHP renderer checks visibility for each request. Test rapid changes, a slow response, Back and Forward, a nested installation, and the no-JavaScript form. The footer sends its normal CSRF-protected preference form with `X-CommunityEx-Pick: 1`. Only a successful preference save returns the JSON acknowledgement.

Sign-in links carry a random key. `FriendlyUrls::rememberLoginPage()` stores up to 20 approved display destinations within the session. Use `php LoginIdentityTests.php` to check return paths. Never save an arbitrary URL or replay a form, file transfer or external link.

## Trace a topic or conversation update

The page renderer emits a session-bound discussion key and a visible entry ID. The browser checks the current URL using a same-origin GET with an X-CommunityEx-Watch header. The router rechecks the session, deployment profile, board or participant membership and visibility on each request. A quiet poll returns 204. A change returns the destination page number. Loading that page reuses the standard renderer and read tracking, without incrementing topic views or extending session idle time. Keep each response private and uncached.

Run **php EditorTests.php** to check reader isolation, withheld content, message read status and revoked access. The browser posts the normal form with the session-bound discussion key in the X-CommunityEx-Reply header. A successful transaction returns a permalink or an approval notice. A second authorized read uses the permalink to get the correct page. Background reads defer the read receipt until the visible cursor catches up. Keep these requests uncached.

The stream keeps existing articles mounted when appending replies on the same page, then emits `cx:discussion` for quote and copy controls. The form emits `cx:reply-sending`, then `cx:reply-sent` or `cx:reply-failed`. Use the success event’s `detail.unchanged` flag before clearing text. Keep the composer and upload queues outside the stream.

## Trace a chat request

Read the [chat guide](CHAT.md), then follow [ChatViews.php](ChatViews.php) and [chat.js](chat.js) through the signed-in page and poll endpoint. Both call `chatState()` in [Chat.php](Chat.php). Apply the same room visibility rules to unread counts, replies, search, pins and reports. Recheck the session and room for each poll. A visitor who loses a role, group membership or direct chat access must lose access to subsequent responses.

Run changes through the normal POST gate and `chatChange()` inside `atomic()`. The client acknowledges the last displayed message using a separate form. Keep the read cursor monotonic and verify the message belongs to that room. Background poll, read and typing traffic must not extend the authenticated session. A direct chat uses the inbox's conversation allowance when opened for the first time and its message allowance on each send.

[ChatSchema.php](ChatSchema.php) provisions storage during a fresh installation or via `php console.php chat-setup` on an upgraded site. Run it outside a MySQL write transaction. Core schema 24 does not imply that chat storage exists. Check `chatInstalled()` before using optional tables. Apply retention on reads, exports and cleanup. Include changes in the [erasure review](PRIVACY-ERASURE.md) and test preservation holds.

## Add a small feature

Suppose you want a new announcement setting.

1. Decide who can view and edit it. Define how an empty value, invalid UTF-8, a missing field and a stale form should behave. Reuse the typed settings and validation patterns in GeneralSettings.php.
2. For a new screen, add its display title and rendering case in Views.php. Add a discoverable link in the appropriate administration section. Use `form()` for the anti-forgery token and action name.
3. Validate every submitted field and authorize the actor on the server. Use `field()` for bounded strings. Check allowed values and numeric ranges explicitly. Use placeholders in `one()`, `rows()`, `query()` and `value()`. Select SQL identifiers from fixed code-owned lists.
4. Recheck the current user and permissions inside the write transaction. Keep external requests, large file transfers and provider redirects outside that transaction. Record a concise audit event without the submitted content or secrets.
5. Escape member text with `esc()`. Use `cxHtml()` for translated interface labels. Check [language packs](LANGUAGES.md) and long labels at a narrow viewport. Keep trusted editorial markup separate from user submissions.
6. Return a local destination, then reload the saved value through the normal read path. Test the stored value as an administrator, a member and a guest, including direct links.
7. Update the corresponding section of the [administrator manual](ADMINISTRATOR.md) and document any environment variables, recovery steps and compatibility considerations here.

Edit asset sources at the repository root. Run `php console.php build` after changing them. The build replaces generated copies in `public/`. Review cache versions when a script depends on new markup.

## Testing concurrent reads

The 0.3.31 homepage test used 50,000 fictional accounts, 20,000 topics and 150,000 posts on 40 boards. Four boards had restricted access. The Windows loopback fixture used MySQL 8.4, PHP 8.3 with OPcache, both count caches at 60 seconds and one PHP worker per independent cookie jar. Eight simultaneous signed-in readers waited for the entire HTML response at each iteration. The median and 95th percentile went from 696 and 765 ms on the previous development build to 96 and 107 ms. This measures warm homepage requests only. It excludes TLS, assets, browser rendering and the cost of sign-in.

When changing the recent-discussions query, compare the first five results with a single ordered reference query. Include equal timestamps, hidden replies, topics with no visible posts and public boards under restricted parents. Test with the same viewer permissions on each run.

For discussion pages, check the first page and a later page as a guest, member and moderator. The query selects visible IDs in creation order before loading bodies, signatures and author details. Keep the same ID tie-breaker in both orders. Check the public description separately since a moderator may see additional posts.

Run `php PostWriteTests.php` to exercise the gap between duplicate screening and the locked save. For a timing run, use separate sessions, follow each redirect and check the exact saved post anchor and notification count. Report the POST and follow-up GET separately. A 0.3.32 development run with four writers on the loopback setup above reduced the median complete reply in a 20,006-post topic from 804 to 183 ms. Most of the saving came from loading the last page. Ordinary replies were similar at 145 and 147 ms. These figures describe a disposable test, and hosting results will vary.

Use a disposable installation for load tests. Keep production traffic bounded and check each response for the expected status and body. Measure first visits with separate cookie jars, then request gallery thumbnails in parallel with one session. On MySQL, check the change in the InnoDB deadlock counter during simultaneous guest arrivals.

The database integration suite compares GET and HEAD using signed-in and guest sessions. HEAD must preserve topic views, read positions, inbox state, followed download revisions and the member’s last activity. Reaction and attachment queries must stay within the visible page, even when the next post is hidden.

## Permission and session rules

- Start with the current viewer and the permitted board tree. Reuse `board()`, `topic()`, `post()` and participant checks. Apply the same visibility rules to search results, counts, feeds, files, notifications and embeds. Test a public child of a restricted parent.
- A forum sign-in establishes identity. An administrator must confirm the password again before gaining administrative access. `AdminSession::resolve()` checks the current role and a 20-minute grant bound to the user ID and account version. Use the resolved `$admin` and `$staff` flags. Eligibility alone only permits prompting.
- Successful unlock and explicit lock both rotate the session ID and form token. Expect stale forms to fail. Test password changes, role removal, other sessions, timeouts and blocked accounts. See [AdminSessionTests.php](AdminSessionTests.php).
- Follow [file budgets](STORAGE-BUDGETS.md), [group limits](GROUP-LIMITS.md) and [publishing controls](PUBLISHING.md). Use private storage and permission-checked file handlers. Keep secrets out of public assets, error pages, query strings and audit payloads.

## Verification challenges

Trace the [CAPTCHA policy](SECURITY.md#verification-challenges) through [SignupGuard.php](SignupGuard.php), [Forum.php](Forum.php) and [Pages.php](Pages.php). Allow unlocked administrators to supply public site keys and the expected hostname where the server has no override. Keep private keys in the service environment. Resolve the same effective provider for the rendered widget, route-specific Content Security Policy and server verification. Use fixed verification endpoints. A visitor’s form may supply a response token only.

Keep [SignupGuardTests.php](SignupGuardTests.php) independent of live credentials. Use simulated verification responses to test each provider. Cover configuration precedence, incomplete key pairs, hostname mismatches, wrong Turnstile actions, rejected and expired tokens, malformed responses and provider outages. Test registration separately from optional member login and confirm that administrator unlock still requires its own password.

## Registration notices and publishing rules

[SignupPolicies.php](SignupPolicies.php) renders and validates privacy and terms independently. Save through the normal administrator-only write transaction. The form stamp tracks the notice text and configuration version. A stamp detects stale forms and never substitutes for the CSRF token. Optional legal text is escaped at the point of output. When a response is required, a pending application carries a versioned receipt in the existing digest field. The original confirmation hash is passed unchanged to the password verifier. No raw confirmation code or notice body is written to the receipt. Account creation and the associated audit entry commit together. Existing pending registrations remain usable.

[ApprovalPolicy.php](ApprovalPolicy.php) resolves explicit member settings first, then all group memberships, then the site default. It validates administration access, target scope and the current revision before saving. A publication exception never grants access to the category or forum. [PostApprovals.php](PostApprovals.php) and [DownloadApprovals.php](DownloadApprovals.php) use the existing integer visibility columns. Zero means visible and one means ordinary hidden content. Two is pending review. Three marks a declined post. Never toggle a review state as a boolean. Recheck the audience and submission at decision time. Keep admin clients, web workers, notification workers and CLI code on the same release. Rehearse any rollback with the matching database snapshot.

[MemberPackages.php](MemberPackages.php) accepts new files through the HTTP upload path only. It rechecks category access, content type, group limits, quota and approval inside the write transaction. The default installation disables submissions. Enable uploads only on a test installation when exercising this workflow. Run [signup](SignupPoliciesTests.php), [policy](ApprovalPolicyTests.php), [post](PostApprovalsTests.php) and [download](DownloadApprovalsTests.php) tests alongside the full suite.

## Registration IP lists

Trace the [optional registration IP lists](ABUSE-LISTS.md) from `?p=guard` through `guardPage()` and `registrationAdmin()` in [Accounts.php](Accounts.php). The registration path calls `SignupNetworks::reason()` in [SignupNetworks.php](SignupNetworks.php) before the general spam switch. Both sources default to off. Keep address matching local to registration. An exception skips the two list checks only. Preserve site-wide blocks, ordinary registration safeguards and separate member and administrator authentication.

Use the dedicated CLI refresh or the [scheduler](TASKS.md). Keep network requests outside signup processing. Run `php ScheduledTasksTests.php` to check triggered work, locks, local-only feeds, failure recovery, permissions and request tickets. Fetch only the fixed Spamhaus Project DROP IPv4 and IPv6 JSON feeds when enabled. Keep attribution and publication dates with cached data. Registration must work without a provider connection. The administration screen should report a missing or expired cache while other safeguards continue. Use the existing `guard_events` reason counts without recording applicant IPs or emails.

Use synthetic addresses and fixture feeds in tests. Cover exact IPv4 and IPv6 matches, CIDR boundaries, exceptions, disabled sources, missing cache, expiry after 72 hours and independent spam checks. Confirm a listed client cannot create an account but an existing member on that network can still sign in. Keep production lists and real applicant data out of fixtures.

## Change the database or an importer

The current schema is **20**. Inspect `connect()` in Database.php before editing schemas. The first connection to an older SQLite database may migrate it. Back up with matching old code first. Use `php console.php backup FILE` only for SQLite. Follow [server recovery instructions](UPGRADE.md#server-database-snapshot) for other engines.

The engine choice applies to a new `CX_DATA` directory. An existing `community.sqlite` selects SQLite. A server installation saves `database.json` and matches its private site identifier and the application schema version against `cx_install` on every connection. Fail closed on a mismatch or a missing server. Avoid fallback databases. Treat the entire JSON file as a secret.

[Installer.php](Installer.php), [SetupWeb.php](SetupWeb.php) and the headless `install` command use the same installation logic. Keep the owner and initial settings in the seed transaction. MySQL schema creation can commit independently, so recovery from a failed setup must preserve any partially provisioned database for inspection.

For a structural change, update the SQLite initializer and migrations, [MysqlSchema.sql](MysqlSchema.sql) and [PgSchema.sql](PgSchema.sql) together. Preserve `-- cx-statement` boundaries between server statements, including complete trigger definitions. Add ordered migrations for supported installations and update the schema version. Test fresh setup, upgrades from supported snapshots, an interrupted or rejected change and a repeat connection. Verify foreign keys, hierarchy and post ownership with `php console.php check` and focused assertions. Follow [upgrade and rollback](UPGRADE.md) for a restore rehearsal.

Test query changes on each engine. Pay particular attention to generated IDs, Unicode comparisons, binary attachments, writes that touch unique keys, nested transactions and permission checks after a rollback. Only adapt application-owned SQL. SQL backup readers use local SQLite staging, so keep `pdo_sqlite` available even when testing a server destination. Run the importer against synthetic data with private temporary storage.

The [complete community import](InvisionMigration.php) shares the main transaction and installation lock. Optional readers use savepoints. Unsupported data can hold one module for review. Unexpected failures abort the job. The [account reader](InvisionAccounts.php) checks the original backup digest and matches source identity, group grants and eligibility before storing hashes. Keep credential material out of portable snapshots, reports, tests and logs. Run `php InvisionMigrationTests.php` for both SQL versions, directory rules, owner choices, theme activation, file grants and rollback.

Full store projection runs in the same transaction as the private catalog import. The standalone command remains private. Review [the migration tests](InvisionMigrationTests.php) for both SQL versions, confirmed bylines, receipt mapping, privacy text, login history and gateway-off behavior.

Review [migration mapping](MIGRATION.md) and [password transfer](PASSWORD-IMPORT.md) before touching adapters. Use tiny synthetic fixtures for prefixed tables, special characters, deleted members, hidden content and unsupported records. Compare preview and apply counts. Reconcile rejected rows without publishing private identifiers. Verify historical commerce records remain separate from active orders, payment secrets and provider billing agreements. See [commerce imports](COMMERCE-IMPORT.md).

### Media and external downloads

In [Catalog.php](Catalog.php), `downloadAccessNotice()` checks the package and its category grants before showing the sign-in prompt. Keep file names, file IDs and paths out of the guest notice. `returnDownloadId()` accepts only a positive numeric listing ID. On successful sign-in, rebuild the listing route locally and check the new viewer’s access. Keep the file request separate. Run `php DownloadTrendsTests.php` for the guest, registration and member paths.

[MediaTransfer.php](MediaTransfer.php) is CLI-only. Keep host selection, secrets and staging paths out of snapshots and web actions. Run `php MediaTransferTests.php`, `php InvisionMediaTests.php` and `php ExternalPackageTests.php` with synthetic data. Follow [Media import](MEDIA-IMPORT.md) for operator profiles and recovery.

[ExternalPackages.php](ExternalPackages.php) binds an outbound click to the listing, session, viewer, target and expiry. Access, review state and quotas are rechecked in the transaction before redirecting. Do not send the external URL through public listing queries, analytics or server-side probes.

## Administrator updater

[UpgradeAdmin.php](UpgradeAdmin.php) checks the unlocked administrator role, session form token, backup confirmation and password. It stores the latest version and check time independently of each administrator’s hidden version. No release action runs in the background. Network and archive operations run outside database transactions.

[UpgradeRelease.php](UpgradeRelease.php) validates the official GitHub metadata, size limits, upload source, digest, archive members and file manifest before any staged PHP runs. Package the release at the archive root. Include `ReleaseFiles.json` as a JSON object mapping every managed relative path except the manifest itself to a lowercase SHA-256 digest. Generate the map from the exact release bytes. Preserve line endings. Do not include built assets, private data or generated site configuration. Attach the named ZIP and its SHA-256 file to the stable release.

[UpgradeEngine.php](UpgradeEngine.php) coordinates maintenance, verifies the current installation, builds a private copy and checks core counts with the target release. It retains the previous managed files, a recovery plan and a SQLite snapshot when applicable. Review the [server database recovery procedure](UPGRADE.md#update-from-github-or-a-zip) before making changes to schema ownership or migrations.

Run `php UpgradeReleaseTests.php`, `php UpgradeEngineTests.php` and `php UpgradeAdminTests.php` against disposable installations. Repeat the web upload with a pinned test package and test the upgrade command against copies from each supported schema. For manual upgrades, test the existing database twice with the new release files. Verify that an active reader, an ambiguous data directory or a web asset collision stops the upgrade before any schema change. Use `CX_UPDATE_OFFLINE=1` for offline fixtures.

## Test and release

Run these commands in a separate clean checkout. Leave `CX_DATA` unset. Enable `pdo_sqlite` and explicitly select `CX_DB_DRIVER=sqlite` for local tests and SQLite CI jobs. The automated suites use disposable databases, sample records and loopback HTTP services.

```sh
php console.php build
php tests.php
php SecurityFlowTests.php
php AddonTests.php
php AddonToolsTests.php
php ChatTests.php
php MysqlTests.php --sqlite
php ManualChecks.php
```

Repeat `php MysqlTests.php` in a separate test environment for each server engine. Set `CX_DB_DRIVER` to `mysql`, `mariadb` or `pgsql`. Set `CX_DB_HOST` explicitly to `127.0.0.1`, `::1` or `localhost`. Use a fresh, dedicated `CX_DB_NAME` starting with `cx_` followed by 1–52 ASCII letters, digits or underscores. Supply the test port and account through the [installer variables](README.md#unattended-terminal-setup). Leave `CX_DATA` unset. The suite cleans its own temporary files and leaves the test database on the server. Have the operator retire each disposable database after review.

[ChatHttpTests.php](ChatHttpTests.php) runs inside [MysqlTests.php](MysqlTests.php) on the selected engine. It uses separate guest, administrator and member sessions. Run [AddonTests.php](AddonTests.php) for the package lifecycle and failure cases. [ChatTests.php](ChatTests.php) defaults to in-memory SQLite. For each server engine, give `php ChatTests.php --server` a **different, fresh, empty `cx_` database** using the same connection variables. The chat suite installs its own schema and fixtures and leaves that database for operator review.

Use `php -l File.php` for each changed PHP file. Run the tests with and without optional extensions when relevant. Keep real email delivery and live payment credentials off. Test integrations separately in the provider's sandbox, including duplicate callbacks, failed payments and verification errors. See [commerce](COMMERCE.md), [PayPal](PAYPAL.md) and [mail](MAIL.md).

Before tagging a build, update the README, both manuals and the applicable feature guides in the same change. The manual check reads the version from Database.php, verifies both links from the README and checks local file references. It cannot verify the meaning of instructions. Walk through changed workflows on a fresh installation and on an upgraded copy.

Build a clean source archive from reviewed files, check its contents for runtime data and secrets, extract it to a new directory and rerun the checks. Record the exact PHP version, extensions, test results and limitations. Publish a checksum alongside the archive. Include the [MIT license](LICENSE) and keep the deployment-specific configuration separate.

Report security concerns using the [private reporting instructions](SECURITY.md#reporting). Use synthetic data in public reports and pull requests.

## Attachment submissions

[NativeStorage.php](NativeStorage.php) stores new filesystem uploads in UTC month directories. [ProtectedStorage.php](ProtectedStorage.php) validates per-session keys before file and preview delivery. Run `php NativeStorageTests.php` and `php ProtectedStorageTests.php`. Verify the [independent server denial](ADMINISTRATOR.md#choose-where-post-attachments-go) on the deployment as well. Keep the database, approved directories and external media in the same restore plan.

For add-on authors, [custom topic fields and hooks](ADDON-FIELDS.md) describes value validation, review, visibility, supported placements and search. Run `php AddonFieldsTests.php` and `php AddonSearchTests.php` before shipping a package.

The editor posts `attachment[]` as multipart form data. The server still accepts a scalar `attachment` from older clients. When supplied, `attachment_count` must match the complete selection. Never use the browser count, extension or MIME declaration as authorization. `Actions.php` validates PHP upload results and calculates sizes before `saveAttachment()` validates each file and charges usage inside the post transaction. Keep the post and all files in that transaction so a later failure rolls back earlier files and charges.

### Upload transport

The editor sends sequential multipart pieces to the normal form endpoint. Each request carries the session form token. [UploadChunks.php](UploadChunks.php) binds the batch to a signed-in member, session version and random identifier. A private directory lock guards temporary files. The final create or reply request submits the batch identifier and file count. Only the post transaction may turn the batch into attachments. Recheck group limits, formats and bytes there. A failed batch must roll back all associated writes.

Run `php UploadChunksTests.php` against a CLI environment that supports a loopback server. Test the regular multipart path as well. The smaller one-request forms in [app.js](app.js) request a JSON reply with the next local address. Their controllers still use the original form handlers.

### Access diagnostics, scheduled membership and topic discovery

The [analyzer](PERMISSION-ANALYZER.md) is an administrator-only read path. Keep the caller’s session intact. [Group promotions](PROMOTIONS.md) write secondary memberships. Manual membership changes must call `promotionManualChange` in the same transaction. A grant can affect both visibility and quotas. The [related topic lookup](SIMILAR-TOPICS.md) checks the selected board and uses a bounded set of visible topics. The composer sends only the chosen forum, title and tags after an explicit action.

Run `php tests.php` after `php console.php build`. The suite includes [permission checks](PermissionAnalyzerTests.php), [promotion tests](PromotionsTests.php) and [similar topic tests](SimilarTopicsTests.php). Use a disposable installation for any manual run of a membership rule.

[GroupLimitImport.php](GroupLimitImport.php) validates the optional `limits` and `limitsReview` fields on normalized group rows. Adapters translate source-specific sentinels and units. Use canonical integer values or null for inheritance. The accepted keys are defined in `GROUP_LIMIT_FIELDS`, `POST_ATTACHMENT_FIELDS` and [GROUP_QUOTA_FIELDS](GroupQuotas.php). Restrict review codes to the static dictionary. Keep untrusted data and group names out of review messages.

The importer uses mapped local team IDs inside the migration transaction. Preserve the stricter existing cap, or the higher minimum for `download_min_posts`. Per-group KiB and period rules live under `group_quota_<id>`. Authorize the file and validate the range before calling `reserveGroupDownload` with the actual response length. Slot and byte reservations commit together before streaming. A transfer failure can still use the reservation. Run `php tests.php` and [repeat the database suite](MysqlTests.php) on empty, disposable targets when changing these rules.

`GroupLimits.php` reads `group_attachment_<id>` from settings for current memberships with group limits. The group revision protects concurrent edits. Missing keys inherit, zero blocks and the smallest configured value applies independently for each field. The retained allowance counts file bytes on the member's posts. Check [group limits](GROUP-LIMITS.md) and [storage budgets](STORAGE-BUDGETS.md) when changing quota accounting.

Run the HTTP cases in `MysqlTests.php` on each engine. Verify successful topics and replies, an invalid second attachment, legacy submission, group changes, truncated input and downloads. Also test the actual web server and proxy at the configured request limit.

## Writer directory

[Blog writers](BLOGS.md) uses the existing blogs route with a writer filter or an author ID. The introduction setting stores an entry ID. Check current ownership, publication, category access and profile visibility before displaying its title or excerpt. Run `BlogTests.php` for revision, privacy and moderation cases and `MysqlTests.php` for cross-engine publication, search and comments.

## Social sharing

See [Seo.php](Seo.php) and [SeoTests.php](SeoTests.php). Keep preview metadata and sharing links behind the same guest visibility checks. Derive links from the configured HTTPS site address. A member session, request host or private upload must never supply a preview URL. Test a public installation with sharing on, then restrict the source and verify that both links and metadata disappear.

[StructuredSeoTests.php](StructuredSeoTests.php) exercises the rendered JSON-LD, snippet limits, public ancestors and private crawler downloads. [CrawlerPolicyTests.php](CrawlerPolicyTests.php) covers subdirectory rules. Keep user text out of executable JavaScript and always escape script delimiters in JSON-LD.

Keep presentation lookups scoped to a single read request. Bypass the [forum totals cache](ForumCounts.php) for restricted rows and invalidate it within the transaction when changing topic or post visibility. Run `php SiteCacheTests.php`, `php PerformanceIndexTests.php` and `php SessionPolicyTests.php` after changes. Measure guest and member requests separately, including uncached reads.

## Optional sign-in providers

[SocialLogin.php](SocialLogin.php) binds the browser session, flow purpose, current account version and provider to a single-use callback. [ProviderClient.php](ProviderClient.php) uses fixed HTTPS endpoints. The application keys identities to the provider, client ID and subject. Never substitute an email match. Keep network requests outside database transactions. Pending associations use foreign keys and move into the new member account within the activation transaction.

The General settings form submits public client or app IDs through `SocialLogin::settings()`. An operator-supplied ID takes precedence. Prevent editing an enabled provider’s ID or changing it while any linked account or pending application depends on it. Preserve the original ID on secret rotation. Use `ProviderClient::status()` for public setup diagnostics and keep the private secret in the PHP service environment.

Run `php ProviderClientTests.php` and `php SocialLoginTests.php` against the release sources. Both use offline fixtures. Run the four database checks and the [provider sandbox checklist](SOCIAL-LOGIN.md) before deployment.

## Profile and migration checks

Schema 22 adds the parent links in `feedback_replies`. The installer and upgrade both use `DatabaseConfig::replySchema()`. The link table stores two IDs and a byte count for a collapsible quote. Load roots through the download audience check and traverse published descendants only. `restoreFeedbackLinks()` handles old and new imports. Exercise it with `php FeedbackTests.php`.

`stageImportedFeedback()` resolves the author from the source member mapping, including a linked installer. `restoreLinkedCommentAuthors()` repairs missing bylines from retained history inside a transaction. Keep display order independent of the reply graph. Run `php InvisionMigrationTests.php` to verify both SQL import paths.

`feedbackOldestFirst()` controls both the order of top-level entries and the page calculated after a reply. Apply the sort to creation time and then the local ID before pagination. Only the reply graph determines indentation.

The `core_member_covers` history dataset uses the original member ID. Join through the member mapping and check full profile visibility before rendering or serving an image. Only the profile cover endpoint and the avatar preview may discover the image size while reading. Keep the upload mount read-only. Run `php InvisionMediaTests.php` and `php ProfileIdentityTests.php` after changing either route.

Run `php MemberActivityTests.php` for isolated SQLite tests of profile visibility, administrator identity, filtered activity, pagination, login timestamps and file counters. Run `php tests.php` for the full suite including loopback HTTP sign-in. The password fixtures cover both Invision SQL versions and all four other adapters. Only the operator’s separate password pass reads eligible credentials. Keep new adapters out of that pass until their source identity and account restrictions are verified.

Schema 21 adds two counters with zero defaults and the private download_receipts table. The receipt writer distinguishes a complete file response from an external redirect. The reader list checks the signed-in administrator role and file visibility. Reading it never unlocks administration. Schedule `php console.php download-prune` daily. Keep the SQLite transition in `Database.php`, both server DDL files and the operator-only server upgrade in `DatabaseConfig.php` aligned. Ordinary web requests must never run server DDL.
