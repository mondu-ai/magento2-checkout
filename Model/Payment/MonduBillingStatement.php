<?php

declare(strict_types=1);

namespace Mondu\Mondu\Model\Payment;

use Magento\Payment\Model\InfoInterface;
use Magento\Payment\Model\Method\AbstractMethod;
use Magento\Store\Model\ScopeInterface;
use Mondu\Mondu\Block\Info;

class MonduBillingStatement extends AbstractMethod
{
    public const PAYMENT_METHOD_MONDU_CODE = 'mondubillingstatement';

    /**
     * @var string
     */
    protected $_code = 'mondubillingstatement';

    /**
     * @var bool
     */
    protected $_canUseInternal = true;

    /**
     * Shows the net term the order is settled on in the order view, emails and invoice PDF.
     *
     * @var string
     */
    protected $_infoBlockType = Info::class;

    /**
     * Authorize.
     *
     * @param InfoInterface $payment
     * @param float $amount
     * @return $this|MonduBillingStatement
     */
    public function authorize(InfoInterface $payment, $amount)
    {
        return $this;
    }

    /**
     * SetCode.
     *
     * @param string $code
     * @return $this
     */
    public function setCode($code)
    {
        $this->_code = $code;
        return $this;
    }

    /**
     * CanUseForCountry.
     *
     * @param string $country
     * @return bool
     */
    public function canUseForCountry($country)
    {
        $storeId = $this->getStore();

        $path = 'payment/' . 'mondu' . '/' . 'specificcountry';
        $availableCountries = $this->_scopeConfig
            ->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);
        $allowSpecific = $this->_scopeConfig
            ->getValue('payment/mondu/allowspecific', ScopeInterface::SCOPE_STORE, $storeId);

        if ($allowSpecific == 1) {
            $availableCountries = explode(',', $availableCountries);
            if (!in_array($country, $availableCountries, true)) {
                return false;
            }
        }

        return true;
    }
}
