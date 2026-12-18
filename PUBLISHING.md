# Daily publishing limits

Open **Administration → Registration & spam**. In **Daily publishing limits** set a whole number from 0 to 10,000 for each activity, then choose **Save safeguards**. Set a field to **0** to disable just that limit. Administrators and moderators are exempt.

| Activity | First 7 days | Established accounts |
| --- | ---: | ---: |
| New topics | 4 | 20 |
| Total forum posts | 20 | 120 |
| New conversations | 3 | 20 |
| Total private messages | 10 | 60 |
| Post reports | 5 | 20 |

The first post in a topic counts toward both topic and post limits. Forum and club discussions share these limits. The first message in a conversation counts toward both conversation and message limits. Replies use only the corresponding post or message allowance. Edits do not use a new post. Each successful report counts, including a replacement report on the same post.

To prevent members from sending private messages during their first seven days, check **Prevent new members from sending private messages, including replies**. This option is off by default. When enabled, it blocks outgoing messages with HTTP 403 even if both message limits are zero. Members can still read their inboxes.

## Counting and resets

The account's recorded join time determines the first seven days. Counts follow the account across devices and sessions. Changing limits or moving to the established tier keeps the day's counts. A disabled limit stops counting new activity while it is off.

Counters reset at midnight UTC. An exhausted limit returns HTTP 429. Failed submissions consume no allowance because CommunityEx saves the counters and the submission in one database transaction. Turning off the content spam filter leaves daily limits in place. Separate short-term rate limits also apply.

## Test

Run `php PublishingLimitsTests.php` from the project root to exercise both account ages, staff exemptions, message restrictions, counter resets and rejected writes in a disposable installation.
