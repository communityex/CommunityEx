# Friendly URLs, search engines and feeds

CommunityEx uses query links by default. With **Friendly URLs** enabled, public forums and topics can include a short version of their title after the numeric ID. The ID identifies the record. Readers can still use old numeric paths and paths with an earlier title after a rename. Original query links work in either mode.

| Destination | Original link | Friendly link |
|---|---|---|
| Forum directory | `/?p=home` | `/forums/` |
| Forum | `/?p=board&id=12` | `/forum/12-product-support/` |
| Topic and reply | `/?p=topic&id=34&page=2#post-41` | `/topic/34-installation-tips/page/2/#post-41` |
| Link to a specific post | `/?p=jump&id=41` | `/post/41/` |
| Member profile | `/?p=member&id=5` | `/members/5/` |
| Published page | `/?p=page&slug=getting-started` | `/pages/getting-started/` |
| Event | `/?p=events&id=7&date=2027-04-03` | `/events/7/?date=2027-04-03` |
| Download category | `/?p=downloads&category=2` | `/downloads/?category=2` |
| Conversation | `/?p=inbox&id=7&page=2#message-21` | `/inbox/7/page/2/#message-21` |

For example, `/topic/34/` and `/topic/34-installation-tips/` open the same topic while friendly routing is on. When configured, the canonical link points to the current title. Use a permanent post link such as `/post/41/` when sharing a specific reply, especially if you plan to change the posts per page.

Generated title segments use lowercase ASCII letters, numbers and hyphens. The software normalizes common accented letters and limits the title portion to 76 characters. A title with no usable characters produces an ID-only path. Titles appear only for guest-visible forums and eligible public topics. Restricted forum and topic links retain numeric IDs, including when an administrator views them. Links never grant access. Previously public titles can remain in shared links, logs and browser history after a visibility change.

Other directory links include `/members/`, `/pages/`, `/events/`, `/downloads/`, `/activity/`, `/search/?q=example`, `/saved/`, `/following/`, `/inbox/` and `/alerts/`. Individual downloads use `/downloads/ID/`. The usual visibility and sign-in rules still apply. Keep filters and search terms in the query string. Do not add `p`, `id`, `slug` or `page` query fields to a friendly path.

Administration, account setup, sign-in, downloads of file bytes and image previews keep their query addresses. Forms submit to the installation root. Search and page-jump forms can therefore return a query URL. Generated links and post redirects use the selected mode.

## Enable and verify

1. Start with the setting off. Configure one of the servers below. Make sure ordinary links work first. Serve only the generated `public` directory. Keep all private files, source, tests, the console and the local router outside that web root.
2. Sign in as an administrator. Open **Administration → General settings → Friendly URLs** and follow **the forums test page**. The forum directory should open with **Friendly URL check passed.** A successful GET to `/forums/` also returns the `X-CommunityEx-Routing: ready` response header. A redirect to the homepage without that header does not confirm routing.
3. Select **Use readable links for forums and topics** and choose **Save general settings**. Open a board, follow a topic and go to another page. Check the address, heading, styles, images, search, post links and reply form. Test a restricted topic as a guest and a permitted member.
4. If a test fails, open `/?p=general` directly, clear the checkbox and save. For a subfolder use `/community/?p=general`. If needed, sign in at `/?p=login` under the same installation root. Disable friendly links before removing rewrite rules. With the setting off, nested content paths return a 404 except for the directory probe.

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

For a dedicated HTTPS virtual host with PHP configured, enable `mod_rewrite` and adapt the following example. Keep PHP execution limited to `index.php`. The rules below belong in the virtual host configuration. They preserve the original query string and route requests internally.

```apache
DocumentRoot "/srv/communityex/public"
<Directory "/srv/communityex/public">
    Options -Indexes -MultiViews
    AllowOverride None
    Require all granted
    DirectoryIndex index.php
    RewriteEngine On
    RewriteRule ^index\.php$ - [END]
    RewriteRule ^(?:theme\.css|app\.js|editor\.(?:js|css)|panels\.css|theme-studio\.(?:css|js)|landscape\.svg|mark\.svg)$ - [END]
    RewriteRule ^ index.php [END]
</Directory>
```

To mount at `/community/` on a shared site, keep its existing document root. Map only that prefix to the CommunityEx public folder with `Alias "/community/" "/srv/communityex/public/"`. Retain the directory block above and add `RewriteBase /community/` after `RewriteEngine On`. Keep the site's existing access restrictions in place. In a restricted preview, replace the public access directive with the appropriate authentication requirement.

## Nginx with PHP-FPM

This example is for a dedicated HTTPS server block at the domain root. Adjust the filesystem path and PHP-FPM socket. Use one exact entry point and remove competing generic PHP or static-file handlers from this virtual host.

```nginx
root /srv/communityex/public;
autoindex off;
location = /index.php {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
    fastcgi_pass unix:/run/php/php8.5-fpm.sock;
}
location ~ ^/(?:theme\.css|app\.js|editor\.(?:js|css)|panels\.css|theme-studio\.(?:css|js)|landscape\.svg|mark\.svg)$ {
    try_files $uri =404;
}
location / {
    rewrite ^ /index.php last;
}
```

Verify that the FastCGI parameters include `SCRIPT_NAME` with the entry point, `REQUEST_URI` with the original client path and query, `QUERY_STRING` with the original query, and the correct HTTPS state. A public deployment needs HTTPS and a protected PHP backend. See [deployment notes](SECURITY.md).

## Subfolder and troubleshooting checks

- Prefix all examples with the installation path. A topic mounted under `/community/` becomes `/community/topic/34-installation-tips/`. Use simple directory names beginning with an ASCII letter, digit, underscore or hyphen. Following characters may also include dots.
- For that example PHP must see `SCRIPT_NAME=/community/index.php` and `REQUEST_URI=/community/topic/34-installation-tips/`, with empty `PATH_INFO`. Preserve the installation prefix through any reverse proxy. Rewriting to `/index.php/community/topic/34-installation-tips/` will fail.
- If the web server returns a 404 for the probe, check the document root, rewrite rules and access settings. If every link opens the homepage, verify that the rewrite preserves the original request URI.
- If the layout is missing, request `theme.css` under the installation root. It should return a stylesheet. Check that static files were built with `php console.php build` and that the asset rules match the installed release.
