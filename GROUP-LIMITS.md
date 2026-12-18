# Group usage limits

Open **Administration → Group limits**, select a member group and choose **View group**. Enter only the daily allowances you want to restrict, then save. Review membership under **Administration → Members**. Limits apply to individual accounts across their sessions and devices. They reset at midnight UTC.

| Entry | Meaning |
| --- | --- |
| Blank | Inherit site settings and any limits from other groups. This is the default. |
| `0` | Block this activity for members of this group. |
| Positive whole number | Set an upper bound. The smallest applicable limit wins, including any stricter site limit. |

For example, with a site upload allowance of 50 MiB, a primary group allowance of 20 MiB and another group's allowance of 5 MiB, the member receives 5 MiB per UTC day. Removing the second membership restores the 20 MiB ceiling. Existing usage remains charged.

## What counts

- **Uploads** use the existing [storage accounting](STORAGE-BUDGETS.md) for post attachments and gallery submissions. The group setting accepts up to 1,000,000 MiB per account per day. Per-file restrictions, allowed formats and the shared storage budget still apply. Setting zero in the separate site-wide daily budget turns off that site limit. A group limit still applies.
- **Downloads** count distinct catalog listings for a signed-in member with a configured allowance. Opening a package starts the charge. Retrying an interrupted transfer, requesting ranges or downloading another version under the same listing uses the same slot that UTC day. A failed transfer after authorization can still use a slot. Forum attachments, screenshots and previews do not use it. A group limit cannot grant access to a restricted listing. Guests are outside member quotas, so restrict the catalog audience if sign-in is required.
- **Publishing** uses the existing [publishing counters](PUBLISHING.md). New topics also use a post and new conversations also use a message. The first-week rules, message restrictions and spam filters still apply. Moderators and administrators retain the existing publishing exemption. Group upload and download allowances also cover staff in a configured group.

Download and publishing fields accept up to 10,000. An allowance applies to subsequent requests. Activity while all applicable counters were off cannot be reconstructed. If another administrator saves first, reload and review the new limits before submitting.

## Viewing and group membership

Create a group under **Administration → Group access**. Assign or remove people in **Members**. On a forum, edit **Who can read** under **Forums** and choose the permitted groups. Each parent must also allow access.

For downloads, use **Group access** to choose a category and review its permitted groups before saving. A selected group can narrow the original category audience. It cannot bypass a private parent or open paid or hidden listings. A member must match at least one selected group at every restricted level. These checks apply to listings, file requests and subscription updates. Administrators can inspect all categories. Recheck membership and direct links after moving a listing.

## Privacy and checks

Distinct download enforcement uses a private table containing the UTC day, account number and listing number. Earlier days are cleared on subsequent quota checks for a positive download allowance. If those checks stop, old entries may remain. Account for this in your retention policy and any backups. This accounting is separate from the public aggregate rankings.

Test with a member who belongs to two groups. Try a second package, a repeated range request and a file larger than the remaining allowance. Confirm that an unrelated member retains the site defaults. Run `php GroupLimitsTests.php` in a disposable checkout for synthetic tests.
