# Caching

Use **Administration → Configuration → Caching** to set separate intervals for guest member statistics and public forum totals. Both default to **Off**. Choose 30 seconds, one minute, five minutes or 15 minutes. Start with one minute and check how quickly you need the counts to reflect changes.

## Web PHP and database indexes

The Caching page reports the serving PHP process’s OPcache configuration. If unavailable, ask the host to enable the extension once for web PHP. Keep timestamp validation enabled and use your host’s supported deployment process. A CLI check may read a different configuration. Do not expose a PHP diagnostic page or use a public cache reset endpoint.

Fresh installations include indexes for member activity, download authors, forum topic order, staff views, post visibility, private inboxes, saved topics and followed discussions. On an existing site, point the CLI at the same private data directory and run `php console.php performance-indexes` to see the plan. Verify a database backup, check available disk space and choose a maintenance window. Creating indexes can block writes. Run `php console.php performance-indexes --apply`, then repeat the read-only check. All listed indexes should report ready. Normal browsing requires no extra database privileges.

The optional forum index covers board, visibility, pinned status, last update and topic ID. The ID keeps topics with identical timestamps in a consistent order. The command recognizes equivalent indexes and leaves older ones intact. On a large existing board, compare first and later page query plans before and after the change. An optimizer may still choose the shorter index. Ask the database administrator to examine the plan before making further changes.

## Public forum counts

When a cached total expires, one request recalculates it while other readers briefly recheck the file. If the refresh lock is unavailable or takes longer than about 300 ms, the reader falls back to a live query. The small `.refresh` files are lock handles. They contain no counts or member information and can remain in the private data directory. Transactional reads always use current database values.

The forum index reuses only public board numbers and topic and post totals, with a timestamp and revision in `forum-counts.json` under the private data folder. It checks the set of public boards on every page. A signed-in member may reuse those public totals. Private counts, latest posts, access checks and staff views remain live. Normal posting and moderation changes invalidate the totals. Background jobs and direct database edits may take the selected interval to appear.

Both files can be discarded. Clearing the cache invalidates both snapshots and keeps the intervals. Maintenance and restricted mode bypass both caches.

## Guest member statistics

Only guest GET requests that render this block can reuse its two totals. The database query counts listed, unblocked accounts that participate in public statistics and how many were active in the last 24 hours. A change to eligibility or activity may take up to the configured interval to affect the totals.

The newest member is selected on every visit, including cache hits. Account names, identifiers, profile data, HTML, search results, feed items, menus and permission decisions stay out of the cache. Signed-in users always get fresh counts. Restricted mode and maintenance mode pause reuse and publication.

## Clear and verify

1. Enable the Member Statistics block on the home page and set a refresh interval.
2. Visit the home page while signed out. The first eligible visit computes both totals.
3. As an administrator, return to **Caching** to see the calculation time in UTC.
4. Choose **Clear statistics cache** to discard those counts immediately. This leaves the interval in place. Saving a different interval or switching caching off also invalidates the previous result. Settings changes and purges are recorded in the activity log.

Use **Off** when you need changes reflected in the totals immediately. After a database restore, clear the cache before reopening the site. Keep each installation's data directory separate.

## Files and hosting

The cache uses one small JSON file named `guest-member-stats.json` inside the installation's private `CX_DATA` directory. It contains two integers plus a timestamp and a settings revision. A writer first creates an exclusive `.pending` file in the same directory and then renames it. A busy writer, unavailable storage, invalid data, an expired result or an old revision falls back to calculating fresh totals. A purge also clears an abandoned pending file over two minutes old. Both files are disposable and can be omitted from backups.

Keep dynamic pages and file delivery out of shared proxy caches. Even a guest page can contain a session-specific form token. Preserve the application's `Cache-Control` headers. Never reuse authenticated or password-protected responses across visitors.

For static asset caching, limit any rule to exact, public build files served directly from the generated web root. For example, allow a five-minute browser lifetime for `theme.css`, `app.js` and `editor.js` on an unprotected installation. Respect the URL query string when versioning assets. A permanent immutable policy requires a different URL whenever file contents change. Exclude PHP, rewritten routes, theme generation, member media and every protected preview path.

Run `php SiteCacheTests.php` in an isolated checkout to check expiry, visibility changes, overlapping writes, invalidation, role enforcement and response headers.
