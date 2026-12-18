# Automatic RSS updates

A site operator approves exact public feed addresses. Administrators can then subscribe a forum to an approved feed. Each subscription publishes under the approving administrator's name. Only subscribe to trusted sources that you may republish. Choose [manual preview](RssImport.md) when entries need individual review.

## Configure trusted sources

1. On a private test site, enable PHP cURL and DOM for the CLI. Put a UTF-8 file called `rss-sources.json` inside the installation's private data directory (`CX_DATA`). Keep it outside the document root. Give the worker and web process read access. Restrict edits to the operator.
2. Add a short label and an exact URL for each source. Replace the example below. Use HTTPS with a lowercase host name on port 443. Avoid credentials and private tokens. The worker accepts public IPv4 destinations and pins the resolved address for each TLS request. It rejects redirects and limits a response to 512 KiB. Restrict outbound access at the server too.
3. Go to **Administration → Import RSS**. Select the source, destination and interval. Check the full audience and confirm publication. The first run can publish items already in the feed. Up to 15 entries per poll are published as topics using the same format validation and duplicate checks as file imports.
4. Run `php console.php rss-refresh` with the same data directory and security settings as the web process. Review the counts and check the forum. Schedule that command every five minutes using cron or Task Scheduler. Use absolute paths, a low-privilege account and a single worker. Never expose the command as a public URL.

```json
{
  "Community updates": "https://news.example.org/community.xml"
}
```

## Operate the worker

Each invocation processes up to ten due subscriptions. The chosen interval is one, six or 24 hours. Up to 32 subscriptions can be active. New items are evaluated in feed order. Already imported entries are skipped per destination. Editing a previously published source entry does not synchronize the topic. Short-lived entries can disappear between polls.

Inspect the latest result under **Import RSS**. A changed feed address, forum path, access rule, administrator status or account version can stop publication. Check the new configuration before removing and recreating that subscription. Maintenance and restricted mode pause automatic publishing. An invalid response, authorization failure or publishing throttle leaves the batch unpublished. The command reports a failure and retries at the next interval. **Stop updates** preserves existing topics and duplicate records.

The included tests use a simulated reader. Verify the TLS trust store, network policy, expected item volume, permissions and actual feed format on your host before enabling unattended publication.
