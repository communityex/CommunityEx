# Scheduled tasks

Open **Administration → Configuration → Scheduled tasks** to manage all four jobs on one page.

1. Under **Run tasks using**, choose **Web visits**, **Cron job** (initial choice) or **Web visits and cron**.
2. Each task starts **Off**. Choose **Use shared method** for tasks that should follow the choice above. Select a specific method on a task to override it. Changing the shared method leaves overrides and disabled tasks alone.
3. Select **Save schedules** once. If any task uses cron, configure the [server worker](#choose-how-to-run) separately.

Mail, registration screening and RSS subscriptions still require their own setup. On a [host with a separate downloader](#hosts-with-a-separate-downloader), the operator manages the schedule.

| Task | Interval | What a run does |
| --- | --- | --- |
| [Spamhaus DROP](ABUSE-LISTS.md) | 24 hours | Fetch and validate both fixed feeds when registration network screening is enabled. Requires PHP cURL and acceptance of the provider terms. Failed attempts wait at least an hour. |
| [Temporary uploads](ADMINISTRATOR.md) | 1 hour | Sweep expired post upload parts older than 30 minutes. Completed files remain in place. |
| [RSS imports](RSS-SCHEDULES.md) | 5 minutes | Check up to ten due subscriptions on cron or one on a visit. Approved subscriptions may publish existing items on their first run. |
| [Notification email](NOTIFICATIONS.md) | 5 minutes | Check up to 100 due members on cron or three on a visit. Only subscribed members and pending verification requests qualify. |

## Choose how to run

**Cron job** runs due work when the server invokes the worker. Use this for reliable timing on quiet sites or busy queues. Use an unprivileged service account with the same private data directory, database access and feature-specific environment as web PHP. Use one worker per installation and local files with working file locks.

For example, adapt the absolute paths below to your host. Run it once manually under the service account, then add the second line to that account’s crontab.

~~~sh
CX_DATA=/srv/forum-data /usr/bin/php /srv/forum/console.php tasks
*/5 * * * * CX_DATA=/srv/forum-data /usr/bin/php /srv/forum/console.php tasks
~~~

On Windows, schedule php.exe every five minutes with the full console.php path followed by tasks as the arguments. Set CX_DATA for the task account. Keep output private. Do not run the individual commands for the same jobs alongside this schedule.

**Web visits** use a same-origin background request after a successful forum, topic, activity, member or downloads page loads. Visitors need JavaScript and cookies. The server selects one due job per visit. The visitor cannot select a URL, address, recipient, command or job. The session is released before the job runs. A quiet site or disabled JavaScript can delay work. The web PHP worker needs the relevant extensions and services, and remains busy until that job finishes.

**Web visits and cron** share a nonblocking lock, attempt times and cooldowns. Cron can catch up when no one visits. **Off** prevents new runs of that task through this scheduler. A running task can finish. Separately scheduled individual commands remain independent.

## Verify and troubleshoot

The admin page shows UTC attempt, trigger, last success and next eligibility. A successful check can find no work. The worker prints a short JSON report. A failed job gives a nonzero command exit and leaves other jobs eligible. Busy means another worker holds the lock. A recent result means the provider cooldown applied. A started result that persists can mean the worker was interrupted. Check server time, permissions and the feature settings before retrying. Inspect the network count and date under **Registration & spam** separately. Do not reset timestamps to force more frequent downloads.

Keep the private tasks.lock and tasks-state.json outside the document root. The status file contains latest job results, not a historical audit trail. Back it up with the corresponding data. Admin schedule changes enter the forum audit log. Keep independently protected logs and review failed jobs according to your operating policy.

Maintenance pauses the scheduler. Restricted mode disables visit runs, RSS publishing and notification mail. Operators can require cron using CX_TASKS_CRON_ONLY=1 or the presence of a tasks-cron-only file in CX_DATA. A visit-only job then stays paused.

## Hosts with a separate downloader

Set CX_TASKS_LOCAL_ONLY=1 or create a regular tasks-local-only file under CX_DATA. This replaces the four schedules with a local inbox check every 15 minutes. With both markers, only cron can check the inbox. Use the same policy for CLI and web PHP. This policy applies to the scheduler and to direct abuse-refresh downloads. Review any separate mail and RSS worker commands independently.

An operator-controlled worker can download the public data once for several sites. Place the validated CommunityEx signup-drop.json cache in each private directory as signup-drop.incoming by an atomic replacement. Preserve the original IPv4 and IPv6 feeds, dates and attribution. Use a regular private file, never a link. The scheduler validates both families and only replaces an older or invalid cache. A copy is safe to prepare before registration opens. Actual refusal still depends on the administrator’s DROP switch and correct client IP handling.

Test without real mail, payments or provider access using `php ScheduledTasksTests.php` in a disposable checkout. Monitor the first scheduled run and verify a recovery drill before relying on the schedule.
