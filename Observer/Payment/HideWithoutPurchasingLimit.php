<?php

declare(strict_types=1);

namespace Mondu\Mondu\Observer\Payment;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Store\Model\ScopeInterface;
use Mondu\Mondu\Helpers\BuyerStatus;
use Mondu\Mondu\Helpers\PaymentMethod;
use Throwable;

/**
 * Hides the Mondu payment methods from an approved buyer who has no purchasing limit left.
 *
 * Pay Now stays: the money is collected from the buyer's bank account right away, so it
 * does not depend on the purchasing limit.
 */
class HideWithoutPurchasingLimit implements ObserverInterface
{
    private const NOT_LIMITED = [PaymentMethod::MAPPING[PaymentMethod::PAY_NOW]];

    /**
     * Decisions per customer and website
     *
     * @var bool[]
     */
    private array $noLimit = [];

    /**
     * @param BuyerStatus $buyerStatus
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        private readonly BuyerStatus $buyerStatus,
        private readonly ScopeConfigInterface $scopeConfig,
    ) {
    }

    /**
     * Sets a Mondu method unavailable when the available purchasing limit of the buyer is 0.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $result = $event->getData('result');
        $method = $event->getData('method_instance');
        $quote = $event->getData('quote');

        if (!$result || !$result->getData('is_available') || !$method || !$quote instanceof CartInterface) {
            return;
        }
        // Every Mondu method code starts with "mondu", Pay Now and Pay on account included.
        if (!str_starts_with((string) $method->getCode(), 'mondu')) {
            return;
        }
        if (in_array($method->getCode(), self::NOT_LIMITED, true)) {
            return;
        }

        if ($this->hasNoLimit($quote)) {
            $result->setData('is_available', false);
        }
    }

    /**
     * Checks whether the customer of the quote is an approved buyer with an available limit of 0.
     *
     * @param CartInterface $quote
     * @return bool
     */
    private function hasNoLimit(CartInterface $quote): bool
    {
        $customerId = (int) $quote->getCustomerId();
        if ($customerId <= 0) {
            return false;
        }

        try {
            $store = $quote->getStore();
            $enabled = $this->scopeConfig->isSetFlag(
                'payment/mondu/buyer_onboarding_enabled',
                ScopeInterface::SCOPE_STORE,
                $store->getId()
            );
            if (!$enabled) {
                return false;
            }

            $websiteId = (int) $store->getWebsiteId();
            $key = $customerId . '_' . $websiteId;
            if (!isset($this->noLimit[$key])) {
                $buyer = $this->buyerStatus->getBuyerForCustomer($customerId, $websiteId);
                $this->noLimit[$key] = $buyer
                    && $buyer['state'] === BuyerStatus::STATE_ACCEPTED
                    && isset($buyer['max_purchase_value_cents'])
                    && (int) $buyer['max_purchase_value_cents'] <= 0;
            }

            return $this->noLimit[$key];
        } catch (Throwable $e) {
            return false;
        }
    }
}
