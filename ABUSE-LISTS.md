# Registration IP lists

For cron, site visits or both, choose **Configuration → [Scheduled tasks](TASKS.md)**. Enable the feature first and choose one scheduling method. The individual command below is the alternative for operators running separate jobs.

CommunityEx can decline a **new registration** when the applicant’s IP address matches a network on a list. Both sources are off by default. Open **Administration → Configuration → Registration & spam** (`?p=guard`) and find **Registration network lists** to enable either source or both.

| Source | Who maintains it | How the site gets it |
| --- | --- | --- |
| Local deny list | Your server operator | A private text file at `CX_DATA/signup-deny.txt` |
| Spamhaus DROP | [Spamhaus Project](https://www.spamhaus.org/blocklists/do-not-route-or-peer/) | A scheduled command downloads the IPv4 and IPv6 JSON feeds |

CommunityEx compares addresses locally. This feature sends no applicant IP address, email address or registration form to a list provider. A scheduled download uses the server’s own network connection. Review any separate CAPTCHA or mail services independently.

## Before enabling a list

1. Verify the [reverse proxy configuration](SECURITY.md#tls-and-reverse-proxies). PHP should receive the client’s address in `REMOTE_ADDR`. If every request carries a proxy address, a single matching rule can affect every visitor.
2. Choose the smallest networks that meet your needs. A family, workplace or mobile carrier can share an address. A network match alone cannot identify an individual.
3. Test on an isolated site with registration enabled and synthetic accounts. Keep an existing administrator session available to review results.

## Use a local list

Create `signup-deny.txt` as a regular UTF-8 file in the site’s private data directory. Allow PHP to read it and restrict changes to the operator. Use one literal IPv4 or IPv6 address or CIDR range per line. Use nonzero prefixes from 1 to 32 for IPv4 or 1 to 128 for IPv6. Text following `#` is a comment. Keep the file within **1 MiB** and **25,000 entries**. Use plain addresses without schemes, hostnames or ports.

The following example uses documentation networks.

~~~text
# Single address
192.0.2.7
# Address ranges
198.51.100.0/24
2001:db8:1234::/48
~~~

Select **Use the server’s signup-deny.txt file**, choose **Save safeguards** and check the displayed network count. Replace the file as a single operation when updating it. A missing, unreadable, oversized or malformed file disables the whole local list until corrected. The other checks continue. This source needs no download job.

## Use Spamhaus DROP

Review the [Spamhaus DROP terms](https://www.spamhaus.org/drop/terms/) before enabling this source. Enable PHP cURL for the CLI worker.

1. Select **Use the IPv4 and IPv6 DROP lists** in **Registration & spam** and choose **Save safeguards**.
2. On the application host, use the same private `CX_DATA` as the web service. Run `php console.php abuse-refresh` from the directory containing `console.php`. The command fetches the fixed IPv4 and IPv6 JSON feeds only when the source is enabled. Administrators cannot supply a download URL.
3. Return to **Registration & spam** and check the cache status. Schedule the command **once a day** under a restricted service account. Leave at least one hour between attempts.

An `updated` result reports the number of networks loaded. A `recent` result includes `retry_after` in seconds. A `disabled` result means the source is off. CommunityEx validates both feeds before replacing `CX_DATA/signup-drop.json`. A failed refresh leaves the previous cache in place.

If the cache is missing or invalid, or either the download or a feed’s publication date is more than **72 hours** old, CommunityEx skips this source and continues registration checks. Check the job result, system clock, CLI environment, file permissions and outbound HTTPS access. Restore a successful refresh and verify the displayed network count and UTC timestamp. Keep the other safeguards enabled during an outage.

The DROP data comes from the [Spamhaus Project’s DROP lists](https://www.spamhaus.org/blocklists/do-not-route-or-peer/). Preserve the provider’s date and copyright notice with the data.

## Allow an exception

Enter up to **64** literal IP addresses or CIDR ranges in **Exceptions for these two lists**, one per line without comments. Choose **Save safeguards**. To exempt just one address in the example network, enter `198.51.100.23`. Other addresses in `198.51.100.0/24` remain covered.

An exception skips **only these two lists**. It does not override [site-wide IP blocks](SITE-CONTROLS.md), registration closure, challenges, rate limits, spam filters or approval requirements. The list switches are independent of **Filter automated sign-ups and spam submissions**. They leave browsing, existing account sign-in and administrator authentication unchanged.

## Verify and monitor

On an isolated site, temporarily list the address of a test client. Check that registration is declined, an existing member can still sign in, and an unrelated client can register normally. Add a single-address exception and confirm that the test client reaches the usual registration checks. Remove the test rule and exception afterward.

Review **Refusals in the last 30 days** on the same page. The registration counters use the existing `guard_events` records with a time, area and reason. These records do not include the applicant’s IP address, email or message. Your web server and proxy may maintain their own logs.

To stop using a source, clear its switch and save. Remove the scheduled refresh when turning off Spamhaus DROP. Review exceptions periodically and delete entries that no longer apply.
