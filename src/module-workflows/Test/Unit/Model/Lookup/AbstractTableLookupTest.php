<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Lookup;

use Magento\Framework\DB\Select;
use MageOS\Workflows\Model\Lookup\AbstractTableLookup;
use MageOS\Workflows\Test\Unit\Stub\RecordingResourceConnection;
use PHPUnit\Framework\TestCase;

class AbstractTableLookupTest extends TestCase
{
    public function testAQuestionMarkIsPartOfWhatIsSearched(): void
    {
        // Like Magento's, it takes "?" for a value unless it is told otherwise
        $select = new class extends Select {
            public string $sql = '';

            public function __construct()
            {
            }

            /**
             * @inheritDoc
             */
            public function where($cond, $value = null, $type = null)
            {
                $this->sql = $type === self::TYPE_CONDITION ? $cond : str_replace('?', "'" . $value . "'", $cond);
                return $this;
            }
        };
        $lookup = new class (new RecordingResourceConnection()) extends AbstractTableLookup {
            public function filter(Select $select, string $query): void
            {
                $this->whereAny($select, ["main.name LIKE '" . $this->contains($query) . "'", 'main.id = 1']);
            }

            protected function getSelect(): Select
            {
                throw new \LogicException('Not needed here');
            }

            protected function getIdField(): string
            {
                return 'id';
            }

            protected function getLabel(array $row): string
            {
                return '';
            }
        };
        $lookup->filter($select, 'Why? 100%');

        $this->assertSame("main.name LIKE '%Why? 100\\%%' OR main.id = 1", $select->sql);
    }
}
