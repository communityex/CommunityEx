# Member updates

Signed-in members can read profile updates and replies. A listed, active account with public statistics can post to its own profile or reply to another visible update. Visitors who are signed out cannot see updates on a profile, in the feed or through a direct URL.

Use **My updates** to see your own pending and published updates. Posts are plain text up to 3,000 characters. Opening a conversation shows its replies in chronological order. New replies return to their own page and anchor. A pending reply is visible to its author and to administrators in the review queue.

The profile owner, update author or an administrator can close or reopen replies. Authors may hide their posts. Profile owners can also hide published posts on their profile. Hidden updates remove the entire conversation from the member feed.

## Administrator controls

Open **Review member updates** to manage submissions. Use the **Updates** and **Replies** tabs to switch between pending items, imported drafts, hidden items and rejected submissions. Each publication is a separate decision. An administrator can restore a rejected or hidden item. Publish the parent before publishing any reply.

**Member update settings** controls the entire feature, whether open updates accept new replies and whether new submissions need review. Review is on by default. Updates from administrators can appear immediately. Turning off review never publishes previous submissions or imported drafts.

Visibility depends on the profile owner, the original author and each reply author. Unlisting an account, blocking an account or disabling public statistics excludes that person’s material from the feed and queues. Restricting a profile also hides the updates on it, including those written by others.

## Import historical profile conversations

Use a local SQL or gzip-compressed SQL file from the same installation as the existing member import. Keep it outside the public directory. Preview first.

```sh
php console.php status-import 5 /private/forum.sql.gz forum_
php console.php status-import 5 /private/forum.sql.gz forum_ --apply
```

Use `4` for an Invision 4 source. Omit the prefix on unprefixed tables. Include the table definitions or full column lists for `core_member_status_updates` and `core_member_status_replies`. The importer reads backup data only. It preserves separate profile and author mappings, timestamps, thread associations and reply locks. Text is stripped of HTML. Attachments, external content and Invision code are never loaded.

Only source records marked approved are eligible. Missing or ambiguous member mappings, unmapped parents, invalid dates and empty or oversized text are excluded. The report distinguishes invalid rows, records without approval, unmapped records and existing drafts. Source IDs are matched to the previous member migration. Installation owner ID 1 is excluded. Repeating the import preserves previously reviewed or staged records.

**Every imported item starts as a private draft.** Check its original context, attribution and intended audience before publication. A source approval flag alone cannot establish whether republication is appropriate. Approval of an imported update does not release its replies.

Run `php StatusTests.php` with the normal CLI test dependencies for synthetic v4/v5 imports, review, privacy changes, locking and reply pagination.
