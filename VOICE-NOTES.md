# Voice notes in member chat

[Chat guide](CHAT.md) · [Administrator manual](ADMINISTRATOR.md) · [Upload limits](GROUP-LIMITS.md)

Voice notes are optional recorded messages for eligible chat members. Recording starts only when you choose **Record voice note** and allow microphone access. A preview stays in your browser until you select **Send voice note**. Other members of the conversation can play and save a sent recording. It lives in the forum database and may also appear in backups. There is no end-to-end encryption.

## Enable recording

1. Review the room audiences, storage limits, retention period and your site's privacy notice. Explain who can listen, the rules for recording other people and how members can ask for help. Check applicable recording and preservation requirements before enabling the feature.
2. Fresh installations include the tables. For upgrades, take a verified backup and follow [upgrade and recovery](UPGRADE.md) to prepare the database and web assets. Check [chat storage](CHAT.md#set-up-chat) before enabling voice notes.
3. In **Administration → Community → Chat**, enable member chat and **Allow voice notes in chat**, then save. Enable direct chats separately if required. Reload the chat page after changing the setting. Turning off voice notes hides the players and denies playback requests. Existing recordings still follow chat retention and deletion rules.
4. Test with synthetic content and separate member sessions. Confirm that a guest cannot listen, a member outside a private room cannot open its recording and a direct chat block prevents playback. Confirm that deleting the chat message also removes the recording.

Use HTTPS or a loopback development origin. Recording needs a browser with microphone access, Web Audio, AudioWorklet and JavaScript. Allow same-origin microphone use on chat pages. Keep the worklet script on the forum origin and allow local blob audio previews there. Check the browser's site permissions if controls are missing or recording fails. Leave the microphone disabled on unrelated pages.

## Record and send

1. Open the current conversation and check its name and audience. Choose **Record voice note**. Allow the microphone if prompted.
2. Speak for between a quarter second and 30 seconds. Choose **Stop** or let recording stop at the limit. Leaving the tab while recording discards the unfinished take.
3. Play the local preview. Choose **Discard** to clear it or **Send voice note** to publish. Keep the page open until delivery is confirmed. If the connection fails, check the chat before trying again.
4. Use the audio controls to listen. Delete the message to remove its recording. A preservation hold can prevent deletion. Anyone with prior access might already have saved a copy.

## Storage and operations

The browser sends one mono, 16-bit, 16 kHz PCM WAV recording in a multipart form. The server checks a fixed 44-byte header and the exact sample count. It rejects other containers, codecs, metadata chunks and mismatched lengths. It cannot verify who made a recording or establish consent.

A 30-second recording contains 960,044 bytes including its WAV header. The encoded database value uses 1,280,060 bytes before database overhead. Allow at least 2 MiB per request at the proxy, web server and PHP layers for a full-length note. The group attachment and upload controls still apply, including disabled uploads, size, retained storage and daily allowances. The member's allowance counts decoded bytes. The community storage ceiling counts the encoded data. Deletion releases stored space without refunding daily usage.

Keep the chat and audio routes out of shared caches. Playback checks current sign-in, room access, blocks and retention before serving audio, including requests for a byte range. Direct chats use the inbox conversation and message budgets. Shared rooms retain their usual lock, moderation, mute and slow mode controls. Schedule `php console.php chat-prune` daily after reviewing holds.

[Account cleanup](PRIVACY-ERASURE.md) removes recordings attached to the member's deleted messages. The [JSON export](PRIVACY-EXPORT.md) includes the member's own retained message text and excludes binary recordings. Review recordings, backups, access logs and any external copies separately when handling a request.

## Verify on a disposable installation

Run `php VoiceNotesTests.php` with the usual [test dependencies](DEVELOPER.md#test-and-release), file uploads enabled and the generated public assets. The suite generates a synthetic tone without microphone access. It checks format validation, playback, partial requests, permissions, group quotas, rollback, retention and removal. Test microphone permissions and playback separately on the actual browsers and deployment configuration before inviting members.
