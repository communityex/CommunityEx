# Optional social sign-in

Members can create an account with Google, Facebook or GitHub, sign in again, and link or disconnect providers from **Account settings → Connected accounts**. Existing installations start with providers off. Switching on social profile links or sharing in General settings does not enable sign-in.

## Set up a public installation

1. Verify a restorable backup, including your current database and application configuration. Keep a password-based administrator account. Use a separate test application and HTTPS test site before production.
2. From the application directory, with the same private data location as the web process, run `php console.php social-setup`. This optional command creates the `social_accounts` table and records readiness. It can run again. Use a database account with permission to create the table and foreign keys for this step. A normal page request never creates it.
3. In **Administration → General settings**, save the correct public HTTPS address, including any installation folder. Register the matching web applications using the [provider setup guide](PROVIDERS.md). The **Social sign-in** section shows an exact, distinct callback URL for each provider. Preserve the entire query string and the original HTTPS host. Exclude callback parameters from application, proxy and analytics logs.
4. Set the client IDs and secrets in the PHP service environment. Keep application secrets out of the source, database and browser. Allow only the provider endpoints needed. Reload PHP if required. Confirm the administrator panel sees configuration for each intended provider.
5. Enable the desired sign-in methods in **General settings** and save. Confirm password access in a separate session. Test consent, cancellation, linking, a new registration, two-step verification, blocked accounts and disconnection with test accounts. Do not rely on the offline tests for live provider approval or availability.

## What members see

- To register, choose a provider and confirm the external account. Complete the forum form with a display name, contact email and recovery passphrase. The form may offer an email suggestion. Existing consent, spam filters, challenges, email confirmation and application review rules remain in force.
- If an account already exists, sign in normally, open **Account settings**, confirm your community password and connect the provider. A matching email alone never grants access. Choose a different provider only if you also want that account to be able to sign in.
- To return, choose **Sign in with** the connected provider. The normal second-factor prompt still applies. Administration still requires separate password authentication.
- To revoke a connection, confirm your local password and choose **Disconnect**. Other signed-in sessions expire. Also remove the application from your provider's authorization settings if appropriate.

## Data and recovery

The forum stores a provider name, scoped identity digest, association time and a reference to a member or pending registration. Treat these as personal data. Review notices and retention policies before rollout. The short-lived login session contains flow state and may include the suggested email until registration finishes or the session is cleared. The application does not save access or refresh tokens. Erasing an account removes its link. Rejected or deleted requests lose their pending association.

Unchecking a provider stops new sign-ins without deleting existing links. Keep the same client ID when rotating its secret. Changing application IDs changes the identity scope. Members may need to disconnect old associations and reconnect using their local password. Use the normal password route during a provider outage. Local-only sites, protected previews, maintenance and restricted deployments cannot start a provider login.

## Offline tests

Run `php ProviderClientTests.php` and `php SocialLoginTests.php` from the release directory. The latter copies runtime code to a disposable local folder and substitutes the provider only in that folder. Neither suite requires provider credentials. The database integration suite also checks setup, cleanup and movement of pending links on SQLite, MySQL, MariaDB and PostgreSQL.
