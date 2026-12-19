# Blogs

Open **Administration → Blog settings**. Blogs start disabled, with an administrator preview and a General category. Choose a readership, who can write and how comments should be reviewed. Staff can publish directly. The initial policy sends member entries and comments to review.

## Start a personal blog

1. Open **Blogs → Write an entry**. Choose a category that your intended readers can access. Use the title you want to appear on your blog and introduce the blog in the opening lines. Select **Publish** or **Submit for review** and save.
2. After publication, open the entry and select **Use as my blog introduction**. Its title and a short excerpt appear at the top of your personal blog. The **Read introduction** link opens the complete entry and comments.
3. Write further entries in any category available to you. Use **My entries → View my blog** to open your blog. Each reader sees only the categories and entries they can access.
4. To replace the introduction, choose another published entry you wrote. **Remove introduction** restores the default heading and keeps the original entry. Imported entries cannot serve as introductions.

Open **Blogs → Blog writers** to find a listed writer by name. Writers are sorted by their latest visible publication. The writer page combines published entries across readable categories and includes a search box and a category filter. An unlisted profile stays outside the writer directory. Unlisting the profile leaves its published entries in their original categories.

An introduction follows the entry's permissions and moderation status. If the entry returns to review or becomes hidden, readers see the default heading until it is published again. A reader without permission to view the entry never sees its introductory text.

## Publishing

* Use **Write an entry** to save a private draft or submit an entry. The shared editor supports formatting, links and preview. Entries and comments accept up to 50,000 characters of text. They do not accept attachments.
* **My entries** includes the current writer's drafts and submissions. A private draft is visible only to its author. Returning a published entry to draft or review takes its existing comments out of public view with it.
* **Review** lists pending, declined and hidden content within the reviewer's permitted categories. Each review or edit checks the current revision. An administrator must review imports.
* Category audiences can narrow site readership. A read-only category prevents member submissions and closes new comments. Review current posts and comments before widening access. Entries stay in their original category after first publication.
* Search by entry title, body or writer and narrow by category. Comment links open the page containing that comment for the current reader. The directory and comments use the same visibility rules for counts and content.

## Private Invision blog transfer

Work on a private rehearsal installation. Back up the destination, complete the corresponding forum member import first and use the **same source community** for both imports. Use a complete local SQL or gzip backup outside the web root.

```sh
php console.php blog-import 4 /private/backup.sql.gz
php console.php blog-import 4 /private/backup.sql.gz --apply
```

Use `5` for a version 5 SQL backup. For prefixed tables, supply the prefix after the filename and before `--apply`. Preview rolls back its staging transaction. Check the totals and skipped reasons before applying. The destination accepts one blog transfer. Restore the pre-import copy if another source needs testing.

The reader looks for `blog_blogs`, `blog_entries` and optional `blog_comments`. It projects recognized published or approved text, parent references and dates. It excludes explicit drafts, unapproved, hidden, disabled, private, future and orphaned items where those fields are available. Anonymous and unmatched authors receive a generic byline. Other author numbers resolve only through imported member mappings. SQL data is read as literals. HTML becomes plain text, title lengths are limited, and original templates, attachments, access rules, reaction counts and embedded media are outside this transfer. The supported field shapes are covered by synthetic 4 and 5 fixtures. Custom add-ons and differing schemas may require adjustments.

Every imported blog starts as a locked administrator category. Entries and comments start **Imported for review**. Read them, confirm ownership and source permissions, edit sensitive text and approve eligible entries individually. Then review their comments separately. A staged item stays private even if its category is opened early. Change the category audience in Blog settings only after review. Imported entries initially have new comments closed.

Run `php BlogTests.php` for a disposable local check of visibility, editing, moderation, spam controls, paging and both import formats.
