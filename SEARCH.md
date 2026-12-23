# Forum search, posting and flood control

## Find pages, downloads and discussions

The default search also shows up to five recent published pages and five visible free download listings that match your phrase. It checks page titles and text, plus download titles, versions and descriptions. These results appear separately from the discussion count. Use the Downloads filter to browse all matching listings.

Choose a specific forum, title or post search, activity range, starter, custom field or a different sort order to search discussions alone.

Enter a single phrase in the forum search box. Open **Search options** to narrow the results. For example, to find a recent reply containing a device name, choose **Post text**, select the support forum and set **Activity** to **Last 7 days**.

- **Search in** checks titles and tags, post text or both. Matching uses a literal substring up to 150 characters. Quotes and wildcard characters are literal. SQLite's default case matching covers ASCII. Try the original capitalization for other characters.
- **Forum** searches all accessible forums or one discussion board. Parent restrictions still apply. Hidden topics and hidden post text are excluded, including for staff. Private messages, file contents and unpublished pages stay out of search.
- **Topic starter** takes a full display name up to 40 characters. It identifies who started the topic, even when a reply contains the matching phrase.
- **Activity** uses the topic's last update. Choose any time or the past 24 hours, 7 days, 30 days or 365 days. An older matching reply can appear in a recently updated topic.
- **Order** sorts topics by latest activity or creation date, newest or oldest first. Each topic appears once. **Clear filters** restores the site defaults.

Search terms and starter names appear in the URL and can remain in browser history and server logs. Links reopen the search with the current reader's permissions.

On SQLite 3.43 or later with FTS5, the optional post index also speeds up searches in languages such as Spanish and Japanese. Run `php console.php search-index build` once from the application folder. Existing indexes work without rebuilding. Phrases shorter than three Unicode code points still use standard search. The same forum access rules apply on both paths.

To limit the size of the fast index, enable [Search window](ADDONS.md#search-window) and follow its setup instructions. Older posts remain searchable using standard search. A shorter window trades index space for slower searches across the archive.

Changing the [interface language](LANGUAGES.md) leaves the original post text and your search phrase unchanged. To configure how public topics appear in external search engines, see [canonical links and the sitemap](URLS.md#search-engines-and-rss).

## Set search and posting rules

In **Administration → Search & flood control**, choose the default search area and whether to **Require sign-in to search**. The initial setting includes titles, tags and posts. On large forums, searching post text can be expensive. Consider starting with **Titles and tags** and raising the minimum phrase length. Readers can still select another area.

| Setting | Default | Allowed range |
| --- | ---: | ---: |
| Minimum search length | 1 | 1–20 |
| Minimum topic title length | 1 | 1–180 |
| Minimum visible post characters | 1 | 1–50,000 |
| Maximum post length including formatting | 50,000 | 1–50,000 |
| Minimum seconds between forum submissions | 0 | 0–600 |

Post sizes apply to new topics, replies and edits. The minimum cannot exceed the maximum. The maximum counts submitted characters including formatting. The minimum counts visible base characters after rendering, including link labels. Spaces, combining marks and invisible formatting alone cannot meet it. Multilingual text, emoji and code examples are supported. Unsupported control characters and explicit text direction overrides are rejected.

Topic titles allow up to 180 characters. Enter comma-separated tags within 150 characters in total. An optional poll needs a question and 2–12 distinct choices, one per line, each up to 180 characters. Private messages have separate limits of 1–30,000 characters and a subject of 1–180 characters for new conversations.

The optional delay applies per account between successful forum submissions, including edits. Zero disables this delay. The attempt limits below still apply.

## Limit repeated attempts

Each rule has its own count and window. Choose an attempt count from 1 to the listed maximum and a window of 1 to 3,600 seconds. Select **Save controls** to apply the settings.

| Activity | Default attempts | Default window | Maximum attempts per window |
| --- | ---: | ---: | ---: |
| Guest searches per network | 12 | 60 seconds | 240 |
| Searches per signed-in member | 30 | 60 seconds | 600 |
| Publishing attempts per member | 15 | 60 seconds | 300 |
| Sign-in attempts per network | 20 | 600 seconds | 200 |
| Sign-in attempts per account identifier | 12 | 600 seconds | 100 |

A window starts with the first counted attempt. Counters apply across sessions. Exceeding a limit returns HTTP 429 with a `Retry-After` interval. Sign-in budgets include successful and unsuccessful attempts. Registration has separate controls. Publishing includes edits, messages, gallery uploads and RSS items published under the importing account. Allow room for [scheduled feed imports](RSS-SCHEDULES.md) when setting the site-wide limit per member.

Network rules group requests by IPv4 address or IPv6 /64. Shared networks can put many people in one group. Check [proxy settings](SECURITY.md#tls-and-reverse-proxies) before tightening limits. The [overall traffic limits](SECURITY.md#traffic-limits), [daily publishing rules](PUBLISHING.md) and [group allowances](GROUP-LIMITS.md) also apply.

## Check your settings

Use an isolated installation and a test account. Search for a phrase in a public topic and in a restricted forum. Check the results signed out and again as a permitted member. Submit a short reply, then one at the configured minimum. Verify the delay after a successful edit. Run `php tests.php` in a disposable checkout for automated search, post validation and rate limit checks.
