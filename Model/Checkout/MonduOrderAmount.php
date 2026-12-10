<?php

declare(strict_types=1);

namespace Mondu\Mondu\Model\Checkout;

/**
 * Compares the amount Mondu approved with the total of the Magento order placed for it.
 *
 * The cart stays editable while the buyer is on Mondu's checkout, so the order placed on
 * return can be for a different total than the one Mondu approved. Such an order must not
 * be placed.
 */
class MonduOrderAmount
{
    /**
     * Returns the reason the Mondu order does not cover the given total, or null if it does.
     *
     * A Mondu order without an amount or currency counts as not matching.
     *
     * @param float $baseGrandTotal
     * @param string|null $baseCurrencyCode
     * @param array $monduOrder The "order" object of a Mondu order response.
     * @return array|null
     */
    public function getMismatch(float $baseGrandTotal, ?string $baseCurrencyCode, array $monduOrder): ?array
    {
        $magentoCents = (int) round($baseGrandTotal * 100);
        $monduCents = isset($monduOrder['real_price_cents']) && is_numeric($monduOrder['real_price_cents'])
            ? (int) $monduOrder['real_price_cents']
            : null;
        $monduCurrency = isset($monduOrder['currency']) ? (string) $monduOrder['currency'] : null;

        $sameCurrency = $monduCurrency !== null && strcasecmp($monduCurrency, (string) $baseCurrencyCode) === 0;
        if ($sameCurrency && $monduCents === $magentoCents) {
            return null;
        }

        return [
            'magento_cents' => $magentoCents,
            'magento_currency' => $baseCurrencyCode,
            'mondu_cents' => $monduCents,
            'mondu_currency' => $monduCurrency,
        ];
    }
}
