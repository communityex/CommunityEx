# Sidebar blocks and advertising

An administrator can open **Administration → Publishing → Blocks** or visit `?p=blocks`. The sidebar appears beside the forum on wide screens and below it on smaller screens. If a viewer has no visible blocks, the forum uses the full width.

## Arrange the sidebar

Use the up and down buttons to move one place, or choose a numbered position in **Edit**. The visibility switch keeps the block and its settings when hidden. New custom blocks and copies start hidden. You can create up to 20 custom blocks in addition to the four built-in panels.

Choose **Home page**, **Forum pages** or **Home and forum pages**. Forum pages include category and discussion listings. Topic pages, messages, profiles and administration screens do not display the sidebar.

Choose everyone, guests, signed-in members, staff, administrators or a named group. Staff includes moderators and administrators. Group selection requires actual membership, even for an administrator browsing the site. Administrators can manage and preview saved blocks in the editor. A removed group no longer grants access. Select a replacement group when you edit that block.

### Built-in panels

All four panels begin enabled on the home page. An administrator can edit each title, position, placement, audience and visibility. The underlying forum, event, member and download permissions still apply.

| Panel | Content |
| --- | --- |
| Latest activity | Up to five recently updated topics with visible posts from forums the viewer can access. |
| Upcoming Events | Up to three upcoming calendar entries. |
| Top Downloads | Up to five eligible downloads. The panel disappears when the viewer has no accessible download category. |
| Member Statistics | Counts and recent membership information for listed, unblocked accounts sharing their statistics. |

The initial download period is **All time**. To choose a different default, edit **Top Downloads**. Other choices are **Today**, **Last 7 days**, **Last 30 days** and **Last 365 days**. Shorter periods count the current UTC day and the preceding days in the range. An imported lifetime total alone cannot establish the date of a download. A visitor can change the range on the page without changing the saved default.

### Custom text

Choose **New text block**, enter a title of up to 100 characters and write up to 4,000 characters of text. Use the same supported formatting as posts, including `**bold**`, `*italics*`, bullet lists and `[Read more](https://example.org/guide)`. HTML appears as text. The editor shows the saved version when you reopen it.

**Make a hidden copy** lets you prepare a second version for another audience or placement. The copies can be edited independently. Removing a custom block requires confirmation and permanently deletes that copy.

## Direct sponsorships

Choose **New sponsored block** for a local notice marked **Sponsored**. Enter a title and a plain text message containing all essential information. An optional HTTPS destination creates one link displaying its host. The link uses `rel="sponsored nofollow noopener noreferrer"`. The message cannot add scripts, HTML, tracking pixels or additional clickable links. CommunityEx does not fetch the destination or count clicks.

For decorative artwork, supply the numeric photo ID from a published photo in a public gallery album. The block displays a thumbnail served by the community. The image disappears if the album is archived or made private, or the photo loses published status. An image in a public album remains public even if the block audience is limited. Check that you have permission to publish the artwork. Remote image addresses are not accepted.

Save the block with the visibility switch off, review its saved preview, then enable it when ready. Direct sponsorships do not require Google services.

## Optional Google AdSense

Network advertising is off by default. Only an operator who has configured the service and a trusted consent manager should enable it.

1. Set the server's `CX_ADSENSE_PUBLISHER` to the publisher identifier, using `ca-pub-` followed by exactly 16 digits.
2. Configure the trusted consent integration to provide `CX_ADS_CONSENT=granted` only for each request for which the visitor has granted consent. Never set this value globally, copy it from a browser-supplied header or cache a consented response for other visitors. Remove the signal when consent is withdrawn.
3. In **Blocks**, choose **New AdSense slot**. Give the slot an internal name, enter the 10-digit ad slot ID and choose the placement. Preserve leading zeros. Do not paste an embed script.
4. Enable the slot. The public heading is **Advertisements**. The internal name appears only in administration. No ad is loaded in the editor.

Only eligible guests on the HTTPS home page or a public forum listing can see a network slot. Signed-in sessions, the restricted profile, Global Privacy Control and Do Not Track suppress it. Without the required configuration or consent, the slot reserves no sidebar space. Confirm the consent integration with your deployment and review the provider's requirements before enabling live ads.

### Schedule a placement

Both advertising types have optional **Start date** and **End date** fields. Each date includes the whole UTC day. For example, a placement with the same start and end date runs for that one UTC day. Leave one boundary blank for an open-ended run or both blank to use only the visibility switch. The administration list shows scheduled and ended placements. Disabled blocks stay hidden even inside the date range.

## Recovery and checks

Sidebar settings are stored in the private database. Saving a stale form is rejected if another administrator changed the layout. Reload and review the new order before saving again. If the stored layout cannot be validated, the sidebar stays hidden. Back up the private database before confirming **Restore defaults**. It replaces unreadable custom blocks with the four built-ins and resets the download period to **All time**.

Run `php BlocksTests.php` from the release directory to exercise a disposable local site. This checks audience boundaries, ordering, placement, periods, formatting, gallery visibility, scheduling and disabled network slots without requesting ads.
