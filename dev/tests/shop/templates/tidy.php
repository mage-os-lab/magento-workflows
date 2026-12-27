<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

use Magento\Cms\Model\Page;

return [
    'workflow-error-alert' => ['try' => function (Shop $shop): void {
        $shop->otherWorkflow('Works well', 'sales.order.created', 'flow.log', ['message' => 'All good.']);
        $shop->order(50);
        $shop->deliver();
        $shop->assertNoMail(Shop::TEAM, 'Workflow failed');
        $shop->otherWorkflow('Always fails', 'sales.order.created', 'flow.fail', ['message' => 'The warehouse is closed.']);
        $shop->order(50);
        $shop->deliver();
        $shop->assertMail(Shop::TEAM, 'Workflow failed: Always fails', 'The warehouse is closed.', '/mageos_workflows/execution/view/');
    }],

    'empty-categories-menu' => ['try' => function (Shop $shop): void {
        $empty = $shop->category('Empty Shelf');
        $full = $shop->category('Full Shelf');
        $page = $shop->category('Our Story', ['display_mode' => 'PAGE']);
        $shop->product(['category_ids' => [(int) $full->getId()]]);
        $shop->runSchedule();
        $isInMenu = static fn ($category): bool => (bool) $shop->om->create(\Magento\Catalog\Model\Category::class)
            ->setStoreId(0)->load($category->getId())->getIncludeInMenu();
        $shop->assert(!$isInMenu($empty), 'The empty category is still in the menu. ' . $shop->failure());
        $shop->assert($isInMenu($full), 'A category with products left the menu.');
        $shop->assert($isInMenu($page), 'A category that shows a page left the menu.');
        $shop->assertNotice('Empty categories are no longer in the menu', 'Empty Shelf');
    }],

    'redirect-deleted-products' => ['answers' => ['target' => 'gear/bags.html'], 'try' => function (Shop $shop): void {
        $product = $shop->product();
        $kept = $shop->product();
        $path = $shop->loadProduct((int) $product->getId())->getUrlKey() . '.html';
        $shop->deleteProduct($product);
        $shop->deliver();
        $target = static fn (string $from): string => (string) $shop->value(
            'SELECT CONCAT(redirect_type, " ", target_path) FROM {url_rewrite} WHERE request_path = ? AND store_id = 1',
            [$from]
        );
        $shop->assert($target($path) === '301 gear/bags.html', "The old address $path leads to: '{$target($path)}'. " . $shop->failure());
        $other = $kept->getUrlKey() . '.html';
        $shop->assert(str_starts_with($target($other), '0 '), "The address of another product changed: '{$target($other)}'");
    }],

    'page-change-alert' => ['try' => function (Shop $shop): void {
        $title = uniqid('Terms ');
        $page = $shop->om->create(Page::class)->setData([
            'title' => $title, 'identifier' => uniqid('terms-'), 'content' => 'Old', 'is_active' => 1, 'stores' => [0],
            'page_layout' => '1column',
        ]);
        $pages = $shop->om->get(\Magento\Cms\Api\PageRepositoryInterface::class);
        $pages->save($page);
        $shop->deliver();
        $shop->assertNoMail(Shop::TEAM, $title);
        $pages->save($shop->om->create(Page::class)->load($page->getId())->setContent('New'));
        $shop->deliver();
        $shop->assertMail(Shop::TEAM, 'Page changed: ' . $title, $page->getIdentifier());
    }],

    'delete-unused-accounts' => ['try' => function (Shop $shop): void {
        $unused = $shop->customer();
        $new = $shop->customer();
        $orders = $shop->customer();
        $reads = $shop->customer();
        $shop->order(50, ['customer' => $orders]);
        $shop->subscribe((int) $reads->getId());
        foreach ([$unused, $orders, $reads] as $customer) {
            $shop->makeOlder('customer_entity', (int) $customer->getId(), '800 days');
        }
        $shop->runSchedule();
        $exists = static fn ($customer): bool => $shop->number('SELECT COUNT(*) FROM {customer_entity} WHERE entity_id = ?', [$customer->getId()]) === 1;
        $shop->assert(!$exists($unused), 'The unused account is still there. ' . $shop->failure());
        $shop->assert($exists($new), 'It deleted a new account.');
        $shop->assert($exists($orders), 'It deleted the account of somebody who has ordered.');
        $shop->assert($exists($reads), 'It deleted the account of a newsletter subscriber.');
    }],

    'gdpr-anonymize-on-request' => ['try' => function (Shop $shop): void {
        $leaves = $shop->customer(['firstname' => 'Rosalind']);
        $stays = $shop->customer(['firstname' => 'Rosalind']);
        $order = $shop->order(50, ['customer' => $leaves]);
        $shop->deliver();
        $shop->start((int) $leaves->getId());
        $shop->assertMail($leaves->getEmail(), 'Your personal data will be deleted', 'Hello Rosalind,');
        $after = $shop->loadCustomer((int) $leaves->getId());
        $shop->assert(
            $after->getFirstname() !== 'Rosalind' && $after->getEmail() !== $leaves->getEmail(),
            'The account still has the name or the email address. ' . $shop->failure()
        );
        $shop->assert($shop->reload($order)->getIncrementId() === $order->getIncrementId(), 'The order is gone.');
        $shop->assert($shop->loadCustomer((int) $stays->getId())->getFirstname() === 'Rosalind', 'It changed another customer.');
    }],
];
