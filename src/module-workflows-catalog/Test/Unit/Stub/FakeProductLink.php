<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Stub;

use Magento\Catalog\Api\Data\ProductLinkInterface;

class FakeProductLink implements ProductLinkInterface
{
    public function __construct(
        private ?string $sku = null,
        private ?string $linkType = null,
        private ?string $linkedSku = null,
        private ?int $position = null
    ) {
    }

    public function getSku()
    {
        return $this->sku;
    }

    public function setSku($sku)
    {
        $this->sku = $sku;
        return $this;
    }

    public function getLinkType()
    {
        return $this->linkType;
    }

    public function setLinkType($linkType)
    {
        $this->linkType = $linkType;
        return $this;
    }

    public function getLinkedProductSku()
    {
        return $this->linkedSku;
    }

    public function setLinkedProductSku($linkedProductSku)
    {
        $this->linkedSku = $linkedProductSku;
        return $this;
    }

    public function getLinkedProductType()
    {
        return null;
    }

    public function setLinkedProductType($linkedProductType)
    {
        return $this;
    }

    public function getPosition()
    {
        return $this->position;
    }

    public function setPosition($position)
    {
        $this->position = $position;
        return $this;
    }

    public function getExtensionAttributes()
    {
        return null;
    }

    public function setExtensionAttributes(
        \Magento\Catalog\Api\Data\ProductLinkExtensionInterface $extensionAttributes
    ) {
        return $this;
    }
}
