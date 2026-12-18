<?php

declare(strict_types=1);

namespace Mondu\Mondu\Model\Ui;

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Config\Model\ResourceModel\Config as ResourceConfig;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class ConfigProvider implements ConfigProviderInterface
{
    public const CODE = 'mondu';
    public const SEPA_CODE = 'mondusepa';
    public const INSTALLMENT_CODE = 'monduinstallment';
    public const INSTALLMENT_BY_INVOICE_CODE = 'monduinstallmentbyinvoice';
    public const PAY_NOW_CODE = 'mondupaynow';
    public const BILLING_STATEMENT_CODE = 'mondubillingstatement';

    public const API_URL = 'https://api.mondu.ai/api/v1';
    public const SANDBOX_API_URL = 'https://api.demo.mondu.ai/api/v1';

    /**
     * @deprecated 2.9.2 This constant will be removed in version 2.9.3 without replacement, see getSdkUrl()
     */
    public const SDK_URL = 'https://checkout.mondu.ai/widget.js';

    /**
     * @deprecated 2.9.2 This constant will be removed in version 2.9.3 without replacement, see getSdkUrl()
     */
    public const SANDBOX_SDK_URL = 'https://checkout.demo.mondu.ai/widget.js';

    public const AUTHORIZATION_STATE_FLOW = 'authorization_flow';

    /**
     * @var int|null
     */
    private ?int $contextCode = null;

    /**
     * @param EncryptorInterface $encryptor
     * @param ResourceConfig $resourceConfig
     * @param ScopeConfigInterface $scopeConfig
     * @param TypeListInterface $cacheTypeList
     * @param UrlInterface $urlBuilder
     * @param WriterInterface $writer
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly EncryptorInterface $encryptor,
        private readonly ResourceConfig $resourceConfig,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly TypeListInterface $cacheTypeList,
        private readonly UrlInterface $urlBuilder,
        private readonly WriterInterface $writer,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Returns the widget SDK URL based on the current mode.
     *
     * Nothing in this module uses it any more. Hyvä Checkout below 1.0.8 calls
     * it from its payment component, and a manual install bypasses the composer
     * conflict that would stop that pairing, so it stays for one release.
     *
     * @deprecated 2.9.2 This method will be removed in version 2.9.3 without replacement
     * @return string
     */
    public function getSdkUrl(): string
    {
        return $this->isSandboxModeEnabled() ? self::SANDBOX_SDK_URL : self::SDK_URL;
    }

    /**
     * Returns the current mode (sandbox or live).
     *
     * @return string
     */
    public function getMode(): string
    {
        return $this->isSandboxModeEnabled() ? 'sandbox' : 'live';
    }

    /**
     * Checks if sandbox mode is enabled.
     *
     * @return bool
     */
    public function isSandboxModeEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag('payment/mondu/sandbox', ScopeInterface::SCOPE_STORE, $this->contextCode);
    }

    /**
     * Checks if debug mode is enabled.
     *
     * @return bool
     */
    public function isDebugModeEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag('payment/mondu/debug', ScopeInterface::SCOPE_STORE, $this->contextCode);
    }

    /**
     * Returns the webhook endpoint URL for a store.
     *
     * @param int|null $storeId Store ID for multistore support (optional, uses contextCode if not provided)
     * @return string
     */
    public function getWebhookUrl(?int $storeId = null): string
    {
        $effectiveStoreId = $storeId ?? $this->contextCode;
        
        if ($effectiveStoreId !== null) {
            try {
                $store = $this->storeManager->getStore($effectiveStoreId);
                return $store->getBaseUrl(UrlInterface::URL_TYPE_WEB) . 'mondu/webhooks/index';
            } catch (NoSuchEntityException $e) {
                return $this->urlBuilder->getBaseUrl() . 'mondu/webhooks/index';
            }
        }
        
        return $this->urlBuilder->getBaseUrl() . 'mondu/webhooks/index';
    }

    /**
     * Returns the webhook endpoint URL for a website (same scope as API key).
     *
     * Uses the default store of that website for the base URL.
     *
     * @param int|null $websiteId Website ID (optional)
     * @return string
     */
    public function getWebhookUrlForWebsite(?int $websiteId = null): string
    {
        if ($websiteId === null) {
            return $this->getWebhookUrl(null);
        }
        try {
            $website = $this->storeManager->getWebsite($websiteId);
            $store = $website->getDefaultStore();
            if (!$store) {
                $stores = $website->getStores();
                $store = !empty($stores) ? reset($stores) : null;
            }
            if ($store) {
                return $store->getBaseUrl(UrlInterface::URL_TYPE_WEB) . 'mondu/webhooks/index';
            }
        } catch (NoSuchEntityException $e) {
            $this->logger->warning('Mondu: Could not resolve webhook URL for website', [
                'website_id' => $websiteId,
                'error' => $e->getMessage(),
            ]);
        }
        return $this->urlBuilder->getBaseUrl() . 'mondu/webhooks/index';
    }

    /**
     * Returns the configured API key.
     *
     * @param int|null $websiteId Optional website ID to get API key for specific website
     * @return string|null
     */
    public function getApiKey(?int $websiteId = null): ?string
    {
        // Use provided websiteId or get from context
        if ($websiteId === null) {
            $websiteId = $this->getWebsiteIdForContext();
        }

        if ($websiteId !== null) {
            return $this->scopeConfig->getValue(
                'payment/mondu/mondu_key',
                ScopeInterface::SCOPE_WEBSITE,
                $websiteId
            );
        }

        return $this->scopeConfig->getValue(
            'payment/mondu/mondu_key',
            ScopeConfigInterface::SCOPE_TYPE_DEFAULT
        );
    }

    /**
     * Checks if any Mondu payment method is enabled.
     *
     * @return bool
     */
    public function isActive(): bool
    {
        return $this->scopeConfig->isSetFlag('payment/mondu/active', ScopeInterface::SCOPE_STORE, $this->contextCode) ||
            $this->scopeConfig->isSetFlag(
                'payment/mondusepa/active',
                ScopeInterface::SCOPE_STORE,
                $this->contextCode
            ) ||
            $this->scopeConfig->isSetFlag(
                'payment/monduinstallment/active',
                ScopeInterface::SCOPE_STORE,
                $this->contextCode
            ) ||
            $this->scopeConfig->isSetFlag(
                'payment/monduinstallmentbyinvoice/active',
                ScopeInterface::SCOPE_STORE,
                $this->contextCode
            ) ||
            $this->scopeConfig->isSetFlag(
                'payment/mondupaynow/active',
                ScopeInterface::SCOPE_STORE,
                $this->contextCode
            ) ||
            $this->scopeConfig->isSetFlag(
                'payment/mondubillingstatement/active',
                ScopeInterface::SCOPE_STORE,
                $this->contextCode
            );
    }

    /**
     * Checks whether buyer onboarding is enabled.
     *
     * @return bool
     */
    public function isBuyerOnboardingEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(
            'payment/mondu/buyer_onboarding_enabled',
            ScopeInterface::SCOPE_STORE,
            $this->contextCode
        );
    }

    /**
     * Returns the buyer onboarding type.
     *
     * @return string
     */
    public function getBuyerOnboardingType(): string
    {
        return (string) $this->scopeConfig->getValue(
            'payment/mondu/buyer_onboarding_type',
            ScopeInterface::SCOPE_STORE,
            $this->contextCode
        ) ?: 'hosted_onboarding';
    }

    /**
     * Checks if Cron processing is enabled.
     *
     * @return bool
     */
    public function isCronEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag('payment/mondu/cron', ScopeInterface::SCOPE_STORE, $this->contextCode);
    }

    /**
     * Returns the order status used by Cron for filtering.
     *
     * @return string|null
     */
    public function getCronOrderStatus(): ?string
    {
        return $this->scopeConfig->getValue(
            'payment/mondu/cron_status',
            ScopeInterface::SCOPE_STORE,
            $this->contextCode
        );
    }

    /**
     * Checks whether an invoice is required for Cron processing.
     *
     * @return bool
     */
    public function isInvoiceRequiredCron(): bool
    {
        return $this->scopeConfig->isSetFlag(
            'payment/mondu/cron_require_invoice',
            ScopeInterface::SCOPE_STORE,
            $this->contextCode
        );
    }

    /**
     * Net terms the merchant lets buyers choose from for one payment method.
     *
     * Configured per method because a merchant's terms differ per method, and
     * order creation refuses the wrong pairing. Empty means the feature is off
     * for that method and the plugin sends no net term at all, so the Mondu
     * account keeps applying whatever it applies today.
     *
     * @param string $methodCode Magento payment method code, e.g. "mondu"
     * @param int|null $storeId
     * @return int[]
     */
    public function getAvailableNetTerms(string $methodCode, ?int $storeId = null): array
    {
        $configured = $this->scopeConfig->getValue(
            'payment/' . $methodCode . '/available_net_terms',
            ScopeInterface::SCOPE_STORE,
            $storeId ?? $this->contextCode
        );

        if ($configured === null || $configured === '') {
            return [];
        }

        $netTerms = [];
        foreach (explode(',', (string) $configured) as $value) {
            $value = trim($value);
            if ($value !== '' && ctype_digit($value)) {
                $netTerms[] = (int) $value;
            }
        }

        $netTerms = array_values(array_unique($netTerms));
        sort($netTerms);

        return $netTerms;
    }

    /**
     * Returns the PDF invoice download URL.
     *
     * @param string $orderUid
     * @param string $invoiceId
     * @return string
     */
    public function getPdfUrl(string $orderUid, string $invoiceId): string
    {
        return $this->urlBuilder->getBaseUrl() . 'mondu/index/invoice?' . http_build_query([
            'id' => $orderUid,
            'r' => $invoiceId,
            't' => $this->getPdfToken($orderUid, $invoiceId),
        ]);
    }

    /**
     * Returns the token that authorizes the download of one invoice PDF.
     *
     * The PDF link is sent to Mondu and fetched without a session, so the token is
     * what proves the link was issued here. It is an HMAC keyed with the Magento
     * deployment key, so rotating that key revokes every link issued before.
     *
     * @param string $orderUid
     * @param string $invoiceId
     * @return string
     */
    public function getPdfToken(string $orderUid, string $invoiceId): string
    {
        return $this->encryptor->hash('mondu_invoice_pdf|' . $orderUid . '|' . $invoiceId);
    }

    /**
     * GetConfig.
     *
     * @return array
     */
    public function getConfig(): array
    {
        $descriptionConfigMondu = $this->scopeConfig
            ->getValue('payment/mondu/description', ScopeInterface::SCOPE_STORE);
        $descriptionConfigMondusepa = $this->scopeConfig
            ->getValue('payment/mondusepa/description', ScopeInterface::SCOPE_STORE);
        $descriptionConfigMonduinstallment = $this->scopeConfig
            ->getValue('payment/monduinstallment/description', ScopeInterface::SCOPE_STORE);
        $descriptionConfigMonduinstallmentByInvoice = $this->scopeConfig
            ->getValue('payment/monduinstallmentbyinvoice/description', ScopeInterface::SCOPE_STORE);
        $descriptionConfigMonduPayNow = $this->scopeConfig
            ->getValue('payment/mondupaynow/description', ScopeInterface::SCOPE_STORE);

        $descriptionMondu = $descriptionConfigMondu
            ? __($descriptionConfigMondu) : '';
        $descriptionMondusepa = $descriptionConfigMondusepa
            ? __($descriptionConfigMondusepa) : '';
        $descriptionMonduinstallment = $descriptionConfigMonduinstallment
            ? __($descriptionConfigMonduinstallment) : '';
        $descriptionMonduinstallmentByInvoice = $descriptionConfigMonduinstallmentByInvoice
            ? __($descriptionConfigMonduinstallmentByInvoice) : '';
        $descriptionMonduPayNow = $descriptionConfigMonduPayNow
            ? __($descriptionConfigMonduPayNow) : '';
        $descriptionConfigBillingStatement = $this->scopeConfig
            ->getValue('payment/mondubillingstatement/description', ScopeInterface::SCOPE_STORE);
        $descriptionBillingStatement = $descriptionConfigBillingStatement
            ? __($descriptionConfigBillingStatement) : '';

        return [
            'payment' => [
                self::CODE => [
                    'monduCheckoutTokenUrl' => $this->urlBuilder->getUrl('mondu/payment_checkout/token'),
                    'description' => $descriptionMondu,
                    'title' => __($this->scopeConfig->getValue('payment/mondu/title', ScopeInterface::SCOPE_STORE)),
                ],
                self::SEPA_CODE => [
                    'monduCheckoutTokenUrl' => $this->urlBuilder->getUrl('mondu/payment_checkout/token'),
                    'description' => $descriptionMondusepa,
                    'title' => __($this->scopeConfig->getValue('payment/mondusepa/title', ScopeInterface::SCOPE_STORE)),
                ],
                self::INSTALLMENT_CODE => [
                    'monduCheckoutTokenUrl' => $this->urlBuilder->getUrl('mondu/payment_checkout/token'),
                    'description' => $descriptionMonduinstallment,
                    'title' => __($this->scopeConfig
                        ->getValue('payment/monduinstallment/title', ScopeInterface::SCOPE_STORE)),
                ],
                self::INSTALLMENT_BY_INVOICE_CODE => [
                    'monduCheckoutTokenUrl' => $this->urlBuilder->getUrl('mondu/payment_checkout/token'),
                    'description' => $descriptionMonduinstallmentByInvoice,
                    'title' => __($this->scopeConfig
                        ->getValue('payment/monduinstallmentbyinvoice/title', ScopeInterface::SCOPE_STORE)),
                ],
                self::PAY_NOW_CODE => [
                    'monduCheckoutTokenUrl' => $this->urlBuilder->getUrl('mondu/payment_checkout/token'),
                    'description' => $descriptionMonduPayNow,
                    'title' => __($this->scopeConfig
                                      ->getValue('payment/mondupaynow/title', ScopeInterface::SCOPE_STORE)),
                ],
                self::BILLING_STATEMENT_CODE => [
                    'monduCheckoutTokenUrl' => $this->urlBuilder->getUrl('mondu/payment_checkout/token'),
                    'description' => $descriptionBillingStatement,
                    'title' => __($this->scopeConfig
                                      ->getValue('payment/mondubillingstatement/title', ScopeInterface::SCOPE_STORE)),
                ],
            ],
        ];
    }

    /**
     * Updates webhook secret for a specific website or globally.
     *
     * @param string $webhookSecret
     * @param int|null $websiteId Website ID for per-website secret storage
     * @return $this
     */
    public function updateWebhookSecret($webhookSecret = "", ?int $websiteId = null): self
    {
        if ($websiteId !== null) {
            $scope = ScopeInterface::SCOPE_WEBSITES;
            $scopeId = $websiteId;
        } else {
            $scope = ScopeConfigInterface::SCOPE_TYPE_DEFAULT;
            $scopeId = 0;
        }

        $this->resourceConfig->saveConfig(
            'payment/mondu/' . $this->getMode() . '_webhook_secret',
            $this->encryptor->encrypt($webhookSecret),
            $scope,
            $scopeId
        );

        return $this;
    }

    /**
     * Returns the configured order status for new orders.
     *
     * @return string
     */
    public function getNewOrderStatus(): string
    {
        return $this->scopeConfig->getValue(
            'payment/mondu/order_status',
            ScopeInterface::SCOPE_STORE,
            $this->contextCode
        );
    }

    /**
     * Updates the order status for all Mondu payment methods.
     *
     * @return void
     */
    public function updateNewOrderStatus(): void
    {
        $status = $this->getNewOrderStatus();

        $this->writer->save('payment/mondusepa/order_status', $status);
        $this->writer->save('payment/monduinstallment/order_status', $status);
        $this->writer->save('payment/monduinstallmentbyinvoice/order_status', $status);
        $this->writer->save('payment/mondupaynow/order_status', $status);
        $this->writer->save('payment/mondubillingstatement/order_status', $status);
    }

    /**
     * Returns the decrypted webhook secret.
     *
     * @return string
     */
    public function getWebhookSecret(): string
    {
        $val = $this->scopeConfig->getValue(
            'payment/mondu/' . $this->getMode() . '_webhook_secret',
            ScopeInterface::SCOPE_STORE,
            $this->contextCode
        );

        return $this->encryptor->decrypt($val);
    }

    /**
     * Get send lines (if false Mondu plugin will not send order line information to api).
     *
     * @return bool
     */
    public function sendLines(): bool
    {
        return $this->scopeConfig->isSetFlag(
            'payment/mondu/send_lines',
            ScopeInterface::SCOPE_STORE,
            $this->contextCode
        );
    }

    /**
     * Get require invoice (if false Mondu plugin won't require invoice for shipping).
     *
     * @return bool
     */
    public function isInvoiceRequiredForShipping(): bool
    {
        return $this->scopeConfig->isSetFlag(
            'payment/mondu/require_invoice',
            ScopeInterface::SCOPE_STORE,
            $this->contextCode
        );
    }

    /**
     * Clears configuration cache.
     *
     * @return void
     */
    public function clearConfigurationCache(): void
    {
        $this->cacheTypeList->cleanType('config');
    }

    /**
     * Returns website ID for the current store context, if available.
     *
     * @return int|null
     */
    private function getWebsiteIdForContext(): ?int
    {
        if ($this->contextCode === null) {
            return null;
        }

        try {
            $store = $this->storeManager->getStore($this->contextCode);
            return (int) $store->getWebsiteId();
        } catch (NoSuchEntityException $e) {
            return null;
        }
    }

    /**
     * Sets context code ( for multiple stores ).
     *
     * @param int $storeId
     * @return void
     */
    public function setContextCode(int $storeId): void
    {
        $this->contextCode = $storeId;
    }
}
