# Link a forum's files with one path

For the CommunityEx 0.3.26 release, [set up the worker and select a backup](MIGRATION.md#2-import-from-administration). Use the original forum's top-level directory or a mounted copy of it. CommunityEx links the files in place and keeps each imported attachment's existing parent permissions. Keep this storage available after migration, or [copy the verified files](MEDIA-IMPORT.md#local-copy) before retiring the source.

## Administrator

1. Open **Administration → Import forums** on an empty installation. Leave **Source platform** on **Detect automatically** and the prefix blank. Select the matching database backup. If prompted, choose a specific platform, version or prefix.
2. Check or enter the approved **Original forum root** on the server. A single approved root can appear automatically. For example, use `/mnt/migrations/board` when attachments are in `/mnt/migrations/board/uploads`. Ask the operator to approve [folders outside the forum root](#media-outside-the-forum-root) if needed. A browser folder on your computer must be mounted on the server first. Leave the field blank for a database-only migration.
3. Preview the import. Check the detected software, version, prefix and proposed uploads, package and screenshot folders against the originals. A folder match alone cannot confirm all the files are present. If any folder is wrong, have the operator adjust the configuration and preview again.
4. Confirm the import. The paths are saved with the database changes. A preview, cancellation before applying, or rollback leaves the old settings in place.
5. Before opening the site, run `php console.php media` and `php console.php media-report --all` from the application directory with the same private data configuration. Check the report and test a restricted and a public file with the appropriate users.

If administration locks, open **Import forums** or **Migration review** and confirm your password to return directly to that page. Check the worker's status before submitting again.

## Operator

Give the web process and import worker read-only access to the old media. Keep the source application and its backup outside the CommunityEx public directory. Approve a single root through `CX_FORUM_ROOT` in both processes, or save a JSON array in `forum-roots.json` inside `CX_DATA`. Keep this file writable only by trusted operators. This Windows example approves a folder on a share and another on a local drive.

```json
[
  "//nas.example.test/backups/community",
  {
    "root": "D:/migrations/community",
    "libraries": {
      "uploads": "files/old-uploads",
      "downloads": "packages",
      "screenshots": "previews"
    }
  }
]
```

Use only the entries you need. On Windows, forward slashes in JSON avoid escaping backslashes. A UNC share requires a directory below the share and credentials already available to the PHP service account. If the service has permission to open files but cannot list the forum directory, set `libraries.downloads` to the exact name of the protected package directory. On Linux mount the share first. Never put a username, password, URL or API key in this setting.

Prefer an exact forum root. For a directory containing several dedicated forum backups, `[{"base":"/mnt/migrations"}]` allows a user to enter a matching descendant such as `/mnt/migrations/board-a`. Anyone authorized to import could select any matching directory under that base. Keep unrelated data outside it. Directory links, traversal, drive roots, bare shares and remote URLs are refused. A Windows share that prevents canonical path checks requires an exact approved UNC root. An explicit root rule takes precedence over a base.

### Default subfolders

| Source | Folders relative to the forum root |
| --- | --- |
| Invision Community 4 or 5 | `uploads` for post files, private-message attachments and avatars. Package files can use one `downloads_protect_*` directory, `downloads`, `uploads` or `uploads/downloads`. Screenshots can use `screenshots`, `uploads`, `uploads/screenshots` or `downloads/screenshots`. |
| Simple Machines Forum 2 | `attachments` |
| MyBB 1.8 | `uploads` |
| phpBB 3 | `files` |
| XenForo 2 | `internal_data/attachments` |

Use `libraries` to replace the default subfolders for a library. Each value is a relative subdirectory of the approved root. For multiple protected package folders, set `libraries.downloads` to the intended directory. Use `libraries.uploads` for a custom attachment directory on any supported platform.

### Media outside the forum root

Suppose the restored forum is in `/mnt/migrations/board`, its uploaded images are in `/mnt/migrations/board-images`, and the package files and screenshots are on a separate mounted drive. A trusted operator can export just the directory values into `CX_DATA/forum-roots.json`. Use the paths on the current host. The administrator still enters only `/mnt/migrations/board`.

```json
[
  {
    "root": "/mnt/migrations/board",
    "nearby": ["board-images", "media/old-uploads"],
    "constants": {
      "DOWNLOADS_PATH": "/srv/forum-archive/packages",
      "SCREENSHOTS_PATH": "/srv/forum-archive/screenshots"
    }
  }
]
```

- **Nearby names.** Each `nearby` entry is relative to the forum root's **parent**. The second entry above permits `/mnt/migrations/media/old-uploads`. List up to 32 dedicated folders using forward slashes. Avoid `..` and absolute paths. An exact root checks only the listed siblings. A `base` rule can also check the standard names beside a selected forum and under the adjacent `media` folder, provided the parent stays inside the approved base.
- **Exported constants.** Supply absolute directory values from a trusted storage inventory or administrator settings. For attachments use `UPLOAD_PATH` or `ATTACHMENT_PATH`. For XenForo, `INTERNAL_DATA_PATH` points to the internal data directory and CommunityEx appends `attachments`. For Invision packages and screenshots use the keys shown above. A constant can supply a candidate even when the backup lacks usable hints or samples. Never upload a configuration script, credentials or unrelated settings. CommunityEx does not read or execute the source site's PHP.
- **Existing storage choices.** The worker also considers libraries already approved through `CX_DATA/storage.json` or `CX_UPLOADS`, `CX_DOWNLOADS` and `CX_SCREENSHOTS`. Use identical settings in the worker and web service.

### How the worker chooses a folder

The worker compares approved locations with up to eight distinct relative filenames per library. Matching sizes increase the score. It also compares directory names with storage hints in the SQL export, so a Linux path can help identify a folder moved to a Windows share. An old path in the export never grants access to that location.

For Invision, useful hints include filesystem directories in `core_file_storage` and upload settings in `core_sys_conf_settings`. Other adapters can use SMF `attachmentUploadDir`, MyBB `uploadspath`, phpBB `upload_path` or XenForo `attachmentPath` and `internalDataPath`. Nearby and previously approved external libraries need a matching hint or file sample. If an outside location ties for the best score, narrow the approvals and preview again. With only standard subfolders and no other evidence, the first available folder in the listed order wins.

For split libraries, custom layouts, file associations the SQL converter cannot recover, or object storage, see the [media migration guide](MEDIA-IMPORT.md). You can still select separately approved folders in **Administration → File storage**. Recreate host approvals after restoring a site on a new server. Removing a root approval disables access through that rule. Folders also approved independently through the storage command retain their separate approval.
