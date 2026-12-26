# Tests in a real shop

The unit tests check the parts. These check the whole: a real order, the real
queue, the real cron and the real admin. `.github/workflows/shop.yml` runs them
on every pull request, once with RabbitMQ and once with the MySQL queue. Use a
shop you can throw away, they leave orders, customers and products behind.

| File | What it does |
|---|---|
| `install.sh <folder> <rabbitmq\|mysql>` | Installs a new Magento project, then the workflow packages, by the steps of the main README |
| `templates.php --shop=<folder> [code ...]` | Installs every template like the gallery does, creates records that match and others that don't, and looks at what happened |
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
