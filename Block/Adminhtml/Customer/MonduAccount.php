<?php

declare(strict_types=1);

namespace Mondu\Mondu\Block\Adminhtml\Customer;

use IntlDateFormatter;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Mondu\Mondu\Helpers\BuyerStatus;

/**
 * The Mondu account of the customer on the Customer View tab: onboarding state and purchasing limit.
 */
class MonduAccount extends Template
{
    /**
     * Buyer of the customer
     *
     * @var array|null
     */
    private ?array $buyer = null;

    /**
     * Whether the buyer was loaded
     *
     * @var bool
     */
    private bool $buyerLoaded = false;

    /**
     * Website of the customer
     *
     * @var int
     */
    private int $websiteId = 0;

    /**
     * @param Context $context
     * @param CustomerRepositoryInterface $customerRepository
     * @param BuyerStatus $buyerStatus
     * @param PriceCurrencyInterface $priceCurrency
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly BuyerStatus $buyerStatus,
        private readonly PriceCurrencyInterface $priceCurrency,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Renders nothing for customers without a Mondu account.
     *
     * @return string
     */
    protected function _toHtml(): string
    {
        return $this->getBuyer() ? parent::_toHtml() : '';
    }

    /**
     * Returns the buyer of the customer being edited.
     *
     * @return array|null
     */
    public function getBuyer(): ?array
    {
        if ($this->buyerLoaded) {
            return $this->buyer;
        }
        $this->buyerLoaded = true;

        $customerId = (int) $this->getRequest()->getParam('id');
        if (!$customerId) {
            return null;
        }

        try {
            $this->websiteId = (int) $this->customerRepository->getById($customerId)->getWebsiteId();
        } catch (LocalizedException $e) {
            return null;
        }

        $this->buyer = $this->buyerStatus->getBuyerForCustomer($customerId, $this->websiteId);
        return $this->buyer;
    }

    /**
     * Returns the label of the onboarding state.
     *
     * @return string
     */
    public function getStateLabel(): string
    {
        $labels = [
            BuyerStatus::STATE_INITIATED => __('Application started'),
            BuyerStatus::STATE_PENDING => __('Pending'),
            BuyerStatus::STATE_ACCEPTED => __('Approved'),
            BuyerStatus::STATE_DECLINED => __('Declined'),
        ];
        $state = (string) ($this->getBuyer()['state'] ?? '');

        return (string) ($labels[$state] ?? $state);
    }

    /**
     * Checks whether the buyer is approved.
     *
     * @return bool
     */
    public function isApproved(): bool
    {
        return ($this->getBuyer()['state'] ?? '') === BuyerStatus::STATE_ACCEPTED;
    }

    /**
     * Formats an amount in cents in the currency of the customer's website.
     *
     * @param int|string|null $cents
     * @return string
     */
    public function formatCents($cents): string
    {
        if ($cents === null || $cents === '') {
            return '-';
        }

        try {
            $storeId = (int) $this->_storeManager->getWebsite($this->websiteId)->getDefaultStore()->getId();
        } catch (LocalizedException $e) {
            $storeId = null;
        }

        return $this->priceCurrency->format((int) $cents / 100, false, 2, $storeId);
    }

    /**
     * Returns when the purchasing limit was last updated, in the timezone configured for the shop.
     *
     * @return string
     */
    public function getLastUpdated(): string
    {
        $updatedAt = $this->getBuyer()['purchasing_limit_updated_at'] ?? null;
        if (!$updatedAt) {
            return '';
        }

        return $this->_localeDate->formatDateTime($updatedAt, IntlDateFormatter::MEDIUM, IntlDateFormatter::MEDIUM);
    }
}
