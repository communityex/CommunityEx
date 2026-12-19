# Member profiles, avatars and signatures

Select a linked display name in a discussion, the directory, download bylines, chat or the leaderboard to open a profile. Private and anonymous entries may show plain text. Selecting a file title still opens the file. The profile shows the join date and recorded last sign-in when statistics are visible. Members see their own exact time. Administrators see the exact time and email with their ordinary forum login. Other eligible visitors see only the sign-in date, subject to the site’s presence settings. Missing sign-in dates stay unknown.

The activity list separates topics, replies and other contributions. It checks the reader’s forum, blog, gallery and download permissions before counting and paging. Selecting a reply goes to that post. Private messages, browsing and file download histories do not appear here. Profile visibility does not change access to individual posts.

CommunityEx 0.3.5 adds profile controls in **Account settings**. Schema 20 creates a
profile settings table on upgrade. Existing members keep their current directory
visibility. Imported signatures start unpublished.

## Set up your profile

1. Open **Account settings** from your account menu. Check whether you want your
   profile listed. A listed profile and its published signature can be public.
2. Under **Avatar**, choose an image, then select **Upload avatar** or **Replace
   avatar**. Use a local image up to 2 MiB, 12 megapixels and 8,192 pixels per
   side. The site lists its accepted formats beside the file picker. The center
   square becomes a static PNG up to 256 pixels across. For a portrait, crop the
   original first if you want a different composition.
3. Under **Forum signature**, write up to 300 characters on four lines. Use plain
   text without links or markup. Check **Show my signature on my profile and
   posts** to publish it and choose **Save signature**. Leave the box clear to
   keep a private draft. Publishing updates your profile and eligible existing
   posts as well as future ones.
4. To hide signatures while reading, clear **Show signatures when I read profiles
   and posts** and save the reading preference. This affects only your view.

**Remove avatar** restores initials. **Remove signature** clears the saved text.
The controls save independently. If a profile changed in another tab or a
moderator removed an item, reload before saving again.

### After a migration

An imported photo continues to use the existing linked media library and its
access checks. When a photo is missing or unavailable, initials are used.
Replacing or removing an imported avatar suppresses the old file and preview
links. Rescanning the library will not bring it back. The source files remain
in the operator’s library.

If your migrated account includes a signature, open **Review imported signature**
to see a private suggestion. CommunityEx reads the existing member record in
the local migration archive, strips markup and shortens the text. Review it for
outdated details and remove any remaining links. Select whether to publish it,
then choose **Save reviewed signature**. Saving your own signature also dismisses
the suggestion. Imported content is never published automatically.

## Administration and moderation

Open **Administration → Manage members → Avatars and signatures**. Both features
start enabled. Turning either off hides that content and stops new submissions.
Members can still remove their own saved items. Turning it back on restores
existing content according to its visibility settings.

Moderators can open **Moderate profile** on a listed, active member’s profile.
Administrators can use **Manage members** to remove a member’s avatar or a
published signature, including on an unlisted or blocked account. Moderators
cannot act against other staff. The owner and administrator accounts are protected
from staff removal. Members manage their own items in **Account settings**.
Staff removals record the actor, affected account and type of change in the audit
log. The log omits signature text and image bytes.

Blocked and unlisted profiles do not show their signatures in discussions.
Hidden posts and hidden topics omit signatures even in staff views. The owner and
administrators retain ordinary private profile access to photos. Signatures stay
outside the post body, quotations and feeds.

### Uploads and storage

Avatar uploads require PHP GD with JPEG, PNG and an appropriate image decoder,
plus Fileinfo. The site must permit the image type in **File storage**. A smaller
PHP or server request limit takes precedence. Restricted mode disables new avatar
uploads. Existing avatars and signature controls still work without GD.

Only local multipart uploads are accepted. The server checks file type, dimensions
and available memory, decodes the image and copies its pixels to a new canvas.
It stores the resulting PNG in the private database under a generic filename.
External URLs, the source file, camera metadata and additional animation frames
are excluded. The original linked media library is read-only.

The daily account and group upload allowance covers the larger of the submitted
file and the encoded image. The site’s storage limit counts each distinct stored
object once. A failed replacement keeps the previous photo and allowance intact.
Removing an image frees its bytes only when no other file references them.
See [Storage budgets](STORAGE-BUDGETS.md).

### Privacy requests

A verified private export includes the member’s saved signature, display
preferences and local avatar size when available. Review images and original
migration records separately. The erasure preview counts saved signatures and
uploaded avatars separately from imported files retained for review. Applying
erasure clears the signature and local avatar reference and suppresses imported
photos and signature suggestions. Retained migration archives, shared objects
and backups still need operator review.

Run `php ProfileIdentityTests.php` to exercise these controls on a disposable
loopback site with synthetic accounts and images.
