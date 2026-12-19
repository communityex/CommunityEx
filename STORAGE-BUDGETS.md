# Upload storage limits

Open **Administration → File storage → Upload limits**. Set each limit in whole MiB and save. A value of **0** removes that limit. A GiB is 1,024 MiB.

| Limit | Initial value | How it works |
| --- | ---: | --- |
| Per account per day | 50 MiB | Each account has its own allowance for attachments and gallery uploads, including staff accounts. It resets at midnight UTC. |
| Community media storage | 10,240 MiB (10 GiB) | Caps the combined size of stored database objects, folder attachments, gallery photos and thumbnails. |

The per-file size, permitted formats, publishing rate and server upload limits continue to apply independently. To close new attachments, clear the permitted file types in File storage.

## How usage is counted

* Each accepted attachment uses the uploader's daily allowance, including repeat submissions. SQLite counts one stored copy of an identical object toward the community limit. Files placed in a private attachment folder each take their own space.
* A gallery submission uses the larger of the original upload size and the combined size of its two saved renditions for the daily allowance. Only the normalized photo and thumbnail count toward community storage. Pending, hidden and rejected photos remain stored.
* A linked package, screenshot, avatar or attachment stays on its original storage and uses neither allowance. Conversions that copy media into CommunityEx, including offline gallery staging, count toward stored bytes. Importers can finish even if a community limit is exceeded. Review available disk space before starting a migration.
* A failed save or preview rolls back its charge. Lowering a limit leaves existing content and permissions intact. New uploads that need extra storage are refused when the community limit is reached. A reused database object can still be attached within the uploader's allowance.

Usage continues to be measured while a limit is disabled. Raising a limit takes effect on the next submission. The first upgrade counts existing saved media and starts daily tracking from that point. Only the most recent upload day and byte count are retained per account.

## Disk planning

The panel shows stored media bytes. Monitor free disk space separately for the SQLite database, journals, indexes, backups, generated files, temporary uploads, theme settings and any private attachment folders. Leave headroom for growth and backup operations. Space occupied by missing folder attachments remains reserved until their records are removed. Disabling a folder or hiding content does not reclaim storage.

Back up the private database and all configured attachment folders together. Keep separate copies of linked media. Restoring the database also restores counters, daily usage and limits. After a restore, check the storage paths and run `php console.php media --hash` to validate file availability and checksums.

Developers can run `php StorageBudgetTests.php` against disposable local fixtures. The suite exercises schema upgrades, staff access, rollback, daily rollover, duplicate files, private storage and gallery uploads when GD is available.

## Forum attachments

[Group limits](GROUP-LIMITS.md) can cap files per post, MiB per file and total attachment bytes per member. A pending post consumes space. Daily and shared budgets still apply. A rejected batch leaves no new post or charges.
