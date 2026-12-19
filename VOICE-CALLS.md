# Voice calls

Enable **Member chat**, **Direct chats** and **Voice calls** under **Administration → Community → Chat**. Choose a connection mode and save. All start off. The choice applies to the entire forum. Chat members must open the same one-to-one conversation. Select **Voice call** and wait for the other person to choose **Answer**. Calls do not ring outside that conversation. Either person can mute their microphone or end the call.

Use HTTPS or a loopback development address. Browsers prompt for microphone access. Joining requires a deliberate action on both devices. Chrome, Firefox, Safari and mobile operating systems differ in background audio handling. Keep the conversation active during a call. Test on your own devices before opening access.

| Mode | What participants should know | Setup |
| --- | --- | --- |
| Forum HTTPS relay | The forum host processes unencrypted samples inside the HTTPS connection. No participant address is sent to the other browser by this transport. Expect a delay of a few seconds. | Default choice. Requires writable private storage, PHP and the standard forum endpoint. No new public port. |
| TURN relay only | A relay operator sees the connection addresses. The browsers negotiate encrypted WebRTC audio over the relay. Direct candidates are rejected. | Configure [TURN credentials and relay addresses](TURN.md). If no relay path works, the call fails. |
| Direct connection | The other participant may learn your network address. Both people must confirm the warning before the browser connects. | Uses local WebRTC host candidates only. Can work on a LAN. Firewalls or address translation can prevent connection. No automatic fallback. |

For private communities that want to avoid sharing participant addresses, keep the forum relay or set up TURN. Protect the host, logs and any proxies. Site operators and intermediaries handling HTTPS may have network addresses. Disclose the selected mode and data handling in the community notice.

## Operations

- The invitation expires after 40 seconds. Each call lasts up to 20 minutes. Up to eight calls can run on a single installation at once. Expired calls are refused. Hanging up normally removes their state immediately.
- Protect the private `voice-relay` folder and exclude it from backups, syncing and access logs. It stores short-lived signalling and up to two unplayed packets per direction. The forum relay uses 16 kHz mono PCM with packets of 1.5 seconds. Only the participants can retrieve the other side's packets. The software creates no replayable transcript. The server can access the buffer.
- An abnormal disconnect can leave a buffer until the next call request or cleanup. Active calls time out after 18 seconds without a participant heartbeat. Schedule `php console.php chat-prune` once per minute for prompt cleanup on quiet sites. This also applies message retention and can permanently delete expired chat content. Back up appropriate records and review retention first.
- Each browser in a forum-relayed call sends around 40 media requests per minute in addition to ordinary chat traffic. Plan PHP capacity and shared-address limits accordingly. With several callers sharing an address, prefer TURN. Use a single host or shared private storage with reliable exclusive file locks. Run all web workers with the same settings.
- Changing the transport, pausing calls, blocking a participant or applying a chat mute invalidates the corresponding queue. Direct and TURN connections use signalling heartbeats to close the browser session. A server cannot retract audio that was already delivered.
- [Voice notes](VOICE-NOTES.md) are an independent option. They create stored messages. [Chat](CHAT.md) explains review, permissions, retention and removal.

