# Build and inspect CommunityEx add-ons

[Add-on API and examples](ADDONS.md) · [Developer manual](DEVELOPER.md) · [Administrator manual](ADMINISTRATOR.md)

Use these command-line tools in a private development checkout with PHP's tokenizer and ZIP extensions enabled. The four commands do not connect to the forum database, execute package PHP or activate a package. They print a JSON report on success and exit with an error on failure.

## Create a package

Run these commands from the application directory. A new checkout has no forum data to protect, which makes it a good place to develop.

```sh
php console.php addon-create welcome-line
php console.php addon-validate welcome-line
```

The first command creates `addons/welcome-line/addon.json` and `addons/welcome-line/addon.php`. The starter shows an editable greeting on the forum directory and escapes the administrator's text. Pick a unique, portable identifier with 2–40 lowercase ASCII letters, digits and hyphens. Start with a letter and avoid reserved device names. Creation refuses to replace a directory.

Edit the two files in your development checkout. Keep the identifier in the manifest identical to the directory name. Update the summary, version, compatible application versions and declared callbacks. Use the [package guide](ADDONS.md) for supported hooks, settings and member operations. Keep backups, editor files, build products, private data and credentials outside the package. Before distributing an update, increase its version and rehearse the upgrade on a copy of the previous version.

Validation checks the same manifest rules the running forum uses. It checks PHP syntax and basic file structure without executing the entry file. A valid package can still contain incorrect callbacks, unintended side effects or dangerous code. Review every line of PHP, including lifecycle, event and scheduled handlers. Test dependencies, permissions, output escaping and restoration on an isolated forum. The tools can list declared dependencies without accessing the site's installed package registry.

## Build and verify

```sh
php console.php addon-validate welcome-line
php console.php addon-build welcome-line welcome-line-1.0.0.zip
php console.php addon-inspect welcome-line-1.0.0.zip
```

Choose a new local ZIP filename in an existing directory outside `public/` and `addons/`. The builder checks the archive in a private temporary directory before creating the destination. It never overwrites an existing file. The inspector reads a bounded snapshot of the archive without extracting its contents. It can report an incompatible package with `compatible` set to false. Validation and building require compatibility with the local PHP and CommunityEx versions. Check the web worker configuration too, since it can differ from the CLI.

The report includes the package identifier, version, declared entry points, requirements, file lengths and hashes. Compare `zip_sha256` against a trusted value delivered independently by the publisher. Compare `fingerprint` with the value shown in **Administration → Configuration → Add-ons** after copying the files. ZIP repacking can change the archive checksum. Editing line endings can also change the package fingerprint. Matching hashes verify the bytes. Publisher identity and code quality require separate checks.

### Accepted archive format

- One package per ZIP with exactly `package-id/addon.json` and `package-id/addon.php`. Use forward slashes and omit directory entries, comments and extra files.
- Up to 512 KiB for the archive, 32 KiB for the manifest and 256 KiB for the PHP entry. Use regular files stored directly or compressed with Deflate. Encrypted entries, links, special files, duplicate entries and mixed identifiers are rejected.
- The PHP entry must start with `<?php`, use UTF-8, and include a return statement. Omit closing PHP tags and inline HTML. Return a callback map as described in the [API guide](ADDONS.md).

## Deploy and recover

1. Keep a verified backup of both the application and database. Check the publisher and archive checksum before reviewing the files. Inspect unfamiliar packages in an isolated environment with no service credentials. Use a fresh staging folder and copy only the two reviewed regular files. Never unpack a third-party archive over a live application.
2. Test a disposable installation as a guest, ordinary member, moderator and unlocked administrator. Exercise installation, enablement, disablement, updates, removal, dependency failure and recovery. Recheck audience boundaries for every hook.
3. Deploy identical reviewed files on all workers under `addons/package-id/`. Limit write access to trusted operators. Revalidate the local copy and compare the fingerprint before using the [installation instructions](ADDONS.md). Review package lifecycle code **before installing**. Refresh the PHP code cache when deploying updates.
4. For emergency recovery, set `CX_ADDONS_OFF=1` in the service environment and reload the appropriate PHP workers. Pause scheduled tasks, review logs and keep the faulty package disabled. Restore the matching application and database backups if needed. Remove the switch only after verification.

For repeatable packaging checks, run `php AddonToolsTests.php` from a clean checkout. It uses synthetic packages and temporary copies of the bundled examples. Run `php AddonTests.php` for the separate add-on lifecycle tests.

