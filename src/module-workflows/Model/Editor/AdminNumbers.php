<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Editor;

use Magento\Framework\Locale\ResolverInterface;
use MageOS\Workflows\Api\EditorConfigProviderInterface;

/**
 * How the signed-in person writes numbers: 1.000,50 in German. The editor turns that into 1000.50,
 * the only way numbers are stored.
 */
class AdminNumbers implements EditorConfigProviderInterface
{
    public function __construct(
        private readonly ResolverInterface $localeResolver
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getConfig(): array
    {
        $formatter = $this->getFormatter();

        return ['numbers' => [
            'locale' => str_replace('_', '-', (string) $this->localeResolver->getLocale()),
            'decimal' => $formatter->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL),
            'group' => $formatter->getSymbol(\NumberFormatter::GROUPING_SEPARATOR_SYMBOL),
        ]];
    }

    /**
     * @return string "49.90" or "49,90"
     */
    public function getExample(): string
    {
        $formatter = $this->getFormatter();
        $formatter->setAttribute(\NumberFormatter::FRACTION_DIGITS, 2);

        return (string) $formatter->format(49.9);
    }

    private function getFormatter(): \NumberFormatter
    {
        return new \NumberFormatter((string) $this->localeResolver->getLocale() ?: 'en_US', \NumberFormatter::DECIMAL);
    }
}
