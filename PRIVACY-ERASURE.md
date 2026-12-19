# Core account anonymization

This optional console operation makes **irreversible changes** to a member account. It leaves the account number, forum posts and inbox history in place. It removes the member’s authored chat messages and associated records. It can form one step in a deletion request. It does not establish that every identifying record has been erased.

## Before planning a change

1. In [Privacy management](PRIVACY.md), locate the exact deletion request. Verify the requester independently and record the verification. Check the case number, member number and account identity. Arrange a separate response channel because the account will lose access.
2. Review the request against applicable retention decisions. An administrator can place a hold on any related case. A hold also applies across closed cases. Releasing one requires an administrator's current password, a reason and any enabled second factor. Operators can pause all anonymization by setting `CX_ERASURE_HOLD=1` on the console host. To prevent changes to authored [chat](CHAT.md) messages during a preservation period, set the hold in the web and scheduled worker environments too. A case hold protects that author’s chat messages against edits, deletion and scheduled expiry cleanup. Preserve other records separately, including reports and any messages written by others.
3. Review imported records, files, linked services and backups. Prepare a tested recovery plan consistent with the site's retention policy. Confirm the intended private database in `CX_DATA`. Restrict the directory and console to authorized operators.

The operation refuses an owner, administrator, moderator, blocked account, unverified request, stale verification, inactive verifying administrator or held account. Only a verified **deletion** case **In review** is eligible. A case number and an account number are different identifiers.

## Preview

Run `php console.php privacy-erase CASE_ID` using the request number. Review the account and case numbers, versions, credential counts and retained records. The preview leaves account and case data untouched. On first use it creates a private 32-byte `privacy-confirmation.key` in the data directory. The operating system account running the console needs access to this key.

The `remove.import_credentials` count shows whether the account has a staged login from [optional password migration](PASSWORD-IMPORT.md). A value of 1 means a record is still stored, even if its sign-in window has expired. The report omits the encrypted value. Anonymization works without the migration key. Run a new preview if the staged login is added, replaced, rescheduled or removed after review.

When chat storage exists, review `chat_reset` in the preview. It counts authored chat messages, affected reactions and reports, read and presence records, mutes, direct blocks and pins. The confirmation also covers changes to the content of those records. If someone edits a message, a presence record changes or cleanup runs while reviewing, prepare a fresh preview.

The preview returns a private `confirmation` token that expires after ten minutes. It is bound to the case, account, affected credentials, site directory and preview summary. Keep console output private. Do not copy the token into chat, a permanent environment file, a command argument or a shared log.

## Apply only after review

Pass the token as `CX_ERASURE_CONFIRM` for one invocation of `php console.php privacy-erase CASE_ID --apply`. Use your host’s private environment injection or a hidden-input prompt. Remove the variable immediately afterward. If the preview expires, a hold changes or relevant data changes, review a fresh preview.

CommunityEx rechecks authorization and the preview under the same database write lock as the changes. It replaces the display name with a random alias, clears the account email, password, biography, reputation and join and activity times, disables public listing and statistics, blocks access and revokes existing sessions. It removes that account's staged imported login, authenticator credentials, recovery codes and linked activation requests. A successful operation records an audit entry and, where configured, a sealed security event. The case stays **In review**.

### Chat records removed

The command deletes this member’s messages in shared and direct chats. It removes pins, reactions and reports attached to those messages, including reactions and reports from other people. It clears the member’s own reactions, reports, read and presence records, mutes and both directions of direct chat blocks. Reply previews lose their source text. Room records and messages written by other members can remain, including text copied manually. Disabling chat leaves these records subject to the same account cleanup.

## Finish the request manually

The account identifier, forum posts, inbox conversations, names in quoted text, attachments, avatars and other authored material remain. Review imports and original backups separately, including `legacy`, `history`, SQL dumps, snapshots, upload directories and replicas. Also review pending registrations, commerce records, subscriptions, recovery copies, session files, privacy requests, logs, exports, databases and their journals, third-party services and backup restoration procedures. Check [add-on](ADDONS.md) settings and storage, external integrations and any additional tables a package maintains. The core account command does not inspect arbitrary package data.

The displayed counts cover selected records only. Database updates do not securely overwrite storage media. Assess the remaining links to the person, preserve required records, document further actions and deliver the response through a verified channel. Only then confirm residual review in the case and mark it completed. Do not reactivate or reassign an anonymized account.

## Tests

Run `php PrivacyErasureTests.php` to check disposable synthetic accounts, stale previews, legal holds, staff protections, transactional rollback, credential removal, preservation of other records and manual closure. The tests also verify that a change to a staged login invalidates a preview even when its count stays the same. The test creates its own temporary database and keys. Run `php ChatTests.php` for separate checks of chat cleanup, holds and detection of changes between previews.
