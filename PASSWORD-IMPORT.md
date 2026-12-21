# Keep eligible member passwords during a migration

This optional procedure is for the operator of a self-hosted CommunityEx installation. It is off by default. Ordinary [forum imports](MIGRATION.md) leave local passwords empty. A separate console command can preserve compatible sign-ins for **seven days from the original import**. It never asks for plaintext passwords. The hosted demos and restricted profile cannot enable it.

Use a trusted, current backup after freezing changes on the old forum. An outdated export can reinstate a password, account or permission that has since been revoked. Rehearse using synthetic users before the final cutover. For a community imported before 0.3.4, a missing backup fingerprint, an incompatible format or any uncertainty about identity, use [verified activation or operator recovery](MIGRATION.md#6-verify-accounts-and-rehearse-release). Never edit the migration metadata to authorize an old import.

## Direct transfer in the complete Invision job

The [complete Invision workflow](MIGRATION.md#one-job-for-invision-4-and-5) offers another option for a trusted, private SQL import. Unlike the temporary bridge below, it stores supported hashes on the imported accounts with no seven-day expiry. Registration must be closed. Use the private worker. The source email must be unique, valid and match the account, with matching name, ID mapping and groups. For older bcrypt exports with a second salt field, the field must encode the same salt as the stored hash. PHP verifies the original hash. Recognized bans, failed-login holds, pending validation, two-step flags, conflicting identities, external-login links and unsupported passwords can prevent transfer. A separate opt-in covers verified unrestricted staff groups. Existing sessions and second-factor secrets never transfer. Keep unverified accounts closed until recovered independently.

If you choose to replace the installer password, rehearse with a verified full administrator. Ensure a recovery method is available. Keep the original and destination databases secure and revoke unwanted access on both sites.

The remaining instructions cover the temporary bridge.

## Compatibility

| Source | Eligible in this build | Requires verified recovery |
| --- | --- | --- |
| phpBB 3 | Direct PHP bcrypt or Argon2 in `user_password` | Portable, converted, externally authenticated or wrapped formats |
| Simple Machines Forum 2.1 | PHP bcrypt with a printable ASCII login name of 1–56 bytes. The lowercased `member_name` prefixes the password for the original check. | Older formats, changed login names, unsupported character mappings or lengths |
| MyBB 1.8 | Stock salted passwords with an eight-character alphanumeric salt, or a compatible direct PHP hash without a salt or scheme marker | Missing or malformed legacy salts, pending activation, failed-login holds and unverified plug-in formats |
| XenForo | `XF:Core` or `XenForo_Authentication_Core` with a direct supported hash, a single hash field in a JSON object or the recognized single-string PHP array format | Other classes, custom verifiers and ambiguous data structures |
| Invision Community 4 and 5 SQL | Direct supported PHP hashes in `members_pass_hash` with an identifiable group and clear restriction flags | Salted legacy credentials, unavailable account state, failed-login records and additional authentication factors |
| API exports and portable snapshots alone | No credential transfer | Use [verified activation](MIGRATION.md#6-verify-accounts-and-rehearse-release) |

**Stock MyBB 1.8 sign-ins.** Confirm the old site used the standard [MyBB password function](https://github.com/mybb/mybb/blob/mybb_1841/inc/functions_user.php). Exclude modified or uncertain authentication schemes from the approved list. CommunityEx wraps the original verifier in Argon2id before encrypting the one-time grant. A successful sign-in replaces the grant with a native Argon2id password. The old salted MD5 verifier never becomes a local password. The original backup still contains sensitive data. Protect it separately. Allow time for an Argon2id calculation per approved legacy credential during application. Use smaller batches for large sites.

The importer accepts PHP `$2y$` bcrypt at cost 10–13 and native Argon2id/i version 19 with bounded settings. The SMF 2.1 username-prefixed format also accepts cost 14. Argon2 requires 19–128 MiB, 2–5 passes (at least 3 for Argon2i), 1–4 threads, a 16-byte salt and a 32-byte output. The combined bcrypt input must be shorter than 72 bytes. The submitted password must meet the current CommunityEx policy, including 15 characters excluding surrounding whitespace. A failed check leaves recovery available. Testing included sign-in with fictional accounts from fresh phpBB 3.3.20 and SMF 2.1.8 installations and tested original sign-in, subsequent sign-in and recovery on MyBB 1.8.41. Use an isolated rehearsal to confirm the actual build, encoding, storage format and authentication plug-ins.

## Operator checklist

1. Keep registration closed and use the standard security profile. Import one fresh, complete MySQL backup with **Administration → Import forums** or the [console](MIGRATION.md). Keep the backup and all working files outside the web root. Use the same trusted file for the next step. Plain SQL and gzip are supported. The application checks the SQL fingerprint, table prefix, platform, member ID and address. For a tar archive, first extract the same SQL file privately and use it for the second pass. A direct connection to a restored database without a matching SQL fingerprint cannot stage grants.
2. Verify active membership and mailbox ownership at the source. Review original bans, staff and group access, MFA, third-party sign-in, login restrictions and any pending resets. **Omit every account with an exception or uncertain status**, even if it appears eligible. Custom rules or omitted tables can be invisible to the importer. Use `CX_ACTIVATION_REVIEW_GROUPS` for additional local group IDs that must go through review. Never approve staff accounts, SSO users or members who require a second factor.
3. Create a private `approved.txt` containing only reviewed **source member IDs**, one positive decimal ID per line. No headings, duplicates, addresses, hashes or passwords. Restrict the file to the operator. Preview the operation with the appropriate family and file names.

```sh
php console.php import-passwords smf forum.sql.gz approved.txt
```

Replace `smf` with `invision4`, `invision5`, `phpbb`, `mybb` or `xenforo` as appropriate. Preview does not require the migration key. Counts cover the approved list only. The program checks for duplicate addresses across the source. Blocked, modified, privileged or previously activated accounts and accounts already using two-step sign-in cannot receive a new grant. An unsupported count includes records the source reader could not safely accept. A preview cannot predict whether a member's submitted password will satisfy the current policy.

4. Use a secret manager to provision a fresh, private **32-byte random key encoded as 64 lowercase hex characters** as `CX_PASSWORD_IMPORT_KEY` in both the console and PHP web service environments. Keep it separate from the database, backups, audit keys, source tree, browser and command history. Use matching encryption support in both runtimes, preferably PHP Sodium, or OpenSSL with AES-256-GCM. Confirm HTTPS and login rate limits before allowing sign-in.
5. Apply the reviewed list. The console reports only aggregate results and a UTC expiry. The application seals the approved verifier with the account identity, version, address and expiry. The migration pass reads the SQL stream directly and leaves no password file. Keep sufficient memory available for the membership and status indexes. After any interruption, run another preview to check the transactional result.

```sh
php console.php import-passwords smf forum.sql.gz approved.txt --apply
```

6. Have a test member sign in with the normal email form. A successful verification consumes the grant, stores a fresh Argon2id hash, invalidates pending activations and rotates the session. Check sign-in again and review the operational audit. When ordinary access is ready, reopen registration as appropriate. Members can still sign in during the remaining window.
7. End the migration promptly. The first command counts pending rows. The second revokes all remaining grants and leaves activated accounts intact. Remove the key from all runtimes and restart the affected workers. Securely dispose of the review list and temporary inputs in accordance with your retention plan.

```sh
php console.php revoke-import-passwords
php console.php revoke-import-passwords --apply
```

Sign-in refuses expired grants even without web traffic. Requests clear expired rows. Password changes, account blocking, changes to the email, role or account version, and enrollment of a second factor revoke an outstanding grant. Treat database copies as sensitive until their retention period ends. On a restore, keep the key disabled and revoke any restored grants before opening access. Never keep the key just to reuse it for a future migration.
