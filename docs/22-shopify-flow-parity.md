# Shopify Flow comparison

Use these tables to translate a merchant’s goal into Mage-OS terms. A **match** names a comparable
business operation in a standard or optional package. **Partial** means the record, timing or behavior
differs in a way that can change the outcome. **None** means the packages here have no direct counterpart.
Check the [package requirements](../README.md#packages) and [limits](18-limitations.md) before choosing a workflow.

The index covers the [triggers](https://help.shopify.com/en/manual/shopify-flow/reference/triggers) and [actions](https://help.shopify.com/en/manual/shopify-flow/reference/actions) listed by Shopify on
26 December 2026. The action total includes three additional connector operations for
[Google Sheets](https://help.shopify.com/en/manual/shopify-flow/reference/connectors/add-row-to-spreadsheet), [text generation](https://help.shopify.com/en/manual/shopify-flow/reference/connectors/generate-text)
and [Slack](https://help.shopify.com/en/manual/shopify-flow/reference/connectors/send-slack-message). Several rows can map to the same Mage-OS operation.
These counts describe examples a merchant can look up. They do not measure feature equivalence or test coverage.

| Type | Listed | Match | Partial | None |
|---|---:|---:|---:|---:|
| Triggers | 84 | 49 | 8 | 27 |
| Actions including connectors | 115 | 69 | 19 | 27 |

## Triggers

| Trigger in Shopify Flow | Coverage | In Mage-OS |
|---|---|---|
| Automatic discount created | Match | Cart Price Rule Created |
| Collection created | Match | Category Created |
| Collection deleted | Match | Category Deleted |
| Customer abandons checkout | Match | Cart Abandoned |
| Customer account disabled | Match | Customer Account Locked |
| Customer account enabled | Match | Customer Account Confirmed |
| Customer created | Match | Customer Created |
| Customer deleted | Match | Customer Deleted, without personal data |
| Customer joined segment | Match | [Customer Joined Segment](05-triggers.md#customer-segment-changes) checks saved criteria about every five minutes. The first check records existing members silently. |
| Customer payment method created | Match | Saved Payment Method Added |
| Customer payment method revoked | Match | Saved Payment Method Removed |
| Customer payment method updated | Match | Saved Payment Method Changed |
| Customer subscribed to email marketing | Match | Newsletter Subscription Changed |
| Discount code created | Match | Coupon Created |
| Fulfillment created | Match | Shipment Created |
| Fulfillment order holds released | Partial | Order Unheld applies to the whole order. |
| Fulfillment order line items prepared for pickup | Match | Order Ready for Pickup (`workflows-msi`) |
| Fulfillment order placed on hold | Partial | Order Held applies to the whole order. |
| Fulfillment order ready to fulfill | Partial | Use Order Status Changed and check the new status. |
| Inventory item created | Match | Product Assigned to Source (`workflows-msi`) |
| Inventory item deleted | Match | Product Unassigned from Source (`workflows-msi`) |
| Metaobject entry created | Partial | CMS Page Created and CMS Block Created cover content records. |
| Order canceled | Match | Order Canceled |
| Order created | Match | Order Created |
| Order deleted | Match | [Order Deleted](05-triggers.md#order-deletion) provides the internal ID after an extension deletes the order through Magento. |
| Order fulfilled | Match | Order Shipped |
| Order paid | Match | Order Paid |
| Order risk analyzed | Partial | Order Suspected Fraud covers the flagged outcome. |
| Order transaction created | Match | Payment Transaction Recorded |
| Payment schedule is due | Partial | Invoice Unpaid covers outstanding payments. |
| Product created | Match | Product Created |
| Product deleted | Match | Product Deleted |
| Product status updated | Match | Product Enabled/Disabled |
| Product updated | Match | Product Updated |
| Product variant added | Match | Product Variant Added |
| Product variant back in stock | Match | Product Back in Stock |
| Product variant deleted | Match | Product Variant Removed |
| Product variant inventory quantity changed | Match | Stock Quantity Changed |
| Product variant out of stock | Match | Product Out of Stock |
| Refund created | Match | Credit Memo Created |
| Return approved | Match | Return Approved (`workflows-rma`) |
| Return canceled | Match | Return Canceled (`workflows-rma`) |
| Return closed | Match | Return Closed (`workflows-rma`) |
| Return declined | Match | Return Declined (`workflows-rma`) |
| Return processed | Match | Return Processed (`workflows-rma`) |
| Return reopened | Match | Return Reopened (`workflows-rma`) |
| Return requested | Match | Return Requested (`workflows-rma`) |
| Scheduled time | Match | a schedule in plain rules or a cron expression |
| Tender transaction created | Match | Payment Transaction Recorded |
| Workflow error occurred | Match | Workflow Failed |
| Fulfillment event created | Partial | Shipment Tracking Added covers a new tracking number. Delivery scans stay with the carrier. |
| Customer tags added | Match | Customer Tag Added |
| Customer tags removed | Match | Customer Tag Removed |
| Company contact assigned permission | Match | Company Member Role Changed (`workflows-b2b`) |
| Company contact created | Match | Company Member Added (`workflows-b2b`) |
| Company created | Match | Company Created (`workflows-b2b`) |
| Company location created | Partial | Company Address Added covers addresses in `workflows-b2b`. |
| Customer left online store without making a purchase | None | needs storefront visitor tracking |
| Dispute created | None | disputes live at the payment provider |
| Draft order created | None | no draft orders |
| Draft order deleted | None | no draft orders |
| Fulfillment order cancelled | None | shipments cannot be cancelled |
| Fulfillment order fulfillment cancellation request accepted | None | no fulfillment-service requests |
| Fulfillment order fulfillment cancellation request rejected | None | no fulfillment-service requests |
| Fulfillment order fulfillment cancellation request submitted | None | no fulfillment-service requests |
| Fulfillment order fulfillment request accepted | None | no fulfillment-service requests |
| Fulfillment order fulfillment request rejected | None | no fulfillment-service requests |
| Fulfillment order fulfillment request submitted | None | no fulfillment-service requests |
| Fulfillment order fulfillment service failed to complete fulfillment | None | no fulfillment-service requests |
| Fulfillment order line items prepared for local delivery | None | no local delivery |
| Fulfillment order merged | None | no fulfillment orders |
| Fulfillment order moved | None | no fulfillment orders |
| Fulfillment order rescheduled | None | no fulfillment orders |
| Fulfillment order split | None | no fulfillment orders |
| Inventory transfer completed | None | no transfer documents |
| Inventory transfer ready to ship | None | no transfer documents |
| Selling plan group created | None | no subscriptions |
| Selling plan group deleted | None | no subscriptions |
| Selling plan group updated | None | no subscriptions |
| Subscription billing attempt challenged | None | no subscriptions |
| Subscription billing attempt failure | None | no subscriptions |
| Subscription billing attempt success | None | no subscriptions |
| Subscription contract created | None | no subscriptions |
| Subscription contract updated | None | no subscriptions |

## Actions

| Action in Shopify Flow | Coverage | In Mage-OS |
|---|---|---|
| Add product to collections | Match | Set Product Categories |
| Cancel order | Match | Cancel Order |
| Capture payment | Match | Create Invoice, capture online |
| Hold fulfillment order | Partial | Hold Order applies to the whole order. |
| Look up customer in segment | Match | [Check Customer Segment](07-actions.md#check-a-customer-segment) returns a yes/no answer about a saved set of customer and order conditions. The available filters differ from Shopify. |
| Mark fulfillment order as fulfilled | Match | Create Shipment |
| Mark order as paid | Match | Create Invoice, capture offline |
| Publish product | Partial | [Set Product Websites](07-actions.md#list-products-on-a-website) can add a product and its variants to a website. External channels need a connector. |
| Publish product variant | Partial | Add the changed variant or a specific SKU to a website. Its parent also needs a listing. |
| Release fulfillment order holds | Partial | Release Order from Hold applies to the whole order. |
| Remove product from collection | Match | Set Product Categories |
| Send Shopify alert for errors | Match | Add Admin Notification |
| Send internal email | Match | Send Email |
| Send order invoice | Match | Send Order Email |
| Unpublish product | Partial | Remove the product from selected websites. Shared variants keep their assignments. |
| Unpublish product variant | Partial | Remove the changed variant or a specific SKU from selected websites. |
| Update customer metafield | Match | Set Customer Attribute |
| Update order note | Partial | Add Order Comment appends to the history. |
| Update product metafield | Match | Set Product Attribute |
| Update product status | Match | Enable/Disable Product |
| Update product variant metafield | Match | Set Product Attribute |
| Wait | Match | Delay, Wait for event |
| Get workflow run data | Match | `workflow.*` in every text: name, version, run ID, link, start time |
| Send HTTP request | Partial | [Tell Another System](07-actions.md#http-requests) supports seven methods, status and JSON output, and separate choices for rejections and outages. Its retry schedule differs from [Shopify Flow](https://help.shopify.com/en/manual/shopify-flow/reference/actions/send-http-request). |
| Add customer tags | Match | Add Customer Tags |
| Add order tags | Match | Add Order Tags |
| Add product tags | Match | Add Product Tags |
| Add row to spreadsheet | Match | Add Row to Google Sheet (`workflows-google-sheets`) |
| Cancel return | Match | Change Return Status, canceled (`workflows-rma`) |
| Close return | Match | Change Return Status, resolved (`workflows-rma`) |
| Count | Match | Count |
| Create metafield definition | Partial | Create Product Attribute covers product fields and requires its own permission. |
| Create order risk assessment | Partial | Flag Order as Suspected Fraud records a flag. |
| Create redirect URL | Match | Create URL Redirect |
| Delete customer | Match | Delete Customer (own permission) |
| Delete product | Match | Delete Product (own permission) |
| Delete product variant | Match | Delete Product (own permission) |
| Delete redirect URLs | Match | Delete URL Redirects |
| Evaluate data | Match | Ask AI (`workflows-ai`, needs `MageOS_AiBase`) |
| Fail workflow run | Match | Fail This Run |
| For each loop (iterate) | Match | For each |
| Generate text | Match | Generate Text (`workflows-ai`, needs `MageOS_AiBase`) |
| Get abandoned checkout data | Match | Get Carts |
| Get analytics data | Partial | [Get Sales Figures](07-actions.md#compare-sales) compares order totals, revenue and refunds across two periods. [ShopifyQL](https://help.shopify.com/en/manual/shopify-flow/reference/actions/get-analytics-data) also supports other data sets and grouped rows. |
| Get collection data | Match | Get Categories |
| Get customer data | Match | Get Customers |
| Get discount data | Match | Get Cart Price Rules |
| Get fulfillment order data | Partial | Get Shipments covers shipments that have been created. |
| Get inventory item data | Match | Get Stock |
| Get location data | Match | Get Inventory Sources |
| Get market data | Partial | Get Websites and Get Store Views expose the shop hierarchy. |
| Get metaobject entries | Partial | Get CMS Blocks covers CMS content. |
| Get metaobject entry | Partial | Get CMS Blocks covers CMS content. |
| Get order data | Match | Get Orders |
| Get page data | Match | Get CMS Pages |
| Get product data | Match | Get Products |
| Get product variant data | Match | Get Products |
| Log output | Match | Write to Run Log |
| Move fulfillment order | Partial | Choose the source when you create a shipment. |
| Purchase shipping label | Match | Create Shipping Label |
| Remove collection metafield | Match | Set Category Attribute, clears it too |
| Remove customer metafield | Match | Clear Customer Attribute |
| Remove customer tags | Match | Remove Customer Tags |
| Remove order metafield | Match | Clear Order Field, Clear Custom Order Field |
| Remove order tags | Match | Remove Order Tags |
| Remove product metafield | Match | Clear Product Attribute |
| Remove product tags | Match | Remove Product Tags |
| Remove product variant metafield | Match | Clear Product Attribute |
| Remove shop metafield | Match | Clear Custom Variable |
| Reopen return | Match | Change Return Status, an earlier status (`workflows-rma`) |
| Run code | Partial | [Calculate a Value](calculations.md) supports a fixed set of expressions. There is no script runner. |
| Send Admin API request | Match | Call the Mage-OS API |
| Send Slack message | Match | Send Slack Message (`workflows-slack`) |
| Send payment reminder | Match | Send Payment Reminder |
| Sum | Match | Sum |
| Update collection metafield | Match | Set Category Attribute |
| Update customer note | Match | Set Customer Note |
| Update order metafield | Match | Set Order Field, Set Custom Order Field |
| Update shop metafield | Match | Set Custom Variable |
| Add catalog to company location | None | companies have no catalogs |
| Charge vaulted payment for B2B order | None | companies have no stored payments |
| Delete company | Match | Delete Company (own permission, `workflows-b2b`) |
| Get article data | Match | Get Blog Posts (`workflows-blog`) |
| Get catalog data | None | companies have no catalogs |
| Get company data | Match | Get Companies, Get Company Members (`workflows-b2b`) |
| Get company location data | Partial | Get Company Addresses covers addresses in `workflows-b2b`. |
| Get gift card data | Match | Get Gift Cards (`workflows-gift-card`) |
| Remove catalog from company location | None | companies have no catalogs |
| Remove company location metafield | None | company addresses have no own fields |
| Remove company metafield | Match | Clear Company Field (`workflows-b2b`) |
| Send B2B access email | Match | Send Company Invitation (`workflows-b2b`) |
| Update checkout to draft for company location | None | no draft orders |
| Update company location metafield | None | company addresses have no own fields |
| Update company location note | None | company addresses have no note |
| Update company location payment terms | Partial | Set Company Field stores one term per company in `workflows-b2b`. |
| Update company metafield | Match | Set Company Field (`workflows-b2b`) |
| Update company note | None | companies have no note |
| Update editable shipping address for company location | None | companies have no such setting |
| Add draft order tags | None | no draft orders |
| Add order line item | None | the products of an order can't be changed, editing cancels it and creates a new one |
| Archive order | None | no order archive |
| Find or create fulfillment order batch | None | no fulfillment batches |
| Get cash tracking session data | None | no POS |
| Get draft order data | None | no draft orders |
| Get selling plan group data | None | no subscriptions |
| Get subscription billing attempt data | None | no subscriptions |
| Get subscription contract data | None | no subscriptions |
| Remove draft order metafield | None | no draft orders |
| Remove draft order tags | None | no draft orders |
| Send draft order invoice | None | no draft orders |
| Submit fulfillment cancellation request | None | no fulfillment-service requests |
| Submit fulfillment request | None | no fulfillment-service requests |
| Unarchive order | None | no order archive |
| Update draft order metafield | None | no draft orders |
| Update draft order note | None | no draft orders |
