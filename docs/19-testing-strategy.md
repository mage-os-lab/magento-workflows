# Tests

| Coverage | Location | Command or guide |
|---|---|---|
| Unit tests, without Magento | `src/*/Test/Unit` | `php dev/tests/standalone-runner.php [part of a path ...]` |
| The same tests with Magento's classes | `src/*/Test/Unit` | `vendor/bin/phpunit` in a shop, see the unit job in `check-extension.yml` |
| Integration tests | `src/*/Test/Integration` | [dev/tests/integration-config](../dev/tests/integration-config/README.md) |
| Whole shop: every template, orders, the editor | `dev/tests/shop` | [dev/tests/shop](../dev/tests/shop/README.md) |
| MAGO widgets and editor links | `dev/tests/mago.test.mjs` | `node --test dev/tests/mago.test.mjs` |
| Editor, unit | `src/module-workflows-canvas/app/test` | `npm test` in `app/` |
| Editor, in a browser with a made-up shop | `src/module-workflows-canvas/app/e2e` | `npm run build && npm run test:e2e` in `app/` |

Fast checks that need no shop:

```bash
php dev/tools/dependency-honesty-check.php          # every package declares what it uses
php dev/tools/i18n-collect-phrases.php --check      # en_US.csv is up to date
php dev/tools/template-catalog.php --check          # CATALOG.md is up to date
```

## In CI

| Workflow | Runs | Failure fails the job |
|---|---|---|
| `lint.yml` | PHP syntax and unit tests on PHP 8.1 to 8.5, the three checks above, XML and JSON syntax | Yes |
| `check-extension.yml` | Unit tests with real classes and `setup:di:compile` on every supported Magento version, phpcs, integration tests on the newest version | Yes |
| | PHPStan | No |
| `canvas.yml` | Types, unit and browser tests of the editor, no `eval` in the built file, the built file and the license notices are up to date | Yes |
| `shop.yml` | The whole chain in a new, compiled shop, once with RabbitMQ and once with the MySQL queue | Yes |

## Which kind of test for what

- **Unit**: rules, texts, calculations and the order of calls. Without Magento, small stand-ins replace its classes.
  They must have the same signatures, see [dev/tests/shims](../dev/tests/shims/README.md).
- **Integration**: everything that depends on the database, `di.xml`, permissions, the real models or the queue.
- **Shop**: a template, or something that only works when events, queue, cron and admin play together.

Rules:

- A test describes what the documentation promises. When both disagree, one of them is a bug.
- Workflows are saved through the repository, so every test also passes the checks when saving.
- To exercise a deadline in an integration test, change the stored date and run the cron job again.
- Emails go to Magento's `TransportBuilderMock`, HTTP requests to a stand-in. Nothing leaves the test.
- Integration tests can call `ExecuteConsumer::process()` or `ResumeConsumer::process()` directly. Whole-shop tests exercise the real consumers.
- A new template needs an entry in `dev/tests/shop/templates/`. `SeedPackFixtureTest` fails without one.
- `spec/fixtures` are used by the tests in PHP and in the editor, so both read the format in the same way.

## Performance in a disposable shop

Run [the shop setup](../dev/tests/shop/README.md) with a fresh database and dedicated queues. Keep the
same dependency lock and queue when comparing two revisions. Never point the fixture runner at a store
that takes orders. It creates orders and sends test events.

```bash
php dev/tests/shop/performance.php --shop=/path/to/disposable/shop
```

The runner measures checkout and event delivery separately. It checks the resulting runs and comments
for a shop without a workflow, a skipped order, a matching order and a disabled workflow. It also checks
1,000 subscriptions and 20,000 runs inside a transaction. The workflow list must show correct weekly counts.
The runs list must omit the context and definition snapshots. The number of queries for each list must
stay constant for pages of 1, 20 and 100 rows.

On one Magento 2.4.9 test shop, those page sizes used six queries for workflows and two for runs.
Compare elapsed times on the same host. The test checks query growth and behavior rather than enforcing
an absolute time across different machines.

## Not tested automatically

- Full coverage of the Workflows REST API over HTTP. Integration tests exercise services and permissions. Shop tests use real checkout requests.
- Slack, Google Sheets and AI providers. Tests use stand-ins for them.
- Adobe Commerce.

For older baseline results see the [earlier test inventory and findings](https://github.com/mage-os-lab/magento-workflows/blob/33c85b170b7d805a192b28be7379923776daa01b/docs/19-testing-strategy.md).
That inventory predates this suite.
