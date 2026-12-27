# Test the template gallery

Run the scenarios against a disposable Magento or Mage-OS installation with the workflow
packages enabled. They create real orders, customers, products and other data. Use a
dedicated database, queue and search index and stop consumers for this shop before the run.
Use synthetic records only.

```bash
php dev/tests/shop/templates.php --shop=/path/to/test-shop
php dev/tests/shop/templates.php --shop=/path/to/test-shop hold-large-orders
```

The test installs and activates each compatible template, checks what happens to matching
and nonmatching records, then removes the workflow. Records and notifications stay in the
test shop. Mail, workflow HTTP and external services use test doubles. Templates that need
missing optional modules are reported separately.

Add new cases to [templates](templates). Regenerate the [catalog](../../../src/module-workflows-templates/CATALOG.md)
with `php dev/tools/template-catalog.php` after changing a template.
