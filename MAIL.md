# Outgoing email

CommunityEx uses one sender for registration confirmation, imported account activation, optional email updates and administrator test messages. Sender settings live in the private database. Recipients see the sender address and display name in their email.

## Choose a sender

1. Open **Administration → Email settings**.
2. Enter one email address authorized by your mail service and an optional display name. Choose an available **Delivery method** and save the settings.
3. Review **Mail readiness**. These local checks do not contact a relay or confirm inbox delivery.

The server environment variable `CX_MAIL_FROM` overrides the saved address. You can still change the display name. An invalid override disables delivery. Remove the override to return to the saved address.

If registration already requires email confirmation, switch to administrator approval before clearing the sender.

## Choose a transport

CommunityEx starts with PHP mail. In **Administration → Email settings → Delivery method**, choose PHP mail, SMTP with STARTTLS or SMTP over TLS. Expand **How to set up PHP mail or an SMTP relay** for a local check of each option. Fix any missing prerequisites on the server, reload the page and save your choice. These checks never contact the relay.

An explicit `CX_MAIL_TRANSPORT` locks the method for the process where it is set. Remove the override from both web and scheduled jobs to use the saved choice again. Restricted installations and hosted demos disable method changes and test messages.

Keep server settings in the hosting control panel or service manager. Apply the same settings to web workers and any scheduled activation and notification workers. Restart those processes after environment changes. Keep credentials out of source control, the public directory, command history and diagnostic output.

| Environment variable | Purpose |
| --- | --- |
| `CX_MAIL_TRANSPORT` | Omit to use the saved method. Set `php`, `starttls` or `smtps` to enforce a method. |
| `CX_MAIL_FROM` | Optional server override for one sender mailbox. |
| `CX_SMTP_HOST` | SMTP relay hostname only, such as `relay.example.test`. Omit the URL scheme, path and port. |
| `CX_SMTP_PORT` | Optional port from 1 to 65535. Defaults to 587 for STARTTLS and 465 for implicit TLS. |
| `CX_SMTP_USERNAME` | Login supplied by the relay operator. |
| `CX_SMTP_PASSWORD` | Corresponding password or application password supplied privately through your service configuration. |

### PHP mail

The default uses PHP’s `mail()` function. Configure the host's mail transfer service and PHP mail settings first. The PHP function being available does not establish that the host can deliver mail. The SMTP variables above only affect direct SMTP mode.

### Direct SMTP

Enable PHP cURL with SMTP, TLS and `CURLOPT_PROTOCOLS_STR` support. Use `starttls` when the relay starts with SMTP and requires a TLS upgrade. Use `smtps` when the relay starts with TLS. Supply both credentials, or leave both unset for a relay that authorizes this server without a login.

CommunityEx requires encryption and verifies the relay certificate and hostname. Install a trusted CA bundle on the host. A relay failure does not switch to PHP mail or an unencrypted connection.

## Verify delivery before opening registration

**Send test to my administrator email** sends one real message to the signed-in administrator's saved address. No other recipient can be selected. You can request three tests per account per hour. Check your own inbox and spam folder. An acceptance message means that the transport accepted the submission.

After verifying delivery, open **Administration → Registration & spam** to select email confirmation. Imported account activation is separately controlled by `CX_IMPORT_ACTIVATION=1` and the scheduled command `php console.php activation-mail`. Review account eligibility and privileged groups in [MIGRATION.md](MIGRATION.md) before enabling that workflow.

## Optional email updates

Configure the public HTTPS address in **General settings** and follow the [notification setup guide](NOTIFICATIONS.md). Put `CX_NOTIFICATION_MAIL=1` in both web and CLI environments only when ready. Members choose their own subscriptions under **Account settings → Email updates** and verify their mailbox. Administrators can also choose alerts for their review queues.

Schedule `php console.php notification-mail` separately from imported account activation. One worker every five minutes is a starting point. Each run processes up to 100 eligible accounts and can send real verification codes and digests. Use **Administration → Email settings → Email updates** to pause or resume these jobs without changing member choices. Removing the server switch disables the feature. Registration confirmation and imported account activation have separate controls.

## Offline tests

Run `php console.php build`, `php EmailSettingsTests.php` and `php NotificationMailTests.php` in a development checkout. The settings tests use a disposable database, a loopback site and simulated mail transports. The notification tests capture messages in memory. Both run without contacting a mail provider.
