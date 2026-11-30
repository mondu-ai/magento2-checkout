<?php

declare(strict_types=1);

namespace Mondu\Mondu\Model;

use Exception;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Model\Method\Factory;
use Magento\Payment\Model\MethodInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\StoreResolver;
use Mondu\Mondu\Helpers\PayOnAccount;
use Mondu\Mondu\Helpers\PaymentMethod;
use Mondu\Mondu\Model\Payment\Mondu;

class PaymentMethodList
{
    /**
     * @var array
     */
    private array $paymentMethods = [];

    /**
     * @param Factory $methodFactory
     * @param PaymentMethod $paymentMethodHelper
     * @param StoreResolver $storeResolver
     * @param PayOnAccount $payOnAccount
     * @param CustomerSession $customerSession Proxied, see etc/di.xml
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly Factory $methodFactory,
        private readonly PaymentMethod $paymentMethodHelper,
        private readonly StoreResolver $storeResolver,
        private readonly PayOnAccount $payOnAccount,
        private readonly CustomerSession $customerSession,
        private readonly StoreManagerInterface $storeManager,
    ) {
    }

    /**
     * Returns Mondu payment method instance for the given code.
     *
     * @param string $method
     * @throws LocalizedException
     * @return MethodInterface
     */
    public function getPaymentMethod(string $method): MethodInterface
    {
        if (!isset($this->paymentMethods[$method])) {
            $this->paymentMethods[$method] = $this->methodFactory->create(Mondu::class)
                ->setCode($method);
        }

        return $this->paymentMethods[$method];
    }

    /**
     * Filters payment methods allowed for the current store.
     *
     * Pay on account is kept only for an approved Mondu buyer whose eligible terms include it.
     *
     * @param array $methods
     * @return array
     */
    public function filterMonduPaymentMethods(array $methods): array
    {
        $monduMethods = $this->paymentMethodHelper->getPayments();
        $monduAllowedMethods = $this->paymentMethodHelper->getAllowed((int) $this->storeResolver->getCurrentStoreId());
        $result = [];
        foreach ($methods as $key => $method) {
            if (in_array($key, $monduMethods, true) && !in_array($key, $monduAllowedMethods, true)) {
                continue;
            }
            if ($key === PayOnAccount::METHOD_CODE && !$this->isPayOnAccountAllowed()) {
                continue;
            }
            $result[$key] = $method;
        }

        return $result;
    }

    /**
     * Whether the logged-in customer may pay on account.
     *
     * @return bool
     */
    private function isPayOnAccountAllowed(): bool
    {
        try {
            $store = $this->storeManager->getStore();

            return $this->payOnAccount->isAllowed(
                (int) $this->customerSession->getCustomerId(),
                (int) $store->getWebsiteId(),
                (int) $store->getId()
            );
        } catch (Exception $e) {
            return false;
        }
    }
}
