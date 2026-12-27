# JavaScript worker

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
| Selected input data | 256 KiB |
| Guest heap | 10 MiB |
| Guest stack | 384 KiB |
| Whole process | 5 seconds, with a guest deadline of 4.5 seconds |
| JSON result and console log together | 50,000 UTF-8 bytes and up to 100 log entries |

A compile request checks syntax without evaluating the module. A run returns a JSON object and
console lines, or a fixed error category. On failure it discards partial results, logs, exception
text and stack traces. The worker does not use a remote service.

To run the optional integration tests, set `WORKFLOWS_TEST_NODE` to the absolute path to Node in
the PHP test process after installing the locked packages. This test variable has no effect on a shop.
