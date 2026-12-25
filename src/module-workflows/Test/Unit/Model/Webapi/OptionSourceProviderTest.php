<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Webapi;

use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\OptionSourceInterface;
use MageOS\Workflows\Model\Option\OptionSourcePool;
use MageOS\Workflows\Model\Webapi\OptionSourceProvider;
use MageOS\Workflows\Api\Data\OptionItemInterface;
use MageOS\Workflows\Model\Option\AbstractOptionSource;
use MageOS\Workflows\Test\Unit\Stub\StubAuthorization;
use PHPUnit\Framework\TestCase;

/**
 * GET /V1/workflows/meta/options resolves one source via the pool, projects to
 * DTOs, and 404s an unknown source code.
 */
class OptionSourceProviderTest extends TestCase
{
    private function source(string $code, array $options): OptionSourceInterface
    {
        return new class ($code, $options) implements OptionSourceInterface {
            public array $lastQuery = [];

            public function __construct(private readonly string $code, private readonly array $options)
            {
            }

            public function getCode(): string
            {
                return $this->code;
            }

            public function fetch(?string $query = null): array
            {
                $this->lastQuery[] = $query;
                return $this->options;
            }

            public function all(): array
            {
                return $this->options;
            }

            public function hasValue(string $value): bool
            {
                foreach ($this->options as $option) {
                    if (($option['value'] ?? null) === $value) {
                        return true;
                    }
                }
                return false;
            }
        };
    }

    public function testResolvesSourceToDtos(): void
    {
        $pool = new OptionSourcePool([
            'order_statuses' => $this->source('order_statuses', [
                ['value' => 'processing', 'label' => 'Processing'],
                ['value' => 'complete', 'label' => 'Complete'],
            ]),
        ]);

        $items = (new OptionSourceProvider($pool, new StubAuthorization()))->getOptions('order_statuses', 'proc');

        $this->assertCount(2, $items);
        $this->assertSame('processing', $items[0]->getValue());
        $this->assertSame('Processing', $items[0]->getLabel());
    }

    public function testUnknownSource404s(): void
    {
        $this->expectException(NoSuchEntityException::class);
        (new OptionSourceProvider(new OptionSourcePool([]), new StubAuthorization()))->getOptions('nope');
    }

    public function testWhoMayOnlyLookGetsTheNameOfASavedValue(): void
    {
        $provider = new OptionSourceProvider(
            new OptionSourcePool(['groups' => new class extends AbstractOptionSource {
                public function getCode(): string
                {
                    return 'groups';
                }

                protected function loadOptions(): array
                {
                    return [['value' => '1', 'label' => 'General'], ['value' => '12', 'label' => 'VIP']];
                }
            }]),
            new StubAuthorization(['MageOS_Workflows::manage'])
        );
        $names = static fn (?string $query): array => array_map(
            static fn (OptionItemInterface $item): string => $item->getLabel(),
            $provider->getOptions('groups', $query)
        );

        $this->assertSame(['General'], $names('1'));
        $this->assertSame([], $names(null));
        $this->assertSame([], $names('VIP'));
    }
}
