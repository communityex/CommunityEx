# Outgoing email

CommunityEx uses one sender for registration confirmation, imported account activation and administrator test messages. Sender settings live in the private database. Recipients see the sender address and display name in their email.

## Choose a sender

1. Open **Administration → Email settings**.
2. Enter one email address authorized by your mail service and an optional display name. Save the settings.
3. Review **Mail readiness**. These local checks do not contact a relay or confirm inbox delivery.

The server environment variable `CX_MAIL_FROM` overrides the saved address. While set, only the display name can be changed in Administration. An invalid override disables delivery. Remove the override to return to the saved address.

If registration already requires email confirmation, switch to administrator approval before clearing the sender.

## Choose a transport

Keep server settings in the hosting control panel or service manager. Apply the same settings to web workers and the scheduled activation worker. Restart those processes after environment changes. Keep credentials out of source control, the public directory, command history and diagnostic output.

| Environment variable | Purpose |
| --- | --- |
| `CX_MAIL_TRANSPORT` | Omit for PHP mail, or choose `php`, `starttls` or `smtps`. |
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

After verifying delivery, open **Administration → Registration, spam filters & account approvals** to select email confirmation. Imported account activation is separately controlled by `CX_IMPORT_ACTIVATION=1` and the scheduled command `php console.php activation-mail`. Review account eligibility and privileged groups in [MIGRATION.md](MIGRATION.md) before enabling that workflow.

For **offline testing**, run `php console.php build` and `php EmailSettingsTests.php` in a development checkout. The tests use a disposable database and loopback site. Their mail worker substitutes in-memory transports for PHP mail and cURL execution. They do not contact a mail provider.
