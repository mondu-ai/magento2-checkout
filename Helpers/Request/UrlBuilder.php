<?php

declare(strict_types=1);

namespace Mondu\Mondu\Helpers\Request;

use Mondu\Mondu\Model\Ui\ConfigProvider;

class UrlBuilder
{
    /**
     * @param ConfigProvider $configProvider
     */
    public function __construct(private readonly ConfigProvider $configProvider)
    {
    }

    /**
     * Returns the API URL for listing all orders.
     *
     * @return string
     */
    public function getOrdersUrl(): string
    {
        return $this->build('orders');
    }

    /**
     * Returns the API URL for retrieving a specific order.
     *
     * @param string $orderUid
     * @return string
     */
    public function getOrderUrl(string $orderUid): string
    {
        return $this->build("orders/{$orderUid}");
    }

    /**
     * Returns the API URL for adjusting an existing order.
     *
     * @param string $orderUid
     * @return string
     */
    public function getOrderAdjustmentUrl(string $orderUid): string
    {
        return $this->build("orders/{$orderUid}/adjust");
    }

    /**
     * Returns the API URL for canceling an order.
     *
     * @param string $orderUid
     * @return string
     */
    public function getOrderCancelUrl(string $orderUid): string
    {
        return $this->build("orders/{$orderUid}/cancel");
    }

    /**
     * Returns the API URL for confirming an order.
     *
     * @param string $orderUid
     * @return string
     */
    public function getOrderConfirmUrl(string $orderUid): string
    {
        return $this->build("orders/{$orderUid}/confirm");
    }

    /**
     * Returns the API URL for retrieving order invoices.
     *
     * @param string $orderUid
     * @return string
     */
    public function getOrderInvoicesUrl(string $orderUid): string
    {
        return $this->build("orders/{$orderUid}/invoices");
    }

    /**
     * Returns the API URL for retrieving credit notes related to an invoice.
     *
     * @param string $invoiceUid
     * @return string
     */
    public function getInvoiceCreditNotesUrl(string $invoiceUid): string
    {
        return $this->build("invoices/{$invoiceUid}/credit_notes");
    }

    /**
     * Returns the API URL for retrieving available payment methods.
     *
     * @return string
     */
    public function getPaymentMethodsUrl(): string
    {
        return $this->build('payment_methods');
    }

    /**
     * Returns the API URL for the merchant's payment terms (net terms per country).
     *
     * The terms can be narrowed to one order source and/or one payment method.
     *
     * @param array $filters e.g. ['source' => 'async', 'payment_method' => 'invoice']
     * @return string
     */
    public function getPaymentTermsUrl(array $filters = []): string
    {
        $url = $this->build('payment_terms');

        return $filters ? $url . '?' . http_build_query($filters) : $url;
    }

    /**
     * Returns the API URL for webhook registration.
     *
     * @return string
     */
    public function getWebhooksUrl(): string
    {
        return $this->build('webhooks');
    }

    /**
     * Returns the API URL for retrieving webhook signing keys.
     *
     * @return string
     */
    public function getWebhookKeysUrl(): string
    {
        return $this->build('webhooks/keys');
    }

    /**
     * Returns the API URL for updating external info on an async order.
     *
     * @param string $orderUid
     * @return string
     */
    public function getUpdateExternalInfoUrl(string $orderUid): string
    {
        return $this->build("orders/{$orderUid}/update_external_info");
    }

    /**
     * Returns the API URL for listing plugin-triggered events.
     *
     * @return string
     */
    public function getPluginEventsUrl(): string
    {
        return $this->build('plugin/events');
    }

    /**
     * Returns the buyer hosted onboarding URL.
     *
     * @return string
     */
    public function getBuyerHostedOnboardingUrl(): string
    {
        return $this->build('buyers/hosted_onboarding');
    }

    /**
     * Returns the trade account URL.
     *
     * @return string
     */
    public function getTradeAccountUrl(): string
    {
        return $this->build('trade_account');
    }

    /**
     * Returns the buyer purchasing limit URL.
     *
     * @param string $buyerUuid
     * @return string
     */
    public function getBuyerPurchasingLimitUrl(string $buyerUuid): string
    {
        return $this->build("buyers/{$buyerUuid}/purchasing_limit");
    }

    /**
     * Returns the API URL for creating an async order.
     *
     * @return string
     */
    public function getCreateAsyncOrderUrl(): string
    {
        return $this->build('orders/create_async');
    }

    /**
     * Builds the full Mondu API URL based on the path and environment mode.
     *
     * @param string|null $path
     * @return string
     */
    private function build(?string $path = null): string
    {
        $baseUrl = $this->configProvider->isSandboxModeEnabled()
            ? ConfigProvider::SANDBOX_API_URL
            : ConfigProvider::API_URL;

        return $baseUrl . ($path ? '/' . $path : '');
    }
}
