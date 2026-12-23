# Import attachments, uploads and downloads

**Save both the database and the files.** A forum SQL dump tells CommunityEx which post, message, member or download owns a file. The original bytes usually live in separate folders. Take a consistent snapshot of both, keep a second restorable copy and rehearse on a private installation with registration closed.

## File source in the web importer

Leave **File source** on automatic to match a single approved forum root. With several approved roots, the worker compares real file samples first and uses path hints to break ties. Ties and missing evidence require a manual choice. Broad parent directories are never searched automatically.

- **Use files in place** reads approved local folders or a mounted share. Keep them online and readable.
- **Create new copies** stages independent files. Originals are left untouched.
- **Copy from SFTP, FTPS or FTP** always downloads files into local storage. Use the profile builder above the import form and install its JSON privately following [Remote copy](#remote-copy). The importer suggests one matching profile per library when the name equals the library or ends in its name after a hyphen, such as *old-uploads*. Review the selections, especially if you have multiple installations.
- **Import database only** defers linking until you choose a source later.

For either copy option, set the import worker’s *CX_MEDIA_STAGE* environment variable to an existing dedicated private folder outside the application, all original media, the web root and private data. Restart the worker. Leave room for the known bytes shown in the preview, files of unknown size and the database. Remote credentials belong to the worker environment. The SQL backup cannot specify a remote server or a destination. No remote connection occurs during the preview.

After approval the worker saves the database first. It stages the referenced files and verifies each copy. Each complete library switches independently. An incomplete copy remains separate for review. Reopen **Import forums** to see the result. Check **File storage** before removing any old library. After an interruption, check the completed database and use the command-line tools for recovery. Do not reapply the SQL backup to an installed site.

Choose one method per library.

| Where the originals are | How to proceed |
|---|---|
| A private folder or a mounted NAS that will remain available | [Link the folder directly](#link-a-library). No duplicate storage is needed. |
| A local disk or mounted share that you want to retire | [Copy referenced files](#local-copy) to a new folder, verify them and switch the library. |
| A server with SFTP, SSH file transfer, FTPS or FTP | [Use a private transfer profile](#remote-copy) to pull a local copy. The forum serves the resulting local files. |
| Object storage, a custom file provider or an unsupported layout | [Export the originals separately](#files-that-need-separate-work) and match the paths on a private copy. |

## Prepare the import

Run commands from the CommunityEx application directory. Set `CX_DATA` to the installation’s private data folder in the CLI and web service. Keep the SQL dump, file trees, transfer profiles and reports outside the web root and the source repository.

- **New migration.** Follow the [forum migration guide](MIGRATION.md) to preview and apply one core import into an empty installation. In the 0.3.37 release, follow [worker setup and backup selection](MIGRATION.md#2-import-from-administration) for **Administration → Import forums**, or use the CLI. Review skipped records before applying. In a CLI snapshot, compare `media.jsonl` with the media and review counts in Invision’s `inventory.json` or the other adapters’ `skipped` counts in `manifest.json`. A preview rolls back, so the copy commands need an applied import.
- **Previously imported forum.** Back up the installed database, directory settings and original media before [upgrading](UPGRADE.md). Run `php console.php media-report --all` on the upgraded copy to see which references already exist. You can restore or relocate their files without importing the forum again. An upgrade cannot reconstruct associations that the previous converter skipped. To recover those associations, convert the original SQL again and import it into a fresh private installation. Compare the results and plan for any newer posts before switching sites. Core imports do not merge forum histories.

## Source layouts

For an administrative import, leave **Source platform** on **Detect automatically** and enter [one approved original forum root](FORUM-ROOT.md) such as `/mnt/forum`. Both the worker and web service need read access. The preview compares file references and selected storage settings from the dump with approved locations. Verify each proposed library. The SQL upload supplies references and settings only. Leave the source mounted after applying until you have verified independent copies.

For a sibling such as `/mnt/board-images` or an alternate drive, have the operator [approve nearby names or export directory constants](FORUM-ROOT.md#media-outside-the-forum-root). CommunityEx never loads the source site's PHP configuration. If no candidate matches, verify the mount and file layout, then preview again or [link a library](#link-a-library) separately after importing. If administration expires, opening **Import forums** or **Migration review** and unlocking returns you directly to that page.

When configuring individual libraries in **File storage**, the library root is the directory **above** the relative path in the report. For example, if the report says `monthly_2025_01/image.jpg` and the file is `/mnt/forum/uploads/monthly_2025_01/image.jpg`, select `/mnt/forum/uploads`. Preserve case, subfolders and generated storage names. Two users can upload different files with the same display name.

### Invision Community 4 and 5

Use the SQL import for file associations. Include the relevant content tables, `core_attachments`, `core_attachments_map`, `core_members` and, for Downloads, `downloads_files` and `downloads_files_records`. For automatic version and folder detection, include `core_applications`, `core_file_storage` and `core_sys_conf_settings`. The worker uses local filesystem hints when available. Paths from the old host do not authorize new folders.

| Library | What the SQL adapter links | What to copy |
|---|---|---|
| `uploads` | Matched post and archived post attachments, eligible private message attachments, download description attachments and custom avatars | The original `attach_location` tree and profile photo paths. A thumbnail can be used when the main photo field is empty. |
| `downloads` | Current, visible package records of type `upload` | The originals at the recorded `record_location` paths. |
| `screenshots` | Current, visible screenshot records of type `ssupload` | The corresponding screenshot tree, including its subdirectories. |

An attachment can have more than one valid parent. Keep each relationship so access follows the parent. Check the review counts for ambiguous or missing mappings, moderation holds, deleted conversations, files on comments or reviews, older package versions and external links. Keep paid or restricted listings private until their access rules are verified. If the source split one library across multiple stores, assemble a private tree by exact relative path. Resolve collisions against trusted originals before proceeding.

### Other SQL adapters

These experimental adapters map supported **post attachments** to `uploads`. Their private messages, avatars, add-on libraries and custom file permissions require separate review.

| Source | Expected layout under `uploads` |
|---|---|
| Simple Machines Forum 2.x | Approved, ordinary attachments use `<id_attach>_<file_hash>.dat` on SMF 2.1 and `<id_attach>_<file_hash>` on earlier releases, with a 40-character hexadecimal hash. For one folder, put the originals directly under the root. If the report lists multiple SMF folders, use numeric `id_folder` subfolders such as `3/<id_attach>_<file_hash>`. Check the generated paths. For SMF 2.0 with an empty file hash, the importer also recognizes common legacy ASCII filenames. Keep the original physical filenames and review missing, malformed or skipped entries. |
| MyBB 1.8 | Keep the original uploads tree, including each visible attachment’s relative `attachname` and date folders. |
| phpBB 3.x | Select the folder containing each `physical_filename`, commonly the source `files` directory. The converter excludes orphan and private-message attachments. |
| XenForo 2.x | Select the original `internal_data/attachments` tree. Associated post files use `<floor(data_id / 1000)>/<data_id>-<file_key>.data`. For example, data ID 2345 and key `abc123` give `2/2345-abc123.data`. If the schema lacks `file_key`, the adapter uses a valid 32-character hexadecimal `file_hash`. Custom `file_path` records and thumbnails require separate handling. |

## Link a library

Only approve dedicated private media folders. Give the PHP service read access, including permission to traverse parent directories. Avoid a share root, a source application directory or any folder containing unrelated backups or keys. **The storage command immediately selects the path.** For a remote pull, skip this step until the copy is ready.

```sh
php console.php storage uploads "/mnt/forum/uploads"
php console.php storage downloads "/mnt/forum/downloads"
php console.php storage screenshots "/mnt/forum/screenshots"
php console.php media
```

Use only the libraries you have. On Windows a mounted share can be configured with PowerShell.

```powershell
php console.php storage uploads '\\server\share\forum\uploads'
php console.php media
```

The CLI records approved paths in `CX_DATA/storage.json`. **Administration → File storage** lets an administrator select among them. Changing a root marks its references pending. Run the scan again after switching. If you plan to leave the originals in place, go to [verification and recovery](#verification-and-recovery).

## Local copy

First link the source library. If it is a trusted, complete copy, run `php console.php media --hash` to establish fingerprints before moving it. Create an empty, writable destination. Use an absolute path outside the application, web root, `CX_DATA`, approved libraries and new attachment stores. Choose a separate destination for each library. Avoid links and paths through linked directories.

```sh
php console.php media-copy uploads /srv/forum-media/uploads
```

Check the plan, including `references`, distinct `paths`, `expected_bytes`, `unknown_sizes` and `unresolved`. Allow extra space for unknown sizes and temporary files. A plan checks configuration and recorded paths. It does not open individual source files or test a remote login. After review, run the same command with `--apply` last.

```sh
php console.php media-copy uploads /srv/forum-media/uploads --apply
```

The copy processes each referenced relative path once. It skips unrelated files and keeps the existing library selected. **Finish retries before approving the destination** because the copier refuses to write into an approved library. See [verification and recovery](#verification-and-recovery) to switch.

## Remote copy

Use a dedicated read-only account limited to the backup tree. Create the destination as described under [Local copy](#local-copy). The profile supplies the source, so you can skip linking the originals. Make sure the CLI PHP cURL extension supports the chosen protocol. This command lists the protocols in that PHP build.

```sh
php -r 'print_r(curl_version()["protocols"]);'
```

Create `CX_DATA/media-sources` privately. Use a short profile name beginning with a lowercase letter, followed by lowercase letters, digits, underscores or hyphens, up to 32 characters total. Store the JSON and any private key as regular, unlinked files of at most 64 KiB each. On Unix use mode `0700` for the directory and `0600` for each file. On Windows restrict access to the operator. Keep passwords and passphrases out of JSON, URLs, web settings and shell history.

### SFTP and SSH

Save the following as `media-sources/old-uploads.json` inside the private data folder. Replace the example values. Obtain the SSH server’s SHA-256 host key fingerprint independently from the server operator. The placeholder must be replaced by the actual Base64 fingerprint.

```json
{
  "protocol": "sftp",
  "host": "archive.example.org",
  "port": 22,
  "base": "/backups/uploads",
  "username": "forum-reader",
  "host_sha256": "SHA256:REPLACE_WITH_VERIFIED_FINGERPRINT",
  "key": true
}
```

`ssh` also uses the SFTP subsystem. A shell-only or SCP-only account cannot be used. The PHP cURL build must support `sftp` and SSH host key pinning. For key authentication put the matching private key in `media-sources/old-uploads.key` and provide `CX_MEDIA_KEY_PASSPHRASE` in the CLI environment if required. For password authentication omit `key` or set it to `false` and supply `CX_MEDIA_PASSWORD` at apply time.

```sh
php console.php media-copy uploads /srv/forum-media/uploads old-uploads
php console.php media-copy uploads /srv/forum-media/uploads old-uploads --apply
```

### FTPS and legacy FTP

For explicit FTPS, the following `media-sources/old-downloads.json` requests TLS on port 21. For implicit FTPS choose `ftps-implicit` and port 990. Use a hostname matching the server certificate and a trusted CA configuration. Omit SSH fields.

```json
{
  "protocol": "ftps",
  "host": "archive.example.org",
  "port": 21,
  "base": "/backups/packages",
  "username": "forum-reader",
  "max_bytes": 1073741824
}
```

For all protocols `base` is an absolute subdirectory as seen by the login, with no trailing slash. The optional positive integer `max_bytes` caps each file in bytes. Here it is 1 GiB. Set it high enough for the largest expected package. Use a separate profile for each source folder.

**Plain FTP exposes the login and files in transit.** Prefer SFTP or FTPS. Only on a trusted, isolated network, an operator can explicitly select legacy FTP with the following settings.

```json
{
  "protocol": "ftp",
  "host": "legacy.example.org",
  "port": 21,
  "base": "/backups/packages",
  "username": "forum-reader",
  "allow_plain_ftp": true
}
```

For a password-based profile, preview first. This Bash example prompts for the password inside a temporary subshell. Replace the profile name if needed.

```bash
php console.php media-copy downloads /srv/forum-media/downloads old-downloads
```

After reviewing the plan, run the transfer.

```bash
(
  read -r -s -p 'Transfer password: ' CX_MEDIA_PASSWORD || exit 1
  printf '\n'
  export CX_MEDIA_PASSWORD
  php console.php media-copy downloads /srv/forum-media/downloads old-downloads --apply
)
```

Clear any credentials set outside the subshell after transfer. Retire temporary profiles, keys and server access after acceptance. If PHP lacks the protocol or host verification support, use a trusted transfer client to download the same folder tree in binary mode, then follow [Link a library](#link-a-library).

## Verification and recovery

1. Check `unresolved` and the exit status after copying. An incomplete batch can leave successfully copied files in place. The summary shows up to 25 example local file IDs. Fix the cause and retry against the same destination. Identical files count as `unchanged`. A different file becomes a `conflict` and stays untouched.
2. Compare the staged tree with trusted source checksums. The copier checks nonzero content, recorded lengths when available, stored hashes and a SHA-256 reread of newly staged bytes. A first fingerprint establishes a baseline. It cannot prove an unknown original was complete or safe. Scan imported content for malware before allowing access.
3. When all expected files are accounted for, grant the PHP service read access to the new tree. Its subdirectories and files may initially be readable only by the CLI operator. Record the previous root, then switch one library at a time. For example, after copying uploads run the following commands.

   ```sh
   php console.php storage uploads /srv/forum-media/uploads
   php console.php media --hash
   php console.php media-report
   php console.php check
   ```

4. Review **Administration → File storage → File status**. `media` updates saved scan results across configured libraries. `media --hash` also records eligible SHA-256 fingerprints and can take hours. `media-report` reads the last results as JSON lines and defaults to exceptions. Add `--all` for every linked reference. Keep reports private because they include relative paths, checksums and parent IDs. New native attachments have separate scan totals.
5. Test actual previews and downloads with both permitted and excluded accounts. Include an older post, a hidden topic, a private message participant and an unrelated member, an avatar, a screenshot and a package where available. Keep unresolved content private. If verification fails, reselect the previous trusted root in **File storage**, rescan and restore the matching backup if needed.

| Finding | Next action |
|---|---|
| Missing, empty or incomplete | Check the exact library root, spelling, case, date folders, mounted volume, read permissions and original backup. Restore the original bytes and rescan. |
| Size or hash mismatch | Compare against the same snapshot. Check for a partial transfer, recompressed image, thumbnail or different version. The local size exception does not relax copy checks. |
| Unsafe path or conflicting records | Review the stored key and parent manually. The copier rejects traversal, hidden path components, script-like names and some nonportable characters including literal `#` and `?`. If the source and destination both support a legitimate special character, copy the exact name privately and verify it with a library scan. Never expose a whole uploads folder or guess by display name. |
| Over profile limit, connection or write failure | Check the per-file cap, disk space, permissions, credentials, protocol support and server identity. Resolve trust failures with the source operator. Retry before switching. |
| Interrupted copy or conflict | The copier first tries a hard link from the verified temporary file. Where unavailable it creates the final file exclusively and rechecks the bytes. Allow extra space for both copies. After a power failure, inspect partial files and manually move incomplete or conflicting copies aside in private storage before retrying. Preserve trusted originals. |

## Files that need separate work

- **Missing associations or unsupported storage.** REST capture alone does not create media associations. Use a matching SQL backup where possible. For a custom provider, export exact original object keys to a dedicated tree using the provider’s tools. If an exact safe path already exists in the report, a private read-only mount or manual binary copy can supply it. For unmapped files, verify the parent and audience first, then reattach through an authorized account or build a [reviewed offline snapshot](MIGRATION.md#snapshot-format-for-adapter-authors). Keep ambiguous items in a restricted archive.
- **Inline images, external URLs and embeds.** A linked attachment can appear separately from its old position inside a post. Inspect imported posts, articles and descriptions, restore permitted files and edit broken references. The copier does not crawl pages or download URLs found in posts.
- **Gallery and themes.** Follow the [Gallery import guide](GALLERY-IMPORT.md) for a separate offline pass over a dedicated local image tree. Eligible still images are re-encoded. Preserve originals, animations, videos and unsupported formats separately. Use the [theme backup guide](THEME-BACKUP.md) for supported design assets.
- **Embedded snapshot files and future uploads.** Explicit `attachments` rows with checksummed files under the snapshot’s `files/` folder use database storage. The library copier handles linked `media` rows only. [Storage settings for new attachments](ADMINISTRATOR.md#choose-where-post-attachments-go) govern future posts and replies. They do not relocate previously imported media.
