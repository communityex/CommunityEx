# Optional email updates

For cron, site visits or both, choose **Configuration → [Scheduled tasks](TASKS.md)**. Enable the feature first and choose one scheduling method. The individual command below is the alternative for operators running separate jobs.

Members already receive in-app alerts for replies and new topics in followed forums. **Following downloads** shows changes to listings they follow. Email delivery is a separate, optional digest. Installing or upgrading leaves it off. Imported follow lists never enroll anyone in email.

## For administrators

1. Configure the [sender and transport](MAIL.md) and set the public HTTPS address in **General settings**. Include the installation subfolder. Verify that **Account settings**, **Notifications** and **Following downloads** open at this address.
2. Put `CX_NOTIFICATION_MAIL=1` in both the web and CLI environments. The worker needs the site's private data directory, sender and transport configuration. Keep relay credentials private. Maintenance and restricted modes pause delivery.
3. Use a private staging installation and a non-delivering test relay for initial setup. Run `php console.php notification-mail` from the installation directory. This command processes the queue and can send real messages through the configured transport. The regression suite below uses no relay.
4. Schedule one worker with cron or Task Scheduler, typically every five minutes. Supply absolute paths and use a low-privilege account. Each invocation checks up to 100 eligible accounts, prioritizing verification requests. Check the counts for accepted, failed and skipped submissions. Monitor delayed jobs on large sites. Do not expose this command as a web endpoint.

Open **Administration → Email settings → Email updates** to review setup. Once the server enables the feature, choose **Pause email updates** to stop new verification messages and digests without clearing subscriptions. The scheduled worker skips delivery while paused. Messages already in progress may still arrive. Registration and imported account activation continue under their own settings.

Choose **Resume email updates** when the sender, delivery method and public HTTPS address are configured and maintenance mode is off. Removing `CX_NOTIFICATION_MAIL` from the server disables the feature and the admin controls. A member can still choose **Stop email updates** when delivery is paused. A changed account address, role, suspension state or sign-in version clears that person's verification and preferences.

## For members

If your site uses [Notification control](ADDONS.md#notification-control), **Forum notifications** changes the notification list, the bell and the inbox indicator. You can change these without changing your email choices. A category marked **Off by site policy** is unavailable for delivery. You can always stop existing email updates, even if the site has turned every category off.

Under **Account settings → Email updates**, choose replies to topics you follow, new topics in forums you follow, changes to downloads you follow or any combination. Administrators can also choose their review queues. Select **Send a verification code**. Return after the next mail run and enter the eight-digit code sent to your saved account address. Requests expire after 24 hours in the queue. A dispatched code lasts 15 minutes and allows five attempts.

No activity is sent until the address is confirmed. You can change your choices or select **Stop email updates** without changing your follows. Digest links take you back to the site. Usually you need to sign in to see the content.

## Delivery and privacy

The worker combines new unread activity into at most one digest per hour per account. It checks current follows, inherited audience permissions, hidden status, download eligibility and administrator role when preparing a digest. Administrators receive one prompt for existing work and subsequent prompts when a queue count rises between checks. Items replaced at the same count may produce no new prompt. Use the in-app queues as the source of record.

Messages use generic labels and fixed site links. No post content, titles, display names, download filenames or ticket text appear in them. The transport necessarily receives the recipient address and mail contents. Consider delivery logs, backups, privacy notices, retention and consent requirements before switching on real mail.

The queue stores choices, progress markers, hashed pending codes and aggregate administrator counts. Each batch is claimed before submission. A transport interruption can mean that a message was already accepted, so failed or interrupted digests are not automatically replayed. In-app alerts remain available. If a verification message is lost, stop the pending request and request a new code. Rate limits apply. A successful submission confirms transport acceptance only.

Run `php NotificationMailTests.php` in a disposable source checkout for synthetic verification, delivery, retry prevention and permission checks. The tests capture all messages in memory.
