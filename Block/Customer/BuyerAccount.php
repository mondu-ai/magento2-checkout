<?php

declare(strict_types=1);

namespace Mondu\Mondu\Block\Customer;

use IntlDateFormatter;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Mondu\Mondu\Controller\Buyer\Index;
use Mondu\Mondu\Helpers\BuyerStatus;
use Mondu\Mondu\Model\Ui\ConfigProvider;
use Mondu\Mondu\Service\BuyerLimitRefresher;

/**
 * The Mondu account section on the Stored Payment Methods page and the Digital Trade Account banner on the
 * account dashboard.
 */
class BuyerAccount extends Template
{
    private const GDPR_URL = 'https://www.mondu.ai/gdpr-notification-for-buyers/';
    private const GDPR_URL_UK = 'https://www.mondu.ai/en-gb/gdpr-notification-for-buyers/';
    private const GDPR_URLS = [
        'de' => 'https://www.mondu.ai/de/gdpr-notification-for-buyers/',
        'nl' => 'https://www.mondu.ai/nl/gdpr-notification-for-buyers/',
        'fr' => 'https://www.mondu.ai/fr/reglement-general-sur-la-protection-des-donnees-pour-les-acheteurs/',
        'it' => 'https://www.mondu.ai/it/gdpr-notifica-per-acquirenti/',
        'es' => 'https://www.mondu.ai/es/rgpd-notificacion-para-compradores/',
    ];

    /**
     * Buyer of the logged in customer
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
     * @param Context $context
     * @param CustomerSession $customerSession
     * @param BuyerStatus $buyerStatus
     * @param ConfigProvider $configProvider
     * @param StoreManagerInterface $storeManager
     * @param PriceCurrencyInterface $priceCurrency
     * @param SerializerInterface $serializer
     * @param BuyerLimitRefresher $limitRefresher
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly CustomerSession $customerSession,
        private readonly BuyerStatus $buyerStatus,
        private readonly ConfigProvider $configProvider,
        private readonly StoreManagerInterface $storeManager,
        private readonly PriceCurrencyInterface $priceCurrency,
        private readonly SerializerInterface $serializer,
        private readonly BuyerLimitRefresher $limitRefresher,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Renders nothing when buyer onboarding is off or nobody is logged in.
     *
     * @return string
     */
    protected function _toHtml(): string
    {
        if (!$this->customerSession->isLoggedIn() || !$this->configProvider->isBuyerOnboardingEnabled()) {
            return '';
        }

        if ($this->getData('banner_only') && !$this->isBannerVisible()) {
            return '';
        }

        return parent::_toHtml();
    }

    /**
     * Returns the buyer of the logged in customer, with a fresh purchasing limit.
     *
     * @return array|null
     */
    public function getBuyerData(): ?array
    {
        if ($this->buyerLoaded) {
            return $this->buyer;
        }

        $customerId = (int) $this->customerSession->getCustomerId();
        $store = $this->storeManager->getStore();
        $websiteId = (int) $store->getWebsiteId();
        $buyer = $this->buyerStatus->getBuyerForCustomer($customerId, $websiteId);

        $refreshed = !$this->getData('banner_only')
            && $this->limitRefresher->refreshIfStale($buyer, (int) $store->getId(), $websiteId);
        if ($refreshed) {
            $buyer = $this->buyerStatus->getBuyerForCustomer($customerId, $websiteId);
        }

        $this->buyer = $buyer;
        $this->buyerLoaded = true;
        return $buyer;
    }

    /**
     * Returns the onboarding state of the logged in customer, 'none' before the first application.
     *
     * @return string
     */
    public function getBuyerState(): string
    {
        $buyer = $this->getBuyerData();
        return $buyer ? $buyer['state'] : 'none';
    }

    /**
     * Returns the configured onboarding type.
     *
     * @return string
     */
    public function getOnboardingType(): string
    {
        return $this->configProvider->getBuyerOnboardingType();
    }

    /**
     * Checks whether the customer can still apply.
     *
     * @return bool
     */
    public function canApply(): bool
    {
        return in_array($this->getBuyerState(), ['none', BuyerStatus::STATE_INITIATED], true);
    }

    /**
     * The Digital Trade Account banner is shown until the customer has applied.
     *
     * @return bool
     */
    public function isBannerVisible(): bool
    {
        return $this->getOnboardingType() === 'trade_account' && $this->canApply();
    }

    /**
     * Returns the URL the application is sent to.
     *
     * @return string
     */
    public function getApplyUrl(): string
    {
        return $this->getUrl('mondu/buyer/apply');
    }

    /**
     * Returns the URL of the Mondu account section.
     *
     * @return string
     */
    public function getAccountUrl(): string
    {
        return $this->getUrl(Index::ACCOUNT_PATH, ['_fragment' => 'mondu-account']);
    }

    /**
     * Formats an amount in cents in the store currency.
     *
     * @param int|null $cents
     * @return string
     */
    public function formatCents(?int $cents): string
    {
        if ($cents === null) {
            return '-';
        }
        return $this->priceCurrency->format($cents / 100, false);
    }

    /**
     * Returns the payment methods and net terms Mondu allows for the buyer.
     *
     * @return array
     */
    public function getEligibleTerms(): array
    {
        $buyer = $this->getBuyerData();
        if (!$buyer || empty($buyer['eligible_terms'])) {
            return [];
        }

        try {
            return $this->serializer->unserialize($buyer['eligible_terms']);
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Returns the URL of the Mondu GDPR notice for buyers.
     *
     * The UK notice is used when the default country of the store view is the United Kingdom, otherwise the
     * notice in the language of the store view, English when Mondu has none in that language.
     *
     * @return string
     */
    public function getGdprUrl(): string
    {
        $country = $this->_scopeConfig->getValue(
            DirectoryHelper::XML_PATH_DEFAULT_COUNTRY,
            ScopeInterface::SCOPE_STORE
        );
        if ($country === 'GB') {
            return self::GDPR_URL_UK;
        }

        $locale = (string) $this->_scopeConfig->getValue(
            DirectoryHelper::XML_PATH_DEFAULT_LOCALE,
            ScopeInterface::SCOPE_STORE
        );

        return self::GDPR_URLS[strtok($locale, '_')] ?? self::GDPR_URL;
    }

    /**
     * Returns when the purchasing limit was last updated, in the timezone of the store view.
     *
     * @return string
     */
    public function getLastUpdated(): string
    {
        $updatedAt = $this->getBuyerData()['purchasing_limit_updated_at'] ?? null;
        if (!$updatedAt) {
            return '';
        }

        return $this->_localeDate->formatDateTime($updatedAt, IntlDateFormatter::MEDIUM, IntlDateFormatter::MEDIUM);
    }
}
