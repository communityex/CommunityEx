# Friendly URLs, search engines and feeds

## Search previews and AI discovery

In **General settings → Search engines**, save your public HTTPS address. Structured data is optional. Choose **Site name and breadcrumbs** to add JSON-LD on the home page and public forum paths. **Also include public discussions and display names** adds discussion markup on eligible first pages. A browser password, local-only mode, a private parent, maintenance or a restricted installation suppresses this markup. Only enable this setting for content intended for public distribution.

The original and eligible replies appear in order, within the first ten visible contributions and a text budget. Hidden originals, unlisted or blocked authors and posts containing code, quotes or detected links or email addresses can be omitted. Review published content yourself. Automated filtering cannot recognize every personal detail.

The default preview follows the search provider. Short previews request a maximum of 160 characters. Disabled previews use `nosnippet` and suppress the description on eligible pages. Both choices omit discussion bodies from structured data. The full option allows longer text and large image previews. These are [crawler directives](https://developers.google.com/search/docs/crawling-indexing/robots-meta-tag). Anyone who can open a page can still read it.

In **Configuration → AI crawler preferences**, choose independently for [OAI-SearchBot and GPTBot](https://developers.openai.com/api/docs/bots/) and [Google-Extended](https://developers.google.com/crawling/docs/google-extended). To allow ChatGPT search and decline GPTBot training crawls, select Allow for OAI-SearchBot and Disallow for GPTBot. Inherit generates no rule for that agent. To undo an old rule, remove it from the host file too.

Download the fragment after checking the installation folder. Back up and [merge it into the host’s /robots.txt](https://developers.google.com/search/docs/crawling-indexing/robots/create-robots-txt) on the same scheme, hostname and port. Specific groups may replace wildcard rules. Preserve intended restrictions, unrelated paths and sitemap lines. Keep secret paths out of this public file. The forum never writes host-wide rules, calls a model or grants access based on crawler names.

Validate public pages with the [Rich Results Test](https://search.google.com/test/rich-results) and review [discussion markup](https://developers.google.com/search/docs/appearance/structured-data/discussion-forum). Check the HTML source on a restricted page and confirm the discussion data is absent. Do not send private URLs to external tools. [Google’s AI search guidance](https://developers.google.com/search/docs/fundamentals/ai-optimization-guide) emphasizes useful, accessible content. Markup cannot guarantee a ranking, citation or inclusion.

## Readable paths

CommunityEx uses query links by default. With **Friendly URLs** enabled, public forums, topics, downloads, categories, albums, photos, blog entries and clubs can include a short version of their title after the numeric ID. The ID identifies the record. Readers can still use old numeric paths and paths with an earlier title after a rename. Original query links work in either mode.

| Destination | Original link | Friendly link |
|---|---|---|
| Forum directory | `/?p=home` | `/forums/` |
| Forum | `/?p=board&id=12` | `/forum/12-product-support/` |
| Topic and reply | `/?p=topic&id=34&page=2#post-41` | `/topic/34-installation-tips/page/2/#post-41` |
| Link to a specific post | `/?p=jump&id=41` | `/post/41/` |
| Member profile | `/?p=member&id=5` | `/members/5/` |
| Published page | `/?p=page&slug=getting-started` | `/pages/getting-started/` |
| Event | `/?p=events&id=7&date=2027-04-03` | `/events/7/?date=2027-04-03` |
| Download | `/?p=downloads&id=24` | `/downloads/24-install-guide/` |
| Download category | `/?p=downloads&category=2` | `/downloads/category/2-guides/` |
| Gallery album | `/?p=album&id=7` | `/album/7-community-meetup/` |
| Photo | `/?p=photo&id=12` | `/photo/12-sunrise/` |
| Blog entry | `/?p=blog&id=3` | `/blogs/3-new-release/` |
| Blog category | `/?p=blogs&category=4` | `/blogs/category/4-news/` |
| Club | `/?p=club&id=8` | `/clubs/8-photography/` |
| Conversation | `/?p=inbox&id=7&page=2#message-21` | `/inbox/7/page/2/#message-21` |

For example, `/topic/34/` and `/topic/34-installation-tips/` open the same topic while friendly routing is on. When configured, the canonical link points to the current title. Use a permanent post link such as `/post/41/` when sharing a specific reply, especially if you plan to change the posts per page.

Generated title segments use lowercase ASCII letters, numbers and hyphens. The software normalizes common accented letters and limits the title portion to 76 characters. A title with no usable characters produces an ID-only path. Only guest-visible records are eligible for title segments. Restricted records and members-only club discussions retain numeric IDs even for administrators. File transfers keep their original permission checks and URLs. Search text and optional filters can still appear in the query string. Links never grant access. Previously public titles can remain in shared links, logs and browser history after a visibility change.

Other directory links include `/members/`, `/pages/`, `/events/`, `/downloads/`, `/activity/`, `/search/?q=example`, `/saved/`, `/following/`, `/inbox/` and `/alerts/`. Individual downloads use `/downloads/ID/`. The usual visibility and sign-in rules still apply. Keep filters and search terms in the query string. Do not add `p`, `id`, `slug` or `page` query fields to a friendly path.

Administration, account setup, sign-in, downloads of file bytes and image previews keep their query addresses. Forms submit to the installation root. Search and page-jump forms can therefore return a query URL. Generated links and post redirects use the selected mode.

## Enable and verify

1. Start with friendly links off and check that ordinary links work. Serve only the generated `public` directory. Keep private files, source, tests, the console and the local router outside that web root.
2. Sign in, unlock Administration and open **Configuration → General settings → Friendly URLs**. Check the displayed installation path. Use the appropriate [server download](#download-the-server-rules) or the [local development router](#php-development-server).
3. After the operator installs the rules, follow **the forums test page** from the same settings screen. The forum directory should open with **Friendly URL check passed.** A successful GET to `/forums/` also returns the `X-CommunityEx-Routing: ready` response header. A redirect to the homepage without that header does not confirm routing.
4. Select **Use readable links for forums and topics** and choose **Save general settings**. Open a board, follow a topic and go to another page. Check the address, heading, styles, images, search, post links and reply form. Test a restricted topic as a guest and a permitted member.
5. If a test fails, open `/?p=general` directly, clear the checkbox and save. For a subfolder use `/community/?p=general`. If needed, sign in at `/?p=login` under the same installation root. Disable friendly links before removing rewrite rules. With the setting off, nested content paths return a 404 except for the directory probe.

## Download the server rules

The two downloads in **Friendly URLs** require an unlocked administrator session. They are plain text templates. Downloading a file leaves the forum setting and web server unchanged. Back up the current configuration before merging rules, and keep existing authentication, access restrictions and certificate validation in place.

| Button | File | Operator action |
| --- | --- | --- |
| Download Apache .htaccess | `communityex-apache.htaccess` | Merge into the [Apache](#apache-24) site’s `public/.htaccess`. If there is no existing file, rename the download to `.htaccess` in that directory. |
| Download Nginx configuration | `communityex-nginx.conf` | Merge the `try_files` line into the matching [Nginx](#nginx-with-php-fpm) location in the HTTPS server configuration, outside the web root. |

The path comes from the validated PHP entry point. For an installation at `/community/`, Apache receives `RewriteBase /community/` and Nginx routes missing paths to `/community/index.php`. If the displayed path is wrong, [check the mount](#subfolder-and-troubleshooting-checks) before installing either file. Download fresh rules after moving the forum. The **Public site address** controls canonical URLs and feeds separately.

Both templates leave existing files and directories to the web server. A real directory named `forums`, `topic` or another route can mask the corresponding forum page. Verify public assets and directory names during deployment. If a change interrupts access, restore the saved configuration and test ordinary query links before trying again.

## Search engines and RSS

Open **Administration → General settings → Search engines**. Enter the full **Public site address**, including HTTPS and any installation directory, such as `https://community.example.org/forum/`. Omit filenames, credentials, query strings and fragments. Set **Home page description** to a summary of up to 160 characters or leave it blank to use the welcome text. Save the settings.

CommunityEx builds absolute links from this configured address. Query links and friendly links both support canonical URLs. The home page, public forums, topics with visible posts and published public pages can have canonical links. Eligible paginated views use their own page numbers. Other views receive `noindex, nofollow`. Public snippets can include forum descriptions, page text and excerpts of visible posts. Review what guests can read before enabling discovery.

| Address relative to the installation | Contents |
| --- | --- |
| `?p=sitemap` | One entry per eligible public document. Above 2,000 entries, this returns an index linking to parts of up to 2,000 entries each. |
| `?p=rss` | Latest public topic titles, links and dates across forums. |
| `?p=rss&board=12` | Latest public topics in forum 12. A category feed includes its public descendants. |

Under **RSS feeds**, choose the feed title and number of latest topics per feed, from 1 to 100. Defaults are the community name and 25 topics. Feed item identifiers keep the original query format across routing changes. [Importing feeds](RssImport.md) and [scheduled imports](RSS-SCHEDULES.md) are configured separately.

Open **View XML sitemap** and **View RSS feed** as a guest. Check the hostname, installation folder and a sample of links, including a renamed topic. Verify that restricted forums and hidden topics are absent. Submit the checked sitemap address to your search engine if desired.

Leave the public address blank to disable canonical links, the sitemap and feeds. Maintenance mode and the restricted profile also suppress these outputs. Search engines and feed readers may keep earlier copies.

## PHP development server

Run the following from the project directory after [installation](README.md). Use the same private `CX_DATA` as the installer. Keep the server bound to loopback.

```sh
php -S 127.0.0.1:8080 -t public router.php
```

Open [the local forum directory probe](http://127.0.0.1:8080/forums/). The router serves the installed static assets and dispatches other requests to `public/index.php`. Use this router only for local testing at the server root. A regular production server needs its own routing rules.

## Apache 2.4

Enable `mod_rewrite` for the site, use `DirectoryIndex index.php`, turn off directory listings and MultiViews, and limit PHP execution to `index.php`. To use the download, the operator must permit the rewrite directives in this public directory. Review [Apache’s per-directory rewrite requirements](https://httpd.apache.org/docs/2.4/rewrite/htaccess.html), including `AllowOverride FileInfo` and the symbolic link options, with the host. Keep the existing access rules ahead of the fallback.

If the operator manages rewrites in the virtual host, keep `AllowOverride None` and put the rules directly in its `<Directory>` block. Use one approach per site. This example assumes a dedicated HTTPS host with a working PHP handler.

```apache
DocumentRoot "/srv/communityex/public"
<Directory "/srv/communityex/public">
    Options -Indexes -MultiViews
    AllowOverride None
    Require all granted
    DirectoryIndex index.php
    RewriteEngine On
    RewriteBase /
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteRule ^ index.php [END]
</Directory>
```

To mount at `/community/` on a shared site, keep its existing document root. Map only that prefix to the CommunityEx public folder with `Alias "/community/" "/srv/communityex/public/"` and use `RewriteBase /community/`. For a protected installation retain the configured authentication requirement in place of `Require all granted`. Validate virtual host changes with `apachectl configtest` before a graceful reload. Test `.htaccess` rules with actual requests because Apache reads them during request processing.

## Nginx with PHP-FPM

The downloaded block assumes a working `root` mapping, `index index.php` and an exact PHP handler for this installation’s entry point. Merge the [`try_files` directive](https://nginx.org/en/docs/http/ngx_http_core_module.html#try_files) into an existing location if present. Avoid duplicate locations. Keep PHP source and hidden configuration files inaccessible as static downloads.

This example assumes a dedicated HTTPS server block at the domain root. Adjust the filesystem path and PHP-FPM socket.

```nginx
root /srv/communityex/public;
index index.php;
autoindex off;
location = /index.php {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
    fastcgi_pass unix:/run/php/php8.5-fpm.sock;
}
location ~* \.php(?:/|$) { return 404; }
location ~ /\.(?!well-known/) { return 404; }
location / {
    try_files $uri $uri/ /index.php$is_args$args;
}
```

For a subfolder, verify that the existing mapping serves the correct public assets. Match both the downloaded location and the exact PHP handler to the installation prefix. For example, use `location = /community/index.php` with a `SCRIPT_FILENAME` pointing to that installation’s physical `public/index.php`. Validate with `nginx -t` before reloading.

Verify that the FastCGI parameters include `SCRIPT_NAME` with the entry point, `REQUEST_URI` with the original client path and query, `QUERY_STRING` with the original query, and the correct HTTPS state. A public deployment needs HTTPS and a protected PHP backend. See [deployment notes](SECURITY.md).

## Subfolder and troubleshooting checks

- Prefix all examples with the installation path. A topic mounted under `/community/` becomes `/community/topic/34-installation-tips/`. Use simple directory names beginning with an ASCII letter, digit, underscore or hyphen. Following characters may also include dots.
- For that example PHP must see `SCRIPT_NAME=/community/index.php` and `REQUEST_URI=/community/topic/34-installation-tips/`, with empty `PATH_INFO`. Preserve the installation prefix through any reverse proxy. Rewriting to `/index.php/community/topic/34-installation-tips/` will fail.
- If the web server returns a 404 for the probe, check the document root, rewrite rules and access settings. If every link opens the homepage, verify that the rewrite preserves the original request URI.
- If the layout is missing, request `theme.css` under the installation root. It should return a stylesheet. Check that static files were built with `php console.php build` and that the asset rules match the installed release.
