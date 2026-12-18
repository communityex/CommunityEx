# Import RSS topics from a file

An administrator can turn selected entries from a saved RSS 2.0 file into regular forum topics. The upload form works offline. For feeds that should publish new entries automatically, see [scheduled RSS subscriptions](RSS-SCHEDULES.md).

## First import

1. Use a feed you have permission to republish. Save it as a UTF-8 **.rss** or **.xml** file. For a first trial, choose an administrators-only forum.
2. Open **Administration → Import RSS**, select a discussion or questions forum and choose the file. Click **Preview topics**.
3. Read the destination and parent audiences. A public forum under a private category still inherits that category's restrictions. Check the titles, body text, link destinations and any information that should stay private.
4. Select up to 15 entries, confirm permission and click **Publish selected topics**. Each new topic uses your administrator account and the current time. You follow the topic and forum followers receive the usual alerts.
5. Review any remaining entries or discard the preview. You can upload the same file again to continue later.

Previewing creates no posts. The server keeps the converted entries in your PHP session for review. Approval expires after 15 minutes and is tied to that session, account and destination. A change to the forum, parent hierarchy or audience requires a fresh preview. Discarding a preview leaves published topics intact.

## What is preserved

- Titles and descriptions become native topics and opening posts. A missing description falls back to the content module's encoded text or the title. A missing title uses a short excerpt. Entries with no usable text are skipped.
- The importer converts paragraphs, emphasis, bold text and simple lists to forum markup. It keeps basic HTTPS links from descriptions when they use a hostname and a simple path. Links with credentials, ports, query strings or fragments are omitted. Review the destination yourself. Syntax checks cannot establish who controls a site.
- Raw HTML, embedded resources, attachments, original account identities and publication dates are omitted. Bare URLs and email-like strings are filtered. This cannot remove all personal information or guarantee correct formatting.
- A matching item identifier or matching converted title and body suppresses a duplicate in the same forum. A source link can serve as the identifier if the GUID is absent. The database stores these comparisons as digests. An updated entry with an existing identifier does not overwrite a topic. Hiding or deleting a topic does not reset duplicate detection.

## Limits and troubleshooting

Use PHP DOM and a UTF-8 RSS 2.0 document with one channel, up to 1 MiB, 500 usable entries and 20,000 XML tags. The server's upload and request limits also apply. Split larger feeds. DTDs, external entities, processing instructions and XInclude are rejected. Restricted mode disables the tool.

Titles can contain up to 180 characters and post bodies up to 50,000. The ordinary publishing limit of 15 posts per minute also applies to this administrator's imports. If a batch exceeds the limit, wait a minute and try again. A failed batch rolls back its topics and duplicate records together.

The administrator activity log records the operator, destination and number of published topics. Use normal topic moderation to hide mistakes. Keep a current backup before bulk publication.

Run **php RssImportTests.php** from the application directory to exercise local uploads, publication and rollback with a temporary database and synthetic data.
