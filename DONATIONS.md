# Donate page

The Donate page offers suggested one-time contributions through ordinary [store orders](COMMERCE.md). It starts disabled. The operator chooses dedicated contribution products, optional recurring plans, a currency and a one-time campaign goal. Visitors see the offers available to their audience.

## Set up a campaign

1. Open **Store → Manage store → Products**. Create a dedicated product for each suggested amount, for example USD 5.00 and USD 25.00. Use a positive price, a membership term of zero days and the same currency for all suggestions. Leave the stock blank for unlimited availability. Describe how funds will be used and any benefits or refund terms.
2. Publish the products to **Everyone** or **Members** as appropriate. In **Donate settings** at `?p=commerce-donations`, enter a title and introduction. Choose the currency and up to 24 products and plans in total. A blank or zero goal hides the total. A positive goal publishes the aggregate amount from completed one-time contributions, including member purchases. The page omits donor names and individual payments.
3. Enable the page, save and open the store. Preview `?p=donate` signed out and as a member. Members-only stores require sign-in. Visitors with no eligible offers cannot see the campaign. Sold-out products cannot be added to the cart.

Keep dedicated contribution products separate from regular goods. Their purchases count whether added from the Donate page or the catalog. Editing a product pauses its listing and new contribution attribution until an administrator reselects the current version. Turning off the Donate page leaves the catalog intact. Hide the individual products to stop offering them in the store.

## Optional recurring support

To offer annual support, create an active [Stripe subscription plan](COMMERCE.md#recurring-subscriptions) that renews every year. Select it explicitly in **Donate settings**. Plans appear separately with their renewal amount and frequency only while enrollment and Stripe Billing are enabled. Editing the plan requires renewed selection. Members follow **Review subscription**, review the plan and give separate consent before continuing to Stripe. Changing the Donate page leaves existing renewals intact.

Recurring invoices are excluded from the one-time goal. Leave the goal blank if listing only subscription plans.

## Settlement and reporting

Members can adjust quantities in their cart. The server checks inventory, access, product revisions and prices when the order is submitted. Staff can confirm an order for manual settlement or, when configured and eligible, [Stripe Checkout](COMMERCE.md#optional-stripe-checkout) or [PayPal](PAYPAL.md). Adding a contribution never triggers a charge or recurring subscription.

Confirm that funds have settled before completing an order. Only completed orders count. The progress total includes the contribution lines at their submitted prices and quantities, excluding unrelated items, added taxes and test payments. It shows gross contributions before provider fees. A PayPal payment marked for review is excluded. Reconcile records with the provider separately, especially for manual or Stripe refunds and disputes. The progress display cannot issue a tax receipt or determine deductibility.

Changing the goal preserves the current total. Select **Start a new campaign** to start from zero or change currencies after receiving orders. Each contribution stays with the campaign active at order submission even if fulfilled later. Earlier records remain in order history. Historical imports do not supply a starting balance.

Run `php DonationTests.php` for guest, member and administrator checks on a disposable local store. Provider settlement tests use synthetic records and make no external requests.
