<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Test\Unit\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filter\TranslitUrl;
use MageOS\Tags\Model\OrderFieldManagement;
use MageOS\Tags\Test\Unit\Stub\FakeConnection;
use MageOS\Tags\Test\Unit\Stub\FakeTag;
use PHPUnit\Framework\TestCase;

class OrderFieldManagementTest extends TestCase
{
    public function testMakesACodeFromTheName(): void
    {
        $fields = new OrderFieldManagement(
            new FakeConnection(new FakeTag(), []),
            new class extends TranslitUrl {
                public function __construct()
                {
                }

                public function filter($string)
                {
                    return strtolower(trim((string) preg_replace('/[^0-9a-z]+/i', '-', $string), '-'));
                }
            }
        );
        $this->assertSame('gift_message', $fields->getCode(' Gift  message! '));
        $this->assertSame('gift_message', $fields->getCode('gift_message'));

        foreach (['', '  ', '数', str_repeat('x', 61)] as $name) {
            try {
                $fields->getCode($name);
            } catch (LocalizedException) {
                continue;
            }
            $this->fail('Accepted "' . $name . '"');
        }
    }

    /**
     * Every order page and the workflow editor ask for the names in use. With 100,000 orders
     * that took 80 ms, until one index had both columns.
     */
    public function testTheNamesInUseComeFromAnIndex(): void
    {
        $schema = simplexml_load_file(dirname(__DIR__, 3) . '/etc/db_schema.xml');
        $columns = array_map(
            static fn (\SimpleXMLElement $column): string => (string) $column['name'],
            $schema->xpath('table[@name="mageos_order_field"]/index/column')
        );
        $this->assertSame(['code', 'name'], $columns);
    }
}
