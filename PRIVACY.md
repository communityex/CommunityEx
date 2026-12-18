# Privacy controls and requests

CommunityEx includes tools for operators handling GDPR, CCPA and CPRA requests. The controls cover this installation. They cannot establish compliance, choose legal deadlines or govern processing by other services. Review the actual deployment, integrations, policies and applicable obligations before publication.

## Before opening the site

1. Open **Administration → Privacy** or `?p=privacy-admin`. Expand **Public privacy notice**. Identify the controller, add a monitored public email address or HTTPS contact page, and replace the sample text with the site's actual categories, purposes, recipients, retention periods or criteria and other disclosures.
2. Include hosting, email, bot checks, analytics, storage providers, migrations, archives and backups in the review. Add any additional contacts, choices, geographic disclosures, appeals routes or other details that apply. The software does not inventory outside services.
3. Publish and check **Privacy & choices** while signed out. Verify that a guest can contact the operator without an account. The notice also opens directly on login and registration pages. A deployment can provide a fallback public address or HTTPS page through `CX_PRIVACY_CONTACT`. The saved public contact takes precedence. A public contact is never inferred from a private administrator or mail sender address.

The software does not offer a switch to enable the sale of personal information or advertising sharing. This protection applies by default, including for guests. A request with `Sec-GPC: 1` receives an acknowledgment in the privacy center and footer. The signal creates no identifier or preference record. Absence of the signal does not weaken the default. Check any separate tracking, advertising and proxy configuration independently.

## Member choices

On **Privacy & choices**, a member can change directory listing and public statistics separately. An unlisted account remains outside public statistics even if its statistics preference is enabled. These controls do not redact posts, names in historical conversations, quotations or administrator records.

Members can request access, a portable copy, correction, deletion, restriction, objection, consent withdrawal or limits on sensitive information. An open request prevents a duplicate request of that type. The privacy center displays the member's own requests and final responses. Visitors and members who cannot sign in can use the published contact channel.

## Process a request

1. Open the queue and select the case number. Check the account and assign a target date in UTC. The operator sets the date. Monitor the **Past target date** filter. No email reminders or automatic extensions are sent.
2. Check identity independently. Record the outcome using **Record verification**. Avoid putting identity documents, credentials or exported content in notes. Verification belongs to the account version checked. A blocked account or version change invalidates it.
3. Check related holds, existing copies, content and external services. **Place a hold** requires an internal reason. A hold on any case for the same account blocks the anonymization operation and deletion completion. Releasing a hold requires an administrator’s current password, a reason and an authenticator or recovery code when enabled. Hold decisions remain in the internal history. The operator must separately preserve affected files, backups and external records.
4. Perform the requested work through the appropriate tools. A submitted request does not automatically change data, delete an account, stop processing, alter outside services or send a file. Follow up through a verified channel. Internal notes and draft responses are private to administrators.
5. Enter a response and mark the request completed or declined. Completion requires verification. A closed response is visible to the signed-in requester. Arrange a separate channel before limiting account access or applying anonymization. Case records and hold history have no automatic purge schedule.

### Portable copies

For a verified access or export case **In review**, use `php console.php privacy-export CASE_ID` from the project directory. Use the printed location in the private exports directory. Review the copy before delivery, especially messages, quotations and references to other people. Keep exports outside the web root and deliver only through a verified private channel.

Exports cover selected local records, including profile information, preferences and member-authored content. Raw import history, account secrets, financial records, internal notes and attachment binaries require separate handling or exclusion. Inspect other records and services for the actual request. Protect temporary copies and remove them under the operator's retention policy.

### Deletion requests

See [Core account anonymization](PRIVACY-ERASURE.md) for the separate operator-only preview and confirmation process. Review remaining records independently. Completing a case in the queue does not execute this operation.

## Tests

Run `php PrivacyTests.php` for synthetic checks of pre-sign-in disclosure, guest signals, directory and statistics choices, queue access, verification, legal holds and manual case completion.
