# CommunityEx 0.3.6 administrator guide

**Start with registration closed.** Configure sign-in, test the audiences for your content and verify a backup before inviting members. The menu names below use the English interface.

## Open and lock Administration

1. Sign in to the forum with an administrator account. Complete two-step sign-in if enrolled.
2. Choose **Administration** and enter the **same forum password** again. Select **Open administration**. Until you confirm, the site treats you as an ordinary member.
3. Administration opens for **20 minutes**. Save your work before that window ends. If a form expires, reopen Administration and reload the form before resubmitting.
4. Choose **Lock administration** when finished. This keeps your forum session active. **Sign out** before leaving a shared device.

The administrator controls community settings in the browser. The server operator manages PHP, private files, service credentials, scheduled commands and recovery. Run commands from the directory containing `console.php`. Set the same absolute `CX_DATA` directory for the web server, console and jobs.

## Choose your starting point

**New site.** Check the [PHP requirements and installer instructions](README.md#install-communityex). Use 64-bit PHP 8.5 or later. Keep data and sessions on private, unsynchronized local storage and expose only `public/` over HTTPS.

- Run `php console.php setup` for guided setup. Save the generated administrator password privately.
- For browser setup, run `php console.php setup-web` instead. Open `?p=setup`, enter the single-use key within 30 minutes and finish the owner form within 15 minutes. Keep the key out of URLs and logs.
- For a migration, use an owner email distinct from imported addresses and leave the installation empty.

**Existing CommunityEx site.** Follow [Upgrade and rollback](UPGRADE.md). Version 0.3.6 uses schema 20, shared with 0.3.5. The first connection to an older database can migrate it, including a connection made by `check`. Drain traffic and stop workers. With the installed release, run `php console.php backup FILE` using a new private filename. Preserve the matching code, configuration, keys and external media separately. Rehearse on a restored copy. From the new release run `php console.php build` and `php console.php check`. Skip setup and import.

**Moving from another platform.** Rehearse one complete [forum migration](MIGRATION.md) in an isolated installation with outgoing mail disabled.

1. Put a trusted UTF-8 `.sql` or `.sql.gz` copy directly under `CX_DATA/import-inbox/`. Give PHP read access. Keep the originals and matching media separate.
2. In **Configuration → Import forums**, select the source, file and exact table prefix. **Run preview** and compare counts, skipped records and checksums. Use the console workflow for large imports.
3. After backing up, choose **Apply private import** within 15 minutes in the same session. Open **Migration review** and run `php console.php check`. Imported forums start private. Review optional modules separately before publishing.
4. Verify mailbox ownership, bans and group access before activating accounts. Ordinary imports omit passwords and staff roles. Use [verified recovery](MIGRATION.md#6-verify-accounts-and-rehearse-release) for Invision accounts. [Optional password migration](PASSWORD-IMPORT.md) covers selected compatible formats for seven days from import. Keep keys in the service environment and never request a member’s plaintext password.

## Configure sign-in and registration

To **require email for every sign-in**, open **Configuration → General settings → Sign in with**, select **Email address** and save. Test in another browser session before closing the working one. Check that the email works and a display name alone fails. **Username** uses the current display name. **Email address or username** accepts either when the match is unambiguous.

Mailbox confirmation is a separate decision. Configure **Email settings** and send a test to your administrator mailbox. Check receipt. In **Registration & spam → Activation**, choose **Confirm email with a code**, **Administrator approval** or **Immediate access**. Review spam filters and [daily publishing limits](PUBLISHING.md). Configure the production signup challenge and verify it on your host before enabling **Allow new accounts** in **Overview**.

Enroll administrators in two-step sign-in and protect recovery codes. Review **Security review**, **Search & flood control** and **Activity log**. Follow the [security guide](SECURITY.md) before switching profiles or changing network controls.

## Set audiences and publish

| Task | Where to work | What to verify |
| --- | --- | --- |
| Create a category and discussion board | **Community → Forums** | Check parent and child audiences, read-only status and who can reply. |
| Assign groups | **Group access**, then **Members** | Review every forum, download category, page and menu the new membership could reveal. |
| Limit use | **Group limits** | Blank inherits, zero blocks the activity and the smallest applicable allowance wins. See [group limits](GROUP-LIMITS.md). |
| Publish pages | **Publishing → Pages**, then **Menus** | Set the page audience separately from navigation. Choose a published public page under **Homepage** or keep the forum directory. |
| Change the layout | **Themes** and **Blocks** | Check desktop and narrow screens. Review [HTML blocks](BLOCKS.md) and verify custom blocks are visible to the intended audience. |
| Manage media | **Configuration → File storage**, then **Community → Downloads** | Approve private storage roots, allowed formats and [budgets](STORAGE-BUDGETS.md). Run `php console.php media --hash` to check linked media. |

**Test direct links.** Use separate sessions for a guest, an ordinary member and a member of the selected group. Open a restricted board, topic, page and download directly. Confirm only the intended accounts can read or download them. Remove the test membership, sign in again and repeat. Test posting and moderation separately.

## Run the community

- **Overview** links to work awaiting review. Check applications, reports, gallery submissions, updates, comments, orders and privacy requests. Verify requesters before [export](PRIVACY-EXPORT.md) or [erasure](PRIVACY-ERASURE.md).
- **Members** lets you assign the Moderator role, block an account, set a timed ban or revoke sessions. Access changes sign the member out and cancel pending activation codes. Use **Reports** to investigate content and [Case history](MODERATION.md) to document decisions. Case notes stay private. Use **Issue a notice** for the message the member should see.
- **Commerce** starts closed. Create a hidden product, verify price, currency, stock and fulfillment, then review the audience. Test checkout, signed payment notifications and cancellations in a sandbox. Reconcile payment status before delivery. Configure [Stripe and subscriptions](COMMERCE.md), [PayPal](PAYPAL.md) and [donations](DONATIONS.md) separately. [Imported history](COMMERCE-IMPORT.md) excludes recurring subscriptions and payment credentials.

## Schedule jobs and verify delivery

Configure [mail](MAIL.md) for both PHP environments. Run each enabled command once on a test installation with controlled recipients or sources. Schedule one worker per task using absolute paths and a low-privilege account. Keep worker output private.

| Command | When to enable | Check |
| --- | --- | --- |
| `php console.php activation-mail` | Imported account activation with `CX_IMPORT_ACTIVATION=1` | Start with a one-minute schedule so codes arrive before expiry. |
| `php console.php notification-mail` | [Opt-in digests](NOTIFICATIONS.md) with `CX_NOTIFICATION_MAIL=1` | Try every five minutes. Review failures and confirm a verified subscriber receives the digest. |
| `php console.php rss-refresh` | [Scheduled feeds](RSS-SCHEDULES.md) after operator approval and forum selection | Check **Import RSS** for results. The first run can publish existing entries under the approving administrator’s name. |

## Recover safely

If checks fail, keep traffic and jobs paused. Restore the verified snapshot into a clean private directory with matching code, keys, configuration and media. Use fresh sessions. Compare counts, confirm administrator access and repeat the audience tests. Reconcile any intervening orders and external activity before reopening. Follow the [recovery procedure](UPGRADE.md) for database sidecars and rollback checks.
