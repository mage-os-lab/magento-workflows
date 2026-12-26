<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Action\Product;

use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Framework\Filter\TranslitUrl;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\WorkflowsCatalog\Action\Product\CreateAttribute;
use MageOS\WorkflowsCatalog\Model\Attribute\AttributeCreator;
use MageOS\WorkflowsCatalog\Model\Option\AttributeSetOptionSource;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\CatalogFixture;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeAttribute;
use PHPUnit\Framework\TestCase;

/**
 * "badge" exists as a text attribute in every attribute set (4 and 9).
 */
class CreateAttributeTest extends TestCase
{
    private object $creator;

    public function setUp(): void
    {
        $this->creator = new class extends AttributeCreator {
            public array $created = [];
            public array $assigned = [];
            public int $missingSets = 0;

            public function __construct()
            {
            }

            public function find(string $code): ?Attribute
            {
                return $code === 'badge' ? new FakeAttribute('badge') : null;
            }

            public function create(string $code, string $label, array $settings, array $options): void
            {
                $this->created[] = [$code, $label, $settings, $options];
            }

            public function assign(string $code, array $attributeSetIds): int
            {
                $this->assigned[] = $attributeSetIds;
                return $this->missingSets;
            }
        };
    }

    public function testAnAttributeIsCreatedForAllAttributeSets(): void
    {
        $result = $this->execute(['label' => 'Care instructions']);

        $this->assertSame(['attribute_code' => 'care_instructions', 'created' => 1], $result->getOutput());
        $this->assertSame([[
            'care_instructions',
            'Care instructions',
            ['frontend_input' => 'text', 'is_global' => 0, 'is_visible_on_front' => 0],
            [],
        ]], $this->creator->created);
        $this->assertSame([[4, 9]], $this->creator->assigned);
    }

    public function testAListGetsItsOptionsAndTheChosenSettings(): void
    {
        $this->execute([
            'label' => 'Season', 'input' => 'select', 'options' => 'Summer, Winter,,Summer', 'scope' => 'global',
            'show_on_product_page' => '1', 'attribute_set_ids' => '9', 'attribute_code' => 'my_season',
        ]);

        $this->assertSame('my_season', $this->creator->created[0][0]);
        $this->assertSame(1, $this->creator->created[0][2]['is_global']);
        $this->assertSame(1, $this->creator->created[0][2]['is_visible_on_front']);
        $this->assertSame(['Summer', 'Winter'], $this->creator->created[0][3]);
        $this->assertSame([[9]], $this->creator->assigned);
    }

    public function testRunningTwiceIsFine(): void
    {
        $this->assertSame('skipped', $this->execute(['label' => 'Badge'])->getStatus());

        // The first attempt stopped before it reached all attribute sets
        $this->creator->missingSets = 1;
        $this->assertTrue($this->execute(['label' => 'Badge'])->isSuccess());
        $this->assertSame([], $this->creator->created);
    }

    public function testUnusableInputIsRefused(): void
    {
        foreach ([
            '"Name" is empty' => [],
            '"Options to choose from" is empty' => ['label' => 'Season', 'input' => 'multiselect'],
            'can\'t be created' => ['label' => 'Season', 'input' => 'media_image'],
            'another kind of value' => ['label' => 'Badge', 'input' => 'date'],
            '"Bad Code" can\'t be' => ['label' => 'Season', 'attribute_code' => 'Bad Code'],
            'No attribute code can be made from the name "尺寸"' => ['label' => '尺寸'],
            'ID 77 no longer exists' => ['label' => 'Season', 'attribute_set_ids' => '4,77'],
        ] as $message => $config) {
            $result = $this->execute($config);
            $this->assertTrue($result->isFailure(), $message);
            $this->assertStringContainsString($message, (string)$result->getError());
        }
        $this->assertSame([], $this->creator->created);
        $this->assertSame([], $this->creator->assigned);
    }

    public function testACodeStartsWithALetter(): void
    {
        $this->assertSame('attr_2nd_life', $this->execute(['label' => '2nd life'])->getOutput()['attribute_code']);
    }

    public function testTheTestModeCreatesNothing(): void
    {
        $result = $this->action()->simulate(CatalogFixture::ctx(), ['label' => 'Season']);

        $this->assertSame('Create the attribute "Season" (season) in 2 attribute sets', $result->getOutput()['would']);
        $this->assertSame([], $this->creator->created);
    }

    public function testItHasItsOwnPermission(): void
    {
        $this->assertStringContainsString(
            (string)$this->action()->getAclResource(),
            (string)file_get_contents(dirname(__DIR__, 4) . '/etc/acl.xml')
        );
    }

    private function execute(array $config): ActionResultInterface
    {
        return $this->action()->execute(CatalogFixture::ctx(), $config);
    }

    private function action(): CreateAttribute
    {
        $sets = new class extends AttributeSetOptionSource {
            public function __construct()
            {
            }

            protected function loadOptions(): array
            {
                return [['value' => '4', 'label' => 'Default'], ['value' => '9', 'label' => 'Bag']];
            }
        };
        $filter = new class extends TranslitUrl {
            public function __construct()
            {
            }

            public function filter($string)
            {
                return trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($string)), '-');
            }
        };
        return new CreateAttribute($this->creator, $sets, $filter);
    }
}
