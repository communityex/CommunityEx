# Permission analyzer

Sign in to administration and open **Permission analyzer**. You can also open **Members**, find an account and follow the analyzer link on its detail page. The tool requires current administrator privileges. Moderators cannot open it.

1. Choose a recent account or enter a numeric member ID. Use **0** to check guest access.
2. Choose a forum, a download category, or both. The menus mark each destination visible or denied.
3. Select **Check permissions**. Read the account status first, then the audience checks from the root to the selected destination. A matching child rule cannot undo a denial at a parent.
4. Follow the group links to inspect limits. Make any changes on the relevant administration screen, then run the check again.

The analyzer only reads policy and usage data. It does not sign in as the selected member, grant privileges, submit content, reserve storage, spend a download slot or modify account settings.

## Reading the results

- An administrator normally uses ordinary member permissions until completing a separate admin sign-in. For an eligible administrator, **Assume successful separate administrator sign-in** shows the elevated policy. This option grants no privileges. Clear it before switching to a different account.
- A blocked account cannot use authenticated access. Inspect the guest separately to see public content. Maintenance and restricted mode also affect visibility. A result assumes successful sign-in where required, including any required second factor. The analyzer does not test credentials or infer that an active session exists.
- Each group shows its primary or secondary status, local ID and available imported ID. Every membership participates. The smallest explicit cap wins, and the highest published-post minimum wins. A blank group field inherits. Zero blocks a quota, while zero for the post minimum imposes no requirement.
- Staff are exempt from daily publishing quotas. Upload and download restrictions still apply. A new topic consumes both a topic and a post. A new private conversation consumes both a conversation and a message. Usage resets at midnight UTC.
- An individual approval choice overrides group and site rules. When groups disagree, approval wins. A signed-in administrator bypasses review for forum topics, replies and edits. An approval decision only describes what happens to an otherwise eligible submission.
- A new listing consumes one distinct slot per configured window. Transfer quotas include retries and ranges. Weeks start on Monday and months on the first in UTC. Only published posts in visible-state topics count toward the minimum. A quota check cannot establish permission to download an individual paid, hidden or missing file.
- The attachment section reflects PHP limits and remaining member allowances. A download submission has its own switch and does not inherit the allowed number of attachments per forum post.

## Scope

A pass describes the selected policy at the time of inspection. A specific request may still fail because of network controls, flood protection, spam checks, file type or size, available space, a locked or archived discussion, hidden content or intervening changes. The application checks permissions again when serving a request.

Run `php PermissionAnalyzerTests.php` from a built checkout to exercise the analyzer against a disposable SQLite database and a loopback HTTP server. The suite checks access boundaries, inherited rules, approval precedence, quotas, escaped output and unchanged viewer and database state.
