# Store, payments and memberships

The optional store starts closed. Administrators can prepare a catalog privately using **Commerce settings → Products**. Only signed-in members can submit an order. Manual payment is the default. Operators can offer one-time payments through [Stripe Checkout](#optional-stripe-checkout) or [PayPal](PAYPAL.md). Configure [recurring Stripe plans](#recurring-subscriptions) and [donations](DONATIONS.md) separately. Staff handle delivery. Keep card details, addresses and billing information out of forum posts and messages.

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
| Confirmed | For manual orders, staff can fulfill or cancel. For Stripe orders, wait for signed confirmation. For PayPal, confirm that the payment was captured. Verify settlement before delivery. |
| Completed | The order remains in history. Any membership term starts at completion. |
| Declined or cancelled | Reserved units return to stock once. |

Review outstanding requests regularly. Pending orders keep their stock reserved until staff or the requester resolve them. CommunityEx sends no order receipts. Staff manage delivery, taxes, refunds and other arrangements separately. Provider receipt settings are independent.

## PayPal for one-time orders

Follow the [PayPal setup guide](PAYPAL.md) to configure the sandbox merchant, credentials and webhook. Confirm an eligible order for PayPal. The member approves the order with PayPal and explicitly confirms payment in CommunityEx. A return link alone cannot collect payment. Review the capture and any disputes before fulfillment. Enabling exclusive Stripe Tax prevents new PayPal approvals and charges.

## Donation campaigns

Choose dedicated contribution products under **Donate settings** and publish a [Donate page](DONATIONS.md). Offer recurring support through explicitly selected Stripe plans. The campaign goal counts completed one-time contributions. Recurring payments and imported donation history stay outside the goal.

## Optional Stripe Checkout

1. Use a private rehearsal installation with HTTPS, PHP cURL, current CA certificates and an accurate server clock. Restrict access to operator environment variables. Use a Stripe sandbox first. Keep secret values out of the database, logs, source code and browser.
2. In Stripe Workbench create an HTTPS [webhook endpoint](https://docs.stripe.com/webhooks) at `https://forum.example.org/community/?p=stripe-webhook`. Substitute the actual site root, including any subfolder. Choose snapshot events for this account, select `checkout.session.completed` and `checkout.session.expired` for orders, and add the [subscription events](#subscription-events) if offering recurring plans. Use API version `2026-12-16.endive` to match the [versioned requests](https://docs.stripe.com/api/versioning). Allow signed POST requests to reach this exact route without redirects, HTTP login or body transformations. Connect accounts and thin events are unsupported.
3. Supply the following environment variables to the web PHP process and reload it. Use the same Stripe account and mode for both secrets. A restricted API key needs permission to create and read Checkout Sessions.

| Variable | Value |
| --- | --- |
| `CX_STRIPE_MODE` | Leave unset to disable Stripe. Use `test` for rehearsals. Only `live` with live credentials can process real money. |
| `CX_STRIPE_SECRET` | Server-side secret or restricted API key for the selected mode. |
| `CX_STRIPE_WEBHOOK` | Signing secret for this endpoint, starting with `whsec_`. |
| `CX_STRIPE_BASE` | Fixed HTTPS forum root such as `https://forum.example.org/community/` without credentials, port, query or fragment. |
| `CX_STRIPE_TAX` | Leave unset or use `off` to collect the order amount alone. Use `exclusive` only after configuring Stripe Tax. |
| `CX_STRIPE_BILLING` | Set to `1` to enable subscription checkout and the customer portal. Leave unset for one-time payments only. |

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
* One-time orders support a single card payment. Reconcile refunds, disputes and chargebacks directly in Stripe and handle the order and any benefits manually.
* Run `php StripeCheckoutTests.php` for synthetic transport and signature checks. An installed public root also enables loopback webhook and history checks. These tests never contact Stripe. Complete a sandbox checkout, expiry, webhook retry and tax review on the actual hosting setup before using live credentials.

Fixed-term memberships expire automatically after the recorded number of 24-hour days. An administrator can end an active term early under **Orders → Memberships**. Ordering the same membership again requires the previous term to end. A membership records a term for staff-managed benefits. It never changes permissions, roles, groups or access to paid downloads.

## Recurring subscriptions

**Commerce → Products → All products** lists recurring offers alongside one-time items and fixed-term memberships. Choose **Recurring plans** to narrow the list, or **Catalog imports** to find imported offers. Selecting a recurring donation opens its plan editor under **Manage plans**. A plan can appear here while checkout is disabled. Listing a plan does not enroll anyone or restart existing charges.

1. Complete the Stripe setup above in **test** mode. Use a dedicated Stripe account or sandbox for the installation. Add all events below to the same endpoint. Set `CX_STRIPE_BILLING=1` in the server environment. Follow [Stripe's key guidance](https://docs.stripe.com/keys-best-practices). A restricted key needs customer and Checkout creation and retrieval, portal session creation, and read access to subscriptions, invoices, payment intents and charges. Verify permissions for inline pricing and tax in the sandbox.
2. In Stripe, [configure the default customer portal](https://docs.stripe.com/customer-management/configure-portal) for invoice history, payment method changes and cancellation at the end of the billing period. Disable plan switches, quantity changes, discounts and retention offers. Use Stripe's standard `checkout.stripe.com` and `billing.stripe.com` domains. Treat hosted session links as private and exclude them from logs and analytics.
3. In **Store → Subscriptions → Manage plans**, create a plan with a name, price, currency and interval. Explain the benefits, renewal terms, taxes and cancellation policy to buyers. Activate the plan, enable new subscriptions and open the store. Members choose a plan under **Store → Subscriptions** and complete payment on Stripe.
4. Verify the customer, invoice, charge, renewal date and local status in the sandbox. Test a failed payment, recovery, duplicate delivery, cancellation, refund and expiry. Run `php StripeBillingTests.php` and `php StripeBillingEventTests.php` for offline checks. These simulate Stripe. Repeat the portal, endpoint and key setup for live mode only after verifying the hosted integration.

Each checkout creates an [inline recurring price](https://docs.stripe.com/api/checkout/sessions/create) from the accepted plan. The one-time currency and amount limits apply. Intervals are 1–36 days, weeks or months, or 1–3 years. Only one ongoing subscription per member, plan and mode is allowed. Price changes apply to future checkouts. Stripe collects a single recurring card payment per period. Trials, coupons, credits, manual settlement, proration, split payments and multiple line items are unsupported. With exclusive tax enabled Stripe collects and updates the billing address. Review existing customer addresses and the default tax code before selling.

### Subscription events

Select all 15 [event types](https://docs.stripe.com/api/events/types) below for the installation's account.

| Resource | Events |
| --- | --- |
| Checkout | `checkout.session.completed`, `checkout.session.expired` |
| Subscription | `customer.subscription.created`, `customer.subscription.updated`, `customer.subscription.deleted`, `customer.subscription.paused`, `customer.subscription.resumed` |
| Invoice | `invoice.paid`, `invoice.payment_failed`, `invoice.payment_action_required`, `invoice.voided`, `invoice.marked_uncollectible` |
| Charge | `charge.refunded`, `charge.dispute.created`, `charge.dispute.closed` |

After a signed delivery, CommunityEx checks the current Stripe records against the original customer, plan, currency, amount and tax. Only a verified, fully captured payment on an active subscription can extend the paid period. Returning to the forum grants nothing. Compare the latest Stripe invoice and subscription with the local record before providing benefits. [Investigate failed deliveries](https://docs.stripe.com/billing/subscriptions/webhooks) and resend the original event after correcting configuration errors.

### Cancellation and recovery

* Members manage their own subscription through the portal. A scheduled cancellation retains the verified term until it ends. **Closing the store or disabling new subscriptions leaves Stripe renewals running.** Keep the operator flag, credentials and endpoint active for existing members. Removing the flag cuts off portal access. Confirm [cancellations in Stripe](https://docs.stripe.com/billing/subscriptions/cancel) before closing accounts or decommissioning a site.
* A partial or full refund or dispute on the current charge places the subscription under review and clears its local paid term. This does not cancel future charges. Review the case in Stripe. Closing a dispute does not automatically restore access. Resolve and cancel the affected subscription before starting a replacement.
* Retry a lost response using the same account and plan. Hosted checkouts expire after one hour and require verified expiry before replacement. A start without an issued link can be replaced after expiry plus five minutes. If customer creation remains unresolved for 23 hours, automatic retries stop to avoid [duplicate customers](https://docs.stripe.com/api/idempotent_requests). Reconcile in Stripe using the stored `cx_customer` metadata reference. Never assign a customer by email or edit the `cx_customer` or `cx_subscription` metadata to force a match.

## Private catalog transfer

Use a disposable rehearsal installation with a database backup and a local SQL or gzip dump outside the web root.

```sh
php console.php commerce-import 4 /private/backup.sql.gz
php console.php commerce-import 4 /private/backup.sql.gz --apply
```

For version 5 select `5`. If the tables have a prefix, supply it after the filename and before any flags. Preview rolls back. Compare the totals with the source before applying. One catalog transfer is supported per destination. Restore the backup to retry with a different source.

The default [Invision Commerce import](COMMERCE-IMPORT.md) creates hidden one-time product drafts with blank live prices and zero membership days. Review each description, currency, stock level, category and audience before publishing. The editor shows supported source price references separately. Unrecognized stock values start at zero.

For private customer, invoice, transaction, purchase and donation history, add `--history` before `--apply`. Preview first using the same flag without `--apply`. Review **Commerce → Imported history** and investigate missing links and refunds. The archive can include settled payment totals. It excludes recurring subscriptions, billing agreements, payment methods, API keys and paid entitlements. Restrict access to the archive and include it in privacy reviews.

Run `php CommerceTests.php` to exercise the synthetic catalog imports, carts, manual orders, inventory and membership checks in a disposable loopback installation. Run `php CommerceImportTests.php` and `php CommerceHistoryTests.php` for archive projection, customer matching and administrator access checks.
