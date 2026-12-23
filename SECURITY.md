# Security and deployment

CommunityEx 0.3.39 uses schema 22. Rehearse on an isolated installation, test recovery and arrange independent review before deployment. The built-in checks cover specific controls and cannot establish that a deployment meets a legal, regulatory or organizational requirement.

## Deployment boundaries

Unlock Administration to review the web process’s [PHP capabilities](PHP-SAFETY.md). The report can identify functions that warrant review. It cannot establish that a server is secure. Test configuration changes on an isolated copy and keep the original configuration available for rollback.

Treat downloaded [friendly URL rules](URLS.md) as configuration examples. Retain server-level access controls and existing HTTPS requirements. Limit PHP execution to the forum front controller, and check that restricted pages remain inaccessible to guests after enabling rewriting.

- Use a patched 64-bit PHP 8.3 or later runtime with Argon2id, PDO with the driver for your chosen database, mbstring, DOM, fileinfo, filter, sessions and zlib. Check the [installation requirements](README.md) for optional modules. Keep PHP, its extensions, your database and the web server updated.
- Choose SQLite, MySQL, MariaDB or PostgreSQL during setup. For server databases, use a dedicated database and credentials per site. Protect `database.json` like a password, exclude it from version control and use verified TLS for remote connections. Follow the [database preparation instructions](ADMINISTRATOR.md#prepare-the-database).
- Serve only the generated **public** directory. Disable directory listings and restrict PHP execution to the application entry point. Keep source files, tests, logs, snapshots, SQL dumps, media libraries and application secrets outside the web root. Keep dynamic pages, file downloads and error responses out of shared caches. The optional [guest statistics cache](CACHING.md) stores only aggregate counts and refresh metadata in the private data directory.
- Set `CX_DATA` to an absolute private directory on a local filesystem. The default is the data folder beside the source. Restrict permissions to the service identity and authorized operators. SQLite uses WAL. Keep the active database, session files, locking and traffic counters off network shares and synchronized drives.
- For a local rehearsal, use the PHP development server bound to loopback and set `CX_LOCAL_ONLY=1`. This setting requires the CLI server, a loopback client and a loopback host. Use a production server with TLS for deployment. Keep PHP errors out of browser responses and protect server logs.
- Use dedicated read-only roots for linked media. Approve writable storage for new attachments separately. Check web server and PHP body-size limits, disk capacity and [storage budgets](STORAGE-BUDGETS.md). The application checks uploaded formats and permits up to 5 MiB per new post attachment or gallery upload. Imported media needs separate review. Apply your own scanning policy to untrusted files.
- Treat a database backup as sensitive. It can contain account details, private messages, historical records, uploaded content, notes and edit history. Protect backups in storage and transit, restrict access and test a full restore.

### TLS and reverse proxies

PHP considers a request secure when its server environment supplies HTTPS or when the operator sets `CX_HTTPS=1`. Set the override only on a backend that can accept traffic exclusively from a trusted TLS terminator. Redirect or reject cleartext requests at the edge. Block direct origin access and validate the requested host.

Configure the web server to resolve client addresses from **only the known proxy addresses** and pass the result as `REMOTE_ADDR`. Strip untrusted forwarding headers before adding the edge’s own values. CommunityEx reads the server address variable directly. A proxy that supplies its own address for every visitor puts those visitors in the same traffic bucket. Test both a legitimate proxied request and a forged forwarding header in staging.

Review [IP blocks and trusted country hints](SITE-CONTROLS.md) after changing proxy configuration. A CIDR block can affect shared connections, administrators and payment webhooks. It applies at the forum entry point and leaves directly served files unaffected. The private database contains blocked networks and staff notes. Define a retention period and remove obsolete rules.

### Traffic limits

[Traffic.php](Traffic.php) checks requests reaching the forum entry point before opening a session or database connection. It tracks fixed one-minute windows. One request counts toward the request limit and, where applicable, the POST and fresh-session limits.

| Budget | Per address bucket | Default per minute | Across this installation | Default per minute |
|---|---|---:|---|---:|
| All requests | `CX_RPM_REQUESTS` | 480 | `CX_RPM_TOTAL_REQUESTS` | 6,000 |
| POST requests | `CX_RPM_POSTS` | 100 | `CX_RPM_TOTAL_POSTS` | 1,000 |
| Requests without a matching session file | `CX_RPM_SESSIONS` | 80 | `CX_RPM_TOTAL_SESSIONS` | 600 |

Set the variables in the PHP server environment. Each accepts `0` or a positive decimal integer of up to eight digits without leading zeros. Zero disables that individual limit. An unset or malformed value uses its default. The restricted readiness check expects all six limits to be positive.

- IPv4 addresses use their full address. IPv4-mapped IPv6 addresses use the IPv4 form. Other IPv6 addresses use their first 64 bits. Unknown addresses share a bucket. The limiter hashes these values into 8,192 slots, so unrelated clients can occasionally share a budget. Shared networks and browsers without cookies can reach the limits sooner.
- The private `CX_DATA/request-window.bin` contains a random salt and fixed-size counters. Keep it writable and support file locking. A depleted budget returns HTTP 429. Counter storage or locking failures can return HTTP 503. These responses include `Retry-After` for the next minute boundary.
- The application also applies [search, publishing and sign-in throttles](SEARCH.md) and [daily publishing limits](PUBLISHING.md). Enforce connection, request body, timeout and traffic controls upstream. PHP may receive or parse request bodies before the application runs. Static files served directly by the server bypass the PHP counters. Test peak browsing, galleries, shared connections and sign-in on your intended server.

Search URLs can contain phrases and display names. Review the retention of browser history, access logs, proxy logs and analytics. Limit access to logs and omit query strings where practical.

## Installation and administration

Administration requires a separate password confirmation after normal sign-in, including any configured second factor. The 20-minute grant is tied to the account and its current sign-in version. Locking administration leaves the forum session open and replaces the session ID and form token. Use Sign out on shared devices. See the [administrator manual](ADMINISTRATOR.md).

**Configuration → [Setup guides](ADMINISTRATOR.md#find-settings-and-setup-guides)** describes operator requirements for locked controls. The web and scheduled PHP processes can have different environments. Supply only what each needs, reload the affected service and check the relevant control again. Keep secret values out of form fields, command history, screenshots and support requests. Readiness checks inspect local configuration. Test actual provider delivery and callbacks separately.

Run `php console.php setup` privately or use `php console.php setup-web` on a fresh private directory for browser installation. The browser key expires after 30 minutes. Keep it out of URLs, shared logs and chat. Restrict access to the setup page. Browser setup is unavailable under the restricted profile.

Keep registration closed on an empty private installation. Use the [import worker](MIGRATION.md#start-the-import-worker) under the same unprivileged account and environment as the web service. Limit write access to the private inbox, staging and job folders to this account and trusted operators. Keep them outside web and synced directories. Database backups may contain private messages, identifiers and password hashes. Verify provenance and checksums before applying. Approve only dedicated [read-only media roots](FORUM-ROOT.md) and restrict changes to the approval list to operators.

Use HTTPS for browser transfers outside loopback. [Set the shared upload budget](MIGRATION.md#browser-upload-limits) to leave room for conversion and recovery, or disable browser uploads with `CX_IMPORT_UPLOAD_BYTES=0`. The budget covers browser transfers. Staged files, expanded data and database growth need separate monitoring. Stop the worker between jobs before upgrades. Check [interruption recovery](MIGRATION.md#recover-an-interrupted-job) before repeating an apply. Remove obsolete working copies according to your retention policy.

Maintenance mode pauses ordinary forum access while allowing administrators to sign in and work. For an offline snapshot, also stop administrative writes, scheduled jobs and command-line changes.

### Native packages

[Add-ons](ADDONS.md) execute native PHP with the forum worker's privileges. A malicious package could read credentials or change any data available to the worker. Audience controls, manifest validation and file fingerprints do not isolate PHP or establish who published it. Review the source and dependencies before deployment. Protect the application tree from writes by the web process. Expose only `public/`. Keep reviewed files, checksums and a matching database recovery copy.

Use **Administration → Configuration → Add-ons** to install, configure and enable packages separately. A package can run code during installation, upgrade or removal. Review every lifecycle operation before installation and test a narrow audience before wider rollout. Changed files require review. To pause execution, set `CX_ADDONS_OFF=1` and reload all affected workers, including the environment that runs scheduled jobs. The restricted security profile pauses packages too. Review logs, correct the installation and retest on an isolated copy before resuming. Include each package's data and external services in your privacy inventory.

### Member chat

Review call diagnostics under **Chat** at `?p=chat-admin#call-setup`. Keep the [TURN](TURN.md) shared secret in the web service environment and configure only approved relay addresses. TURN-only calls fail closed if the relay is unavailable. Direct connections can disclose network addresses to the other participant. The forum HTTPS relay processes the audio on your server. Explain the selected mode to participants before enabling calls.

[Chat](CHAT.md) and direct conversations start disabled. Members need a current sign-in for pages, history, polls and changes. Keep these responses out of shared caches. Avoid logging query strings, which can include search terms. Include chat polling in your traffic budget and check that a background tab cannot prolong a session. Review the roster with online visibility turned off and with a member who has opted out of public statistics.

A group room grants current members access to retained history. Unlocked administrators can access all shared rooms. A moderator needs membership to enter a group room. Direct chat access is limited to the two eligible participants in the application. Database and backup operators can still read stored messages. Inform members that chat lacks end-to-end encryption. A direct block hides the conversation from both people and can be reversed.

Choose a retention window under **Administration → Community → Chat** and schedule `php console.php chat-prune`. The default is 30 days. Expired messages are hidden before physical cleanup. A case hold protects the affected author's chat messages against editing, deletion and expiry cleanup. To suspend these changes across the site, set `CX_ERASURE_HOLD=1` in both the web and worker environments. Preserve any additional evidence separately, including reports, logs and backups. See [erasure scope](PRIVACY-ERASURE.md) and [export scope](PRIVACY-EXPORT.md).

### External services and public content

- Set the public HTTPS address only after reviewing guest access. The [sitemap and RSS feeds](SITE-CONTROLS.md) publish links and topic titles based on guest permissions. Test private parent forums and hidden topics from a signed-out browser. Search engines and feed readers can retain earlier copies.
- Under **Pages → Homepage**, use a published public page with content. Check its links as a guest. Restricting or unpublishing the selected page restores the forum directory.
- Prefer [Safe HTML](BLOCKS.md#safe-html) for sidebar formatting. [Raw HTML](BLOCKS.md#raw-html) uses a sandboxed frame and is unavailable in restricted mode. External images and stylesheets can still contact third parties. Review all resource URLs and test with an administrator-only audience before widening access.
- Review [RSS uploads](RssImport.md) before publishing. Keep `CX_DATA/rss-sources.json` writable only by trusted operators. [Scheduled feeds](RSS-SCHEDULES.md) publish as the subscribing administrator without individual review. Restrict job network access and stop subscriptions if a source or its audience changes.
- Optional YouTube players contact the provider after a reader requests playback. Restricted mode suppresses these players and network advertising.
- Set the public [AdSense](BLOCKS.md) publisher ID under **IP blocks & embeds → Advertising** at `?p=site-controls#advertising`. A server value in `CX_ADSENSE_PUBLISHER` overrides the saved ID. Empty or invalid overrides keep network ads off. The public ID and slot settings cannot grant permission to load ads.
- Require a trusted server-side consent integration to set `CX_ADS_CONSENT=granted` only for verified individual requests. Remove the signal on withdrawal. Never set it site-wide or derive it directly from a browser header or cookie. Keep shared caches from replaying consented responses. Check that signed-in sessions, Global Privacy Control, Do Not Track and requests without verified consent suppress ads.
- Review moderation and retention before [deleting a discussion](SITE-CONTROLS.md#moderation-and-deletion). Hiding an attachment preserves the original. Neither hiding nor deleting a post recalls downloaded copies, quotes or backups.

### Hosted payments

The store and external payments start disabled. Follow the [Stripe](COMMERCE.md#optional-stripe-checkout) and [PayPal](PAYPAL.md) guides to configure separate sandbox credentials and fixed HTTPS base addresses. Keep secrets and webhook configuration in a protected server environment. Exclude keys, access tokens, payment links, query strings and payloads from logs, analytics, source control and backups of application code. Disable live credentials on clones.

**Store settings → Hosted payments** reports local prerequisites and the presence of provider variables. It cannot authenticate provider credentials or verify that events reach the site. If you enable `CX_COMMERCE_GEOIP=1`, use a trusted server module to populate `GEOIP_COUNTRY_CODE` after resolving trusted proxies. The cart estimate is optional and does not determine the tax charged.

Preserve the raw POST body and provider headers at `?p=stripe-webhook` and `?p=paypal-webhook`. Keep the clock synchronized. A browser return never marks an order paid. Stripe requires a signed event. PayPal buyers approve with the provider and confirm the payment in CommunityEx. Investigate failed delivery, check the receiving account and reconcile currency, tax, total and payment reference with the provider before fulfillment. Automated tests simulate provider responses and establish no live payment or tax outcome.

For [recurring Stripe plans](COMMERCE.md#recurring-subscriptions), keep the verification endpoint available while subscriptions exist. Closing enrollment, restoring a database or hiding a [Donate page](DONATIONS.md) leaves provider renewals in place. Resolve cancellations, refunds and disputes with the provider. Review campaign totals separately from payment settlement.

## Standard and restricted profiles

The server accepts `CX_SECURITY_PROFILE=standard` (the default) or `CX_SECURITY_PROFILE=restricted`. An unknown profile blocks the forum web entry point and imported account activation. Operator CLI commands have separate authority. Before switching to restricted mode, turn off `CX_IMPORT_ACTIVATION`, pause its scheduler and review outstanding requests. These settings belong to the server operator. Use matching configuration for web requests and CLI jobs.

| Control | Standard | Restricted |
|---|---|---|
| Signed-in session expiry | 2 hours idle or 24 hours from sign-in | 15 minutes idle or 8 hours from sign-in |
| Guest access | Follows site and forum permissions | Home redirects to sign-in. Guests can access sign-in, its second step and the privacy notice. |
| Authentication | Two-step sign-in when enrolled | Every signed-in account must be enrolled and have a second-step-verified session. |
| Enrollment and imports | Subject to administrator and operator settings | Browser setup, registration, signup approvals, imported-account activation routes, browser imports and browser file uploads are blocked. Disabling two-step sign-in is blocked. |
| Post edits | Set `CX_POST_HISTORY=1` to capture prior text | Previous text is retained and an edit reason is required. |
| Transport and response headers | HTTPS outside supported loopback testing | HTTPS and a usable audit key are mandatory. The app adds one-year HSTS, no-referrer and search-engine exclusion headers. |

### Prepare for a restricted deployment

1. Use a privately isolated standard installation for setup and migration. Close registration, keep content screening enabled, customize the privacy notice and verify the recovery procedure. Finish any required browser uploads or imports first.
2. Enroll every active account with a password in two-step sign-in, including at least one available administrator. Store recovery codes and protect the separate authenticator key. A password alone cannot establish a restricted session. Confirm access in a second session before changing deployment policy.
3. Generate a random 32-byte key using a cryptographically secure generator and supply its 64 hexadecimal characters as `CX_AUDIT_KEY` through a secret manager. The validator also requires at least 12 distinct decoded bytes. Protect it independently of the database. Use the same key in web and CLI environments. Keep it available for backups and verification. Replacing or losing the key breaks continuity.
4. Configure HTTPS, select `restricted` and restart the applicable PHP workers. Sign in with the second factor and perform a controlled administrative action to create a sealed event. Verify that guest access and uploads are blocked. Check session expiry and recovery using test accounts.
5. Open **Administration → Security review** and run the checks below. Correct every unexpected result before use.

```sh
php console.php security-check
php console.php audit-verify
```

The first command reports restricted readiness and exits with code 2 if any readiness item fails. It also verifies the chain when all items pass. The second command verifies the event chain directly. Save the returned `checkpoint` value in separate protected storage. To verify against a previously saved checkpoint, replace the placeholder in `php console.php audit-verify SEQUENCE:SEAL` with that exact value.

[Assurance.php](Assurance.php) chains selected events using HMAC-SHA-256 and verifies linked administrator records and post revisions. Supplying a valid audit key can start sealing in standard mode too. After initialization, keep the key available for subsequent writes. An independent checkpoint helps detect rollback of the recorded history. The chain cannot independently protect against loss of both the database and the verification key or prove that every server operation was captured. Keep separate server logs, monitoring and recovery controls. See the [deployment review guide](REGULATORY-REVIEW.md).

## Identity and access

For [password-protected boards](MIGRATION.md#password-protected-invision-boards), a new Invision SQL import can restore access for explicitly exempt groups with existing read rights. The board password stays out of CommunityEx. Check existing installations separately before changing a group’s access.

Signing in from a download returns the member to the listing. Each file request still checks permissions. The forum sign-in leaves the administration panel locked until the administrator confirms access separately.

### Sign-in identifiers

In **Administration → General settings → Sign in with**, select **Email address** (default), **Username** or **Email address or username**. The username is the current display name. Registration and account recovery still require email. Username sign-in cannot activate an account with an unusable email or bypass two-step verification.

When usernames are enabled, a name that matches another account’s email is ambiguous and rejected. ASCII letters match without regard to case. Other characters require the stored spelling. Both identifiers share the account’s sign-in limit. The settings form checks that each active administrator with a password retains a usable sign-in method. In restricted mode it also checks administrator two-step enrollment. Verify administrator access in a separate session before signing out.

### Verification challenges

Use **Administration → Configuration → Registration & spam** to choose the CAPTCHA provider for registration. The optional sign-in setting also covers the ordinary forum login. Two-step sign-in and the separate administration password prompt retain their own policies.

**Automatic** skips the challenge only for the built-in PHP server on loopback. On other hosts, registration stays unavailable until a provider is configured or challenges are explicitly switched off. **Off** leaves registration policy, rate limits and other spam checks in place. A missing key, unavailable verification service or failed check prevents the protected action.

#### Prepare the provider

Enable PHP cURL, use HTTPS and restrict each site key to the intended domain. Set the private secret in the web service environment. Enter the public site key in **Registration & spam → Verification challenge** or supply it on the server. Keep the secret out of browser forms, source files, command lines and logs. Reload the affected PHP workers after environment changes.

| Admin choice | `CX_CAPTCHA_MODE` | Site key and secret | Additional configuration |
| --- | --- | --- | --- |
| [Cloudflare Turnstile](https://developers.cloudflare.com/turnstile/get-started/widget-management/dashboard/) | `turnstile` | `CX_TURNSTILE_SITE_KEY` and `CX_TURNSTILE_SECRET` | Set the forum hostname. The verifier checks both hostname and action. |
| [Google reCAPTCHA v2 Checkbox](https://docs.cloud.google.com/recaptcha/docs/create-key-website) | `recaptcha` | `CX_RECAPTCHA_SITE_KEY` and `CX_RECAPTCHA_SECRET` | Set the forum hostname. Select a website checkbox key and its matching legacy secret for [SiteVerify](https://docs.cloud.google.com/recaptcha/docs/verify). |
| [hCaptcha](https://docs.hcaptcha.com/) | `hcaptcha` | `CX_HCAPTCHA_SITE_KEY` and `CX_HCAPTCHA_SECRET` | The verifier sends the expected site key with the token. |

For Turnstile and Google, enter the exact public hostname, such as `forum.example.org`, without a scheme, port, path or wildcard. The provider’s site key variable and `CX_CHALLENGE_HOSTNAME` each override and lock the corresponding field when set. Remove the override to use the saved value. Use separate credentials for each provider and environment. CommunityEx rejects known public test keys.

#### Decide who controls the setting

- Leave `CX_CAPTCHA_MODE` unset to let an administrator select a provider. A nonempty server value overrides this selection. Use one of the provider values above or `off`. Check the effective status after saving.
- Leave `CX_CHALLENGE_LOGIN` unset to use the administration checkbox. Set it to `1` to require the configured challenge at member login or `0` to restrict it to registration.
- Existing deployments can continue using `CX_CHALLENGE_SITE_KEY` and `CX_CHALLENGE_SECRET` when `CX_CAPTCHA_MODE` explicitly names the provider and both provider-specific variables are absent. Supply both legacy values together. For provider-specific setup, the private secret always comes from the server and the site key can come from the panel.
- By default the server omits the applicant’s address from its verification request. `CX_CHALLENGE_SEND_IP=1` adds it when available. Review [trusted proxy settings](#tls-and-reverse-proxies) first. The browser still connects to the selected widget provider. Account for third-party scripts and data transfers in the privacy notice.

To transfer provider selection to Administration, keep a working administrator session open. Set the matching provider-specific pair and verify it with the server override still active. Pause registration during the change. Remove `CX_CAPTCHA_MODE`, reload PHP, then select the provider in Administration and choose **Save safeguards**. Check the displayed status and test sign-in before reopening registration. Keep the previous configuration available for rollback.

#### Verify before opening registration

Keep a working administrator session open. Test the challenge on an isolated HTTPS installation with a separate browser session. Confirm the correct widget loads and a missing or expired token fails. Submit a fresh challenge to complete a registration. [Turnstile](https://developers.cloudflare.com/turnstile/get-started/server-side-validation/) tokens expire after five minutes and [reCAPTCHA](https://developers.google.com/recaptcha/docs/verify) tokens after two minutes. Both are single-use. Reload the form to start a fresh challenge.

If the widget is missing, check the effective provider, PHP environment and any additional Content Security Policy sent by the proxy. Allow only the selected provider’s required origins. Check outbound HTTPS access and trusted certificates if verification is unavailable. Before enabling the optional login challenge, test an ordinary account and verify an administrator can still sign in.

### Registration and recovery

Review [scheduled jobs](TASKS.md) and external connections before enabling them. Site visits use a single-use session ticket plus CSRF checks. Use cron-only mode if web workers cannot contact external services. Restricted mode disables web runs, notification mail and RSS publishing. Check the [regulatory review](REGULATORY-REVIEW.md) against your deployment.

Registration starts closed. Review the [verification challenge](#verification-challenges) and [optional registration IP lists](ABUSE-LISTS.md) before opening it. Outside local preview the default signup mode requires manual review. Immediate access skips mailbox verification. Email confirmation needs a verified sender and [working mail transport](MAIL.md). The server’s `CX_MAIL_FROM` overrides the administrator’s sender selection. Confirmation codes are tied to the requesting browser for 15 minutes with up to five attempts.

Passwords use Argon2id. New passwords require at least 15 characters excluding leading and trailing whitespace and must fit within 512 UTF-8 bytes. They must pass basic repetition and common-password checks. Use the exact passphrase at sign-in, including any spaces. Use unique passphrases or a password manager. Members can enroll an authenticator under account settings. Keep the ten recovery codes private. Back up `CX_DATA/two-step.key` separately from the database and retain support for the same encryption provider after a server move.

Imports omit sessions. By default they also omit password hashes and staff grants. The [complete Invision workflow](MIGRATION.md#one-job-for-invision-4-and-5) can directly retain eligible modern hashes and separately restore verified unrestricted group grants on a private installation. Treat the source, new database, inbox, staging directories and backups as sensitive. Validate the source date and account state, including account holds, before cutover. A copied password can remain valid after the original changes. Respond to a compromise on both sites. The separate, time-limited [credential procedure](PASSWORD-IMPORT.md) requires a trusted operator, a matching original backup and an external key. It is available only on unrestricted self-hosted installations. Remove the key and revoke pending credentials before enabling a restricted profile. Review identity, mailbox ownership, bans, validation flags and privileged groups individually. Imported email activation is off by default. Keep it off during a rehearsal with real addresses and in restricted deployments. See [account activation and recovery](MIGRATION.md#6-verify-accounts-and-rehearse-release) for manual recovery and optional mail worker instructions.

Run `php console.php groups` to find local group IDs. Use `php console.php new-group NAME`, `php console.php group USER_ID GROUP_ID` and `php console.php revoke USER_ID GROUP_ID` to manage membership. A group does not confer a staff role. Review every ancestor before changing a forum audience. Private conversations require participant access. Historical moderation cases remain [administrator-only](MODERATION.md).

The administrator dashboard shows pending work, including deletion requests, reports and registration applications. Review these queues directly even if email is enabled. [Optional email updates](NOTIFICATIONS.md) require separate opt-in and mailbox verification. Messages contain generic prompts and site links. The mail transport receives recipient addresses. Review log access, retention and queued preferences after a restore.

Use `CX_MAIL_TRANSPORT` to enforce a delivery method or leave it unset to let an unlocked administrator choose an available method under [Email settings](MAIL.md). Keep relay hosts, ports and credentials in private server settings. The operator must enable `CX_NOTIFICATION_MAIL=1` for both web and worker processes before administrators can pause or resume updates. A pause preserves member choices and can leave messages already in transit. Registration and imported activation run separately. Restricted and maintenance modes pause notification delivery.

### Profile content

Review [avatars and signatures](PROFILE.md) under **Manage members**. Configure allowed image formats and upload budgets. Uploaded images are decoded and stored as new square PNGs. Imported photos can still use linked media. Members choose whether to publish signatures. A published signature can appear on existing posts as well as new ones. Verify profile visibility, moderation and removal with separate accounts.

## Online visibility

Open **Administration → General settings**. Choose **Count a member as online for** to set a 5, 15, 30 or 60 minute activity window. The default is 15 minutes. Under **Who’s online**, choose one mode.

| Mode | What visitors see |
| --- | --- |
| Members and guest count | Eligible online members and one aggregate count of recent guest sessions. This is the default. |
| Members only | Eligible online members, with guest counting disabled. Guests can still see the public member list. |
| Off | The online panel and online directory filter are unavailable. Guest counting stops. |

The panel follows the **Member Statistics** sidebar block and links to the online member directory. It lists up to eight recent names. Only listed, unblocked accounts with public statistics enabled contribute to online names and member counts. Members can clear **Include my account in public statistics and online lists** under **Privacy and your choices**. This choice leaves existing posts and their bylines intact.

Guest totals estimate sessions. One person using two browsers may count twice. A random session marker is refreshed at most once a minute on eligible guest page requests. The count excludes markers outside the selected activity window. The marker record contains no IP address, session ID or visited URL. It expires after one hour and cleanup can occur later. Signing in removes that session’s marker. Saving either mode without guest counts clears stored guest markers. Other session, traffic-limit and server logs have their own retention policies.

Check the panel signed out and with a member who has opted out. Review [browser language preferences](LANGUAGES.md) and online activity in your [privacy notice](PRIVACY.md). Avoid shared caching of personalized HTML. [Guest statistics caching](CACHING.md) controls member totals separately.

## Privacy and operator requests

Customize the [privacy notice and request workflow](PRIVACY.md) for the actual installation, including the responsible organization, contact method, services, retention and backups. Review listing and public-statistics preferences separately. A profile preference does not remove existing contributions or historical records.

Treat the optional [Commerce history](COMMERCE-IMPORT.md) and its backups as private financial records. The `--history` projection excludes payment credentials, API keys, recurring subscriptions and billing agreements. Settled totals and source identifiers remain sensitive, including records without a local member link. Review those records and external provider records separately for each privacy request.

- For a verified access or export case under review, run `php console.php privacy-export CASE_ID`. The CLI stages a private file under `CX_DATA/exports`. Review the content, recipient and delivery channel before release. Neither automatic delivery nor case closure occurs. See [private export scope](PRIVACY-EXPORT.md).
- For a verified deletion case, `php console.php privacy-erase CASE_ID` previews the proposed core account anonymization. Protect the confirmation token, review holds and retained records, and follow the [anonymization procedure](PRIVACY-ERASURE.md) before any irreversible step. Review imported archives, media, backups and external systems separately.
- Treat case notes, verification evidence, old post revisions, exported files and audit data as sensitive. Limit access and review retention and preservation requirements. Never store passwords, recovery codes or original identity documents in case notes.

## Operational checks

1. Pause traffic and workers. Take a recovery copy with the installed version. A first connection from newer code can upgrade an older SQLite schema. Follow the [upgrade guide](UPGRADE.md) when moving from schema 21 to 22.
2. For SQLite, back up to a new protected file with `php console.php backup PATH`. For server databases, use the engine’s native backup tools and preserve the matching private configuration. Preserve linked libraries, native upload folders, path configuration, authenticator and audit keys, and applicable private operational keys separately. Test an isolated restore.
3. For a manual upgrade, set `CX_DATA` to the intended private directory. Run `php console.php upgrade-existing --backup-confirmed` from the new release, then `php console.php check` and compare source totals. Run `php tests.php` in an isolated checkout. Check denied access through search, direct links, private messages, profiles, files and notifications using separate roles.
4. Measure a representative workload on the intended host. SQLite serializes writers. Keep the original system available for rollback until cutover is accepted.

## Reporting

Please keep vulnerability reports and reproduction details private. Use the repository’s private security reporting channel if enabled. Do not include live data, credentials or member information.

## Optional sign-in providers

[Social sign-in](SOCIAL-LOGIN.md) is off by default. Register distinct callback URLs, use strict HTTPS, suppress callback query strings in logs, and restrict the PHP environment and outbound access. Review consent, retention and account recovery. Revoke the application at the provider if it is compromised. Keep an independent password login for administrators.

Only public client or app IDs belong in **General settings → Social sign-in**. Supply the matching secrets in the PHP service environment. A server ID overrides the saved ID. The form locks IDs for enabled providers, linked accounts and pending applications. Preserve the original ID when rotating a secret. Changing the client ID changes which provider identities can sign in.

## Software update access

A verified release executes PHP and can migrate the site database. Keep the application tree read-only for web workers when deployment is operator-managed. Use a separate system identity for deployment. Restrict access to the private upgrade and recovery directories. Review the [release trust model and backup procedure](UPGRADE.md#update-from-github-or-a-zip). Audit GitHub account and publishing access separately. HTTPS asset digests cannot detect compromise of the publishing account itself.

## File migration and external links

Use dedicated read-only sources and a private, offline staging folder. Verify the SFTP host fingerprint separately. Require trusted TLS certificates for FTPS. Plain FTP exposes the login and file contents. Keep profiles, keys and [media reports](MEDIA-IMPORT.md) outside web and source directories. Never use reusable secrets in [outbound download links](ADMINISTRATOR.md#external-downloads). Anyone following a link can retain it.

### Member profile access

An administrator’s ordinary forum session can read email addresses on accessible profiles and download history on accessible files. Locking the panel leaves these details visible. Administration and account management still require a separate unlock. Sign out before leaving a shared device.
