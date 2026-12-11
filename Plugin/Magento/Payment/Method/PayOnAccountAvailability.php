<?php

declare(strict_types=1);

namespace Mondu\Mondu\Plugin\Magento\Payment\Method;

use Magento\Quote\Api\Data\CartInterface;
use Mondu\Mondu\Helpers\PayOnAccount;
use Mondu\Mondu\Model\Payment\MonduBillingStatement;
use Throwable;

/**
 * Makes Pay on account unavailable to every customer who may not pay on account.
 *
 * The decision uses the customer of the quote, not the storefront session, so the storefront
 * checkout, the REST API and headless storefronts list the method for the same customers. Magento
 * checks the availability again before it places the order.
 */
class PayOnAccountAvailability
{
    /**
     * @param PayOnAccount $payOnAccount
     */
    public function __construct(private readonly PayOnAccount $payOnAccount)
    {
    }

    /**
     * Keeps the method available only for an approved buyer who may pay on account.
     *
     * @param MonduBillingStatement $subject
     * @param bool $result
     * @param CartInterface|null $quote
     * @return bool
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterIsAvailable(MonduBillingStatement $subject, $result, ?CartInterface $quote = null): bool
    {
        if (!$result || $quote === null) {
            return false;
        }

        try {
            $store = $quote->getStore();

            return $this->payOnAccount->isAllowed(
                (int) $quote->getCustomerId(),
                (int) $store->getWebsiteId(),
                (int) $store->getId()
            );
        } catch (Throwable $e) {
            return false;
        }
    }
}
