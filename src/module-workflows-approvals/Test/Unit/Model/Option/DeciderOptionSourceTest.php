<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Test\Unit\Model\Option;

use MageOS\Workflows\Api\Data\OptionItemInterface;
use MageOS\Workflows\Model\Option\OptionSourcePool;
use MageOS\Workflows\Model\Webapi\OptionSourceProvider;
use MageOS\Workflows\Test\Unit\Stub\StubAuthorization;
use MageOS\WorkflowsApprovals\Model\Option\DeciderOptionSource;
use MageOS\WorkflowsApprovals\Model\PossibleDeciders;
use PHPUnit\Framework\TestCase;

class DeciderOptionSourceTest extends TestCase
{
    public function testWhoeverMayOnlyLookReadsWhoDecidesButGetsNoList(): void
    {
        $this->assertSame(['Dora Test (dora)'], $this->getLabels('dora', ['MageOS_Workflows::manage']));
        $this->assertSame([], $this->getLabels(null, ['MageOS_Workflows::manage']));
        $this->assertSame(['Dora Test (dora)', 'Emil Test (emil)'], $this->getLabels(null, []));
    }

    /**
     * @param string[] $denied
     * @return string[]
     */
    private function getLabels(?string $query, array $denied): array
    {
        $deciders = new class extends PossibleDeciders {
            public function __construct()
            {
            }

            public function getPeople(): array
            {
                return ['dora' => 'Dora Test (dora)', 'emil' => 'Emil Test (emil)'];
            }
        };
        $people = DeciderOptionSource::PEOPLE;
        $provider = new OptionSourceProvider(
            new OptionSourcePool([$people => new DeciderOptionSource($deciders, $people)]),
            new StubAuthorization($denied)
        );

        return array_map(
            static fn (OptionItemInterface $option): string => $option->getLabel(),
            $provider->getOptions($people, $query)
        );
    }
}
