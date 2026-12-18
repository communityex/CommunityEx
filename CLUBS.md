# Clubs

Sign in as an administrator and open **Clubs → Create club**. Start with the archive option checked, review the description and add any initial members. When ready, edit the club and clear the archive option.

| Membership policy | Who sees the listing | How members join |
| --- | --- | --- |
| Private | Club members and site administrators | An administrator adds the account |
| Listed with applications | Everyone | Apply to join, then wait for approval |
| Listed with immediate joining | Everyone | A signed-in account can join immediately |

Listed names and descriptions are public. **Discussions are restricted to active club members and site administrators** under all three policies. Archiving hides the entire club from everyone except administrators and closes new posts. Reopening preserves existing approvals.

## Membership and moderation

Open **Memberships** to review applications. **Approve** admits an account and **Decline** closes its request. For a new member, get the account number from **Manage members**. Use the controls on the existing row if the account has a membership history.

Members can withdraw a pending application or leave an active club. Leaving or removal ends access immediately and preserves existing posts. An account can join or reapply to a listed club after removal. Choose **Block from club** to prevent rejoining. Unblocking leaves the account outside the club until it joins again or an administrator adds it.

Site moderators can hide and restore posts and topics, and lock and unlock topics, within clubs they have joined. Administrators can moderate any club. Only administrators manage admissions. Actions appear in the administrative activity log.

Club discussions use the post editor and share [daily publishing limits](PUBLISHING.md) with forum posts. They stay out of forum search, profile activity, alerts and the general activity feed. Club posts do not support uploads. Club membership never changes site roles, groups or forum grants.

## Review imported Invision clubs

New [Invision 4 or 5 SQL migrations](MIGRATION.md) stage clubs automatically. For an existing import with club history, back up the private CommunityEx data directory. Keep the same `CX_DATA` when running the following commands from the project directory.

```sh
php console.php clubs-import
php console.php clubs-import --apply
```

The first command previews counts and rolls back its changes. The second stages new clubs for review. Repeating the command skips previously staged clubs, including their membership and forum links, so reviewed decisions survive a retry.

The importer reads the selected `core_clubs`, `core_clubs_memberships` and `core_clubs_members` records in private snapshot history. It resolves accounts and associated forums through the existing import mappings. A REST capture alone does not include club history. A zero club count may mean the snapshot has no club data.

1. In **Clubs**, open each archived club. Review its name, description and original membership policy. Imported clubs always start private and archived. A mapped owner appears as a reference for administrators only.
2. In **Memberships**, verify the original roles and identities. Recognized members, leaders, moderators and requests await individual approval. Approving grants ordinary club membership. Invitations stay inactive, bans stay blocked and conflicting records require review. Unmapped accounts remain in history. No invitation emails are sent.
3. Check **Associated forums** separately. Each link points to the existing imported board, preserving its topics, posts, files, parent restrictions and current grants. Only viewers with both discussion access and permission to see the board can see that link. **A forum's own audience still governs direct access to it.** Leave restricted boards administrator-only until their original access policy is understood.
4. Select the intended joining policy and clear the archive option. Test with an approved member, a nonmember and a signed-out visitor. Check direct discussion and forum links as well as listings.

The import converts descriptions to plain text and records supported links. It leaves original board content in place. Club-specific media, application modules, custom fields, delegated leadership and invitation workflows are outside this import. Retain the original backup for comparison.

## Tests

Run `php ClubTests.php` to check membership, privacy, moderation, redirects and publishing quotas in a disposable installation. Run `php ClubImportTests.php` to check private staging, source mappings, rollback and repeat imports.
