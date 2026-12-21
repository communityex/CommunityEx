# Reviewing PHP capabilities

Unlock **Administration** and open **Overview → PHP capabilities** or **Configuration → Security review**. When a check needs attention, a **PHP** badge links to the overview. Only an administrator with an active administration session sees the findings.

The panel describes the PHP worker serving that request. It never starts a command, loads a library, changes settings or sends a warning email. It leaves the review queues and digest counts alone. The next page load checks again.

## What the panel detects

Open **All capability checks** to see every entry, including disabled or unavailable features. Compare the PHP version and interface at the top with the web server you intended to configure. A terminal, another virtual host or a scheduled job can have different settings. “Preload only” describes the restriction on ordinary web requests. “Configuration mismatch” means PHP reports an internal function that is also listed as disabled. Confirm the active configuration with your host. Only the names on this checklist are shown.

| Finding | What to review |
| --- | --- |
| `exec`, `system`, `shell_exec`, `passthru` | PHP can expose commands to the host operating system. Review scripts and extensions that call external utilities. |
| `proc_open`, `popen`, `expect_popen` | These functions can start a process and exchange data with it. Check media conversion, archive and backup tools. |
| `pcntl_exec`, `pcntl_fork` | Process control can replace a running program or create a child process. Check any workers that depend on the PCNTL extension. |
| `dl` | A native dynamic loader is present and `enable_dl` is enabled. Support depends on the PHP interface and platform. See [PHP dynamic loading](https://www.php.net/manual/en/function.dl.php). |
| FFI | PHP exposes its foreign function interface and its policy permits direct use. The [preload setting](https://www.php.net/manual/en/ffi.configuration.php) restricts ordinary web requests while allowing preloaded files and command-line use. Review preloaded bindings separately. |

An enabled function can be legitimate. A host policy, service account or container can still block a particular operation. PHP 8 removes disabled built-ins and allows application code to reuse their names. The check uses [reflection](https://www.php.net/manual/en/reflectionfunctionabstract.isinternal.php) to distinguish native functions from those replacements. Inconclusive checks appear separately.

A warning alone does not establish compromise. An empty report does not establish security, isolation or regulatory compliance. The check covers this fixed list only. It cannot evaluate every extension, application wrapper, other worker or operating-system policy.

## Reducing exposure

1. **Identify the affected service.** Ask the host which web PHP configuration and service pool handle this site. List other applications sharing that pool. The [PHP configuration file](https://www.php.net/manual/en/configuration.file.php) can differ between the web server and the command line. Avoid posting configuration dumps or private paths in support requests.
2. **Prepare a rollback.** Save a private copy of the active configuration, including pool overrides. Keep a separate way to restore it if the forum becomes inaccessible. Use an isolated staging site with representative settings first.
3. **Check dependencies.** Review application extensions, host integrations and scheduled tasks. Remove access only where unnecessary. For a shared host, request a dedicated pool or service before introducing restrictions that would affect unrelated sites.
4. **Apply a reviewed change.** An operator can add unused internal functions to [`disable_functions`](https://www.php.net/manual/en/ini.core.php#ini.disable-functions) in the applicable PHP configuration. Preserve prior entries. The directive applies to internal functions and offers limited protection. [PHP-FPM pool settings](https://www.php.net/manual/en/install.fpm.configuration.php) can append additional restrictions for the whole pool. Review `enable_dl` and `ffi.enable` separately. FFI is an extension and class API.
5. **Validate and reload.** Use the host's configuration validation procedure and reload the affected service during an appropriate maintenance window. Recheck each application and worker group.

For an isolated staging environment where these functions are unused, an example set of restrictions is shown below. Merge any existing disabled functions before applying a change.

```ini
disable_functions = exec,system,shell_exec,passthru,popen,proc_open,pcntl_exec,pcntl_fork,expect_popen,dl
enable_dl = Off
ffi.enable = Off
```

## Verification and recovery

- Visit the forum as a guest. Sign in as a member, post and reply, and test permitted uploads, downloads and image processing. Unlock administration and recheck both PHP panels. Review the host's logs privately for new errors.
- In a disposable test installation, run `php PhpSafetyTests.php`. The harness uses `proc_open` in the test CLI to start isolated loopback servers. One child reads a temporary, more restrictive configuration. A production web worker does not need that test permission. Use `php console.php check` for the database consistency check.
- Verify the scheduler separately with the PHP executable and identity used for each job. Exercise queued notification and activation mail against a test mailbox, plus any feed imports, backups and extension workers in use. Confirm queue progress, successful completion and the absence of duplicate deliveries. Avoid running test jobs against real recipients or production queues.
- If a feature fails, stop the rollout, restore the backed-up configuration and pool overrides, validate and reload the affected service. Retest the failed workflow and check pending jobs before retrying them. Record any required capability, its owner and the reason it must remain available.

Keep PHP patched and restrict the service account's filesystem and network access. The [PHP manual](https://www.php.net/manual/en/ini.core.php#ini.disable-functions) cautions against relying on function restrictions as a shared-host security boundary.
