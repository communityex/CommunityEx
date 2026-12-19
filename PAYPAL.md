# PayPal for one-time orders

Administrators can offer PayPal on eligible [store orders](COMMERCE.md). CommunityEx uses [Orders v2](https://developer.paypal.com/api/orders/v2) with one merchant, one purchase unit and one final capture. The operator decides whether the fixed, tax-inclusive price is appropriate. The integration supports USD, GBP and EUR from 0.01 to 999,999.99, subject to provider limits. Shipping, recurring plans and automatic tax calculations are unavailable through this payment method. Enabling exclusive Stripe Tax prevents new PayPal approvals and charges.

## Configure a private sandbox

1. Use a private HTTPS installation with PHP cURL, current CA certificates and an accurate clock. Create a dedicated REST app and separate [sandbox merchant and buyer accounts](https://developer.paypal.com/sandbox-testing/accounts). Enable merchant checkout and webhook verification for the app.
2. [Register a webhook](https://developer.paypal.com/api/rest/webhooks/rest/) at the forum root with `?p=paypal-webhook`, for example `https://forum.example.org/community/?p=paypal-webhook`. Allow HTTPS POST requests without login, redirects or changes to the request body and PayPal signature headers. Keep the endpoint ID. Configure these [events](https://developer.paypal.com/api/rest/webhooks/event-names/).

| Group | Event names |
| --- | --- |
| Capture | `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.PENDING`, `PAYMENT.CAPTURE.DECLINED` |
| Reversal | `PAYMENT.CAPTURE.REFUNDED`, `PAYMENT.CAPTURE.REVERSED` |
| Dispute | `CUSTOMER.DISPUTE.CREATED`, `CUSTOMER.DISPUTE.UPDATED`, `CUSTOMER.DISPUTE.RESOLVED` |

3. Supply these variables to the web PHP process and reload it. Use one environment and app for all values. Keep credentials in a server secret store. Exclude credentials, access tokens, approval links, query strings and payment payloads from source control, browser scripts, logs and analytics. The server obtains an [OAuth access token](https://developer.paypal.com/api/rest/authentication/) for each action.

| Variable | Value |
| --- | --- |
| `CX_PAYPAL_MODE` | `sandbox` for rehearsal or `live` for real payments. Leave unset to disable PayPal. |
| `CX_PAYPAL_CLIENT` | REST app client ID |
| `CX_PAYPAL_SECRET` | Corresponding client secret |
| `CX_PAYPAL_MERCHANT` | The receiving account's 13-character merchant ID |
| `CX_PAYPAL_WEBHOOK` | Webhook ID for this endpoint on the same app |
| `CX_PAYPAL_BASE` | Fixed HTTPS forum root such as `https://forum.example.org/community/`, including any subfolder and without credentials, port, query or fragment |

## Verify the buyer and staff flows

1. Run `php PayPalTests.php` for synthetic, offline checks. Complete a separate rehearsal with actual sandbox accounts. The PayPal webhook simulator cannot test [postback signature verification](https://developer.paypal.com/api/webhooks/v1/verify-webhook-signature-post).
2. Submit an order as a member. Confirm it for PayPal as an administrator. Open **My orders** as the buyer, continue to PayPal and approve with the sandbox buyer. Returning to the forum leaves payment pending until the buyer explicitly submits the payment form. Closing the tab or following a return link never initiates a charge.
3. Check the merchant, currency, amount and capture ID in both systems. The server [reads the order](https://developer.paypal.com/api/orders/v2/orders-get) before requesting [capture](https://developer.paypal.com/api/orders/v2/orders-capture) and checks the final payment before recording it. Only a completed live payment can proceed to manual fulfillment. Staff can cancel simulated orders to release stock.
4. Rehearse cancellation, checkout expiry, delayed delivery, retries and refunds. Resolve open attempts before changing modes, tax settings or accounts. Configure separate live credentials and webhook settings only after verifying your own hosted setup. Never copy sandbox payment records into a live installation.

## Recover and reconcile

* A local approval window lasts one hour. An unused approval may be replaced or cancelled after an additional five minutes. For a lost response, refresh the original order. Retries use the [same request identifier](https://developer.paypal.com/api/rest/idempotency/) for that operation.
* Capturing and pending payments keep stock reserved. Check the original payment in the merchant dashboard before taking action. Once an attempt expires, status checks can still reconcile a completed payment. Resolve uncertain captures with the provider. Do not collect a second payment.
* Verified refund, reversal and dispute events linked to the capture flag the payment for staff review. A later event cannot automatically clear review. Check the provider dashboard before delivery and reconcile unlinked or missing events manually. Refunds, dispute responses and any changes to benefits, delivery and inventory require staff action. Review payment identifiers, event records and timestamps under your retention policy.
