# Workflow templates

In the admin, open **Marketing → Automation → Templates**. The categories below follow the gallery.

A template asks up to three questions. Review the result in the editor, try it with
a sample record and turn it on when you are ready. New workflows start switched off.

- **Questions** are what the merchant answers. Some have an answer already.
- **Needs** are the packages that must be installed besides `mage-os/workflows` and
  `mage-os/workflows-actions-core`. The suite covers common store features. Some templates
  also need an optional pack or a connection. The gallery explains what is missing.
- The code in the second line is for `bin/magento workflow:template:install <code>`.

See [how to test the templates](../../dev/tests/shop/README.md) with matching and nonmatching
records, or [how to write a template](templates/README.md).

<!-- Written by dev/tools/template-catalog.php, don't edit below this line. -->

78 templates.

## Sell more

| Template | What it does | Starts | Questions | Needs |
|---|---|---|---|---|
| **Remind customers of their wish list**<br>`wishlist-reminder` | Newsletter subscribers get one reminder with up to 20 in-stock products and a link to the full wish list, unless they ordered since their last addition. | Added to Wish List | Time until the reminder | `workflows-catalog`<br>`workflows-customer`<br>`workflows-inventory`<br>`workflows-newsletter`<br>`workflows-sales`<br>`workflows-wishlist` |
| **Send a birthday coupon**<br>`birthday-coupon` | A week before their birthday, newsletter subscribers get an email with a coupon. It works for everybody who has entered a date of birth. | Customer Birthday Upcoming | Days before the birthday<br>Discount | `workflows-customer`<br>`workflows-newsletter`<br>`workflows-sales` |
| **Tell customers when a wish list product goes on sale**<br>`wishlist-sale` | When a product goes on sale, newsletter subscribers who have it on their wish list get an email. | Product Goes on Sale | - | `workflows-catalog`<br>`workflows-customer`<br>`workflows-inventory`<br>`workflows-newsletter`<br>`workflows-wishlist` |
| **Tell customers when they have enough points**<br>`enough-loyalty-points` | When a customer reaches the number of loyalty points you choose, they get an email that invites them to use them. | Loyalty Points Added | Number of points | `workflows-customer`<br>`workflows-loyalty` |
| **Welcome new newsletter subscribers**<br>`newsletter-welcome-coupon` | Everybody who subscribes to your newsletter gets a welcome email with a coupon. Whoever unsubscribes and comes back gets no second one. | Newsletter Subscription Changed | Discount | `workflows-newsletter`<br>`workflows-sales` |
| **Win back abandoned carts**<br>`abandoned-cart-recovery-coupon` | Remind newsletter subscribers about their cart. If they still haven't ordered a day later, send a coupon. One coupon per customer. | Cart Abandoned | Hours until the reminder<br>Smallest cart worth a reminder<br>Discount | `workflows-customer`<br>`workflows-newsletter`<br>`workflows-sales` |
| **Win back customers who stopped ordering**<br>`win-back-inactive-customers` | Every Monday, newsletter subscribers who have not ordered for half a year get a coupon. Each customer gets it only once. | Every Monday at 09:00 | Days since the last order<br>Discount | `workflows-customer`<br>`workflows-newsletter`<br>`workflows-sales`<br>`workflows-scheduler` |

## Get paid

| Template | What it does | Starts | Questions | Needs |
|---|---|---|---|---|
| **Cancel orders that were never paid**<br>`unpaid-order-cleanup-sweep` | Orders by bank transfer or check that are still unpaid after a week are canceled. The customer gets an email about it. | Every hour | Hours to wait for the payment | `workflows-sales`<br>`workflows-scheduler` |
| **Follow up on overdue invoices**<br>`overdue-invoice-follow-up` | When an invoice is still open some days after its date, the customer gets a payment reminder and your team an email. | Invoice Unpaid | Days after the date of the invoice<br>Who gets the email? | `workflows-sales` |
| **Remind customers before an invoice is due**<br>`b2b-net-terms-payment-reminder` | Customers who pay by invoice get a reminder a few days before the payment is due. Skipped if they have already paid. | Invoice Created | Time between the invoice and the reminder | `workflows-sales` |
| **Remind customers to pay**<br>`remind-unpaid-orders` | If an order by bank transfer or check is still unpaid after a few days, the customer gets a payment reminder. One reminder per order. | Every day at 10:00 | Days to wait for the payment | `workflows-sales`<br>`workflows-scheduler` |
| **Tell customers that their payment has arrived**<br>`confirm-bank-transfer` | When an order by bank transfer or check is paid, the customer gets a short email. Nobody has to ask whether the money has arrived. | Order Paid | - | `workflows-sales` |

## Stop risky orders

| Template | What it does | Starts | Questions | Needs |
|---|---|---|---|---|
| **Ask before large orders are processed**<br>`approve-large-orders` | Orders above your limit wait on hold until somebody says yes or no. A no cancels the order and tells the customer why. A reminder goes out every two days. | Order Created | Ask about orders above<br>Who decides? | `workflows-approvals`<br>`workflows-sales` |
| **Check large orders with your fraud service**<br>`high-value-order-fraud-hold` | Orders above the amount you choose are put on hold and sent to your fraud service. If nobody releases an order within four hours, you get a message. | Order Created | Check orders above<br>Address (URL) of your fraud service<br>Key for the signature | `workflows-sales` |
| **Check orders that ship to another country**<br>`check-different-countries` | If an order above the amount you choose ships to another country than the billing address, it is put on hold. Your team gets an email to check it. | Order Created | Hold orders above<br>Who gets the email? | `workflows-sales` |
| **Email your team about large orders**<br>`email-large-orders` | Get the order number, total and a link by email when an order exceeds your limit. The order stays in its current status. | Order Created | Send an alert for orders above<br>Who on your team gets the email? | `workflows-sales` |
| **Get an email about suspected fraud**<br>`suspected-fraud-alert` | As soon as an order gets the status "Suspected Fraud", your team gets an email with the details. | Order Suspected Fraud | Who gets the email? | `workflows-sales` |
| **Hold large orders**<br>`hold-large-orders` | Orders above the amount you choose are put on hold. Your team gets an email and releases them after a check. | Order Created | Hold orders above<br>Who gets the email? | `workflows-sales` |
| **Hold large orders from new customers**<br>`hold-large-first-orders` | If the first order of a customer is above the amount you choose, it is put on hold. Your team gets an email to check it. | Order Created | Hold orders above<br>Who gets the email? | `workflows-sales` |
| **Put orders on hold with a tag**<br>`hold-orders-by-tag` | Give an order the tag "Stop" and it goes on hold. In the order list this works for many orders at once. | Order Tag Added | Tag that puts an order on hold | `workflows-sales`<br>`workflows-tags` |
| **Spot many orders in a short time**<br>`many-orders-in-a-short-time` | If somebody places several orders within an hour, the newest one is put on hold and your team gets an email. | Order Created | Number of orders within an hour<br>Who gets the email? | `workflows-sales` |
| **Spot unusually large discounts**<br>`large-discount-alert` | Get an email when the discount of an order is larger than you expect. You find mistakes in your cart price rules early. | Order Created | Smallest discount you want to know about, in percent<br>Who gets the email? | `workflows-sales` |

## Ship on time

| Template | What it does | Starts | Questions | Needs |
|---|---|---|---|---|
| **Email the tracking number**<br>`email-tracking-number` | When you add a tracking number to a shipment, the customer gets an email with it. Useful if you ship first and add the number later. | Shipment Tracking Added | - | `workflows-sales` |
| **Find orders stuck in processing**<br>`order-stuck-in-processing-escalation` | Every morning, orders that stay in processing for too long get a comment and you get a message in the admin. Once per order. | Every day at 08:00 | Hours an order may stay in processing<br>Comment for your team | `workflows-sales`<br>`workflows-scheduler` |
| **Get a daily list of orders to ship**<br>`paid-orders-not-shipped` | At 8 am each weekday, get up to 1,000 fully paid orders still in processing with no shipment. The oldest appear first. | Every weekday at 08:00 | Days an order may wait<br>Who gets the email? | `workflows-sales`<br>`workflows-scheduler` |
| **Get one email a day with all new orders**<br>`new-orders-list` | Instead of an email for every order: every evening, your team gets one list with the orders of the day. | Every day at 18:00 | Who gets the email? | `workflows-sales`<br>`workflows-scheduler` |
| **Remind your team of orders on hold**<br>`orders-on-hold-reminder` | Every weekday morning, your team gets a list of orders that have been on hold for more than a day. | Every weekday at 08:00 | Who gets the email? | `workflows-sales`<br>`workflows-scheduler` |
| **Tag large orders**<br>`tag-large-orders` | Orders from a certain amount on get the tag "Large order", so your team spots them in the order list. | Order Created | Smallest total of a large order | `workflows-sales`<br>`workflows-tags` |
| **Tag orders from wholesale customers**<br>`tag-wholesale-orders` | When a customer from your wholesale group places an order, the order gets the tag "Wholesale". | Order Created | Wholesale customer group | `workflows-sales`<br>`workflows-tags` |
| **Tag orders with certain products**<br>`tag-orders-with-certain-products` | Orders with one of the products you choose get a tag, for example for fragile goods or gifts. | Order Created | SKUs of the products<br>Tag for the order | `workflows-catalog`<br>`workflows-sales`<br>`workflows-tags` |

## Look after customers

| Template | What it does | Starts | Questions | Needs |
|---|---|---|---|---|
| **Check in after a refund**<br>`refund-follow-up` | A few days after a refund, the customer gets an email with the amount. They can tell you what went wrong. | Credit Memo Created | Time between the refund and the email | `workflows-sales` |
| **Get a Slack message about large orders**<br>`slack-large-orders` | When somebody places a large order, your team gets a message on Slack. | Order Created | Smallest order you want to know about<br>Slack channel | `workflows-sales`<br>`workflows-slack` |
| **Get a message when a VIP customer orders**<br>`vip-order-notification` | When a customer from your VIP group places an order, you get a message in the admin and the order gets a comment. | Order Created | VIP customer group | `workflows-sales` |
| **Get an email about new business customers**<br>`new-business-customer-alert` | When somebody registers with a VAT number, your team gets an email. You can then put them into the right customer group. | Customer Created | Who gets the email? | `workflows-customer` |
| **Invite guests to create an account**<br>`guest-order-registration-invite` | A few days after their last guest order, customers get an invitation to create an account. Skipped if they already have one. | Order Created | Time between the last order and the invitation | `workflows-sales` |
| **Mark orders from VIP customers**<br>`mark-vip-orders` | When a customer with the tag "VIP" places an order, the order gets the tag too and you get a message in the admin. | Order Created | - | `workflows-customer`<br>`workflows-sales`<br>`workflows-tags` |
| **Move loyal customers to a VIP group**<br>`vip-auto-group-assignment` | Every morning, customers who have spent enough move to your VIP group. They get a thank-you email. | Every day at 08:00 | Money spent to become a VIP<br>VIP customer group<br>Only customers from this group | `workflows-customer`<br>`workflows-sales`<br>`workflows-scheduler` |
| **Tag new customers for a while**<br>`tag-new-customers` | A new account gets the tag "New customer". After 30 days, or the time you choose, it is removed again. | Customer Created | How long is a customer new? | `workflows-customer`<br>`workflows-tags` |
| **Tag repeat buyers**<br>`tag-repeat-buyers` | From the second order on, a customer gets the tag "Repeat buyer". You can filter your customer list by it. | Order Created | Number of orders | `workflows-customer`<br>`workflows-sales`<br>`workflows-tags` |
| **Tag your best customers**<br>`tag-best-customers` | Customers whose orders add up to a certain amount get the tag "VIP". | Order Created | Total of all orders that makes a customer a VIP | `workflows-customer`<br>`workflows-sales`<br>`workflows-tags` |
| **Thank customers for large orders with a gift card**<br>`gift-card-for-large-orders` | Some time after a large order was paid, the customer gets a gift card by email. Refunded orders get none. | Order Paid | Smallest order worth a gift card<br>Amount of the gift card<br>Time between the payment and the gift card | `workflows-gift-card`<br>`workflows-sales` |
| **Thank customers for their fifth order**<br>`loyal-customer-thank-you` | Thank newsletter subscribers for their fifth order with a coupon for the next one. Everybody gets it only once. | Order Created | Which order to celebrate<br>Discount | `workflows-customer`<br>`workflows-newsletter`<br>`workflows-sales` |
| **Welcome new customers**<br>`new-customer-welcome-series` | Welcome new customers who subscribe to your newsletter. Send a coupon a few days later if they still subscribe and haven't ordered. | Customer Created | Time until the coupon<br>Discount | `workflows-customer`<br>`workflows-newsletter`<br>`workflows-sales` |

## Handle reviews

| Template | What it does | Starts | Questions | Needs |
|---|---|---|---|---|
| **Answer bad reviews quickly**<br>`bad-review-email` | When somebody writes a bad review, your team gets an email with the text and the address of the customer. | Product Review Submitted | Maximum stars for a bad review<br>Who gets the email? | `workflows-catalog`<br>`workflows-review` |
| **Ask for a review after delivery**<br>`post-purchase-review-request` | A week after an order was shipped, the customer gets a friendly email asking for a review. Skipped if the order was refunded. | Order Shipped | Time between shipping and the email<br>Subject of the email | `workflows-sales` |
| **Flag angry reviews**<br>`ai-flag-angry-reviews` | AI reads every new review. When a customer is angry or has a serious problem, you see a message in the admin. | Product Review Submitted | - | `workflows-ai`<br>`workflows-catalog`<br>`workflows-review` |
| **Publish good reviews automatically**<br>`publish-good-reviews` | Reviews with four or five stars from customers with an account appear in your shop right away. You check all others yourself. | Product Review Submitted | Minimum stars for a good review | `workflows-catalog`<br>`workflows-review` |
| **Thank customers for good reviews**<br>`product-review-triage` | When you approve a good review, the customer gets an email with a coupon as a thank-you. Everybody gets it only once. | Review Status Changed | Minimum stars for a good review<br>Discount | `workflows-catalog`<br>`workflows-review`<br>`workflows-sales` |

## Manage stock

| Template | What it does | Starts | Questions | Needs |
|---|---|---|---|---|
| **Get a Slack message when a product sells out**<br>`slack-sold-out-products` | When customers can no longer buy a product, your team gets a message on Slack. | Product Out of Stock | Slack channel | `workflows-catalog`<br>`workflows-inventory`<br>`workflows-slack` |
| **Get a weekly reorder list**<br>`weekly-reorder-list` | Every Monday morning, you get a list of the products that are running low, the lowest stock first. | Every Monday at 08:00 | List products with this quantity or less<br>Who gets the email? | `workflows-catalog`<br>`workflows-scheduler` |
| **Get an email when stock runs low**<br>`low-stock-email` | When only a few pieces of a product are left, your team gets an email. You choose the number. | Stock Is Running Low | Pieces left<br>Who gets the email? | `workflows-inventory` |
| **Remove sold-out products from a category**<br>`sold-out-products-category` | When a product sells out, it leaves the category you choose, such as "Bestsellers". Once it is back in stock, it returns. | Product Out of Stock | Category | `workflows-catalog`<br>`workflows-inventory` |
| **Reorder from your supplier automatically**<br>`stock-threshold-supplier-webhook` | When only a few pieces of a product are left, your supplier's system gets a message. You choose the number. | Stock Is Running Low | Pieces left<br>Address (URL) of your supplier's system<br>Key for the signature | `workflows-inventory` |

## Keep products in order

| Template | What it does | Starts | Questions | Needs |
|---|---|---|---|---|
| **Catch price mistakes early**<br>`price-change-check` | Get an email when the price of a product changes more than you expect. A typo or a wrong import is found before customers see it. | Product Price Changed | Smallest change you want to know about, in percent<br>Who gets the email? | `workflows-catalog` |
| **Don't sell products without an image or price**<br>`unfinished-products-offline` | When a product is saved without an image or a price, it is disabled again and you get a message. Enable it once it is complete. | Product Updated | - | `workflows-catalog` |
| **Find unfinished products**<br>`incomplete-products-list` | Every Monday morning, you get a list of products in your shop without an image, a description or a price. | Every Monday at 08:00 | Who gets the email? | `workflows-catalog`<br>`workflows-scheduler` |
| **Know which sales are about to end**<br>`sales-ending-soon` | Every morning, you get a list of special prices and cart price rules that end in the next few days. | Every day at 08:00 | How many days ahead?<br>Who gets the email? | `workflows-catalog`<br>`workflows-sales`<br>`workflows-scheduler` |
| **Let AI write short descriptions for new products**<br>`ai-short-descriptions` | When you create a product that is still disabled and has no short description, AI writes one. Check the text before you enable the product. | Product Created | - | `workflows-ai`<br>`workflows-catalog` |
| **Remove expired special prices**<br>`remove-expired-sale-prices` | Every night, special prices whose last day has passed are removed. Your products stay tidy and nobody reactivates an old price by mistake. | Every day at 02:00 | - | `workflows-catalog`<br>`workflows-scheduler` |

## See your numbers

| Template | What it does | Starts | Questions | Needs |
|---|---|---|---|---|
| **Get a weekly sales report by email**<br>`weekly-sales-report` | Every Monday, see what changed in sales and refunds from one week to the next, how many customers joined and how many orders still need a first shipment. | Every Monday at 07:00 | Who gets the email? | `workflows-customer`<br>`workflows-sales`<br>`workflows-scheduler` |
| **Get yesterday's sales on Slack**<br>`slack-daily-sales` | Every morning, your team sees on Slack how many orders came in yesterday and what they were worth. | Every day at 08:00 | Slack channel | `workflows-sales`<br>`workflows-scheduler`<br>`workflows-slack` |
| **Get your daily sales by email**<br>`daily-sales-report` | Every morning, you get yesterday's number of orders and revenue, and the five largest orders. | Every day at 07:00 | Who gets the email? | `workflows-sales`<br>`workflows-scheduler` |
| **Keep a list of your orders in Google Sheets**<br>`google-sheet-orders` | Every new order becomes a row in your sheet, with date, country, total and coupon code. | Order Created | Google Sheet | `workflows-google-sheets`<br>`workflows-sales` |
| **Keep a list of your refunds in Google Sheets**<br>`google-sheet-refunds` | Every refund becomes a row in your sheet, for example for your bookkeeping. | Credit Memo Created | Google Sheet | `workflows-google-sheets`<br>`workflows-sales` |

## Keep the shop tidy

| Template | What it does | Starts | Questions | Needs |
|---|---|---|---|---|
| **Delete accounts that were never used**<br>`delete-unused-accounts` | Every Monday, customer accounts without an order are deleted for good once they are old enough. Newsletter subscribers keep theirs. | Every Monday at 04:00 | Age of the account in days | `workflows-customer`<br>`workflows-newsletter`<br>`workflows-sales`<br>`workflows-scheduler` |
| **Get an email when a page changes**<br>`page-change-alert` | When somebody changes a CMS page, you get an email. You notice changes to your legal texts or home page right away. | CMS Page Updated | Who gets the email? | `workflows-cms` |
| **Get an email when a workflow fails**<br>`workflow-error-alert` | When a workflow stops with an error, you get an email with the reason and a link to the run. | Workflow Failed | Who gets the email? | - |
| **Redirect visitors of deleted products**<br>`redirect-deleted-products` | When you delete a product, its old address leads to a page you choose. Visitors and search engines see no error page. | Product Deleted | Where should visitors go instead? | `workflows-catalog`<br>`workflows-url-rewrite` |
| **Remove an order tag after a few days**<br>`remove-order-tag-later` | A tag such as "Call back" disappears from the order by itself, so your team only sees current ones. | Order Tag Added | Which tag?<br>How long does the tag stay? | `workflows-sales`<br>`workflows-tags` |
| **Remove personal data on request**<br>`gdpr-anonymize-on-request` | Start it from the customer list. The customer gets a confirmation, then name, addresses and other personal data are removed for good. | By hand, from the list of records | - | `workflows-customer` |
| **Take empty categories out of the menu**<br>`empty-categories-menu` | Every night, categories without products disappear from the menu of your shop. You get a message with their names. | Every day at 03:00 | - | `workflows-catalog`<br>`workflows-scheduler` |

## Handle returns

| Template | What it does | Starts | Questions | Needs |
|---|---|---|---|---|
| **Approve returns automatically**<br>`approve-returns-by-reason` | When an item arrives broken or wrong, the return is approved right away. The customer doesn't have to wait for your team. | Return Requested | Which reason is always fine? | `workflows-rma`<br>`workflows-sales` |
| **Know when to refund a return**<br>`returned-items-arrived` | When returned items have arrived, your team gets an email with the items and the order. The customer gets the money back sooner. | Return Processed | Who gets the email? | `workflows-rma` |
| **Remind your team of open returns**<br>`open-returns-reminder` | Every weekday morning, your team gets a list of returns that nobody has looked at yet. No customer waits too long. | Every weekday at 08:00 | Days without an answer<br>Who gets the email? | `workflows-rma`<br>`workflows-scheduler` |
| **Spot customers who return a lot**<br>`customers-who-return-a-lot` | When a customer asks for many returns within six months, your team gets an email with a list of these returns. | Return Requested | How many returns are too many?<br>Who gets the email? | `workflows-rma`<br>`workflows-sales` |

## Sell to companies

| Template | What it does | Starts | Questions | Needs |
|---|---|---|---|---|
| **Don't keep new companies waiting**<br>`companies-waiting-for-approval` | Every weekday morning, your team gets a list of companies that still wait for your approval. | Every weekday at 08:00 | Days without an answer<br>Who gets the email? | `workflows-b2b`<br>`workflows-scheduler` |
| **Get an email about new companies**<br>`new-company-alert` | When a new company is added to your shop, your team gets an email and can check and approve it. | Company Created | Who gets the email? | `workflows-b2b` |
| **Invite companies once they are approved**<br>`invite-approved-companies` | As soon as you approve a company, its contact gets an email with a link to join it. | Company Status Changed | - | `workflows-b2b` |
