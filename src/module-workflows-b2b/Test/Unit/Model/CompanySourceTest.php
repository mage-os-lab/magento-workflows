<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Test\Unit\Model;

use MageOS\Workflows\Model\Search\Field;
use MageOS\WorkflowsB2b\Model\CompanyFields;
use MageOS\WorkflowsB2b\Model\Search\CompanySource;
use MageOS\WorkflowsB2b\Test\Unit\Stub\CompanyTable;
use MageOS\WorkflowsB2b\Test\Unit\Stub\FakeCompanyOptions;
use PHPUnit\Framework\TestCase;

class CompanySourceTest extends TestCase
{
    public function testDescribesCompanies(): void
    {
        $options = new FakeCompanyOptions();
        $source = new CompanySource($options, new CompanyFields(new CompanyTable(), $options));
        $fields = $source->getFields();

        $this->assertSame(
            "(CASE main.status WHEN 1 THEN 'pending' WHEN 2 THEN 'approved' WHEN 3 THEN 'rejected' "
                . "WHEN 4 THEN 'blocked' END)",
            $fields['status']->column
        );
        $this->assertSame('approved', $fields['status']->getOptions()[1]['value']);
        $this->assertSame(Field::TEXT, $fields['internal_rating']->type);
        $this->assertSame(Field::NUMBER, $fields['credit_limit']->type);
        $this->assertSame(Field::DAY, $fields['review_on']->type);
        $this->assertSame(['website' => 'website_id', 'all' => true], $source->getScopeFields());
        $this->assertSame('MageOS_B2BCompany::company_manage', $source->getAclResource());
    }
}
