# Member chat

[Administrator manual](ADMINISTRATOR.md) · [Developer manual](DEVELOPER.md) · [Installation](README.md)

Chat is a built-in, optional feature. It uses the forum's accounts, member groups, session, database and private storage. A normal PHP web server can run it without a separate messaging service. The original private inbox remains available independently.

For recorded messages, see [Voice notes](VOICE-NOTES.md). For live one-to-one audio, see [Voice calls](VOICE-CALLS.md) and the [TURN configuration guide](TURN.md). Each option has its own administrator switch.

## Set up chat

1. Back up the database and private configuration before upgrading. Rehearse the upgrade on a private copy. Deploy the same version of the PHP files, generated assets and command-line tools on every worker.
2. New installations and completed upgrades include chat storage. For a site on the current schema that still needs chat tables, run the following commands with the forum’s private configuration and permission to create tables and indexes. If your database is on an older schema, complete the [upgrade procedure](UPGRADE.md) first. Keep the normal runtime account’s privileges limited.

   ```sh
   php console.php chat-setup
   php console.php build
   ```

3. Sign in and unlock **Administration → Community → Chat**. Review the General room, decide who needs access, and set the retention period. Chat and direct conversations both start switched off.
4. Select **Enable member chat**, then **Save settings**. Select **Open chat**. Test as an ordinary member and a moderator in separate browser profiles. If you want direct conversations, also enable **Allow direct chats between members**.
5. Schedule `php console.php chat-prune` daily in the application directory under the forum service account. Use the same private database configuration as the web application. Check job failures and verify the backup and retention policy regularly.

To pause chat, clear **Enable member chat** and save. Members lose access to rooms and live updates. The stored content remains subject to retention, including scheduled cleanup. To roll back a deployment, restore the matching application, configuration and database snapshot together.

## Choose an audience

| Conversation | Who can read it |
| --- | --- |
| Members | Signed-in members, including staff |
| One member group | Current members of the selected group and unlocked administrators |
| Staff only | Moderators and unlocked administrators |
| Direct chat | The two eligible participants while direct chats are enabled and neither has blocked the other |

Use **New room** to choose an audience and set a name and description. The audience is fixed once the room exists. You can update the name, description and lock under **Manage rooms**. A new group member can read the group's retained history. Use a separate room with a different group for a new audience. Open a shared room to pin one message, review reports or lock the conversation. A locked room remains readable.

Direct chats require listed, active member accounts with local sign-in credentials. Choose **New direct chat** and enter the member's exact display name. **Block** stops direct communication between both people and hides that conversation. The member who set the block can undo it under **Blocked members**. Unblocking can restore access to retained history. Blocks apply only to direct chats. Staff cannot open someone else's direct chat through moderation tools. Messages are stored on the forum server and can be read by operators with database or backup access. There is no end-to-end encryption.

## Send and find messages

Open **Chat** in the account menu or select the chat icon. On a phone, expand **Conversations** to change rooms. Unread counts appear beside conversations.

- Write up to 2,000 characters of plain text. Use **Send** or press Enter. Use Shift + Enter for a new line. HTML is displayed as text. Files and rich media stay in forum posts.
- Choose **Reply** to quote a message in the same room. A quote follows edits to the original and disappears if the source becomes unavailable. Choose a reaction to add it, select a different one to replace it, or select it again to remove it.
- You have 15 minutes to edit your own message while you can still post. **Delete** has a separate confirmation. Preservation holds can prevent changes.
- **Search** looks in the current conversation. Use up to 100 characters. The latest 40 matches appear in chronological order. Use **Older matches** or **Earlier messages** to go back another page, and **Back to latest** to resume live updates.
- When reading older messages in the live view, use **New messages** to jump to the end. With JavaScript disabled, use **Refresh** and **Mark as read**. Ordinary forms still support posting, replies, edits and moderation.

The roster shows up to 100 recent participants with visible profiles and public statistics. Visibility also follows the forum's online setting. Presence expires after 90 seconds and typing indicators after six seconds. The app transmits a typing signal without the draft text. Search terms are included in browser history and can appear in web server logs.

## Moderate and retain

Members can report another person's message in a shared room. Staff who can open that room see **Reports**, including the reason, reporter and current message. They can resolve the report or remove the message. Deleting the message removes related reports and reactions. Preserve any required records before removal. For a direct conversation, use **Block** and contact site staff through the forum's usual support channel.

Moderators can mute ordinary members across chat from five minutes to seven days using the message controls. Choose **Lift mute** to undo a mute. Administrators can also review active mutes in chat settings. Muting leaves history readable. Slow mode defaults to a two-second pause for ordinary members. Administrators can set it from 0 to 300 seconds. The independent message rate limit, request controls, direct-message safeguards and search limits still apply.

Retention defaults to 30 days. Choose 1 to 3,650 days or zero for indefinite history. The cutoff applies to messages, direct chats, pins and quotes immediately on read. Shortening the period can permanently erase older messages on the next cleanup. Until removal, lengthening the period can make hidden records visible again. Active preservation holds protect affected messages during cleanup. Include database backups, application logs, room membership information and any required audit records in the site's own retention policy.

## Operation and verification

The live view polls every four seconds during active use and backs off after errors. It pauses in hidden tabs, after five minutes without interaction, and during search and history browsing. Polls recheck room access and session identity. A changed login clears the current conversation. Drafts are held in the current page only. If a connection fails while sending, use **Refresh** to check delivery before trying again.

Keep chat pages and polling responses out of proxy and CDN caches. Forward the application's same-origin request headers and preserve the private session cookie. Size request limits for the number of active chat windows, especially behind shared networks. Verify that the operator's login, a second member and a guest have distinct sessions. Check that a staff room is absent from the member's directory, that a removed group member loses access on refresh, and that a block hides a direct conversation in both windows.

Developers can inspect [room policy and persistence](Chat.php), [schema creation](ChatSchema.php), [server-rendered controls](ChatViews.php) and the [browser client](chat.js). Run `php ChatTests.php` for the disposable SQLite checks. The [HTTP tests](ChatHttpTests.php) exercise separate users and the [database integration suite](MysqlTests.php). Run integration tests only against disposable installations with synthetic accounts.

