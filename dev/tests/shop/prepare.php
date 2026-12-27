<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Indexer\IndexerRegistry;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Import\WorkflowExporter;

// Reuse the example on restart. On a fresh shop, serve.sh exercises the CLI import.
if (empty($argv[1]) || !is_file($argv[1] . '/var/workflows-test-shop')) {
    throw new InvalidArgumentException('Use a disposable shop created with install.sh.');
}
require $argv[1] . '/app/bootstrap.php';
require __DIR__ . '/Shop.php';

$shop = new Shop();
$example = json_decode(file_get_contents(__DIR__ . '/large-orders.json'), true, 512, JSON_THROW_ON_ERROR);
$criteria = $shop->om->create(SearchCriteriaBuilder::class)
    ->addFilter('name', $example['name'])
    ->addFilter('status', WorkflowInterface::STATUS_ENABLED)
    ->setPageSize(2)
    ->create();
$matches = $shop->om->get(WorkflowRepositoryInterface::class)->getList($criteria)->getItems();
if (count($matches) > 1) {
    throw new RuntimeException('Several copies of Mark large orders are on. Turn off the extra copies in the test shop.');
}
if ($matches) {
    // JSON object keys may have changed order during import.
    $stored = $shop->om->get(WorkflowExporter::class)->export(reset($matches));
    if ($stored != $example) {
        throw new RuntimeException('Mark large orders differs from the example. Use a fresh test shop or turn it off.');
    }
}

foreach (['table' => 200, 'candle' => 20] as $sku => $price) {
    if (!$shop->om->get(\Magento\Catalog\Model\ResourceModel\Product::class)->getIdBySku($sku)) {
        $shop->product(['sku' => $sku, 'name' => ucfirst($sku), 'url_key' => $sku, 'price' => $price]);
    }
}

$prices = $shop->om->get(IndexerRegistry::class)->get('catalog_product_price');
if ($prices->isScheduled()) {
    // Saving the products leaves price changes queued even after indexing each row.
    // A scheduled update between the shipping estimate and selection can invalidate the cart's rates.
    $view = $prices->getView();
    $view->update();
    $shop->assert(
        (int) $view->getState()->getVersionId() >= (int) $view->getChangelog()->getVersion(),
        'Finish indexing the test products before starting checkout.'
    );
}

fwrite(STDOUT, $matches ? "ready\n" : "import\n");
