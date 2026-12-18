# Site controls

CommunityEx 0.3.1 separates administrator settings from server configuration. Test changes in a private copy with guest, member and staff accounts. Keep the public address, paid services and external jobs disabled in rehearsals unless you are specifically testing them.

## Search engines, sitemap and RSS

Under **Administration → General settings**, enter the full public HTTPS address, including any installation folder, such as `https://forum.example.org/community/`. Omit filenames, credentials, queries and fragments. Set the home page description or leave it blank to use the welcome text. Test [friendly URLs](URLS.md) before enabling them.

Eligible public pages receive canonical links. Leaving the public address blank disables canonical links, the sitemap and outgoing RSS. Both XML services also close during maintenance and under the restricted profile. Check these addresses relative to the site root before sharing them.

| Address | Contents |
| --- | --- |
| `?p=sitemap` | Home, public forums, published public pages and visible public topics with visible posts. Larger sites use an index linking to groups of up to 2,000 URLs. |
| `?p=rss` | Latest public topic titles, links and dates across forums. |
| `?p=rss&board=12` | Public topics in forum 12. A category includes eligible public descendants. Use **Forum RSS** to obtain the correct address. |

Under **RSS feeds**, customize the feed title and the number of latest topics, from 1 to 100. The defaults are the community name and 25 topics. Feed selection follows guest permissions even for requests from administrators.

### Bring RSS entries into a forum

- **One-time upload.** In **Administration → Import RSS**, choose a discussion or questions forum and a UTF-8 RSS 2.0 file in `.xml` or `.rss` format, up to 1 MiB and 500 entries. Review the audience and text. Confirm permission and publish up to 15 selected topics at a time during the 15-minute preview. The topics appear under your name. See [RSS upload instructions](RssImport.md).
- **Automatic updates.** In standard mode, the operator lists trusted HTTPS feeds in `CX_DATA/rss-sources.json`. In **Import RSS → Automatic updates**, an administrator chooses the source, forum and interval and approves ongoing publication under their name. The operator schedules `php console.php rss-refresh` with the site's `CX_DATA`. Review [scheduler setup](RSS-SCHEDULES.md) before enabling it. Choose **Stop updates** to end a subscription.

## Network and account access

Open **Administration → IP blocks & embeds**. Check that the displayed address matches the client after [trusted proxy configuration](SECURITY.md#tls-and-reverse-proxies). Enter a single IPv4 or IPv6 address, or a CIDR network with host bits cleared, such as `192.0.2.0/24` or `2001:db8::/48`. Zero-length prefixes and ranges containing your current address are rejected.

Choose one hour, one day, seven days, 30 days or until removed. Check shared-network impact, confirm, and use **Add block**. Remove a rule from **Network rules**. A maximum of 256 active rules applies. Forum requests, including sign-in, can be blocked. Static files served by the web server remain reachable.

For one account, use **Administration → Members → Timed ban**. Set minutes, hours, days or weeks up to 365 days. The timer starts on save. Existing posts remain visible. Expired bans clear during forum requests. A permanent block stays in effect until explicitly removed.

## Embedded content

Use **IP blocks & embeds → Embedded content**. Put a single URL on its own line in a forum post. Quotes, code, lists, inline links and private messages keep ordinary formatting. Up to four cards are considered per post.

- Local topic cards start enabled. A link such as `?p=topic&id=12` or `topic/12/` can show the topic title and forum name. Full addresses must match the configured public address. The reader must be able to access the board and its parents. Hidden topics never expand.
- YouTube starts disabled. When enabled, supported HTTPS links on `www.youtube.com` and `youtu.be` display a button. Selecting it loads the player from `www.youtube-nocookie.com` and sends the reader's address and the site's origin to YouTube. The player stays off under the restricted profile.

Manage [sidebar blocks](BLOCKS.md) separately. **Top Downloads** offers all time, today, or the last 7, 30 or 365 UTC days, including today. [Import daily totals](MIGRATION.md#daily-download-totals) for a migrated catalog with a compatible source log.

## Moderation and deletion

Moderators and administrators can open **Post images** to review image attachments in forums they can access. **Hide image** blocks normal previews and downloads while retaining the file and post. **Restore image** returns it to the original audience. Staff review remains available. Message attachments, avatars, gallery items and download screenshots have separate controls.

Previews require GD and a supported JPEG, PNG, GIF or WebP decoder. The source must fit within 12 MiB, 12 megapixels and 8,192 pixels per side. Previews use a re-encoded still image. New attachment uploads retain their separate size and format limits.

Permanent deletion is administrator-only. Hide the reply first, or hide a topic that contains only its opening post. Review the deletion notice, choose a reason, type the exact confirmation and supply your password and any enrolled second factor within ten minutes. The operation cannot be undone from the forum.

Deletion is unavailable for archived discussions, imported records, attachments, retained revisions, unresolved reports and certain linked records or holds. A poll, linked download or menu entry can prevent topic removal. Restricted mode, post history and sealed audit retention also prevent deletion. Hiding an image leaves the attachment in place. Quotes, backups and audit entries may survive deletion.

## Event venues and checkout location

In the event editor, enter **Venue or street address** to add Google Maps search and directions links. A Google Place ID is optional and requires a venue. Use letters, numbers, underscores or hyphens. Check the venue against the event's audience before publishing. The links open a separate page and send the venue to Google when followed.

For an optional cart country estimate, enable `CX_COMMERCE_GEOIP=1` and have a trusted web-server GeoIP module set `GEOIP_COUNTRY_CODE` to an uppercase two-letter country code after resolving the actual client address. Avoid browser-supplied headers. The hint is advisory. [Stripe Tax](COMMERCE.md#sales-tax) uses the billing address collected at hosted checkout.
