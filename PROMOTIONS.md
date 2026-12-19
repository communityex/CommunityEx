# Automatic group promotions

Rules start disabled. An administrator can award a secondary group when a member reaches all the selected thresholds. Account roles and primary memberships stay unchanged.

**Group membership can grant access to private content.** Check forum permissions, category restrictions, downloads, pages, courses, messaging areas and group limits before you enable a rule. Use a dedicated group and test with an ordinary account. Changes to the group’s permissions can affect everyone already promoted.

## Set up a rule

1. Open **Administration → Group promotions**. Create the target in **Group access** first if necessary.
2. Choose the group. Enter at least one positive minimum for account age in whole 24-hour days, published forum posts or reputation points. Zero skips that criterion. Hidden posts and posts in hidden topics do not count. Visible posts in restricted forums count.
3. Choose whether the rule should remove its own grants when members cease to qualify. Reversal is off by default.
4. Select **Preview rule** and inspect the proposed changes. The preview covers the first batch of up to 60 eligible accounts in ID order. Later batches may affect additional accounts. The preview expires after ten minutes. Preview again if the rule, administrator session or proposed changes have changed.
5. Confirm the access review and select **Enable for future runs**. Enabling saves the rule. Memberships change on the next run.

You can have up to eight rules, one per target group. Only unblocked ordinary members with a local password participate. The owner, administrators, moderators and accounts awaiting activation are skipped. Staff-labelled groups, recognized imported staff groups and those listed in `CX_ACTIVATION_REVIEW_GROUPS` require manual management. Review other sensitive groups yourself.

## Run and schedule

Use **Run next batch** for a single enabled rule. To run a batch for every enabled rule from a private shell, use the same PHP version, application directory, database configuration, data directory, security settings and audit environment as the site.

```sh
php console.php promotions
```

Use cron or Windows Task Scheduler to call the command regularly. No web request or background service is required. Each invocation checks up to 60 accounts per rule and reports aggregate counts. A member can contribute to several checks when several rules are enabled. Each rule resumes from its saved position on the next invocation. After a complete cycle it starts again. For example, checking 600 qualifying accounts takes ten invocations per rule. Schedule accordingly if timely revocation matters.

The scheduler and administrator actions share the database write lock. Each batch records changes in the audit log, revokes affected sessions and clears pending activation codes. A failed scheduled command rolls back that invocation. Inspect the error and correct the affected rule before retrying.

## Change or stop automation

- **Edit criteria** requires a new preview and confirmation. This restarts the scan. Reversal can affect memberships the same rule awarded under its previous criteria.
- **Pause rule** stops future checks and keeps memberships intact. Preview the rule to resume it.
- **Retire rule** permanently removes a paused rule. Existing grants stay in place. A replacement rule cannot claim ownership of them.
- A manual grant or removal using **Manage members** or the supported CLI group commands takes precedence for that rule. An existing automatic grant can be confirmed as manual with `php console.php group USER_ID TEAM_ID`. Manual decisions persist through edits and pauses. Review them before creating a replacement rule.

Only secondary memberships recorded as awarded by the current rule can be reversed automatically. Use the supported member and CLI controls to preserve that record. Direct database edits bypass the ownership checks. For urgent changes, pause the rule and review access manually.
