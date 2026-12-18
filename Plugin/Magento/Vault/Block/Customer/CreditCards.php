<?php

declare(strict_types=1);

namespace Mondu\Mondu\Plugin\Magento\Vault\Block\Customer;

use Magento\Vault\Block\Customer\CreditCards as Subject;
use Mondu\Mondu\Model\Ui\ConfigProvider;

/**
 * The Mondu account is shown on the Stored Payment Methods page, so the "You have no stored payment methods."
 * notice of Magento would contradict it.
 */
class CreditCards
{
    /**
     * @param ConfigProvider $configProvider
     */
    public function __construct(private readonly ConfigProvider $configProvider)
    {
    }

    /**
     * Drops the empty notice when the Mondu account is on the page.
     *
     * @param Subject $subject
     * @param string $html
     * @return string
     */
    public function afterToHtml(Subject $subject, $html)
    {
        if (count($subject->getPaymentTokens()) === 0 && $this->configProvider->isBuyerOnboardingEnabled()) {
            return '';
        }

        return $html;
    }
}
