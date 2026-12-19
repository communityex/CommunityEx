# Group usage limits

Open **Administration → Group limits**, select a member group and choose **View group**. Enter only the allowances you want to restrict, then save. Review membership under **Administration → Members**. Limits apply to individual accounts across their sessions and devices. Daily limits reset at midnight UTC. Stored space remains charged while the files are attached.

| Entry | Meaning |
| --- | --- |
| Blank | Inherit site settings and any limits from other groups. This is the default. |
| `0` | Block this activity for members of this group. |
| Positive whole number | Set an upper bound. The smallest applicable limit wins, including any stricter site limit. |

For example, with a site upload allowance of 50 MiB, a primary group allowance of 20 MiB and another group's allowance of 5 MiB, the member receives 5 MiB per UTC day. Removing the second membership restores the 20 MiB ceiling. Existing usage remains charged.

## Import group quotas

Use **Administration → Import forums** to preview a SQL backup. Review **Group limits** and **Skipped or needing review** before applying. After importing, open **Group limits**, select each flagged group and read its import notes. Test a regular member with the same primary and secondary memberships. Access permissions, approval rules and usage limits are separate checks.

| Source | What the converter can carry over | What to review |
| --- | --- | --- |
| Invision Community 4 and 5 SQL | Daily posts and conversation starts, explicit posting and messaging prohibitions, combined attachments per post, retained storage, distinct downloads and transfer volume per day, week and month, minimum posts for downloads | Source kB fields are interpreted as KiB. Group prohibitions can overlap. Time-limited posting caps remain until an admin changes them. Review exemptions, concurrent transfers, wait times and rolling periods. |
| MyBB 1.8 | Group posting caps and retained space, shared attachment counts | A rolling 24-hour cap becomes a UTC calendar day. Check per-forum exceptions. |
| SMF 2 | Shared attachment counts, per-file and per-post sizes where representable | Shared controls apply only to the groups present during import. |
| XenForo 2 | Supported shared attachment counts | Check file types, size limits and exceptions separately. |
| phpBB 3 | Group membership and review warnings for recognized shared limits | Check board storage, per-extension rules and permissions manually. |

The Invision REST route cannot establish the same restrictions. Prefer a complete SQL backup. Shared ceilings are flagged for review. Missing fields inherit. Source-specific unlimited values are translated before applying a policy. The importer never copies an old member’s running usage totals. Stored space counts files linked to posts, including held posts, and voice notes when enabled. The saved combined per-post limit is independent of the current PHP configuration. A group with a 50 MiB combined limit needs enough file slots and a sufficiently large PHP and web server request allowance to use it.

## Existing imports

Installing an update leaves existing group policies unchanged. To recover supported limits on an older SQL import, first back up CommunityEx. In isolation, **regenerate** the snapshot from the exact original SQL file with the same table prefix and the current [conversion command](MIGRATION.md). Use private, trusted files. The manifest contains checksums. Only use snapshots you generated yourself.

```sh
php console.php group-limits-import /private/new-snapshot
# Inspect changedGroups, reviewByTeam and groupLimits before applying.
php console.php group-limits-import /private/new-snapshot --apply
```

This command checks the saved source fingerprint, prefix and group identities. It can add or tighten limits. It preserves stricter local settings and skips changes to membership, topics, access and existing credentials. If the original import predates stored fingerprints, the groups have changed or the backup is different, use a separate fresh staging installation and transfer reviewed values through **Group limits**. Keep the old installation intact.

## Download periods and transfer limits

Daily allowances reset at 00:00 UTC. A week starts on Monday, and a month starts on the first. One package listing uses one slot in each applicable period. For example, with 10 daily and 25 weekly slots, a repeat download on Wednesday of a listing first opened on Tuesday uses a Wednesday slot and shares Tuesday’s weekly slot.

Transfer limits charge the authorized byte range on every GET, even on retries or interrupted transfers. A HEAD request, an invalid range or a screenshot uses no allowance. A minimum post count is a threshold. The highest applicable threshold wins, and zero removes that group’s minimum. Hidden or pending posts and posts in hidden topics do not qualify. Existing download permissions still apply.

## Attachments on new topics and replies

Open **Administration → Group limits**, select a group and choose **View group**. In **Forum attachments**, set the limits below and save. A blank field inherits the other groups' choices. The smallest explicit value for each field applies. Enter zero to block new post attachments. Existing files remain accessible under their normal permissions.

| Control | Inherited default | What it limits |
| --- | --- | --- |
| Files per post | 5 | Up to 20 files on a new topic or reply |
| MiB per file | 5 | Up to 5 MiB for each attachment |
| Stored forum attachments per member in MiB | No additional group cap | Total bytes on that member's posts, including posts awaiting approval |
| Daily uploads | Site allowance | Per-account uploads across supported features until midnight UTC |

Example — Allow a new member two files per reply, 1 MiB each, 4 MiB per day and 15 MiB retained. Enter 2, 1 and 15 in **Forum attachments** and 4 in the daily upload field. The next day restores the daily allowance. It leaves the stored files counted against the 15 MiB limit.

Use **File storage** to select permitted formats, private storage and site budgets. The default selection of five files at 5 MiB each totals 25 MiB. A group can have more files and a larger combined allowance. PHP, the web server, the per-file limit and available storage still govern each request. If a file fails validation, the entire submission is rejected. Re-select the files before trying again. The same limits apply with JavaScript disabled.

Use **Attachment sizes in KiB** for smaller or more precise limits. A per-file value of 512 KiB and a total of 768 KiB lets a member attach two 384 KiB files. When KiB and MiB fields are both set, the smaller allowance applies.

### Attach files and preview images

Click the single reply line, tab into it or quote a post to open the full editor. Choose **Attach a file** or drop files into the editor. The browser builds image thumbnails locally. A topic or reply starts uploading only when the author submits. Wait for confirmation before leaving. Cancel a transfer to keep editing. Retry starts a fresh transfer.

With JavaScript, the topic editor can send files in parts of up to 512 KiB. A completed attachment must still fit the group, format, storage and daily limits. The browser falls back to a regular form where possible, including without JavaScript. Set `CX_UPLOAD_CHUNKS=0` in the web worker environment to require regular form transfers. Reload your PHP workers after changes.

- Enable PHP file uploads and give the forum private data directory room for temporary files. A transfer needs at least 64 KiB per file part plus 16 KiB of room for form fields. The final text and poll must fit a separate request. Check web server and proxy limits separately.
- A member can have one active batch at a time. Starting a new batch replaces the old one. Incomplete batches expire after 30 minutes. Each transfer checks for expired files. Schedule `php console.php upload-clean` to remove abandoned parts even when the site is quiet. Pending parts have a combined ceiling of 512 MiB and 512 files per installation. Exclude `upload-parts/` from media backups.
- Parts count toward request flood controls. On a host with very small limits, increase the request size before allowing large batches. A server refusal can happen before PHP runs. Confirm the resulting post and retry only if it did not arrive.
- Avatar, gallery, download submission, RSS and theme forms show upload progress in supported browsers. They use a single request and retain their own validation and size limits.

For the full default allowance in one request, configure PHP with `file_uploads=On`, `upload_max_filesize=5M`, `post_max_size=26M` and `max_file_uploads=21`. The extra file slot lets the application detect selections above its 20-file ceiling. Give the server and proxy at least 26 MiB per request, keep the temporary upload directory private and writable by PHP, and verify the effective limits through a test post. Consider other forms such as theme imports before lowering shared server limits. Smaller host limits can restrict the picker or prevent a request from reaching PHP.

## What counts

- **Uploads** use the existing [storage accounting](STORAGE-BUDGETS.md) for post attachments and gallery submissions. The group setting accepts up to 1,000,000 MiB per account per day. Per-file restrictions, allowed formats and the shared storage budget still apply. Setting zero in the separate site-wide daily budget turns off that site limit. A group limit still applies.
- **Downloads** count distinct catalog listings for a signed-in member with a configured allowance. Opening a package starts the charge. Retrying an interrupted transfer, requesting ranges or downloading another version under the same listing uses the same slot that UTC day. A failed transfer after authorization can still use a slot. Forum attachments, screenshots and previews do not use it. A group limit cannot grant access to a restricted listing. Guests are outside member quotas, so restrict the catalog audience if sign-in is required.
- **Publishing** uses the existing [publishing counters](PUBLISHING.md). New topics also use a post and new conversations also use a message. The first-week rules, message restrictions and spam filters still apply. Moderators and administrators retain the existing publishing exemption. Group upload and download allowances also cover staff in a configured group.

Download and publishing fields accept up to 10,000. An allowance applies to subsequent requests. Activity while all applicable counters were off cannot be reconstructed. If another administrator saves first, reload and review the new limits before submitting.

## Viewing and group membership

Create a group under **Administration → Group access**. Assign or remove people in **Members**. On a forum, edit **Who can read** under **Forums** and choose the permitted groups. Each parent must also allow access.

For downloads, use **Group access** to choose a category and review its permitted groups before saving. A selected group can narrow the original category audience. It cannot bypass a private parent or open paid or hidden listings. A member must match at least one selected group at every restricted level. These checks apply to listings, file requests and subscription updates. Administrators can inspect all categories. Recheck membership and direct links after moving a listing.

## Privacy and checks

Distinct download enforcement stores the UTC day, account number and listing number. Subsequent listing checks discard entries outside both the current week and the current month. This preserves active periods when a member changes groups. Transfer limits use three per-account totals with period start dates. They reset on subsequent requests. Inactive records can remain until cleanup or account erasure. Account for this in your retention policy and backups. Public aggregate rankings use separate records.

Test with a member who belongs to two groups. Try a second package, a repeated range request and a file larger than the remaining allowance. Confirm that an unrelated member retains the site defaults. Run `php GroupLimitsTests.php` in a disposable checkout for synthetic tests.
