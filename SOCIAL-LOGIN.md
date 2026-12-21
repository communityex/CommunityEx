# Optional social sign-in

Members can create an account with Google, Facebook or GitHub, sign in again, and link or disconnect providers from **Account settings → Connected accounts**. Existing installations start with providers off. Switching on social profile links or sharing in General settings does not enable sign-in.

## Set up a public installation

1. Verify a restorable backup, including your current database and application configuration. Keep a password-based administrator account. Use a separate test application and HTTPS test site before production.
2. From the application directory, with the same private data location as the web process, run `php console.php social-setup`. This optional command creates the `social_accounts` table and records readiness. It can run again. Use a database account with permission to create the table and foreign keys for this step. A normal page request never creates it.
3. In **Administration → General settings**, save the correct public HTTPS address, including any installation folder. Register the matching web applications using the [provider setup guide](PROVIDERS.md). The **Social sign-in** section shows an exact, distinct callback URL for each provider. Preserve the entire query string and the original HTTPS host. Exclude callback parameters from application, proxy and analytics logs.
4. Set each private secret in the PHP web service environment using your host’s protected settings or secret manager. Ask your hosting provider for help if you cannot change service variables. Enable PHP cURL, allow the provider endpoints in [PROVIDERS.md](PROVIDERS.md), reload the web service and refresh **General settings**. Keep secrets out of the source, database and browser.
5. In **Social sign-in**, enter the application's public ID. You can save the ID before setting the secret. A server ID overrides the saved value and locks editing, even when the server ID is invalid. The panel displays the status of server settings without showing their values.
6. Enable the provider and save. Keep the current session open. In a private browser window, confirm password access, link a test account and try signing in again. Test cancellation, registration, two-step verification, blocked accounts and disconnection. The setup checks cover local configuration only. Live provider approval and credentials need a separate test.

| Provider | Public value in General settings | Optional server override | Required server secret |
| --- | --- | --- | --- |
| Google | Web client ID ending in `.apps.googleusercontent.com` | `CX_OAUTH_GOOGLE_ID` | `CX_OAUTH_GOOGLE_SECRET` |
| Facebook | Numeric app ID | `CX_OAUTH_FACEBOOK_ID` | `CX_OAUTH_FACEBOOK_SECRET` |
| GitHub | OAuth app client ID | `CX_OAUTH_GITHUB_ID` | `CX_OAUTH_GITHUB_SECRET` |

## Troubleshooting

- **Missing controls** — Run `php console.php social-setup` with the same database and data directory as the website. Local-only, restricted and browser-password-protected sites suppress provider setup and sign-in. Maintenance pauses sign-in.
- **Unavailable checkbox** — Save the public HTTPS site address and confirm the PHP web service has cURL and the named secret. A command-line environment variable alone may be invisible to the website.
- **No sign-in button** — Visit the configured public HTTPS hostname while signed out and check the provider is enabled. Verify that the provider accepts the exact callback address for this installation. Keep the local password route available while diagnosing problems.
- **Locked ID** — Server-managed IDs must be changed in the hosting environment. To edit a saved ID, disable the provider and save first. Any connected member or pending registration keeps the ID locked even when the provider is disabled. If a server ID is lost, restore the original value on the server.

## What members see

- To register, choose a provider and confirm the external account. Complete the forum form with a display name, contact email and recovery passphrase. The form may offer an email suggestion. Existing consent, spam filters, challenges, email confirmation and application review rules remain in force.
- If an account already exists, sign in normally, open **Account settings**, confirm your community password and connect the provider. A matching email alone never grants access. Choose a different provider only if you also want that account to be able to sign in.
- To return, choose **Sign in with** the connected provider. The normal second-factor prompt still applies. Administration still requires separate password authentication.
- To revoke a connection, confirm your local password and choose **Disconnect**. Other signed-in sessions expire. Also remove the application from your provider's authorization settings if appropriate.

## Data and recovery

The forum stores a provider name, scoped identity digest, association time and a reference to a member or pending registration. Treat these as personal data. Review notices and retention policies before rollout. The short-lived login session contains flow state and may include the suggested email until registration finishes or the session is cleared. The application does not save access or refresh tokens. Erasing an account removes its link. Rejected or deleted requests lose their pending association.

Unchecking a provider stops new sign-ins without deleting existing links. Keep the same client ID when rotating its secret. Changing IDs creates a different identity scope and invalidates sign-ins in progress. Before replacing an application, confirm members can sign in with their passwords, ask them to disconnect the old application, and resolve pending registrations. After verifying the new application, members can reconnect it themselves. Changing a server ID never transfers existing links to the new application.

## Offline tests

Run `php ProviderClientTests.php` and `php SocialLoginTests.php` from the release directory. The latter copies runtime code to a disposable local folder, exercises the real settings and identity binding, and substitutes the external provider only in that folder. Neither suite requires provider credentials. The database integration suite also checks setup, cleanup and movement of pending links on SQLite, MySQL, MariaDB and PostgreSQL.
