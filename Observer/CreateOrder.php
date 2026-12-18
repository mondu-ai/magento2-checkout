<?php

declare(strict_types=1);

namespace Mondu\Mondu\Observer;

use Exception;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Event\Observer;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Mondu\Mondu\Helpers\AdminOrder;
use Mondu\Mondu\Helpers\ContextHelper;
use Mondu\Mondu\Helpers\Log as MonduLogHelper;
use Mondu\Mondu\Helpers\Logger\Logger as MonduFileLogger;
use Mondu\Mondu\Helpers\MonduTransactionItem;
use Mondu\Mondu\Helpers\OrderHelper;
use Mondu\Mondu\Helpers\PaymentMethod as PaymentMethodHelper;
use Mondu\Mondu\Model\Checkout\CartChangedException;
use Mondu\Mondu\Model\Checkout\MonduOrderAmount;
use Mondu\Mondu\Model\Checkout\OrderUuidContext;
use Mondu\Mondu\Model\Request\Factory as RequestFactory;

class CreateOrder extends MonduObserver
{
    /**
     * @var string
     */
    protected string $name = 'CreateOrder';

    /**
     * @param ContextHelper $contextHelper
     * @param MonduFileLogger $monduFileLogger
     * @param PaymentMethodHelper $paymentMethodHelper
     * @param CheckoutSession $checkoutSession
     * @param MonduLogHelper $monduLogHelper
     * @param MonduTransactionItem $monduTransactionItem
     * @param OrderHelper $orderHelper
     * @param RequestFactory $requestFactory
     * @param OrderRepositoryInterface $orderRepository
     * @param OrderUuidContext $orderUuidContext
     * @param AdminOrder $adminOrder
     * @param MonduOrderAmount $monduOrderAmount
     */
    public function __construct(
        ContextHelper $contextHelper,
        MonduFileLogger $monduFileLogger,
        PaymentMethodHelper $paymentMethodHelper,
        private readonly CheckoutSession $checkoutSession,
        private readonly MonduLogHelper $monduLogHelper,
        private readonly MonduTransactionItem $monduTransactionItem,
        private readonly OrderHelper $orderHelper,
        private readonly RequestFactory $requestFactory,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderUuidContext $orderUuidContext,
        private readonly AdminOrder $adminOrder,
        private readonly MonduOrderAmount $monduOrderAmount,
    ) {
        parent::__construct($contextHelper, $monduFileLogger, $paymentMethodHelper);
    }

    /**
     * Creates or adjusts a Mondu order based on order context.
     *
     * @param Observer $observer
     * @throws LocalizedException
     * @return void
     */
    public function _execute(Observer $observer): void
    {
        $orderUid = $this->orderUuidContext->getOrderUuid() ?? $this->checkoutSession->getMonduid();
        /** @var OrderInterface $order */
        $order = $observer->getEvent()->getOrder();
        $payment = $order->getPayment();
        $createMonduDatabaseRecord = true;

        if ($this->adminOrder->isNewAdminOrder($order)) {
            // There is no checkout session to confirm: a new admin order goes to
            // Mondu through create_async, see CreateAsyncOrder.
            $this->monduFileLogger->info(
                'New admin order, left to CreateAsyncOrder',
                ['orderNumber' => $order->getIncrementId()]
            );
            return;
        }

        $isEditOrder = $this->adminOrder->isEdit($order);
        $isMondu = $this->paymentMethodHelper->isMondu($payment);

        if ($isEditOrder && !$isMondu) {
            // checks if order with Mondu payment method was changed to other payment method and cancels Mondu order.
            $this->orderHelper->handlePaymentMethodChange($order);
        }

        if (!$isMondu) {
            $this->monduFileLogger->info(
                'Not a Mondu order, skipping',
                ['orderNumber' => $order->getIncrementId()]
            );
            return;
        }

        if ($isEditOrder) {
            $this->monduFileLogger
                ->info(
                    'Order has parent id, adjusting order in Mondu. ',
                    ['orderNumber' => $order->getIncrementId()]
                );
            $this->orderHelper->handleOrderAdjustment($order);
            $orderUid = $order->getMonduReferenceId();
            $createMonduDatabaseRecord = false;
        }

        try {
            $storeId = (int) $order->getStoreId();
            $orderData = $this->requestFactory->create(RequestFactory::TRANSACTION_CONFIRM_METHOD, $storeId)
                ->setValidate(true)
                ->process(['orderUid' => $orderUid]);

            $orderData = $orderData['order'];

            // The cart stays editable while the buyer is on Mondu's checkout. An edit has just
            // been sent to Mondu by handleOrderAdjustment(), so only new orders are compared.
            if (!$isEditOrder) {
                $this->assertAmountMatches($order, $orderData);
            }

            $authorizationData = $this->confirmAuthorizedOrder(
                $orderData,
                $order->getIncrementId(),
                (int) $order->getStoreId()
            );
            $orderData['state'] = $authorizationData['state'];

            $order->setData('mondu_reference_id', $orderUid);
            $order->addCommentToStatusHistory(__('Mondu: order id %1', $orderData['uuid']));
            $this->orderRepository->save($order);

            if ($createMonduDatabaseRecord) {
                $this->monduLogHelper
                    ->logTransaction($order, $orderData, null, $this->paymentMethodHelper->getCode($payment));
            } else {
                $transactionId = $this->monduLogHelper
                    ->updateLogMonduData($orderUid, null, null, null, $order->getId());

                $this->monduTransactionItem->deleteRecords($transactionId);
                $this->monduTransactionItem->createTransactionItemsForOrder((int) $transactionId, $order);
            }
        } catch (CartChangedException $e) {
            // Its message is for the buyer, see Success.
            throw $e;
        } catch (Exception $e) {
            $this->monduFileLogger->error('Error in CreateOrder observer', [
                'orderNumber' => $order->getIncrementId(),
                'error' => $e->getMessage(),
            ]);
            throw new LocalizedException(__($e->getMessage()));
        }
    }

    /**
     * Runs for Mondu orders and for every edit.
     *
     * An edit that moved a Mondu order to another payment method is not a Mondu
     * order any more, but the Mondu order it replaces still has to be cancelled.
     *
     * @param OrderInterface $order
     * @return bool
     */
    protected function shouldExecute(OrderInterface $order): bool
    {
        return $this->checkOrderPlacedWithMondu($order) || $this->adminOrder->isEdit($order);
    }

    /**
     * Refuses to place an order whose total is not the amount Mondu approved.
     *
     * Runs before the Mondu order is confirmed. The Mondu order of a refused cart is canceled.
     *
     * @param OrderInterface $order
     * @param array $orderData
     * @throws CartChangedException
     * @return void
     */
    private function assertAmountMatches(OrderInterface $order, array $orderData): void
    {
        $mismatch = $this->monduOrderAmount->getMismatch(
            (float) $order->getBaseGrandTotal(),
            $order->getBaseCurrencyCode(),
            $orderData
        );

        if ($mismatch === null) {
            return;
        }

        $this->monduFileLogger->error('CreateOrder: order total differs from the Mondu order', [
            'orderNumber' => $order->getIncrementId(),
            'order_uuid' => $orderData['uuid'] ?? null,
        ] + $mismatch);

        $this->cancelMismatchedMonduOrder($order, $orderData, $mismatch);

        throw new CartChangedException(
            __('Mondu: The cart changed after the payment was approved. Please try to order again.')
        );
    }

    /**
     * Cancels the Mondu order the refused cart was approved for.
     *
     * No Magento order is placed for it, and placing the order again creates a new Mondu
     * order, so this one would otherwise stay open. Only done when Mondu returned an amount
     * and a currency that differ from the order: without them nothing is known to be wrong
     * with the Mondu order. A failed cancellation is logged and does not stop the refusal.
     *
     * @param OrderInterface $order
     * @param array $orderData
     * @param array $mismatch
     * @return void
     */
    private function cancelMismatchedMonduOrder(OrderInterface $order, array $orderData, array $mismatch): void
    {
        $orderUid = $orderData['uuid'] ?? null;
        if (!$orderUid || $mismatch['mondu_cents'] === null || $mismatch['mondu_currency'] === null) {
            return;
        }

        $notes = sprintf(
            'The cart changed after the payment was approved. The shop order total was %s %s, '
            . 'the approved amount %s %s. No order was created in the shop.',
            number_format($mismatch['magento_cents'] / 100, 2, '.', ''),
            (string) $mismatch['magento_currency'],
            number_format($mismatch['mondu_cents'] / 100, 2, '.', ''),
            (string) $mismatch['mondu_currency']
        );

        try {
            $result = $this->requestFactory->create(RequestFactory::CANCEL, (int) $order->getStoreId())
                ->process(['orderUid' => $orderUid, 'cancelation_notes' => $notes]);
            $this->monduFileLogger->info('CreateOrder: canceled the Mondu order of the changed cart', [
                'orderNumber' => $order->getIncrementId(),
                'order_uuid' => $orderUid,
                'mondu_state' => $result['order']['state'] ?? null,
            ]);
        } catch (Exception $e) {
            $this->monduFileLogger->error('CreateOrder: could not cancel the Mondu order of the changed cart', [
                'orderNumber' => $order->getIncrementId(),
                'order_uuid' => $orderUid,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Confirms authorized Mondu order if applicable.
     *
     * @param array $orderData
     * @param string $orderNumber
     * @param int $storeId
     * @throws LocalizedException
     * @return array
     */
    protected function confirmAuthorizedOrder(array $orderData, string $orderNumber, int $storeId): array
    {
        if ($orderData['state'] === OrderHelper::AUTHORIZED || $orderData['state'] === 'pending') {
            $authorizationData = $this->requestFactory->create(RequestFactory::CONFIRM_ORDER, $storeId)
                ->process(['orderUid' => $orderData['uuid'], 'referenceId' => $orderNumber]);

            return $authorizationData['order'];
        }

        return $orderData;
    }
}
