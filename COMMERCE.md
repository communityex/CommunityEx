# Manual store and memberships

The optional store starts closed. Administrators can prepare a catalog privately using **Commerce settings → Products**. Only signed-in members can submit an order. There is no payment gateway or automatic delivery. Keep card details, addresses and other billing information out of the forum.

## Open a catalog

1. Add a hidden product. Describe its contents and how staff will fulfill it. Give it a category, a currency and a unit price. Enter a period for decimal prices, such as `12.50`. The store keeps amounts as integer minor units in USD, GBP or EUR.
2. For limited stock, set available units. Blank means unlimited. Zero marks the product out of stock.
3. Set the membership length to zero for a one-time item, or enter a fixed number of days for a membership. Save and review the product before choosing its audience.
4. Choose **Members** or **Everyone** in Commerce settings. Individual products can further narrow this audience. Closing the store pauses orders while members retain their order and membership history.

## Handle requests

Members can update a cart and review the total in a single currency. Product edits require another review before checkout. The server checks current prices and inventory, reserves stock and saves a snapshot of the accepted name, duration, quantity and price.

| Order status | Next step |
| --- | --- |
| Submitted | The requester can cancel. An administrator can confirm or decline. |
| Confirmed | Staff complete manual fulfillment, then mark the order complete. They can also cancel it. |
| Completed | The order remains in history. Any membership term starts at completion. |
| Declined or cancelled | Reserved units return to stock once. |

Review outstanding requests regularly. Pending orders keep their stock reserved until staff or the requester resolve them. The store sends no external notifications or receipts. Staff manage payment, delivery, taxes, refunds and other arrangements separately.

Memberships expire automatically after the recorded number of 24-hour days. An administrator can end an active term early under **Orders → Memberships**. Ordering the same membership again requires the previous term to end. A membership records a term for staff-managed benefits. It never changes permissions, roles, groups or access to paid downloads.

## Private catalog transfer

Use a disposable rehearsal installation with a database backup and a local SQL or gzip dump outside the web root.

```sh
php console.php commerce-import 4 /private/backup.sql.gz
php console.php commerce-import 4 /private/backup.sql.gz --apply
```

For version 5 select `5`. If the tables have a prefix, supply it after the filename and before `--apply`. Preview rolls back. Compare the totals with the source before applying. One catalog transfer is supported per destination. Restore the backup to retry with a different source.

The projection reads the Nexus package list, parent group names, recognized package language labels, inventory and optional base-price and subscription hints. It excludes customer records, financial transactions, payment history, active subscriptions, access assignments, templates and delivery logic. Every product starts hidden with a blank live price and zero membership days. The editor shows recognized source price references separately. Inspect descriptions, currency, terms, stock, source restrictions and audience before publishing. Unrecognized stock values start at zero.

Run `php CommerceTests.php` to exercise the synthetic catalog imports, carts, manual orders, inventory and membership checks in a disposable loopback installation.
