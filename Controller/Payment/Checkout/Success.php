<?php

declare(strict_types=1);

namespace Mondu\Mondu\Controller\Payment\Checkout;

use Exception;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NotFoundException;
use Mondu\Mondu\Model\Checkout\CartChangedException;

class Success extends AbstractSuccessController
{
    /**
     * Confirms Mondu order and redirects to the success page.
     *
     * @throws NotFoundException
     * @return ResponseInterface|ResultInterface
     */
    public function execute(): ResponseInterface|ResultInterface
    {
        $monduId = $this->request->getParam('order_uuid');
        if (!$monduId) {
            throw new NotFoundException(__('Not found'));
        }

        // The order/authorized webhook may be placing the same order right now.
        $isLocked = $this->checkoutRecovery->lock($monduId);
        if (!$isLocked) {
            $this->monduFileLogger->warning('Success: could not lock the Mondu order', ['order_uuid' => $monduId]);
        }

        try {
            $monduTransaction = $this->monduTransactions->getTransactionByOrderUid($monduId);

            if ($monduTransaction && $monduTransaction['is_confirmed']) {
                $order = $this->orderRepository->get($monduTransaction['order_id']);
                $this->checkoutSession->setLastOrderId($order->getId())
                    ->setLastRealOrderId($order->getIncrementId())
                    ->setLastOrderStatus($order->getStatus())
                    ->setLastSuccessQuoteId($order->getQuoteId())
                    ->setLastQuoteId($order->getQuoteId());

                return $this->redirect('checkout/onepage/success/');
            }

            $quote = $this->checkoutSession->getQuote();
            $storeId = $quote ? (int) $quote->getStoreId() : null;

            $order = $this->placeOrder($quote);
            $this->checkoutSession->clearHelperData();
            $quoteId = $this->checkoutSession->getQuoteId();
            $this->checkoutSession->setLastQuoteId($quoteId)->setLastSuccessQuoteId($quoteId);

            if ($order) {
                $this->authorizeMonduOrder($monduId, $order->getIncrementId(), $storeId);

                $order->addCommentToStatusHistory(__('Mondu: order id %1', $monduId));
                $this->orderRepository->save($order);
                $this->checkoutSession->setLastOrderId($order->getId())
                    ->setLastRealOrderId($order->getIncrementId())
                    ->setLastOrderStatus($order->getStatus());

                if (!$order->getEmailSent()) {
                    $this->orderSender->send($order);
                }
            }
            return $this->redirect('checkout/onepage/success/');
        } catch (CartChangedException $e) {
            // Tells the buyer why there is no order, instead of the generic message below.
            $this->messageManager->addErrorMessage($e->getMessage());
            return $this->redirect('checkout/cart');
        } catch (LocalizedException $e) {
            return $this->processException($e, 'Mondu: An error occurred while trying to confirm the order');
        } catch (Exception $e) {
            return $this->processException($e, 'Mondu: Error during the order process');
        } finally {
            if ($isLocked) {
                $this->checkoutRecovery->unlock($monduId);
            }
        }
    }
}
