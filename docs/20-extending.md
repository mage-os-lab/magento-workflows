# Extending Workflows

Put the extension in a Magento module that requires `mage-os/workflows`. Require the individual packages
whose classes or services you use. Each shop can install a different set of packages.

## Add a step

Start with [Log](../src/module-workflows-actions-core/Action/Flow/Log.php) for a step that records a value,
or [Email](../src/module-workflows-actions-core/Action/Notify/Email.php) for a step with an external effect.

1. Extend [AbstractAction](../src/module-workflows/Model/Action/AbstractAction.php). Give your step a stable
   code, a group and a label. The editor uses the description to explain when to choose it. Return the record
   types it can handle from `getApplicableEntities()`. An empty list means all types.
2. Describe the inputs in `getConfigForm()`. Check settings that depend on each other with
   [ChecksConfigInterface](../src/module-workflows/Api/ChecksConfigInterface.php). Validate the resolved
   values again when running the step. Use [DescribesOutputInterface](../src/module-workflows/Api/DescribesOutputInterface.php)
   to offer the result to later steps in the value picker.
3. Implement `execute()` and return [an action result](../src/module-workflows/Model/Action/ActionResult.php).
   Mark an error retryable only if repeating the operation is safe. For a test or trial run, implement
   [SimulateableActionInterface](../src/module-workflows/Api/SimulateableActionInterface.php) without writing
   to the shop or sending anything.
4. Declare the permission in your module's `etc/acl.xml` and return its ID from `getAclResource()`.
   Check it with a restricted admin role. Use a separate permission for a step with greater consequences.
5. Add the action to the pool in `etc/di.xml`. The item name must match the value of `getCode()`.

```xml
<type name="MageOS\Workflows\Model\Action\ActionPool">
    <arguments>
        <argument name="actions" xsi:type="array">
            <item name="warehouse.reserve" xsi:type="object">Vendor\Warehouse\Action\Reserve</item>
        </argument>
    </arguments>
</type>
```

See the [action registrations](../src/module-workflows-actions-core/etc/di.xml) for complete examples.

## Add a start

Declare the event, record type, label and example values in your module's `etc/workflow_triggers.xml`.
Follow the [schema](../src/module-workflows/etc/workflow_triggers.xsd) and the
[CMS example](../src/module-workflows-cms/etc/workflow_triggers.xml). Check that the shop actually publishes
the event. Declaring its label only describes it to the editor.

For a new event, use [EventPublisher](../src/module-workflows-triggers-core/Service/EventPublisher.php) from
`mage-os/workflows-triggers-core`. Pass a callback to `publishSafely()` so an unused event costs no extra
record loads. Include the record ID and only the values the start needs. Test a commit and a rollback.
See [Triggers](05-triggers.md) for per-workflow settings and the choice of test records.

## Add values or a record type

For a calculated condition on an existing record, implement
[AggregateProviderInterface](../src/module-workflows/Model/Rule/AggregateProviderInterface.php). Register it
by record type and a unique name in `AggregateProviderPool`. The [newsletter package](../src/module-workflows-newsletter/etc/di.xml)
also supports guests by address and store through [GuestAggregateProviderInterface](../src/module-workflows/Model/Rule/GuestAggregateProviderInterface.php).

For a new record type, the [CMS configuration](../src/module-workflows-cms/etc/di.xml) shows the pieces
together. `CollectionRecordSource` loads a record for the engine and offers recent examples for a test.
`ConditionCombinePool` supplies the root condition, and `RecordAccess` maps the type to its permission.
For related records, register a relation in [RelationPool](../src/module-workflows/Model/Relation/RelationPool.php).

## Verify the extension

Run the [relevant tests](19-testing-strategy.md). In a test shop, open the editor with and without the required
permission. Save, reopen and test a workflow, then turn it on and trigger it with a matching and a nonmatching
record. Check the stored result, the history and the number of side effects after a second delivery.
