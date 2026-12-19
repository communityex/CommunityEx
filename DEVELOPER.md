# CommunityEx developer manual

**CommunityEx 0.3.6** · [Administrator manual](ADMINISTRATOR.md) · [Install](README.md#install-communityex) · [Security](SECURITY.md)

Use this guide to set up a disposable forum, trace a request, add a feature and test a release. Start with synthetic accounts and sample posts. Keep production backups, runtime directories, service keys and user uploads outside the checkout.

## Run a development copy

Use a current patched 64-bit PHP 8.5 build. Check the [extension list](README.md#install-communityex) and run `php -m` with the same binary you use for the CLI. The tests also need cURL, local loopback access and `proc_open`. Install GD to cover image processing. No package build step is required.

In a clean checkout, set `CX_DATA` to a new, private, writable directory. Use `export CX_DATA=/absolute/path/to/scratch` in a POSIX shell or `$env:CX_DATA = 'C:\dev\scratch'` in PowerShell. Pick a directory that is empty and is outside the web root. Unset any production service configuration in the test shell.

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
| [FriendlyUrls.php](FriendlyUrls.php) | Map readable routes and generate local redirects. Preserve query-string routes for sites without rewriting. |
| [Database.php](Database.php) | Open SQLite, migrate schemas, evaluate permissions and provide parameterized query and transaction helpers. |
| [Views.php](Views.php) and [Administration.php](Administration.php) | Resolve titles, render screens, build forms and map administration navigation. |
| [Actions.php](Actions.php) and [AdminSession.php](AdminSession.php) | Authenticate, renew sessions, verify administrative access and dispatch changes. |
| [Assurance.php](Assurance.php) | Apply restricted-mode controls and record configured security events. |

To trace **General settings**, follow `?p=general` from the title map and rendering switch to [GeneralSettings.php](GeneralSettings.php). The form posts the action `general-settings`. Find its dispatch in [Actions.php](Actions.php), follow the server-side checks, then read the save and redirect paths. A request can be made without first loading a page. Enforce authorization wherever data is read or changed.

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

## Permission and session rules

- Start with the current viewer and the permitted board tree. Reuse `board()`, `topic()`, `post()` and participant checks. Apply the same visibility rules to search results, counts, feeds, files, notifications and embeds. Test a public child of a restricted parent.
- A forum sign-in establishes identity. An administrator must confirm the password again before gaining administrative access. `AdminSession::resolve()` checks the current role and a 20-minute grant bound to the user ID and account version. Use the resolved `$admin` and `$staff` flags. Eligibility alone only permits prompting.
- Successful unlock and explicit lock both rotate the session ID and form token. Expect stale forms to fail. Test password changes, role removal, other sessions, timeouts and blocked accounts. See [AdminSessionTests.php](AdminSessionTests.php).
- Follow [file budgets](STORAGE-BUDGETS.md), [group limits](GROUP-LIMITS.md) and [publishing controls](PUBLISHING.md). Use private storage and permission-checked file handlers. Keep secrets out of public assets, error pages, query strings and audit payloads.

## Change the database or an importer

The current schema is **20**. Inspect `connect()` in Database.php before editing schemas. The first connection to an older database may migrate it. Back up with matching old code first.

For a structural change, add an ordered migration, update the schema version and test fresh setup plus upgrades from supported snapshots. Exercise an interrupted or rejected change and a repeat connection. Verify foreign keys, hierarchy and post ownership with `php console.php check` and focused assertions. Follow [upgrade and rollback](UPGRADE.md) for a restore rehearsal.

Review [migration mapping](MIGRATION.md) and [password transfer](PASSWORD-IMPORT.md) before touching adapters. Use tiny synthetic fixtures for prefixed tables, special characters, deleted members, hidden content and unsupported records. Compare preview and apply counts. Reconcile rejected rows without publishing private identifiers. Verify historical commerce records remain separate from active orders, payment secrets and provider billing agreements. See [commerce imports](COMMERCE-IMPORT.md).

## Test and release

Run these commands in a separate clean checkout. The automated suites use disposable databases, sample records and loopback HTTP services.

```sh
php tests.php
php SecurityFlowTests.php
php ManualChecks.php
```

Use `php -l File.php` for each changed PHP file. Run the tests with and without optional extensions when relevant. Keep real email delivery and live payment credentials off. Test integrations separately in the provider's sandbox, including duplicate callbacks, failed payments and verification errors. See [commerce](COMMERCE.md), [PayPal](PAYPAL.md) and [mail](MAIL.md).

Before tagging a build, update the README, both manuals and the applicable feature guides in the same change. The manual check reads the version from Database.php, verifies both links from the README and checks local file references. It cannot verify the meaning of instructions. Walk through changed workflows on a fresh installation and on an upgraded copy.

Build a clean source archive from reviewed files, check its contents for runtime data and secrets, extract it to a new directory and rerun the checks. Record the exact PHP version, extensions, test results and limitations. Publish a checksum alongside the archive. Include the [MIT license](LICENSE) and keep the deployment-specific configuration separate.

Report security concerns using the [private reporting instructions](SECURITY.md#reporting). Use synthetic data in public reports and pull requests.
