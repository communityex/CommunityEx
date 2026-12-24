# Invision Commerce migration

The full community importer reads store availability, published catalog flags, prices and eligible payment methods. A fresh, unconfigured store can open with unrestricted root-category products and simple monthly or yearly offers with matching renewal prices. Checkout relies on the destination’s own configured Stripe or PayPal gateway. New recurring enrollment requires Stripe Billing. Review inventory, tax, original permissions, fulfillment and the selected currency before connecting a gateway. Other products stay private or require review. Existing orders and recurring payment authority never move into active checkout.

In **Commerce → Products**, choose **Catalog imports** to see imported items or **Recurring plans** to find monthly and yearly offers. A full import preserves the category name even when it contains only recurring plans. Older imports can recover a category name from matching products in the same group. If the name is unavailable, the plan still appears under **All categories**.

## Standalone command

The command reads an Invision 4 or 5 MySQL or MariaDB dump on a self-hosted installation. By default it stages eligible one-time products as **hidden drafts** with no live price, access grants or membership days. The optional **`--history`** flag adds a private, read-only financial archive for administrators.

**Recurring subscriptions and API keys are excluded.** Settled invoice and transaction totals can include past payments for any product. Those totals carry no renewal terms, billing agreements or authority to collect another payment. The import makes no payment calls, sends no email, and leaves any existing agreements with the original provider untouched.

## Rehearse on a private copy

1. Back up the destination. Use a separate installation and a local, readable UTF-8 `.sql` or `.sql.gz` file outside the web root. Use an ordinary table dump without procedures, triggers or executable routines. The reader parses SQL as data.
2. For member links, finish the [forum SQL migration](MIGRATION.md) first. Keep the same backup file, major version and table prefix. A REST capture cannot supply these Commerce tables.
3. Run a preview and review the counts before applying. The examples use version 5 and prefix `ibf_`. Change `5` to `4` for Invision 4. Omit the prefix argument for unprefixed tables.

To import **only the product catalog**, run these commands separately.

```sh
php console.php commerce-import 5 /private/forum.sql.gz ibf_
php console.php commerce-import 5 /private/forum.sql.gz ibf_ --apply
```

To include **private history**, use the following pair instead. You can also use this pair to add history after a previous catalog import from the same file. Existing catalog edits remain intact.

```sh
php console.php commerce-import 5 /private/forum.sql.gz ibf_ --history
php console.php commerce-import 5 /private/forum.sql.gz ibf_ --history --apply
```

Preview rolls back all destination changes. Applying writes the eligible rows and audit entry in one transaction. One history import is supported per installation. Restore the pre-import backup before repeating an applied transfer. Earlier catalog imports may contain existing subscription hints, which this tool leaves untouched.

## Review the result

Open **Commerce → Imported history** as an administrator. Source invoice numbers identify historic orders. Live orders, inventory, paid access, role assignments and recurring billing remain separate. Review each draft under **Products** before publishing. Check audience, description, source restrictions, currency and stock manually. An unknown stock value starts at zero.

| Source area | Retained information |
|---|---|
| Catalog | Eligible package names, descriptions, group paths, stock and supported USD, GBP or EUR reference prices. Marked subscription and renewal products are skipped. |
| Customers and spend | Numeric customer references, optional local member links and source spend by currency. Account contact fields are excluded from the archive. |
| Orders and invoices | Settled invoice numbers, dates, status, currency, totals and supported discount and tax amounts. Recognized JSON line items for mapped one-time products can include quantity and unit price. |
| Transactions | Completed and refunded payment amounts, dates, currency, status and supported partial refund and credit values. Pending, failed, held, review and unrecognized states are excluded. |
| Purchases | Supported one-time product and file purchases, status and source dates. No entitlement is created. |
| Donations | [Standalone goals](DONATIONS.md) start closed. Supported goals include targets and opening totals from matching historical gifts. Other records stay in the archive. Anonymous gifts have neither a donor link nor an invoice link. |

Historical amounts retain decimal text and currency without conversion. Compare each currency and record type separately. Invoices, payments and customer spend can describe the same money. **Adding those categories together double-counts sales.** Review refunds separately and reconcile against the original records before using figures for accounting.

## Identity and exclusions

Recent SQL migrations bind the archive to the same uncompressed SQL content and prefix. For both current and older snapshots, account links require a matching source member ID in the forum migration, a unique source email and agreement with both the original and current account email. Duplicate or changed addresses, missing records and the installation owner stay unlinked. A destination without a forum migration can retain source references only. Run the forum migration first if local links are required.

The importer skips subscription and renewal details, plan settings, gateways, API credentials, stored payment methods, card details, license keys, processor references, addresses, custom fields, notes and raw invoice payloads. It never deserializes PHP objects. The archive still contains private purchase data. Restrict access and include it in backup, retention and privacy procedures.

The report contains counts only. Check the following before applying.

- `history` and `historyRecords` show the retained rows by kind and in total. `products` counts newly created drafts only.
- `excludedSensitiveTables` counts distinct excluded tables encountered. Their contents are skipped.
- `excludedSubscriptionProducts`, `excludedRecurringPurchases` and `excludedRenewalDetails` report recurring product, purchase and invoice-detail exclusions. `excludedUnsettled` includes unknown payment states.
- `unreadableItemLists`, `excludedItems`, `unsupportedPurchases` and `excludedProductLinks` identify unsupported payloads, item types and missing or excluded product links. A settled invoice total can remain available without item details.
- `invalidAmounts` and `incompleteTotals` flag unsupported precision or missing values. `fullRefunds` uses the full payment amount for a fully reversed transaction. `partialRefunds` counts partially refunded transactions. A partial amount must be positive, smaller than the original payment and in the same currency. `refundsNeedingReview` counts ambiguous cases left without a refund amount.
- `unlinkedRecords` flags unresolved customers. The report breaks `unlinkedInvoices` into missing, unsettled or incomplete invoices, member conflicts and currency conflicts. `recurringProductLinks` and `missingProductLinks` explain excluded product links. Investigate these in the private source copy.

Run `php CommerceImportTests.php` to check synthetic version 4 and 5 sources, including preview rollback, duplicate detection, refund precision, account matching and exclusions. Run `php CommerceTests.php` for catalog and native checkout checks. Customized schemas, serialized line items and third-party modules may require a separate migration review.
