# Moderation cases and private notices

CommunityEx separates administrator case records from the notices a member can see. Moderators may continue using the forum’s ordinary post reports. Only administrators can search or review this additional case history.

## Review earlier moderation records

First complete the normal Invision database migration with history enabled. The moderation command reads only the local history datasets already stored by that migration. Preview first.

```sh
php console.php moderation-import
php console.php moderation-import --apply
```

The preview rolls back. The report counts warnings, report cases, individual reports, existing records, invalid IDs, unmapped members and unlinked reports. Applying again skips previously staged source identifiers and preserves review decisions.

- Each `core_members_warn_logs` record becomes a private historical warning case. Both earlier member notes and earlier moderator notes stay private.
- Each `core_rc_index` record becomes a private report case. Related `core_rc_reports` records are grouped by their original report index number. An unmatched submission remains in the imported archive and is counted as unlinked.
- A source account number is matched only through the existing member import map. An unmapped warning or report remains available to administrators without linking it to a local account. Installation owner ID 1 is excluded from this mapping.

The projection keeps plain text and selected metadata for review. The original archive remains separate. Historical source numbers, dates, points, status and suspension values are reference information only. No account state, posting permission, reputation, billing record or member notice changes. Historical cases cannot issue member notices.

## Use the case queue

Open **Moderation cases** to search subjects, member names or numbers, notes and report material. Filter by open, closed, native, imported warning or imported report. The queue and the private event log are paginated.

To document a new issue, use **New case**, enter the member number, and add a private subject and administrator note. Opening a case records it privately. The member sees nothing at this stage.

To send a native in-app warning, open the case, verify the intended recipient and expand **Issue a notice**. Enter the member-facing title and message separately, then confirm the recipient and text. Private notes and historical records are never automatically copied into the notice.

The recipient can read and acknowledge the notice in **My notices**. The account menu counts outstanding acknowledgments. Only the recipient sees that inbox item. Administrators can review the issued text, acknowledgment and withdrawal in the case history. No email or automatic penalties are triggered.

Closing a case requires a private reason and leaves any active notice visible. **Withdraw notice** removes it from the recipient’s inbox and direct link while retaining the private event record. A case supports one notice. Open a separate case if another notice is needed.

Keep private notes factual and avoid credentials or unnecessary personal data. Review retention and access requirements for the original archive and the administrator projection separately.

Run `php ModerationTests.php` with the standard CLI test dependencies for synthetic staging, permissions, search, paging, acknowledgment and withdrawal checks.
