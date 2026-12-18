# Importing Invision Gallery photos

This experimental command handles selected Invision Community 4 and 5 Gallery SQL layouts. It has been tested with synthetic fixtures. Verify the schema, counts, sample images and privacy settings on an isolated installation before relying on the result.

## Prepare the files

1. Install CommunityEx and configure the CLI with the correct private `CX_DATA`. Finish any planned [forum import](MIGRATION.md) first. The Gallery command runs independently and does not require an imported forum.
2. Back up the destination to a new private file. Keep a restorable copy of the source database and all original media.
3. Prepare a trusted UTF-8 MySQL dump with standard `INSERT` statements, table definitions or explicit column names, and no triggers or stored routines. Use a local `.sql` or `.sql.gz` file outside the public folder. Do not put the dump inside the image tree.
4. Make a dedicated local copy of the Gallery image files, retaining their relative directory structure. Keep it read-only and separate from the application, its database and other uploads. Supply an absolute path. This is the only media folder approved for the command. Do not use a web URL, network share, live uploads root or symbolic links.
5. Enable GD with JPEG and PNG support, fileinfo and zlib in the CLI PHP runtime. Check the enabled extensions with `php -m`. Leave space for temporary SQLite storage, database growth and the transaction log. Run offline, since the image stage holds a database write lock.

## Preview and apply

Run from the CommunityEx source directory. Replace the example paths and table prefix. Use `4` or `5` for the source major version and omit `ibf_` for unprefixed tables.

```sh
php console.php backup /private/before-gallery.sqlite
php console.php gallery-import 5 /private/forum.sql.gz /private/gallery-images ibf_
```

The preview decodes each eligible image, generates renditions and rolls back the transaction. Compare `sourceImages`, `albums`, `images`, `inputBytes` and the `skipped` reasons with the source. The report omits names, captions and paths. If no image rows are found, check that Gallery was installed and exported, the prefix matches and the source includes the expected columns.

**Applying commits the verified subset.** Resolve missing and rejected files before continuing. Keep the reviewed backup and image tree unchanged. The command reads them again on apply. To apply the example above, run both commands below.

```sh
php console.php gallery-import 5 /private/forum.sql.gz /private/gallery-images ibf_ --apply
php console.php check
```

For an unprefixed version 4 dump on Windows, a preview could use the following command.

```powershell
php console.php gallery-import 4 'D:\Backups\forum.sql' 'D:\GalleryCopy'
```

An apply with zero verified images fails. A database failure rolls back the transaction. CommunityEx records one successful Gallery import per installation. Replaying the same backup, prefix and major version does not duplicate photos. To correct a partial import or use a changed backup, restore the pre-import backup in isolation and repeat the rehearsal. There is no incremental merge.

## What transfers

| Source | Supported fields and behavior |
|---|---|
| `gallery_images` | Requires `image_id`, `image_approved`, an album or category ID column, and `image_masked_file_name` or `image_file_name`. Only rows with approval value `1` qualify. Explicitly hidden or deleted rows, future dates and rows marked as other media are skipped. |
| Albums | A positive `image_album_id` requires a matching `album_id` from `gallery_albums` or `gallery_albums_main`. Album name and description become plain text. |
| Images without albums | A positive `image_category_id` must match `category_id` in `gallery_categories`. Each such category becomes a separate album. Missing references, hidden containers and unassigned images are skipped. Categories and albums retain separate identities even when their numeric IDs match. Empty albums are omitted. |
| Image path | The masked filename takes precedence when the column exists. A bare filename can use `image_directory` as its parent. A relative path already containing a slash is resolved directly under the approved folder. No recursive filename search or remote retrieval occurs. A positive `image_file_size` must match the file length. |
| Photo metadata | `image_caption` and `image_description` become a single plain-text caption up to 1,000 characters. `image_date` supplies the Unix timestamp when present. No member identity is inferred from an old numeric ID. |

Eligible files are JPEG, PNG, GIF or WebP images supported by the server's GD build. The extension and detected type must agree. Input limits are 12 MiB, 12 megapixels and 8,192 pixels on either side. The decoder can reject images that exceed the current PHP memory budget. CommunityEx stores a still photo up to 1,920 pixels and a thumbnail up to 480 pixels as re-encoded JPEG or PNG data in SQLite. Animated images lose animation. Originals, EXIF metadata and executable content are not copied into the gallery.

## Privacy review

Every imported album starts archived, restricted to administrators and closed to member uploads. The approved images inside it are ready to display as soon as the album is restored and given a wider audience. Review every image and caption before changing either setting. Test direct photo and thumbnail access as a guest, member and administrator.

Source permissions, ownership, club membership, private sharing, comments, likes, tags, custom fields, category hierarchy and moderation history do not transfer. Missing localized labels use an ID-based fallback. Videos, external media, storage-provider URLs and alternate filename layouts need separate review. Keep originals and source permissions available for comparison.
