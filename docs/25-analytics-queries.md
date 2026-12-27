# Choose the columns in a workflow report

In any of the four **Group** reports, choose **Analytics query**
under **Build the report with**. **Use this example** inserts an editable starting point.
**Available fields and examples** lists the names this shop knows. Use **Preview report**
to see five rows and **Larger view** for the full selection.

## Count orders for each day

~~~text
FROM sales
SHOW orders, total_sales
TIMESERIES day
DURING last_7_days
LIMIT 7
~~~

Includes the seven complete days before today, including days with no orders.
For a step called `report`, loop over `steps.report.items` and use `{{ item.day }}`
and `{{ item.total_sales | money }}`. To add up the whole week, use **Sum** on
**Report rows** and select **Revenue after refunds**. A list of rows can also go into a
message with `{{ steps.report.items | table }}`.

To see completed weeks, try
`FROM sales SHOW orders TIMESERIES week SINCE -4w UNTIL yesterday`. A week
starts on Monday in the selected website's time zone. The first and last weeks
can be partial. For exactly the previous Monday through Sunday use
`DURING last_week`. Quarters have labels such as `2026-Q2`. Grouping never
widens the dates you chose, even when the first label is earlier.

## How much of today's business is still in processing?

For shops using the `processing` status code, try this before the afternoon dispatch.
Use your own status code if the shop has a custom one.

~~~text
FROM sales
SHOW customers, total_sales
WHERE status = 'processing'
SINCE today
~~~

Without a grouping, the result is one row. If two orders belong to the same registered
customer and a third is a guest order, **Customers** is one. All three matching orders
contribute to sales. With no matches, `{{ steps.report.first.total_sales }}` is zero.

## Rank payment methods

~~~text
FROM payments
SHOW net_payments, refunds
WHERE base_grand_total >= 100
GROUP BY payment_method
DURING last_month
ORDER BY net_payments DESC
LIMIT 5
~~~

This report groups **orders by their order date**. It uses their paid and refunded amounts
as of the run. A refund made later can change an earlier month's figures. The threshold
in the example uses each order's base currency. The results use the shop's global currency.
The same [order selection and exchange rates](07-actions.md#rank-sales-payments-and-products)
apply to the form and the query. A canceled order is excluded even if a filter matches it.

## See the next five payment methods with at least ten orders

~~~text
FROM payments
SHOW orders, net_payments
GROUP BY payment_method
HAVING orders >= 10 AND net_payments > 0
DURING last_month
ORDER BY net_payments DESC
LIMIT 5 OFFSET 5
~~~

`WHERE` selects orders before counting. `HAVING` compares the totals of each group.
With a time series it also checks days that had no orders. `OFFSET` skips matching
groups in the chosen order. Reports are read again each time, so use a completed
period when comparing pages.

## Find the most ordered SKUs

~~~text
FROM products
SHOW quantity_ordered, orders
GROUP BY sku
SINCE -30d UNTIL yesterday
ORDER BY quantity_ordered DESC
LIMIT 10
~~~

The report uses the visible order lines. A bundle and its children do not count twice.
The results describe groups. They cannot act as the target product for a change.

## Find SKUs running low

~~~text
FROM inventory
SHOW quantity_on_hand, depleted
GROUP BY sku
ORDER BY quantity_on_hand ASC
LIMIT 10
~~~

This shows [current stock](07-actions.md#find-low-stock-by-warehouse-or-sku) before
reservations. Skip date clauses. For a breakdown by warehouse use `GROUP BY source_code`
on a shop with inventory sources. A `WHERE quantity < 5` filter checks each stock row
before the report adds up quantities across the selected sources.

## Compare product views with visits

~~~text
FROM product_visits
SHOW visits, views
TIMESERIES day
DURING last_7_days
~~~

Use **Include** to choose guests or signed-in customers. This report has no `WHERE` fields.
It uses [recorded product views](07-actions.md#report-on-recorded-product-visits) and counts
a new visit after 30 minutes without a product view. Visits that never reach a product page
are outside this dataset. The step requires product view reporting and never enables it.

## Change the columns of a saved report

Later steps use the names after `SHOW`. For example, `SHOW orders AS purchases` makes
`purchases` available in `HAVING`, `ORDER BY` and the picker for the next step. A
renamed amount keeps its currency in the preview. If a later sum still uses the old
name, validation points to that step so you can select the new column before activating.

If you remove `total_sales` from the weekly
example, **Sum** and the message in the loop still need it. The editor marks each
affected step. Add `total_sales` back to the query or choose another field in those
steps. Use **Test** to confirm the new total.

## Check the report before going live

Saving a draft checks the query text. When you turn the workflow on or apply changes
to a live workflow, the shop also runs each distinct query with the proposed website
selection. If an order has no usable exchange rate or a period has too many product
views, the editor points to the query. Your draft stays saved and the live version
stays as it was.

A filter that uses a value from the trigger or a previous step needs a real record.
Use **Test** to check those reports. Publication checks their structure and leaves
the filter in place for the run. Preview totals can change as new records arrive.

## Supported clauses

Each clause sets an option on the selected Mage-OS report. Only fields exposed by the installed
packages are available. The same filters and permissions apply when the workflow runs.
A query cannot execute SQL or select an external data source.

| Clause | How it works |
|---|---|
| `FROM` | Use `sales` or `payments` in **Group Sales and Payments**, `products` in **Group Ordered Products**, `inventory` in **Group Inventory** and `product_visits` in **Group Product Visits**. |
| `SHOW` | Choose one or more measures, separated by commas. Use the names in the editor. To rename a column, add `AS new_name`. Use a unique name of up to 48 letters, digits or underscores starting with a letter. Names are lowercased. Avoid reserved names, existing measures, groups, `id` and names ending in `_id`. |
| `WHERE` | Optional. Compare up to five listed fields with a number or single-quoted text using `=`, `!=`, `<`, `>`, `<=` or `>=`. Join filters with `AND`. The usual conditions below the query still apply. |
| `GROUP BY` | Pick one dimension. Only matching groups appear. The row contains the dimension value, `label` and the selected measures. |
| `TIMESERIES` | Use `day`, `week`, `month`, `quarter` or `year` where available, in place of `GROUP BY`. Includes quiet periods as zero rows, oldest first. |
| `HAVING` | After `GROUP BY` or `TIMESERIES`, compare up to five selected measures to numbers. Use the same comparison operators as `WHERE` and join them with `AND`. |
| `DURING` | Pick a preset such as `yesterday`, `last_7_days`, `last_30_days`, `previous_30_days`, `last_90_days`, `last_365_days`, `this_week`, `last_week`, `this_month`, `last_month`, `this_year` or `last_year`. |
| `SINCE` and `UNTIL` | Use in place of `DURING`. Both calendar dates count. `UNTIL` defaults to today. Use `today`, `yesterday`, `YYYY-MM-DD`, `-7d`, `-4w`, `-1m` or `-1y`. A month ending before the chosen day uses its last day. |
| `ORDER BY` | Choose a selected measure or grouping and optionally `ASC` or `DESC`. Otherwise groups rank by the first measure, highest first. Ties use the grouping value in ascending order. |
| `LIMIT` | Return 1 to 100 rows. The default is 100. `count` is the number returned, `total` counts all matching groups and `has_more` indicates later rows. |
| `OFFSET` | After `LIMIT`, skip 0 to 10,000 groups. Going past the last group returns no rows and preserves the total. |

`total_sales` means revenue after refunds. `total_payments` means amount paid,
`net_payments` deducts refunds from the amount paid, and `average_order_value` uses
the original order total. All names are case insensitive. Quoted values keep their case.

Use the clauses in the order shown. Date ranges cover up to 366 days in the report's time
zone. Queries take up to 2,000 bytes. Keep workflow variables in the condition builder.
The query itself is literal. The same website selection, permissions and preview controls
apply in both modes. API authors set `config.report_mode` to `query` and put the text in
`config.query`. Workflows without this setting keep their existing controls and results.
