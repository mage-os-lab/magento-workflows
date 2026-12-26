# Tags for admin GraphQL clients

Install `mage-os/module-tags-graph-ql` with `mage-os/module-tags`. These two packages work independently of Workflows. Use the store's usual module enable and upgrade process. The Workflows suite leaves GraphQL optional.

Call `/graphql` from a trusted server with a token the shop accepts for an administrator or integration. The shop's own token policy still applies. Never send admin credentials to a storefront. All three queries disable caching. Guests and customer accounts cannot use these fields, even for their own records.

Use entity IDs for orders, customers and products. For an order, look up its entity ID first if you only have the displayed order number. For products this API uses the entity ID even though the REST route accepts a SKU.

## Check a packing instruction

Give the role permission to view orders and read tags, notes and custom fields.

```graphql
query PackingSlip($id: Int!) {
  adminRecordTags(record_type: ORDER, record_id: $id)
  adminOrderFields(order_id: $id) { code name value }
}
```

## Mark an order for review

Give the role permission to change order tags as well. Use `ADD` or `REMOVE` to leave unrelated tags alone. Use `REPLACE` for the whole list. Replacing with an empty list clears every tag on the record. Each change accepts up to 100 names and returns the resulting list.

```graphql
mutation MarkForReview($id: Int!) {
  updateAdminRecordTags(
    record_type: ORDER
    record_id: $id
    operation: ADD
    tags: ["Review"]
  )
}
```

## Permissions

Every operation requires **both** access to the record and permission for the operation.

| Root field | Required record permission | Additional permission under `MageOS_Tags` |
| --- | --- | --- |
| `adminRecordTags` | View the order, manage customers or access products, according to `record_type` | `tags` |
| `updateAdminRecordTags` | Same as reading that record | `order_tags`, `customer_tags` or `product_tags`, according to the type |
| `adminOrderFields` | View orders | `tags` |
| `setAdminOrderField`, `removeAdminOrderField` | View orders | `order_fields` |
| `adminCustomerNote`, `saveAdminCustomerNote` | Manage customers | `customer_note` |

An empty note clears it. Custom fields are addressed by name. Check the GraphQL `errors` array even on HTTP 200. If a request contains multiple changes, a successful change can persist when another field fails. See the [schema](etc/schema.graphqls) for exact arguments and return types.
