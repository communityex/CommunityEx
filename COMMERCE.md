# Store, payments and memberships

The optional store starts closed. Administrators can prepare a catalog privately using **Commerce settings → Products**. Only signed-in members can submit an order. Manual payment is the default. Operators can enable one-time card payments through Stripe Checkout. Staff handle delivery in either case. Keep card details, addresses and billing information out of forum posts and messages.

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
| Confirmed | For manual orders, staff can fulfill or cancel. For Stripe orders, wait for signed payment confirmation before fulfillment. |
| Completed | The order remains in history. Any membership term starts at completion. |
| Declined or cancelled | Reserved units return to stock once. |

Review outstanding requests regularly. Pending orders keep their stock reserved until staff or the requester resolve them. CommunityEx sends no external notifications or receipts. Staff manage delivery, taxes, refunds and other arrangements separately. Stripe receipt settings are independent.

## Optional Stripe Checkout

1. Use a private rehearsal installation with HTTPS, PHP cURL, current CA certificates and an accurate server clock. Restrict access to operator environment variables. Use a Stripe sandbox first. Keep secret values out of the database, logs, source code and browser.
2. In Stripe Workbench create an HTTPS [webhook endpoint](https://docs.stripe.com/webhooks) at `https://forum.example.org/community/?p=stripe-webhook`. Substitute the actual site root, including any subfolder. Choose snapshot events for this account, select `checkout.session.completed` and `checkout.session.expired`, and use API version `2026-12-16.endive` to match the [versioned requests](https://docs.stripe.com/api/versioning). Allow signed POST requests to reach this exact route without redirects, HTTP login or body transformations. Connect accounts and thin events are unsupported.
3. Supply the following environment variables to the web PHP process and reload it. Use the same Stripe account and mode for both secrets. A restricted API key needs permission to create and read Checkout Sessions.

| Variable | Value |
| --- | --- |
| `CX_STRIPE_MODE` | Leave unset for manual orders. Use `test` for rehearsals. Only `live` with live credentials can process real money. |
| `CX_STRIPE_SECRET` | Server-side secret or restricted API key for the selected mode. |
| `CX_STRIPE_WEBHOOK` | Signing secret for this endpoint, starting with `whsec_`. |
| `CX_STRIPE_BASE` | Fixed HTTPS forum root such as `https://forum.example.org/community/` without credentials, port, query or fragment. |
| `CX_STRIPE_TAX` | Leave unset or use `off` to collect the order amount alone. Use `exclusive` only after configuring Stripe Tax. |

4. Open **Store settings** to verify the selected mode. Submit an eligible order as a buyer. On the submitted order an administrator can choose **Confirm for Stripe test checkout** or **Confirm manual order**. Existing confirmations stay on their original payment method. Free items and amounts outside the supported range use manual orders. CommunityEx accepts USD and EUR from 0.50, GBP from 0.30 and up to eight minor-unit digits including tax. Stripe may impose [additional currency limits](https://docs.stripe.com/currencies).
5. As the buyer, open **My orders**, select the order, choose **Prepare Stripe checkout**, then **Continue to Stripe**. Enter only [Stripe test details](https://docs.stripe.com/testing) while rehearsing. The first action prepares a hosted payment link. Returning to the forum leaves payment status unchanged until a signed event arrives. Refresh the order to check. Only the buyer sees the payment link.
6. Check the Stripe Dashboard and both order histories. Test payments display as simulated. Staff can cancel them to return stock. Only verified live payments can proceed to manual fulfillment on Stripe orders. Review the payment reference, any disputes and refunds in Stripe before completing the order. Completion starts any membership term.

### Sales tax

In Stripe, configure business location, registrations and an appropriate default product tax code before enabling [Stripe Tax for Checkout](https://docs.stripe.com/tax/checkout). This integration sends one combined line item per order, using the [account preset and exclusive tax behavior](https://docs.stripe.com/tax/products-prices-tax-codes-tax-behavior). Use it only when one tax classification suits the entire catalog and adding tax to the displayed subtotal is appropriate. Products requiring different treatment, inclusive pricing or shipping calculations need separate handling.

Stripe collects the billing address, calculates any applicable tax and shows the total before payment. CommunityEx accepts a completed calculation only when the original subtotal plus tax equals the verified total in the original currency, with no discounts or shipping charges. A zero tax calculation is possible. The optional country hint in the cart does not determine tax. Staff and the buyer see the subtotal, tax and paid amount. CommunityEx retains amounts, timestamps and payment references. It discards the incoming webhook body and billing address. Include Stripe and the payment records in your site privacy and retention review. Operators remain responsible for registration, reporting, filing and remittance arrangements.

### Recovery and limitations

Closing the store prevents new checkout preparations. Existing hosted links can still be paid. Keep the endpoint and secrets available while any sessions remain active. Resolve outstanding attempts before changing Stripe account, mode, tax settings or public URL.

* Returning from Stripe or closing the tab keeps the order open. An issued link has a one-hour lifetime. After a verified expiry, the buyer can prepare another attempt or staff can cancel. An attempt whose link was never issued can be retried with the same [idempotency key](https://docs.stripe.com/api/idempotent_requests) and released after expiry plus a five-minute grace period.
* A delayed or missing webhook keeps the order pending. Check [event delivery in Stripe](https://docs.stripe.com/events/manage-webhook-endpoints), compare the order and amounts, and retry the original event from Stripe. Duplicate confirmations do not repeat fulfillment. Never collect a second payment to clear a pending status.
* The integration supports one-time card Checkout only. There is no automated refund, dispute handling, chargeback tracking, partial payment, subscription billing or automatic delivery. Reconcile reversals directly in Stripe and handle the order and any benefits manually.
* Run `php StripeCheckoutTests.php` for synthetic transport and signature checks. An installed public root also enables loopback webhook and history checks. These tests never contact Stripe. Complete a sandbox checkout, expiry, webhook retry and tax review on the actual hosting setup before using live credentials.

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
