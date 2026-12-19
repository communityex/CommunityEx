# Download reviews and event comments

Signed-in members can comment on accessible downloads and on events that are ongoing or have a future occurrence. A repeating event has one comment section for the entire series. Past events retain approved comments and close new submissions.

On a download, choose a rating from one to five stars to submit a review. A download author can comment on their own listing but cannot rate it. Members may have one native review per download and can submit a replacement after rejection. The displayed average uses published ratings only.

Every new submission awaits administrator approval. Comments and reviews share the [daily post allowance](PUBLISHING.md), short-term publishing limit and spam checks. They do not create forum posts or alerts.

## Review feedback

On a download, use **Reply** under a review, comment or another reply. The editor opens there. Submitting returns to the parent on the correct page. The administrator sees the parent in the queue. Each reply needs approval and can be hidden individually. Hiding an ancestor hides the branch. Approving a parent again restores its previously published replies. Threads allow eight levels of new replies.

The Reviews and Comments tabs count top-level entries. Replies stay with their root when you change pages and never add a rating. A review can also have an original response from its download author.

As an administrator, select **Review feedback** on a download or event. Select **All pending feedback** to review the entire site. Filter by status or area and use the page controls to work through longer queues.

- **Approve** publishes the entry to the item's current audience. Review the body, rating, version and any imported download author response together. **Reject** keeps an entry private.
- **Hide** removes an approved entry and its rating. **Return to review** moves a hidden or rejected entry back into the pending queue. Publishing still requires a separate approval.
- Paid and hidden downloads and draft events cannot receive new feedback or approvals. Private category rules, parent categories, event audiences and team membership still govern access. Changing an item's audience also changes who can see its published feedback.

Only administrators can operate the review queue. Decisions are recorded in the activity log. If a record changes during review, reload before making another decision.

## Import existing feedback

New [Invision 4 and 5 SQL imports](MIGRATION.md) stage supported feedback automatically. For an existing import, back up the private data directory and run the following commands from the project directory with the same `CX_DATA` setting.

```sh
php console.php feedback-import
php console.php feedback-import --apply
```

The first command previews counts and rolls back. The second stages entries for administrator review. Repeating either command skips previously staged source IDs and preserves review decisions. A REST-only capture lacks this history.

| Snapshot history | Supported fields |
| --- | --- |
| `downloads_comments` | Download, author when available, date, comment, source approval and verified quote links |
| `downloads_reviews` | Download, author when available, date, review, rating, version when available, original author response and source approval |
| `calendar_event_comments` | Event series, author when available, date, comment and source approval |

Source approval `1` normally goes to **Awaiting review**. All other values, including missing approval, go to **Hidden**. In the web importer, **Restore approved reviews, ratings and comments on available downloads** publishes only original approvals without warning flags on visible, free downloads. Each entry follows its parent’s audience. The preview shows counts. This option leaves event comments, prior moderation decisions and new submissions unchanged. Filter the download page by **Reviews** or **Comments** to see the separate totals. Explicitly anonymous entries receive no account association. For reviews exported without an anonymity column, the importer matches a public byline and the original member ID. Older reviews from a schema with public bylines may have only the ID. A conflicting name stays anonymous, as does an unknown source format.

Imported download reviews, comments and author responses use the same formatting rules as download descriptions. The converter preserves paragraph breaks, lists, emphasis, safe links and preformatted code. It removes indentation from editor markup. Event comments use plain text. The importer excludes scripts and template fragments. It limits each review, comment and author response to 100,000 characters. Invalid ratings are excluded from averages. Entries missing a usable target, identifier or supported content stay in private history. Check the preview's unmapped and invalid counts against the original archive. Attachments, reactions and edit history stay outside this projection. A single identifiable quote can link a comment to an earlier approved comment on the same download. Ambiguous quotes remain in the text. Original author responses appear below the corresponding review. New replies use the normal feedback queue.

## Restore missing owner names

The importer uses the original member mapping for a linked installer, even when the source and local account numbers differ. On older imports, some named comments by this account appeared as Guest. Back up the database, preview the correction and check the count before applying it.

~~~sh
php console.php feedback-authors
php console.php feedback-authors --apply
~~~

This checks the original member, file, timestamp, approval, anonymity flag and unchanged comment text. It skips ambiguous records, edited or hidden comments, guests and anonymous authors. It leaves moderation status and ratings unchanged.

**All** and **Comments** show top-level entries oldest first across pages. The **Reviews** tab shows the newest reviews first. The **Download author** badge identifies the file owner without changing a comment’s position or indentation. Only replies with a verified parent are nested. **In reply to** links back to that parent. The importer never assigns a parent based on timing alone.

## Reformat an earlier download import

Back up the database and keep the corresponding source history. Run the preview and check the counts first.

~~~sh
php console.php feedback-format
php console.php feedback-format --apply
~~~

The second command corrects spacing and formatting only when the original download, source ID, review or comment text and author response match the earlier converter. It skips edited entries, warning flags and missing mappings. Ratings, moderation decisions and access settings stay unchanged. Fresh imports already use the updated formatting.

## Tests

Run `php FeedbackTests.php` to exercise synthetic imports, rollback, private staging, restricted downloads and events, membership changes, moderation, ratings, paging and publishing limits.
