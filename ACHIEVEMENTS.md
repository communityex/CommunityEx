# Achievements and ranks

**Leaderboard** displays contributions on forums that a guest can read, including every ancestor forum. Ties share a position. Choose all time, the last 30 days, or the last 7 days. Periods use the original post date. Rank titles reflect all-time totals.

By default a public post earns one point, an accepted answer earns five additional points, and each qualifying reaction earns two. Self-reactions do not count. The calculations exclude hidden posts, hidden or archived topics, restricted areas, unlisted or blocked accounts and members who turned off public statistics. Reactions from those accounts do not add points either. Changing access or hiding a post updates the score on the next request. Private messages and imported totals never contribute.

## Manage the program

1. Open **Leaderboard → Manage achievements** as an administrator.
2. Set points per activity from 0 to 100. Changes recalculate existing scores. Turn off the directory to hide achievements and the leaderboard from ordinary visitors.
3. Create ranks with a minimum point threshold. Each enabled threshold must be unique. The highest matching rank is displayed.
4. Create automatic badges using public posts, accepted answers, reactions or points. A badge is visible while the member meets the rule.
5. For a manual badge, enable it and open its edit screen. Enter the recipient’s member number under **Manual awards**. Only active members with listed profiles and public statistics can receive new public awards. Revoke an award from the same screen.

Editing a rank or badge checks its revision. Editing, awarding and revocation are administrator-only actions recorded in the audit log.

## Import historical achievements

After import, open **Manage achievements → Imported leaderboard** to review the top 25 positive point totals from unblocked accounts. This administrator-only list includes historical totals from the source. It is separate from public scores.

On an installation with `CX_LOCAL_ONLY=1`, an administrator can turn on **Local preview only** to include unclaimed imported authors who already have public posts. Only display names and public contribution totals appear. Unlisted accounts have no profile links or photos here. Blocked accounts, hidden posts, private statistics and non-public forums remain excluded. This switch defaults off and has no effect outside local mode.

Import the corresponding community first, then use a local SQL or gzip-compressed SQL export of that same database. Keep it outside the public directory. Start with a preview.

```sh
php console.php achievements-import 5 /private/forum.sql.gz forum_
php console.php achievements-import 5 /private/forum.sql.gz forum_ --apply
```

Use `4` for an Invision 4 export. Omit `forum_` for unprefixed tables. Exports should include table definitions or complete column lists. The importer reads the supported fields from `core_member_ranks`, `core_badges`, `core_members`, `core_member_badges` and matching rank and badge labels in `core_sys_lang_words`. It accepts plain text labels and discards artwork, application code, award rules, recognition text and unrelated account fields. Input SQL is parsed as data.

The preview validates the same records and rolls them back. Check the counts, especially unmapped members and unmapped badges. A source ID must resolve through the existing member import map. Installation owner ID 1 is excluded. Applying again skips existing definitions, awards and totals, preserving local edits. Use a single source community per destination.

New definitions start hidden. Review each one before enabling it. Imported ranks can use the local scoring thresholds, and imported badges become available for manual awards. Original imported awards remain private even after the badge is enabled. The optional **imported history** setting lets each signed-in owner see their own historical points and approved badge history on **My achievements**. Leave it off until the migration has been reviewed.

Run `php AchievementTests.php` with the normal CLI test dependencies to exercise isolated synthetic imports, scoring, privacy filters, stale saves, award administration and revocation.
