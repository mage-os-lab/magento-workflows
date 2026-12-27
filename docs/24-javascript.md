# Run Code

Use **Run Code** for a transformation that [Calculate a Value](calculations.md) cannot express.
The calculation step still works without this package. The optional action is `flow.run_code`.

## Calculate how many cartons to prepare

Start with **Order Created**, add **Run Code** and click **Use this example**. It picks
**Number of items** as the input named **units** and adds a **Whole number** result called
**cartons**. The function assumes six items per carton.

```js
export default function main(input) {
    const qty = Number(input.units);
    if (qty < 1 || !Number.isInteger(qty)) {
        throw new Error();
    }
    return { cartons: Math.ceil(qty / 6) };
}
```

Test with an order for seven units. The result should be two. Add **Write to Run Log** and pick
**Cartons** from the previous step. Review the result before turning the workflow on.

## Choose inputs and results

Click **Add input**, enter a short name and pick a value from the workflow. The names above the
function show how to read those values. Click **Add result** for each field the function returns.
For a list of parcels, choose **List of rows** and add columns for the label and quantity. Click
**Test** to see a sample of the returned rows. The sample shows up to ten rows per list.

If you rename a result or remove a column, the editor points to later steps that
still use it. If you replace a list with a single value, choose a new list for
any loops or calculations that used the old one.

### Saved workflow format

The editor writes these declarations for you. When building an import file, use the following formats.

- **Inputs** maps names to individual values, for example `{"units":"trigger.total_qty_ordered"}`.
  Use `{}` if no data is needed. You can pick trigger values, earlier step results and the workflow's
  ID, name, version or record type. Missing values arrive as `null`. Stored keys are unavailable.
- **Results** declares the returned fields, for example `{"cartons":"integer"}`. Use `string`,
  `number`, `integer` or `boolean`. Add `[]` for a list of one type. To return rows, declare the
  columns once, as in `{"parcels":[{"label":"string","qty":"integer"}]}`. The name and type
  of every result must match exactly. A missing, extra or mistyped field stops the run.
- **JavaScript** takes a synchronous default export. Access selected values as properties of `input`.
  Workflow placeholders in the script stay literal. Never include a password, key or sensitive
  information in the source or a console message. People who can view the workflow can read its
  source. Authorized staff can read the returned values and `console.log` in run details.

Run Code belongs outside loops. Pass a list into the function once and use **Repeat for each item**
on its returned list. Generated rows cannot select a shop record for a later action.
Use a Get step when the loop needs to work on those records.

## Permissions and the assistant

Grant **Add, Test and Publish JavaScript Steps** only to trusted authors, in addition to the usual
workflow permissions. The internal resource is `MageOS_WorkflowsCode::run_code`. The editor checks
drafts and tests, and publication checks the current user's permission again. Template parameters
cannot change the source or either map. MAGO can tell permitted staff whether the action is available.
The drafting service hides the three settings and cannot fill them in or replace them.

## Set up the optional package

Install the [suite from this checkout](../README.md#install-the-suite-from-this-checkout) first.
Use Node.js 22.13 or a newer supported release on the PHP web and queue hosts. The worker needs
the PHP process functions and the WebAssembly runtime included with Node. The base suite does
not install the JavaScript package or start any processes for it.

From the shop root, install the locked dependencies during the build. Deploy the runner directory
with its dependencies to every host. The web and queue users only need read access to that directory.

```bash
composer require 'mage-os/workflows-code:@dev'
cd extensions/magento-workflows/src/module-workflows-code/runner
npm ci --omit=dev --ignore-scripts
npm test
```

Return to the shop root. Add the absolute Node executable path to the deployment configuration.
In `app/etc/env.php`, merge this entry into the existing configuration and keep other settings intact.

```php
'workflows' => [
    'javascript' => ['node' => '/usr/local/bin/node'],
],
```

Run the usual upgrade and compilation steps, flush the configuration cache and restart long-lived
consumers. Leaving out the path keeps the worker disabled. Remove it and restart consumers to
disable execution without removing saved workflows.

## Execution and limits

Each request starts a new process. [QuickJS compiled to WebAssembly](https://github.com/justjake/quickjs-emscripten)
interprets the script. It receives JSON over a single invocation. The guest has no module loader,
file or network functions, shop object, host callbacks, clock or random number generator.
Only the supplied values are available. The [Node permission flags](https://nodejs.org/api/permissions.html)
also limit the launcher's access to files. Apply normal OS restrictions to the PHP and queue accounts.

| Resource | Limit |
| --- | --- |
| JavaScript source | 50,000 UTF-8 bytes |
| Input and result declarations | 5,000 UTF-8 bytes each |
| Selected input data | 256 KiB |
| Guest heap | 10 MiB |
| Guest stack | 384 KiB |
| Whole process | 5 seconds, with a guest deadline of 4.5 seconds |
| JSON result and console log together | 50,000 UTF-8 bytes and up to 100 log entries |

A compile request checks syntax without evaluating the module. A run returns a JSON object and
console lines, or a fixed error category. On failure it discards partial results, logs, exception
text and stack traces. The worker does not use a remote service.

To run the optional integration tests, set `WORKFLOWS_TEST_NODE` to the absolute path to Node in
the PHP test process and set `MAGENTO_DC_WORKFLOWS__JAVASCRIPT__NODE` to the same executable for the disposable
shop. The CI integration job sets both after installing the locked packages.
