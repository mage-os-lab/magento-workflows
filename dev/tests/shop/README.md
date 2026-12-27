# Tests in a real shop

The unit tests check the parts. These check the whole: a real order, the real
queue, the real cron and the real admin. `.github/workflows/shop.yml` runs them
on every pull request, once with RabbitMQ and once with the MySQL queue. Use a
shop you can throw away, they leave orders, customers and products behind.

| File | What it does |
|---|---|
| `install.sh <folder> <rabbitmq\|mysql>` | Installs a new Magento project, then the workflow packages, by the steps of the main README |
| `templates.php --shop=<folder> [code ...]` | Installs every template like the gallery does, creates records that match and others that don't, and looks at what happened |
| `performance.php --shop=<folder>` | Measures checkout, delivery, digest scheduling, subscriptions and paginated collections in one process |
| `upgrade.php <folder> before\|after` | Carries pending orders, a delay, a pause and an approval through a real schema and queue upgrade |
| `serve.sh <folder> [address:port]` | Runs the shop with web server and cron until you stop it |
| `src/module-workflows-canvas/app/shop/` | Playwright: orders over the API and a workflow built with the mouse. Starts `serve.sh` itself |

## Run it

```bash
composer create-project --no-install --repository-url=https://repo.mage-os.org/ \
    mage-os/project-community-edition /tmp/shop
export DB_HOST=127.0.0.1 DB_NAME=workflow_test DB_USER=workflow_test
read -rs -p "Password for this test database " DB_PASSWORD
export DB_PASSWORD
SHOP_ADMIN_PASSWORD="Qa7!$(openssl rand -hex 18)"
export SHOP_ADMIN_PASSWORD
dev/tests/shop/install.sh /tmp/shop rabbitmq

php dev/tests/shop/templates.php --shop=/tmp/shop
php dev/tests/shop/performance.php --shop=/tmp/shop

cd src/module-workflows-canvas/app
npm ci --ignore-scripts && npx playwright install chromium
SHOP=/tmp/shop npx playwright test -c shop/playwright.config.ts
```

- Use an empty, dedicated database and a new project directory. The scripts create
  real orders, change store configuration and run customers through workflows.
  They must only run in a disposable shop. With RabbitMQ, set `AMQP_HOST`,
  `AMQP_USER`, `AMQP_PASSWORD` and `AMQP_VHOST`. Keep the same terminal for the
  browser tests so they can sign in. Afterwards unset `SHOP_ADMIN_PASSWORD` and
  `DB_PASSWORD`. The server and cron helper use Bash and `setsid` on Linux.
- The shop answers at `BASE_URL`, `http://127.0.0.1:8082/` by default.
- mageos-async-events 4.0.8 and older lose events without RabbitMQ
  (mage-os/mageos-async-events#57). Until the fix is released, set
  `ASYNC_EVENTS_VERSION='dev-fix/mysql-queue-trigger-consumer#f1a5aedd33a3c19576b5ce8189925c2c8fc8515c as 4.0.9'`.
- The template scenarios replace the outgoing mail and workflow HTTP clients
  with test doubles. Use only synthetic records. `SHOW=1` prints the emails, so you can read them like a customer, and
  `KEEP=<folder>` stores them as HTML for a look in the browser.
- Run `php dev/tools/ci-packages.php /path/to/shop/composer.lock` with the shop's PHP
  version to see the selected packages. The [selector](../../tools/ci-packages.php)
  reads the Magento framework version, including the version Mage-OS replaces.
  Shops without multi-source inventory keep their existing stock setup. Installing
  the optional `mage-os/workflows-msi` pack explicitly pulls in the inventory
  services and pickup tables. Each skipped scenario lists its missing modules.
- An installed package is a copy. After a change:
  `COMPOSER_MIRROR_PATH_REPOS=1 composer reinstall 'mage-os/workflows*'`.

## Test a shop upgrading to RabbitMQ delivery

Use an empty, disposable Mage-OS 4.2 shop with its own RabbitMQ vhost. Stop cron and consumers and
disable outgoing email. The test creates four orders, saves workflows, changes the shop pause and
answers an approval. Keep the candidate checkout outside the shop and run both stages from that checkout.
The installed packages in the shop change between stages.

From the candidate checkout, set `SHOP` to the absolute path of the new shop. The baseline below is the
last revision before the queue routing fix. Its publisher writes to the database even with RabbitMQ enabled.

```bash
set -euo pipefail
: "${SHOP:?Set SHOP to the dedicated test shop}"
target="$SHOP/extensions/magento-workflows"
mkdir -p "$SHOP/extensions"
mkdir "$target"
git archive 519982a5a376f85cf3ba0dd269dd6b5fdf915bcf | tar -x -C "$target"
(
    cd "$SHOP"
    composer config --json repositories.workflows '{"type":"path","url":"extensions/magento-workflows/src/*","options":{"symlink":true}}'
    mapfile -t packages < <(php -r '
        foreach (glob("extensions/magento-workflows/src/module-*/composer.json") as $file) {
            echo json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR)["name"] . ":@dev\n";
        }
    ')
    composer require --no-interaction "${packages[@]}"
    bin/magento setup:upgrade
    touch var/workflows-test-shop
)
php dev/tests/shop/upgrade.php "$SHOP" before
```

Save a database snapshot and the matching code and lock file for a rollback exercise. Keep the database,
vhost and queue contents in place for the second half. Use a committed candidate with a clean working tree.

```bash
test ! -e "$target.before"
mv "$target" "$target.before"
mkdir "$target"
git archive HEAD | tar -x -C "$target"
(
    cd "$SHOP"
    composer require --no-interaction $(php extensions/magento-workflows/dev/tools/suite-packages.php --without-mago)
    bin/magento setup:upgrade
    bin/magento setup:di:compile
    bin/magento cache:flush
    bin/magento setup:db:status
)
php dev/tests/shop/upgrade.php "$SHOP" after
```

The test backdates two pending runs to 20 minutes and 25 hours ago. Only the recent one should resume
automatically. The test explicitly starts the old one, advances the delay and approves the remaining order.
It then delivers duplicate messages through RabbitMQ and checks for one comment on each order. Repeat on
a fresh shop if more than a day passes between stages. See [the upgrade notes](../../../UPGRADE.md) for
the merchant procedure and rollback precautions.

## Repeat a browser run

You can restart `serve.sh` or run Playwright again on the same disposable installation.
The first start imports **Mark large orders** with the CLI. Later starts reuse that
active example when it still matches `large-orders.json`. If several copies are active
or an active copy has been edited, the server stops before checkout. Keep only the
original example active or use a fresh test shop.

When product prices update on a schedule, `prepare.php` processes the price changes
before the browser creates a cart. Otherwise the first cron run can mark that cart
for recalculation between the shipping estimate and the selection. The shop can
then reject the flat rate it just offered. If price changes are still pending,
check the price indexer in the disposable shop and restart the test.

The editor test puts its new workflow ID in the order comment. It checks for one
matching comment on the large order and none on the small order, then switches off
that workflow. The orders and workflow history remain available for inspection.
Run the template and performance checks before starting the browser tests.

## A new template needs a scenario

`templates/*.php` holds one entry per template. It creates at least one record
that matches and one that doesn't, and asserts what the description promises:

```php
'my-template' => [
    // Only for questions without a default that Shop::answer() doesn't know
    'answers' => ['days' => '3'],
    'try' => function (Shop $shop): void {
        $large = $shop->order(800);
        $small = $shop->order(20);
        $shop->deliver();          // queue and consumers
        $shop->waitIsOver();       // every "wait" step has ended
        $shop->assertStatus($large, 'holded');
        $shop->assertNoMail(Shop::TEAM, $small->getIncrementId());
    },
],
```

`SeedPackFixtureTest` fails when a template has no scenario.

## Measure checkout and the admin lists

Run `performance.php` after the templates and before starting the browser or
consumers. It requires the marker from `install.sh`, no workflows and no active
subscriptions. Each line is the median of five measurements after one warm-up.
Use the same PHP version, database and queue when comparing two revisions.

- The same shop places 24 guest orders for one product. It starts without a
  workflow, adds a rule that skips the order, lowers its threshold to add a
  comment, then switches it off. Every order, including each first order after
  a change, must get the expected result. The test removes its workflow and
  keeps the orders and history.
- Checkout includes quote preparation and payment. Delivery drains the queues
  separately and **includes two 100 ms idle checks**. Compare query counts or
  the difference from idle delivery. The final column counts SQL statements
  mentioning the subscription table or a workflow table on the default connection.
- Each monthly digest sample starts with a fresh calculator. It checks which
  digest should receive 25 events in one minute and when it is due, without
  querying the database. A calculator remembers up to 32 pairs of dates by
  UTC minute, cron expression and time zone. Each workflow keeps its own records.
- Inside a transaction the script adds 1,000 subscriptions with three different
  cart ages and 20,000 runs. It checks the ages and the import opt-in, then reads
  the second page of each admin collection with 1, 20 and 100 rows, including
  the total and weekly counts. The query count must stay constant and run
  payloads must stay out of the list. The transaction rolls back.

On a local Magento 2.4.9 shop with the MySQL queue, the workflow list used six
statements per page and run history used two. Timings are for comparison only.
These measurements cover the collections, not loading the admin in a browser.

## Try a large workflow in Chromium

From `src/module-workflows-canvas/app` with the dependencies and browser installed, run

```bash
npm run build
npm run test:e2e -- --grep '200 steps' --repeat-each=3 --workers=1
```

The browser opens a synthetic 200-step workflow, highlights every matching
card and jumps from the first to the last. It narrows the search, edits the
last step and checks that the new text is searchable and the old text is gone.
This uses the production bundle and a local test page with no database or
network requests to a store. Use `--trace on` to inspect the individual actions.
