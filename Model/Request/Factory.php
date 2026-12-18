<?php

declare(strict_types=1);

namespace Mondu\Mondu\Model\Request;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\ObjectManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Mondu\Mondu\Helpers\HeadersHelper;
use Mondu\Mondu\Helpers\Logger\Logger as MonduFileLogger;
use Mondu\Mondu\Helpers\ModuleHelper;
use Mondu\Mondu\Model\Ui\ConfigProvider;

class Factory
{
    public const TRANSACTIONS_REQUEST_METHOD = 'CREATE_ORDER';
    public const TRANSACTION_CONFIRM_METHOD = 'GET_ORDER';
    public const SHIP_ORDER = 'CREATE_INVOICE';
    public const CANCEL = 'CANCEL_ORDER';
    public const MEMO = 'CREATE_CREDIT_NOTE';
    public const WEBHOOKS_KEYS_REQUEST_METHOD = 'GET_WEBHOOK_KEY';
    public const WEBHOOKS_REQUEST_METHOD = 'CREATE_WEBHOOK';
    public const ADJUST_ORDER = 'ADJUST_ORDER_2';
    public const EDIT_ORDER = 'ADJUST_ORDER';
    public const PAYMENT_METHODS = 'GET_PAYMENT_METHODS';
    public const PAYMENT_TERMS = 'GET_PAYMENT_TERMS';
    public const ORDER_INVOICES = 'GET_ORDER_INVOICES';
    public const ERROR_EVENTS = 'CREATE_PLUGIN_EVENTS';
    public const CONFIRM_ORDER = 'CONFIRM_ORDER';
    public const HOSTED_ONBOARDING = 'CREATE_HOSTED_ONBOARDING';
    public const TRADE_ACCOUNT = 'CREATE_TRADE_ACCOUNT';
    public const PURCHASING_LIMIT = 'GET_PURCHASING_LIMIT';
    public const CREATE_ASYNC_ORDER = 'CREATE_ASYNC_ORDER';
    public const UPDATE_EXTERNAL_INFO = 'UPDATE_EXTERNAL_INFO';
    public const ASYNC_ORDER_SUPPORT = 'CHECK_ASYNC_ORDER_SUPPORT';

    /**
     * @var array
     */
    private array $invokableClasses = [
        self::TRANSACTIONS_REQUEST_METHOD => Transactions::class,
        self::TRANSACTION_CONFIRM_METHOD => Confirm::class,
        self::SHIP_ORDER => Ship::class,
        self::CANCEL => Cancel::class,
        self::MEMO => Memo::class,
        self::WEBHOOKS_KEYS_REQUEST_METHOD => Webhooks\Keys::class,
        self::WEBHOOKS_REQUEST_METHOD => Webhooks::class,
        self::ADJUST_ORDER => Adjust::class,
        self::EDIT_ORDER => Edit::class,
        self::PAYMENT_METHODS => PaymentMethods::class,
        self::PAYMENT_TERMS => PaymentTerms::class,
        self::ORDER_INVOICES => OrderInvoices::class,
        self::ERROR_EVENTS => ErrorEvents::class,
        self::CONFIRM_ORDER => ConfirmOrder::class,
        self::HOSTED_ONBOARDING => HostedOnboarding::class,
        self::TRADE_ACCOUNT => TradeAccount::class,
        self::PURCHASING_LIMIT => PurchasingLimit::class,
        self::CREATE_ASYNC_ORDER => CreateAsyncOrder::class,
        self::UPDATE_EXTERNAL_INFO => UpdateExternalInfo::class,
        self::ASYNC_ORDER_SUPPORT => AsyncOrderSupport::class,
    ];

    /**
     * @param ConfigProvider $configProvider
     * @param HeadersHelper $headersHelper
     * @param ModuleHelper $moduleHelper
     * @param MonduFileLogger $monduFileLogger
     * @param ObjectManagerInterface $objectManager
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly ConfigProvider $configProvider,
        private readonly HeadersHelper $headersHelper,
        private readonly ModuleHelper $moduleHelper,
        private readonly MonduFileLogger $monduFileLogger,
        private readonly ObjectManagerInterface $objectManager,
        private readonly StoreManagerInterface $storeManager,
    ) {
    }

    /**
     * Create class using object manager.
     *
     * @param string $method
     * @param int|null $storeId Store ID for multistore support
     * @param int|null $websiteId Website ID so webhook URL uses website scope (same as API key)
     * @throws LocalizedException
     * @return RequestInterface
     */
    public function create(string $method, ?int $storeId = null, ?int $websiteId = null): RequestInterface
    {
        $className = $this->invokableClasses[$method] ?? null;
        if ($className === null) {
            throw new LocalizedException(__('%1 method is not supported.'));
        }

        $storeIdForContext = $storeId;
        if ($storeIdForContext === null && $websiteId !== null) {
            try {
                $website = $this->storeManager->getWebsite($websiteId);
                $store = $website->getDefaultStore();
                if ($store) {
                    $storeIdForContext = (int) $store->getId();
                }
            } catch (NoSuchEntityException $e) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock
                // leave storeIdForContext null
            }
        }
        if ($storeIdForContext !== null) {
            $this->configProvider->setContextCode($storeIdForContext);
        }

        /** @var RequestInterface $model */
        $model = $this->objectManager->create($className);
        $model->setCommonHeaders($this->headersHelper->getHeaders())
            ->setEnvironmentInformation($this->moduleHelper->getEnvironmentInformation())
            ->setRequestOrigin($method);

        if (method_exists($model, 'setLogger')) {
            $model->setLogger($this->monduFileLogger);
        }

        if ($storeId !== null && method_exists($model, 'setStoreId')) {
            $model->setStoreId($storeId);
        }

        if ($websiteId !== null && method_exists($model, 'setWebsiteId')) {
            $model->setWebsiteId($websiteId);
        }

        if ($method !== self::ERROR_EVENTS) {
            $model->setErrorEventsHandler($this->create(self::ERROR_EVENTS, $storeId));
        }

        return $model;
    }
}
