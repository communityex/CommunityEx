# Sign in with Google, Facebook or GitHub

You can enter public application IDs in **General settings** before enabling a provider. A server-supplied ID takes precedence. Existing links and pending signups protect the current identity configuration. Set the matching client secret privately on the server and check the callback address in the setup panel.

Use a separate application for each provider and each environment. These integrations are optional. A forum password remains available. Sharing buttons and social profile links do not enable sign-in.

## Before you enable a provider

1. Choose the forum's public HTTPS address, including its installation directory. Configure PHP cURL and a trusted certificate bundle. Ensure the web process can reach the relevant provider over HTTPS. The client rejects redirects and bypasses automatic proxy discovery.
2. Register a confidential web application with the provider. Use the exact callback address for that provider. Replace the example host and folder with your own installation path. Keep the trailing slash before the question mark.
3. Store the application ID and secret in the web process environment. Use the server's secret manager or protected service configuration. Keep secrets out of the repository, web root, forum database, test fixtures, support requests and screenshots.
4. Reload the PHP service if needed. Use a separate browser session to confirm that sign-in works and that ordinary password sign-in remains available. Follow the provider's review and publication requirements before inviting members.

| Provider | Exact example callback | Environment variables |
| --- | --- | --- |
| Google | `https://forum.example.org/community/?p=oauth-return&provider=google` | `CX_OAUTH_GOOGLE_ID` and `CX_OAUTH_GOOGLE_SECRET` |
| Facebook | `https://forum.example.org/community/?p=oauth-return&provider=facebook` | `CX_OAUTH_FACEBOOK_ID` and `CX_OAUTH_FACEBOOK_SECRET` |
| GitHub | `https://forum.example.org/community/?p=oauth-return&provider=github` | `CX_OAUTH_GITHUB_ID` and `CX_OAUTH_GITHUB_SECRET` |

Use a [Google web client](https://developers.google.com/identity/openid-connect/openid-connect), a [Facebook Login app](https://developers.facebook.com/documentation/facebook-login/guides/advanced/manual-flow) with strict redirect matching, or a [GitHub OAuth app](https://docs.github.com/en/apps/oauth-apps/building-oauth-apps/authorizing-oauth-apps). A personal access token cannot replace an application's secret. Use a separate application for CommunityEx to keep previously granted permissions separate.

## Identity and permissions

| Service | Requested permissions | Identity source |
| --- | --- | --- |
| Google | `openid email` | The stable `sub` from the authenticated UserInfo response. A verified email may prefill registration. |
| Facebook | Default public profile and `email` | The app-scoped `id` from Graph API after token inspection. Email may be unavailable. |
| GitHub | No extra [OAuth scopes](https://docs.github.com/en/apps/oauth-apps/building-oauth-apps/scopes-for-oauth-apps) | The numeric `id` from the [authenticated user](https://docs.github.com/en/rest/users/users#get-the-authenticated-user) endpoint. A private email is left blank. |

The provider ID and client application ID determine the identity binding. Keep the application ID stable when rotating the secret. Changing applications means members must establish new links. Treat every suggested email as editable contact information. Never use email, profile URLs, usernames or display names to connect an existing forum account automatically.

## Endpoints and operations

The browser follows the authorization URL. The server exchanges a one-time code directly with the provider and reads the profile over verified HTTPS. Google and GitHub use PKCE with S256. The Facebook server flow validates the token's application, user, expiry and type, then supplies a [time-limited app secret proof](https://developers.facebook.com/documentation/facebook-login/security). No browser-supplied identity token is trusted. The client discards provider tokens after each exchange.

| Service | Browser authorization | Server token exchange and profile requests |
| --- | --- | --- |
| Google | `accounts.google.com/o/oauth2/v2/auth` | `oauth2.googleapis.com/token`, `openidconnect.googleapis.com/v1/userinfo` |
| Facebook | `www.facebook.com/v27.0/dialog/oauth` | `graph.facebook.com/v27.0/oauth/access_token`, `/v27.0/debug_token`, `/v27.0/me` |
| GitHub | `github.com/login/oauth/authorize` | `github.com/login/oauth/access_token`, `api.github.com/user` |

Exclude callback query strings, outbound authorization headers, provider request bodies and token inspection URLs from logs and traces. Review the [Meta Graph API version schedule](https://developers.facebook.com/docs/graph-api/changelog/) before deployment. Keep clocks synchronized. Verify application approval, callback matching and HTTPS trust when troubleshooting. Never turn off certificate checks.

## Verification

Run `php ProviderClientTests.php` from the source folder. The tests use synthetic replies and temporary process-local configuration. They check request shapes, PKCE, provider and app binding, missing email, token and user mismatches, large identifiers and generic error responses. They make no external requests.

Complete an end-to-end sign-in with your own test application before deployment. Check consent refusal, absence of email, existing-account protections and any enabled two-step or registration checks. Confirm with an independent browser that a member can sign out and back in. Provider availability, app permissions and future API version behavior require testing in your environment.
