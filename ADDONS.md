# CommunityEx add-ons

CommunityEx includes fifteen optional packages. All start disabled. The packages use the existing settings table. Applying Search window also creates or updates the optional SQLite search index and its triggers. See the [administrator manual](ADMINISTRATOR.md) and [developer manual](DEVELOPER.md) for installation and recovery.

## Turn on a bundled package

1. Sign in to the forum and unlock **Administration → Add-ons** with your administrator password.
2. Open **Package details** and check the PHP requirements, version, dependencies, placement, tasks and callbacks. Select **Install** after reviewing the code. Installation can run a setup callback. The package starts disabled.
3. Under **Settings**, choose an audience and display order. Lower numbers appear first, then package identifiers in alphabetical order. Save the package options.
4. Select **Enable**. Check the forum as a member and as a signed-out guest. Check a member outside the specified group when using a group audience.

| Package | Where to check | Options and behavior |
| --- | --- | --- |
| [Search window](addons/search-window/addon.json) | Administration dashboard | Choose how many days of posts to index. [Apply the window](#search-window) from the command line. |
| [Member reminders](addons/member-reminders/addon.json) | Account settings and administration dashboard | Members request invitations and administrators [review batches](#member-reminders) before delivery. |
| [Notification control](addons/notification-control/addon.json) | Account settings, header and notifications | Set [alert rules](#notification-control) and restrict optional email categories by audience. |
| [Member flags](addons/member-flags/addon.json) | Account settings, directory, topics and profiles | Members pick a [flag](#member-flags) and can remove it at any time. |
| [Campaign progress](addons/campaign-progress/addon.json) | Forum sidebar and administration dashboard | Configure [Donate](DONATIONS.md) first. Visitors see eligible offers and the shared one-time goal. Administrators can see settled order counts. The add-on uses existing checkout and billing settings. |
| [Sponsor rotation](addons/sponsor-rotation/addon.json) | Directory, forums and topics | Set a name and HTTPS destination for each sponsor. Optional UTC dates, forum, audience and relative weights determine which message appears. A zero weight pauses a sponsor. The package stores no visit or click history and skips requests carrying DNT or GPC. |
| [Formatting kit](addons/formatting-kit/addon.json) | Post editor, quick replies and previews | Order the toolbar buttons, choose the basic BBCode option and optionally map a custom tag to a supported format. |
| [Member presence](addons/member-presence/addon.json) | Topics, lists and member directory | Set the marker shape, colour and label. Only members with visible activity within the existing time window qualify. No new tracking is required. |
| [Notice board](addons/notice-board/addon.json) | Forum directory, topics or both | Set the headline, plain-text message and optional HTTPS link. The first and last dates are inclusive UTC days. Leave either blank for an open end. |
| [Open questions](addons/open-questions/addon.json) | Directory sidebar | Choose how many days to look back, the number of results and the order. Each listed topic has one visible post, accepts replies and belongs to a forum this viewer can read. |
| [Event clock](addons/event-clock/addon.json) | Directory sidebar | Set the horizon and time details. The countdown updates on page load. It uses calendar visibility and the event’s own time zone, including recurring events. |
| [Reading time](addons/reading-time/addon.json) | Beneath post content | Set a minimum word count, estimated reading speed and optional word count display. Estimates approximate unspaced East Asian text and omit web addresses. |
| [Community goal](addons/community-goal/addon.json) | Forum directory | Choose a challenge, target and button label. Each eligible signed-in member can log one contribution every 24 hours. Use a new campaign number for a new challenge. Its first contribution replaces the old total. |
| [Support details](ADDON-FIELDS.md) | New topic, first post and search | Add searchable platform and version fields. Choose the audience before collecting values. |
| [Community pulse](addons/community-pulse/addon.json) | More → Community pulse | Show seven UTC dates of public activity, including today. Optionally link the latest public contribution made since activation for up to 24 hours. The page checks visibility again after a post is hidden or a forum becomes private. |

The directory is the forum list, including when a custom page is the homepage. The event and question cards hide when there are no matching results. Community goal records one total and a campaign number. Expiring forum rate-limit records prevent repeat submissions. It is intended for informal participation and does not verify completion.

An audience can be everyone, guests, members, staff, unlocked administrators or one member group. Choosing **Guests** hides all signed-in views, including the administrator’s. Only a signed-in member can submit a package action, so choose another audience for interactive packages. Audience settings cover presentation, page access and member actions. Publication observers and scheduled tasks run for the installation.

The [topic field and hook reference](ADDON-FIELDS.md) includes the manifest format and placements on boards, topics, posts, profiles, downloads and the administration dashboard.

### Configure the editor

Under **Formatting kit → Settings**, enter button names in the desired order. Try `spoiler, mark, kbd, sup, sub, small`. To add a hint button, set **Custom tag** to `hint`, choose **Highlight** and include `custom` in the order. Use a unique name beginning with a letter. The optional basic tags are `[b]`, `[i]`, `[u]` and `[s]`. Full posts and quick replies use the same controls.

Select text and choose a button. In **Preview**, `[kbd]Enter[/kbd]` displays a keyboard key and `[spoiler]Answer[/spoiler]` gives the reader a reveal control. Tags work within one line. Fenced code and inline code keep their literal text. Spoilers hide text visually and provide no confidentiality. The audience controls shortcuts only. Every reader can see the formatted post. Disabling the package, removing an alias or turning off a format makes that syntax visible as plain text. Private messages use their original editor.

## Search window

Use this when a large SQLite FTS5 index takes too much space. Check `php console.php search-index status` first. Other database engines keep their existing search behavior. Set the window from 1 to 3,650 days, with 180 as the default. Searches can still find older posts within the visitor's permissions. Scanning older posts can take longer.

Back up the database. During a quiet period, run `php console.php search-index refresh` to apply the initial window or a changed setting. Rebuilding can delay writes. Check the status again and try a search for an older discussion. Schedule `php console.php addon-tasks` daily to advance the applied window.

Pausing or uninstalling leaves the existing boundary in place. Run `php console.php search-index build` for a full index or `php console.php search-index remove` for ordinary search without the index.

## Member reminders

Set the forum's public HTTPS URL, configure email updates and choose **Members** or **Everyone** as the package audience. Regular members with verified email updates can request reminders in **Account settings**. They can stop them there. Imported accounts, staff and blocked members are excluded. Enabling the package alone sends no mail.

In **Administration → Review invitations**, preview the message and review counts for inactive contributors, members who never posted and members who never returned. Choose a group to queue a batch. The inactivity thresholds, minimum interval between invitations and batch size are configurable. Queued invitations expire after 24 hours.

Run `php console.php member-reminders` for a dry run. Use `php console.php member-reminders --send` to deliver the reviewed batch. The command rechecks eligibility and consent before sending. Stopping email updates also stops reminders. The add-on never deletes inactive accounts.

## Notification control

Under **Administration → Add-ons → Notification control → Settings**, choose the audience. Start with **Members** or a test group. For each of the three forum alerts, select **Member choice**, **Always on** or **Always off**. Save the settings and enable the package.

| Control | Effect |
| --- | --- |
| Replies to followed topics | Shows later posts in the notification list and unread total. |
| New topics in followed forums | Shows the opening post in the notification list and unread total. |
| Unread private message indicator | Shows the unread indicator on the inbox icon. Messages remain available in the inbox. |

Members use **Account settings → Forum notifications**. Their previous choices return when a locked option becomes editable again. Muting an alert leaves follows intact. The notification list hides muted items, so **Mark all read** skips those categories. Unread items can reappear when a member turns alerts back on.

[Email updates](NOTIFICATIONS.md) have independent choices for replies, new topics, downloads and administration queues. Administrators can disable a category for an audience. Only a member can opt in and confirm the mailbox. The worker checks the recipient’s current role and group membership before delivery. Disabling or pausing the package restores ordinary forum behavior, including eligible emails that members already requested. Uninstalling removes the package’s saved alert choices.

## Member flags

Open **Account settings** or **More → Member flags** to select or remove a flag. The add-on offers 249 choices. It never looks up a member's location. Only listed, unblocked members who share public statistics can appear in the results. The directory and sidebar show counts, and profiles and posts can show the selected flag.

Built-in graphics work offline. The [country-flag-icons](https://www.npmjs.com/package/country-flag-icons) artwork is bundled under its MIT license in the package. Administrators can also choose two-letter codes or device emoji. Some systems show emoji as two letters.

## Install third-party code and apply updates

**Review every line of PHP before deploying a package.** It runs with the forum worker’s permissions, including access to private data and the database. Only trusted server operators should write the application directory. Keep the web root at `public/` and give the PHP worker read-only access to `addons/`. CommunityEx discovers local packages. The administrator interface has no PHP uploader or remote installer.

1. Back up the application and database. Test the package and its dependencies on a disposable forum.
2. Copy the reviewed files to `addons/package-id/addon.json` and `addons/package-id/addon.php` beneath the application directory. Each package contains just those two regular files. Remove editor backups and avoid links. Use identical file bytes and line endings on every worker.
3. Refresh **Add-ons**. Invalid packages show a diagnostic. Install required packages first and enable them before their dependents.
4. To update, disable dependent packages, then disable this package. Replace both files with a **higher version**. Refresh the PHP code cache on every worker. Review the change and click **Update**. Existing values that pass the new field rules survive. Removed fields disappear and incompatible values take the new defaults. Check the audience, display order and options before re-enabling in dependency order.
5. **Disable** preserves state. To remove the package, uninstall dependent packages first. Disable it, select **Uninstall**, then type its identifier. This deletes its settings and scoped data from the current database. Delete its files separately if desired. Backups, the administrative activity log and expiring rate-limit records have independent retention.

The displayed fingerprint is SHA-256 of the concatenated lowercase hexadecimal SHA-256 digests of the raw JSON and PHP files, in that order. It detects changed files and does not establish authorship. Obtain the original files and any independent checksums from a trusted channel. Missing, incompatible or modified packages and packages with unmet dependencies stop participating. Restore the exact reviewed bytes or install a reviewed higher version. An altered package at the same version cannot be approved in place.

## Recovery

Use **Pause all add-ons** in Administration to suspend all extensions across the installation. **Resume enabled add-ons** restores only packages already enabled. Settings and data survive. A pause stops new requests from invoking callbacks. It cannot interrupt an already running request.

If administration is unavailable, set `CX_ADDONS_OFF=1` for both the web service and scheduled commands and reload the appropriate PHP workers. The restricted security profile also pauses all packages. Administration cannot override either server control. Disable the problem package and review the server error log. Remove the environment switch and reload only after verifying the fix on a disposable copy.

An ordinary callback failure skips the package for the request and logs the package, hook and error class. A failed member action rolls back its transaction. Trusted PHP can still terminate a request, exhaust resources or perform external actions. This is why read-only code directories, review and offline recovery matter. If the registry is corrupt, restore the matching verified database and application backup before resuming.

## Build a package

Use a unique identifier of 2–40 lowercase ASCII letters, digits and hyphens, starting with a letter. Avoid reserved device names. The same format applies to option, choice, action and scoped data keys. Create a starter package in a development checkout. Edit the generated files, then run the remaining commands. Save archives outside the web root and package folder. Use a fresh output filename for each build.

```sh
php console.php addon-create welcome-line
php console.php addon-validate welcome-line
php console.php addon-build welcome-line welcome-line-1.0.0.zip
php console.php addon-inspect welcome-line-1.0.0.zip
```

Validation and inspection do not execute the entry file. They check structure and syntax. Read the source and test the behavior independently. A simple package in `addons/welcome-line/` can contain the following files.

**addon.json**

```json
{
  "id": "welcome-line",
  "api": 1,
  "name": "Welcome line",
  "version": "1.0.0",
  "minimum": "0.3.14",
  "summary": "Show a short greeting above the forums.",
  "hooks": ["home.top"],
  "settings": {
    "greeting": {
      "type": "text",
      "label": "Greeting",
      "max": 100,
      "default": "Welcome to the discussion."
    }
  }
}
```

**addon.php**

```php
<?php
declare(strict_types=1);

return [
    'home.top'=>static function(AddonContext $ctx,array $data): string {
        return '<section class="card pad" id="addon-welcome-line">'.
            esc($ctx->options['greeting']).'</section>';
    }
];
```

All version fields take three numeric components. Optional `maximum` sets an inclusive application ceiling. Use `"requires": {"welcome-line":"1.0.0"}` in a **different** manifest to require an installed and enabled minimum version. Dependencies are compatibility checks. Each package must supply its own closure handlers. Never depend on another package’s PHP having run or assume its audience matches yours.

### Render hooks

| Hook | Context in `$data` |
| --- | --- |
| `home.top` | Empty on the forum directory |
| `home.aside` | Empty in the directory sidebar |
| `topic.top` | `topic` contains the current permitted topic |
| `post.footer` | `post` contains this displayed post |
| `member.top` | `profile` includes the displayed profile’s ID, name, role and bio |
| `member.settings` | The signed-in member's own account settings page. Use a separate form for each preference. |
| `site.footer` | Empty on selected community pages before the footer |

Return a string with escaped HTML or an empty string. Keep each result under 128 KiB. Use `esc()` for member and administrator text. Avoid output, global declarations, cookies, external requests, per-post queries and writes in render handlers. Never share rendered fragments across visitors. A moderation view can include hidden content. Recheck content-specific visibility before linking to any other record.

### Settings and member actions

- `$ctx->id` is the package identifier. `$ctx->member` is the signed-in user ID or zero. `$ctx->options` contains validated strings. Use explicit integer casts when calculating.
- All fields require `type`, `label` and a string `default`. A `text` or `textarea` field needs a positive `max` up to 2,000. An `integer` needs `min` and `max` within 0–999999999. A `choice` uses an `items` map from identifiers to labels. A `date` takes YYYY-MM-DD. A `url` requires HTTPS. Set `optional` to true for blank text, date or URL fields.
- Declare member operations in `"actions": ["contribute"]`. Register a closure named `action.contribute` returning void. Use `$ctx->button('contribute','Join',123)` to make a form. It includes the session token, package revision and optional numeric target. The callback receives `$data['target']` as an integer. Treat it as untrusted and recheck ownership, current state and permissions inside the transaction.
- The dispatcher checks sign-in, session token, active package, audience, operation, revision and a limit of 15 member actions per package per minute. Apply tighter limits where needed. Successful actions return to the package page if declared, otherwise to the forum directory at `#addon-package-id`. See [Community goal](addons/community-goal/addon.php) for the full example.
- `$ctx->get('total','0')` reads a string with a fallback. In a write callback use `$ctx->put('total','1')` or `$ctx->put('total',null)` to replace or delete a value. Use this for small package state only. Avoid personal information, tokens and secrets. The encoded store has a 16 KiB limit per package.
- Limits include 32 KiB per manifest, 256 KiB per entry file, 20 settings, 16 actions, 16 dependencies, 64 installed packages and 512 KiB for the registry. Add-on settings and data are included in forum database backups.

### Pages, phrases and platform requirements

Declare a `page` object with a plain `title` and optional boolean `menu` to register `?p=addon&slug=package-id`. Return escaped HTML from a `page` closure. When `menu` is true, eligible visitors can find it under **More**. The route rechecks visibility on direct links too. A page-only package may omit `hooks`. Every package needs at least one render hook, page, observer or scheduled task.

Optional manifest fields `php` and `extensions` specify a minimum PHP version such as `8.3.0` and a list of required PHP modules such as `["pdo","mbstring"]`. Each process checks its own environment. A web worker and the command line may load different modules.

Use a `phrases` map of supported language codes to key and string pairs. Supply English for every key. The special `page-title` key localizes the page title and navigation entry. `$ctx->text('greeting',['name'=>$name])` fills a `{name}` placeholder. Escape the result with `esc()`. Lookup uses the current language, base language, English, then the key. [Community pulse](addons/community-pulse/addon.json) demonstrates all eleven languages.

### Storage versions and lifecycle

Declare a positive integer `schema` for scoped storage, defaulting to 1. Declare the setup handlers you provide in `"lifecycle": ["install","upgrade","uninstall"]`. Return matching closures from `addon.php`. Write callbacks take `AddonContext $ctx, array $data` and return void. The manager supplies `from` and `to` storage versions plus `previousVersion` and `version` package versions. Fresh installs start at 0. Uninstall targets 0. The absent package version is null.

On update, the new package’s `upgrade` closure runs even when its storage version is unchanged. A storage increase requires this callback. Handle every supported previous version, including skipped versions, using the transaction already provided. Downgrades are rejected. An exception rolls back the package and its transactional writes. Avoid DDL, nested transactions and non-transactional side effects. Some database engines implicitly commit schema changes.

An uninstall handler runs only when the approved bytes are present and compatible and callbacks are permitted. If it fails, pause all add-ons before retrying removal. Paused, missing or altered packages can be removed without running PHP. Scoped settings, values and schedule state are erased either way. Account separately for any resources created outside this API.

### Publication observers and scheduled tasks

Declare `"events": ["topic.published","reply.published"]` with matching closures to observe new public posts at publication, including initial moderation approval. The payload contains numeric `post`, `topic`, `board` and `created` values. Hidden posts, edits and private forums are excluded. Recheck visibility each time you display content. A database savepoint isolates an observer’s write failure from the member’s post.

Declare up to eight named tasks such as `"tasks": {"expire":3600}`. The matching `task.expire` closure receives a Unix timestamp in `$data['time']`. Intervals are 60 to 31,536,000 seconds. Have the server scheduler run `php console.php addon-tasks` once a minute with the same private configuration as the forum. No task runs automatically on page views. Community pulse hides expired links even without a scheduler. Its scheduled task clears stale post IDs.

The command rechecks the schedule inside the installation write lock. Each due task runs once per invocation. Failed tasks roll back, remain due and cause a nonzero exit. Other tasks still run. An update resets the schedule. Keep tasks brief, idempotent and independent of a browser session. See [Community pulse](addons/community-pulse/addon.php).

### Tests

Run `php AddonTests.php` for isolated lifecycle, role, visibility, failure and rendering tests. On a clean development checkout, run `php console.php build`, then `php AddonHttpTests.php` for independent loopback sessions and `php AddonToolsTests.php` for package tooling. Before distribution, test your own package on all supported databases with an administrator, moderator, guest and members inside and outside your intended audience.
