<?php

declare(strict_types=1);

namespace Mondu\Mondu\Controller\Webhooks;

use Exception;
use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Mondu\Mondu\Helpers\BuyerStatus;
use Mondu\Mondu\Helpers\Log as MonduLogHelper;
use Mondu\Mondu\Helpers\Logger\Logger as MonduFileLogger;
use Mondu\Mondu\Helpers\OrderHelper;
use Mondu\Mondu\Helpers\PaymentMethod;
use Mondu\Mondu\Model\Request\Factory as RequestFactory;
use Mondu\Mondu\Model\Ui\ConfigProvider;
use Mondu\Mondu\Service\CheckoutRecovery;
use Mondu\Mondu\Setup\Patch\Data\PendingBuyerConfirmationStatus;

class Index implements ActionInterface
{
    /**
     * States an async order can be in until the buyer confirmed it.
     */
    private const AWAITING_BUYER_STATES = [
        Order::STATE_NEW,
        Order::STATE_PENDING_PAYMENT,
        Order::STATE_PAYMENT_REVIEW,
    ];

    /**
     * Buyer topics and the onboarding state each one sets; buyer/limit_updated sets no state.
     */
    private const BUYER_STATE_TOPICS = [
        'buyer/accepted' => BuyerStatus::STATE_ACCEPTED,
        'buyer/pending' => BuyerStatus::STATE_PENDING,
        'buyer/declined' => BuyerStatus::STATE_DECLINED,
    ];
    private const BUYER_LIMIT_TOPIC = 'buyer/limit_updated';

    /**
     * @param ConfigProvider $monduConfig
     * @param JsonFactory $resultJson
     * @param MonduLogHelper $monduLogHelper
     * @param MonduFileLogger $monduFileLogger
     * @param OrderRepositoryInterface $orderRepository
     * @param RequestFactory $requestFactory
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param FilterBuilder $filterBuilder
     * @param RequestInterface $request
     * @param SerializerInterface $serializer
     * @param StoreManagerInterface $storeManager
     * @param ScopeConfigInterface $scopeConfig
     * @param EncryptorInterface $encryptor
     * @param PaymentMethod $paymentMethod
     * @param CheckoutRecovery $checkoutRecovery
     * @param BuyerStatus $buyerStatusHelper
     */
    public function __construct(
        private readonly ConfigProvider $monduConfig,
        private readonly JsonFactory $resultJson,
        private readonly MonduLogHelper $monduLogHelper,
        private readonly MonduFileLogger $monduFileLogger,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly RequestFactory $requestFactory,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly FilterBuilder $filterBuilder,
        private readonly RequestInterface $request,
        private readonly SerializerInterface $serializer,
        private readonly StoreManagerInterface $storeManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly EncryptorInterface $encryptor,
        private readonly PaymentMethod $paymentMethod,
        private readonly CheckoutRecovery $checkoutRecovery,
        private readonly BuyerStatus $buyerStatusHelper,
    ) {
    }

    /**
     * Dispatches incoming webhook requests and processes them based on Mondu topic.
     *
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        try {
            $content = $this->request->getContent();
            $headers = $this->request->getHeaders()->toArray();
            $params = $this->serializer->unserialize($content);
            
            $this->monduFileLogger->info('Webhook received', [
                'topic' => $params['topic'] ?? 'unknown',
                'external_reference_id' => $params['external_reference_id'] ?? 'missing',
                'order_uuid' => $params['order_uuid'] ?? 'missing'
            ]);

            $topic = $params['topic'] ?? '';

            if (isset(self::BUYER_STATE_TOPICS[$topic]) || $topic === self::BUYER_LIMIT_TOPIC) {
                $signatureResult = $this->validateBuyerWebhookSignature($content, $headers);

                if ($signatureResult === null) {
                    $this->monduFileLogger->info('Webhook signature not matched for any website, ignoring request');
                    return $this->resultJson->create()
                        ->setHttpResponseCode(200)
                        ->setData(['message' => 'ok', 'error' => 0]);
                }

                [$storeId, $websiteIds] = $signatureResult;
                [$resBody, $resStatus] = $topic === self::BUYER_LIMIT_TOPIC
                    ? $this->handleBuyerLimitUpdated($params, $websiteIds)
                    : $this->handleBuyerStateChanged($params, self::BUYER_STATE_TOPICS[$topic], $storeId, $websiteIds);

                return $this->resultJson->create()->setHttpResponseCode($resStatus)->setData($resBody);
            }

            $validationResult = $this->validateWebhookSignatureAndFindOrder($content, $headers, $params);

            if ($validationResult === null) {
                $this->monduFileLogger->info('Webhook signature not matched for any website, ignoring request');
                return $this->resultJson->create()
                    ->setHttpResponseCode(200)
                    ->setData(['message' => 'ok', 'error' => 0]);
            }

            [$order, $storeId, $websiteId] = $validationResult;

            switch ($topic) {
                case 'order/confirmed':
                    [$resBody, $resStatus] = $this->handleConfirmed($params, $order, $storeId);
                    break;
                case 'order/authorized':
                    [$resBody, $resStatus] = $this->handleAuthorized($params, $order, $storeId);
                    break;
                case 'order/pending':
                    [$resBody, $resStatus] = $this->handlePending($params, $order, $storeId);
                    break;
                case 'order/declined':
                    [$resBody, $resStatus] = $this->handleDeclinedOrCanceled($params, $order, $storeId);
                    break;
                default:
                    throw new AuthorizationException(__('Unregistered topic'));
            }
        } catch (Exception $e) {
            $this->monduFileLogger->error('Webhook processing failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            $resBody = ['error' => 1, 'message' => $e->getMessage()];
            $resStatus = 400;
        }

        return $this->resultJson->create()->setHttpResponseCode($resStatus)->setData($resBody);
    }

    /**
     * Cancels an order Mondu will not pay for.
     *
     * Goes through registerCancellation() rather than cancel(). It does the same
     * work — cancels every item so the stock goes back, writes the canceled
     * totals and moves the order into state canceled with its default status —
     * but it does not dispatch order_cancel_after. That event asks Mondu to
     * cancel the order, which is pointless for an order Mondu itself declined
     * and would fail the webhook into a retry loop. cancel() would be a no-op
     * here anyway: canCancel() is false while the order sits in payment_review,
     * which is exactly where an async order waits for the buyer.
     *
     * @param OrderInterface $order
     * @return void
     */
    private function cancelOrder(OrderInterface $order): void
    {
        if (!$order instanceof Order) {
            $order->setStatus(Order::STATE_CANCELED);
            return;
        }

        if ($order->isCanceled()) {
            return;
        }

        $order->registerCancellation('', true);
    }

    /**
     * Processes the 'order/pending' topic and moves order to payment review state.
     *
     * @param array|null $params
     * @param OrderInterface|null $order
     * @param int|null $storeId
     * @throws Exception
     * @return array
     */
    public function handlePending(?array $params, ?OrderInterface $order = null, ?int $storeId = null): array
    {
        $externalReferenceId = $params['external_reference_id'] ?? null;
        $monduId = $params['order_uuid'] ?? null;

        if (!$externalReferenceId || !$monduId) {
            throw new Exception('Required params missing');
        }

        $order = $order ?? $this->placeMissingOrder($monduId);

        if (!$order) {
            return [['message' => 'Order does not exist', 'error' => 0], 200];
        }

        $currentState = $order->getState();
        $currentStatus = $order->getStatus();

        $this->monduFileLogger->logOrderStatus('[ORDER STATUS] Processing pending webhook - BEFORE status change', [
            'external_reference_id' => $externalReferenceId,
            'order_id' => $order->getEntityId(),
            'order_increment_id' => $order->getIncrementId(),
            'store_id' => $storeId,
            'current_state' => $currentState,
            'current_status' => $currentStatus,
            'mondu_order_state' => $params['order_state'] ?? 'unknown',
            'mondu_order_uuid' => $monduId
        ]);

        $order->setState(Order::STATE_PAYMENT_REVIEW);
        $order->setStatus(Order::STATE_PAYMENT_REVIEW);
        $order->addCommentToStatusHistory(
            __('Mondu: Order Status changed to Payment Review by a webhook')
        );
        $this->orderRepository->save($order);
        $this->monduLogHelper->updateLogMonduData($monduId, $params['order_state']);

        return [['message' => 'ok', 'error' => 0], 200];
    }

    /**
     * Places the Magento order for a Mondu order the buyer did not return from.
     *
     * Failures are logged only: the cron retries unprocessed checkouts.
     *
     * @param string $monduId
     * @return OrderInterface|null
     */
    private function placeMissingOrder(string $monduId): ?OrderInterface
    {
        try {
            return $this->checkoutRecovery->placeOrder($monduId, CheckoutRecovery::SOURCE_WEBHOOK);
        } catch (Exception $e) {
            $this->monduFileLogger->error('Webhook: could not place the order for the Mondu order', [
                'order_uuid' => $monduId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Processes the 'order/confirmed' topic and updates the order to processing state.
     *
     * @param array|null $params
     * @param OrderInterface|null $order
     * @param int|null $storeId
     * @throws Exception
     * @return array
     */
    public function handleConfirmed(?array $params, ?OrderInterface $order = null, ?int $storeId = null): array
    {
        $viban = $params['bank_account']['iban'] ?? null;
        $monduId = $params['order_uuid'] ?? null;
        $externalReferenceId = $params['external_reference_id'] ?? null;

        if (!$viban || !$externalReferenceId) {
            throw new Exception('Required params missing');
        }

        if (!$order) {
            return [['message' => 'Order does not exist', 'error' => 0], 200];
        }

        $currentState = $order->getState();
        $currentStatus = $order->getStatus();

        $this->monduFileLogger->logOrderStatus('[ORDER STATUS] Processing confirmed webhook - BEFORE status change', [
            'external_reference_id' => $externalReferenceId,
            'order_id' => $order->getEntityId(),
            'order_increment_id' => $order->getIncrementId(),
            'store_id' => $storeId,
            'current_state' => $currentState,
            'current_status' => $currentStatus,
            'mondu_order_state' => $params['order_state'] ?? 'unknown',
            'mondu_order_uuid' => $monduId,
            'viban' => $viban
        ]);

        // For async orders: send the final M2 increment_id to Mondu
        if ($monduId && $this->isAsyncOrder($monduId)) {
            $this->requestFactory
                ->create(RequestFactory::UPDATE_EXTERNAL_INFO, $storeId)
                ->process([
                    'orderUid'            => $monduId,
                    'externalReferenceId' => $order->getIncrementId(),
                ]);
        }

        // The webhook usually arrives while the checkout request is still finishing the order, which
        // already put it into processing. Saving it again here would be a no-op for us, but it fires
        // sales_order_save_* in parallel with checkout, and 3rd-party auto-invoice modules hooked there
        // then create the invoice twice. Only save when the state actually changes.
        $alreadyProcessing = $currentState === Order::STATE_PROCESSING
            && $currentStatus === Order::STATE_PROCESSING;

        if (!$alreadyProcessing) {
            $order->setState(Order::STATE_PROCESSING);
            $order->setStatus(Order::STATE_PROCESSING);
            $order->addCommentToStatusHistory(
                __('Mondu: Order Status changed to Processing by a webhook')
            );
            $this->orderRepository->save($order);
        }
        // The buyer may pick another net term on the Mondu confirmation page, so the term
        // stored at order/authorized is not final: order/confirmed carries the final one.
        $confirmedNetTerm = (int) ($params['net_term'] ?? 0);
        $this->monduLogHelper->updateLogMonduData(
            $monduId,
            $params['order_state'],
            $viban,
            null,
            null,
            null,
            $confirmedNetTerm > 0 ? $confirmedNetTerm : null
        );
        $this->monduLogHelper->fillMissingAuthorizedNetTerm($monduId, $storeId);

        $this->monduFileLogger->logOrderStatus('[ORDER STATUS] Processing confirmed webhook - AFTER status change', [
            'external_reference_id' => $externalReferenceId,
            'order_id' => $order->getEntityId(),
            'order_increment_id' => $order->getIncrementId(),
            'previous_state' => $currentState,
            'previous_status' => $currentStatus,
            'new_state' => $order->getState(),
            'new_status' => $order->getStatus(),
            'reason' => $alreadyProcessing
                ? 'Webhook topic: order/confirmed - Order already processing, save skipped'
                : 'Webhook topic: order/confirmed - Order confirmed by Mondu',
            'mondu_order_state' => $params['order_state'] ?? 'unknown'
        ]);

        return [['message' => 'ok', 'error' => 0], 200];
    }

    /**
     * Processes the 'order/authorized' topic: sets order to Pending Buyer Confirmation.
     *
     * Triggered for async orders after Mondu approves but before buyer confirms via email.
     *
     * Mondu sends the topic for checkout orders too, where the buyer has nothing left to
     * confirm, and it can arrive after order/confirmed or order/declined. Only an async
     * order that is still waiting moves; any other order keeps its state and only gets
     * the authorized net term.
     *
     * If the buyer never came back from the hosted checkout, the order does not exist yet
     * and is placed and confirmed here first.
     *
     * @param array|null $params
     * @param OrderInterface|null $order
     * @param int|null $storeId
     * @throws Exception
     * @return array
     */
    public function handleAuthorized(?array $params, ?OrderInterface $order = null, ?int $storeId = null): array
    {
        $monduId = $params['order_uuid'] ?? null;
        $externalReferenceId = $params['external_reference_id'] ?? null;

        if (!$monduId) {
            throw new Exception('Required params missing');
        }

        // Places the order if the buyer never came back from the hosted checkout.
        $order = $order ?? $this->placeMissingOrder($monduId);

        if (!$order) {
            return [['message' => 'Order does not exist', 'error' => 0], 200];
        }

        $this->monduFileLogger->logOrderStatus('[ORDER STATUS] Processing authorized webhook - BEFORE status change', [
            'external_reference_id' => $externalReferenceId,
            'order_id' => $order->getEntityId(),
            'order_increment_id' => $order->getIncrementId(),
            'store_id' => $storeId,
            'current_state' => $order->getState(),
            'current_status' => $order->getStatus(),
            'mondu_order_state' => $params['order_state'] ?? 'unknown',
            'mondu_order_uuid' => $monduId,
        ]);

        $isAsync = $this->isAsyncOrder($monduId);
        if (!$isAsync || !in_array($order->getState(), self::AWAITING_BUYER_STATES, true)) {
            $this->monduFileLogger->logOrderStatus('[ORDER STATUS] Authorized webhook - status left unchanged', [
                'order_increment_id' => $order->getIncrementId(),
                'current_state' => $order->getState(),
                'is_async' => $isAsync,
            ]);
            $this->monduLogHelper->fillMissingAuthorizedNetTerm($monduId, $storeId);

            return [['message' => 'ok', 'error' => 0], 200];
        }

        $order->setState(Order::STATE_PAYMENT_REVIEW);
        $order->setStatus(PendingBuyerConfirmationStatus::STATUS_CODE);
        $order->addCommentToStatusHistory(
            __('Mondu: Order authorized. Waiting for buyer to confirm via email.')
        );
        $this->orderRepository->save($order);
        $this->monduLogHelper->updateLogMonduData($monduId, $params['order_state']);
        $this->monduLogHelper->fillMissingAuthorizedNetTerm($monduId, $storeId);

        return [['message' => 'ok', 'error' => 0], 200];
    }

    /**
     * Processes the 'order/declined' or 'order/canceled' topic and cancels or flags the order as fraud.
     *
     * @param array|null $params
     * @param OrderInterface|null $order
     * @param int|null $storeId
     * @throws Exception
     * @return array
     */
    public function handleDeclinedOrCanceled(?array $params, ?OrderInterface $order = null, ?int $storeId = null): array
    {
        $monduId = $params['order_uuid'] ?? null;
        $externalReferenceId = $params['external_reference_id'] ?? null;
        $orderState = $params['order_state'] ?? null;

        if (!$monduId || !$externalReferenceId || !$orderState) {
            throw new Exception('Required params missing');
        }

        if (!$order) {
            return [['message' => 'Order does not exist', 'error' => 0], 200];
        }

        $currentState = $order->getState();
        $currentStatus = $order->getStatus();
        $declineReason = $params['reason'] ?? null;

        $this->monduFileLogger->logOrderStatus(
            '[ORDER STATUS] Processing declined/canceled webhook - BEFORE status change',
            [
                'external_reference_id' => $externalReferenceId,
                'order_id' => $order->getEntityId(),
                'order_increment_id' => $order->getIncrementId(),
                'store_id' => $storeId,
                'current_state' => $currentState,
                'current_status' => $currentStatus,
                'mondu_order_state' => $orderState,
                'mondu_order_uuid' => $monduId,
                'decline_reason' => $declineReason
            ]
        );

        $order->addCommentToStatusHistory(
            __('Mondu: Order has been declined')
        );

        $newStatus = null;
        $statusChangeReason = null;
        
        if ($orderState === OrderHelper::CANCELED) {
            $this->cancelOrder($order);
            $newStatus = $order->getStatus();
            $statusChangeReason = 'Webhook topic: order/declined - Order state is CANCELED';
            $this->orderRepository->save($order);
        } elseif ($orderState === OrderHelper::DECLINED) {
            if (isset($params['reason']) && $params['reason'] === 'buyer_fraud') {
                // Cancel first, so the order leaves payment_review and its stock is
                // released like any other declined order, then flag it as fraud.
                $this->cancelOrder($order);
                $newStatus = Order::STATUS_FRAUD;
                $statusChangeReason = 'Webhook topic: order/declined - Order declined due to buyer_fraud';
                $order->setStatus($newStatus);
            } else {
                $this->cancelOrder($order);
                $newStatus = $order->getStatus();
                $statusChangeReason = 'Webhook topic: order/declined - Order declined'
                    . ' (reason: ' . ($declineReason ?? 'unknown') . ')';
            }
            $this->orderRepository->save($order);
        } else {
            $this->monduFileLogger->logOrderStatus(
                '[ORDER STATUS] Processing declined/canceled webhook - NO status change',
                [
                    'external_reference_id' => $externalReferenceId,
                    'order_id' => $order->getEntityId(),
                    'order_increment_id' => $order->getIncrementId(),
                    'current_state' => $currentState,
                    'current_status' => $currentStatus,
                    'mondu_order_state' => $orderState,
                    'reason' => 'Unknown order_state value, status not changed'
                ]
            );
        }

        $this->monduLogHelper->updateLogMonduData($monduId, $params['order_state']);

        if ($newStatus !== null) {
            $this->monduFileLogger->logOrderStatus(
                '[ORDER STATUS] Processing declined/canceled webhook - AFTER status change',
                [
                    'external_reference_id' => $externalReferenceId,
                    'order_id' => $order->getEntityId(),
                    'order_increment_id' => $order->getIncrementId(),
                    'previous_state' => $currentState,
                    'previous_status' => $currentStatus,
                    'new_state' => $order->getState(),
                    'new_status' => $order->getStatus(),
                    'reason' => $statusChangeReason,
                    'mondu_order_state' => $orderState,
                    'decline_reason' => $declineReason
                ]
            );
        }

        return [['message' => 'ok', 'error' => 0], 200];
    }

    /**
     * Finds order by increment ID using modern repository pattern.
     *
     * @param string $incrementId
     * @throws AuthorizationException
     * @return OrderInterface
     */
    private function getOrderByIncrementId(string $incrementId): OrderInterface
    {
        $filter = $this->filterBuilder
            ->setField('increment_id')
            ->setValue($incrementId)
            ->setConditionType('eq')
            ->create();

        $searchCriteria = $this->searchCriteriaBuilder
            ->addFilters([$filter])
            ->setPageSize(1)
            ->create();

        $orderList = $this->orderRepository->getList($searchCriteria);

        if ($orderList->getTotalCount() === 0) {
            throw new AuthorizationException(__('Order not found: %1', $incrementId));
        }

        $orders = $orderList->getItems();
        return reset($orders);
    }

    /**
     * Validates the webhook signature and finds the order it refers to.
     *
     * When the order exists, only the secret of the order's own website can sign a
     * webhook for it, so the holder of one website's secret cannot change orders of
     * another website. When it does not exist, every website is tried to find the
     * one that signed the request.
     *
     * Returns validation result if signature matches, null otherwise (no exceptions thrown).
     *
     * @param string $content
     * @param array $headers
     * @param array $params
     * @return array|null [OrderInterface|null, int|null, int|null] - [order, storeId, websiteId] or null if no match
     */
    private function validateWebhookSignatureAndFindOrder(string $content, array $headers, array $params): ?array
    {
        $externalReferenceId = $params['external_reference_id'] ?? null;
        $receivedSignature = $headers['x-mondu-signature'] ?? $headers['X-Mondu-Signature'] ?? null;

        if (!$externalReferenceId || !$receivedSignature) {
            $this->monduFileLogger->info('Missing required webhook parameters', [
                'has_external_reference_id' => !empty($externalReferenceId),
                'has_signature' => !empty($receivedSignature)
            ]);
            return null;
        }

        $websites = $this->storeManager->getWebsites(true);
        $order = null;
        $foundByUuid = false;
        $orderUuid = $params['order_uuid'] ?? null;

        // Primary: look up via mondu_transactions by Mondu UUID — avoids ambiguity when
        // multiple stores share the same increment_id sequence.
        if ($orderUuid) {
            $transaction = $this->monduLogHelper->getTransactionByOrderUid($orderUuid);
            if ($transaction && !empty($transaction['order_id'])) {
                try {
                    $order = $this->orderRepository->get($transaction['order_id']);
                    $foundByUuid = true;
                } catch (Exception $e) {
                    $this->monduFileLogger->warning('Order entity not found for mondu_transactions order_id', [
                        'order_id' => $transaction['order_id'],
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        // Fallback: search by increment_id (may find wrong order on multi-store setups)
        if (!$order) {
            try {
                $order = $this->getOrderByIncrementId($externalReferenceId);
            } catch (AuthorizationException $e) {
                $this->monduFileLogger->info('Order not found by increment_id', [
                    'external_reference_id' => $externalReferenceId,
                ]);
            }
        }

        if ($order) {
            return $this->validateSignatureForOrder(
                $content,
                (string) $receivedSignature,
                $order,
                $orderUuid,
                $foundByUuid
            );
        }

        foreach ($websites as $website) {
            $websiteId = (int) $website->getId();

            if ($websiteId === 0) {
                continue;
            }

            try {
                if ($this->isSignedByWebsite($content, (string) $receivedSignature, $websiteId)) {
                    $storeId = $this->resolveStoreIdForWebsite($order, $website);
                    return [$order, $storeId, $websiteId];
                }
            } catch (Exception $e) {
                $this->monduFileLogger->warning('Error checking signature for website', [
                    'website_id' => $websiteId,
                    'error' => $e->getMessage()
                ]);
                continue;
            }
        }

        $this->monduFileLogger->info('No matching signature found in any website, ignoring webhook');
        return null;
    }

    /**
     * Validates a webhook for an existing order.
     *
     * The webhook is accepted only when it is signed with the secret of the order's website,
     * the order is paid with Mondu and it belongs to the Mondu order sent.
     *
     * @param string $content
     * @param string $receivedSignature
     * @param OrderInterface $order
     * @param string|null $orderUuid
     * @param bool $foundByUuid True when the order came from the mondu_transactions row of $orderUuid
     * @return array|null
     */
    private function validateSignatureForOrder(
        string $content,
        string $receivedSignature,
        OrderInterface $order,
        ?string $orderUuid,
        bool $foundByUuid
    ): ?array {
        $payment = $order->getPayment();
        if (!$payment || !$this->paymentMethod->isMondu($payment)) {
            $this->monduFileLogger->info('Webhook refers to an order not paid with Mondu, ignoring webhook', [
                'order_id' => $order->getEntityId(),
            ]);
            return null;
        }

        // The mondu_transactions row already ties the uuid to the order, so only that path may
        // accept an order without a stored reference. An order found by increment id must carry it.
        $monduReferenceId = (string) $order->getData('mondu_reference_id');
        $referenceMatches = $monduReferenceId === $orderUuid || ($foundByUuid && $monduReferenceId === '');
        if ($orderUuid && !$referenceMatches) {
            $this->monduFileLogger->info('Webhook order_uuid does not belong to the order, ignoring webhook', [
                'order_id' => $order->getEntityId(),
                'order_uuid' => $orderUuid,
            ]);
            return null;
        }

        $storeId = (int) $order->getStoreId();
        try {
            $websiteId = (int) $this->storeManager->getStore($storeId)->getWebsiteId();
            // Read at the order's store view: sandbox mode can be set per store view, and the
            // secret saved at website scope is inherited there.
            $webhookSecret = $this->getWebhookSecret(ScopeInterface::SCOPE_STORE, $storeId);
            if ($this->isSignedWith($content, $receivedSignature, $webhookSecret)) {
                return [$order, $storeId, $websiteId];
            }
        } catch (Exception $e) {
            $this->monduFileLogger->warning('Error checking signature for the order website', [
                'store_id' => $storeId,
                'error' => $e->getMessage()
            ]);
            return null;
        }

        $this->monduFileLogger->warning('Signature does not match the order website, ignoring webhook', [
            'order_id' => $order->getEntityId(),
            'store_id' => $storeId,
            'website_id' => $websiteId,
        ]);
        return null;
    }

    /**
     * Checks the signature against the webhook secret of one website.
     *
     * @param string $content
     * @param string $receivedSignature
     * @param int $websiteId
     * @return bool
     */
    private function isSignedByWebsite(string $content, string $receivedSignature, int $websiteId): bool
    {
        return $this->isSignedWith(
            $content,
            $receivedSignature,
            $this->getWebhookSecret(ScopeInterface::SCOPE_WEBSITE, $websiteId)
        );
    }

    /**
     * Checks the signature against a webhook secret; an empty secret never matches.
     *
     * @param string $content
     * @param string $receivedSignature
     * @param string $webhookSecret
     * @return bool
     */
    private function isSignedWith(string $content, string $receivedSignature, string $webhookSecret): bool
    {
        if ($webhookSecret === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $content, $webhookSecret), $receivedSignature);
    }

    /**
     * Validates the signature of a buyer webhook, which refers to no order.
     *
     * Every website is tried. All websites whose secret signed the request use the Mondu account that sent it,
     * so only their buyer records are changed.
     *
     * @param string $content
     * @param array $headers
     * @return array|null [int|null storeId of the first matching website, int[] websiteIds] or null if no match
     */
    private function validateBuyerWebhookSignature(string $content, array $headers): ?array
    {
        $receivedSignature = $headers['x-mondu-signature'] ?? $headers['X-Mondu-Signature'] ?? null;

        if (!$receivedSignature) {
            $this->monduFileLogger->info('Missing webhook signature header');
            return null;
        }

        $storeId = null;
        $websiteIds = [];
        foreach ($this->storeManager->getWebsites() as $website) {
            $websiteId = (int) $website->getId();

            try {
                if ($this->isSignedByWebsite($content, (string) $receivedSignature, $websiteId)) {
                    $storeId = $websiteIds === [] ? $this->resolveStoreIdForWebsite(null, $website) : $storeId;
                    $websiteIds[] = $websiteId;
                }
            } catch (Exception $e) {
                $this->monduFileLogger->warning('Error checking signature for website', [
                    'website_id' => $websiteId,
                    'error' => $e->getMessage()
                ]);
            }
        }

        if ($websiteIds !== []) {
            return [$storeId, $websiteIds];
        }

        $this->monduFileLogger->info('No matching signature found in any website, ignoring webhook');
        return null;
    }

    /**
     * Handles buyer/accepted, buyer/pending and buyer/declined.
     *
     * @param array $params
     * @param string $state
     * @param int|null $storeId
     * @param int[] $websiteIds Websites whose secret signed the webhook
     * @return array
     */
    private function handleBuyerStateChanged(array $params, string $state, ?int $storeId, array $websiteIds): array
    {
        [$buyerUuid, $externalRefId] = $this->getBuyerReferences($params);
        $companyName = $params['buyer']['company_name'] ?? null;
        $companyName = is_string($companyName) && $companyName !== '' ? $companyName : null;

        $this->monduFileLogger->info('Processing buyer state webhook', [
            'topic' => $params['topic'] ?? null,
            'buyer_uuid' => $buyerUuid,
            'external_reference_id' => $externalRefId,
        ]);

        if (!$externalRefId && !$buyerUuid) {
            $this->monduFileLogger->warning('Buyer webhook has neither external_reference_id nor uuid');
            return [['message' => 'Missing required fields', 'error' => 1], 400];
        }

        $updated = $this->buyerStatusHelper->updateBuyerFromWebhook(
            $externalRefId,
            $buyerUuid,
            $state,
            $companyName,
            $websiteIds,
            $this->getRegistrationNumber($params),
            $this->getRegisteredAddress($params)
        );

        if ($updated && $state === BuyerStatus::STATE_ACCEPTED && $buyerUuid) {
            try {
                $request = $this->requestFactory->create(
                    RequestFactory::PURCHASING_LIMIT,
                    $storeId,
                    $websiteIds[0]
                );
                $result = $request->process(['buyer_uuid' => $buyerUuid]);
                if ($result) {
                    $this->buyerStatusHelper->updatePurchasingLimit($buyerUuid, $result, $websiteIds);
                }
            } catch (Exception $e) {
                $this->monduFileLogger->warning('Failed to fetch purchasing limit after buyer onboarding', [
                    'buyer_uuid' => $buyerUuid,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [['message' => 'ok', 'error' => 0], 200];
    }

    /**
     * Reads the registration number of the company from a buyer webhook.
     *
     * @param array $params
     * @return string|null
     */
    private function getRegistrationNumber(array $params): ?string
    {
        $number = $params['buyer']['registration_number'] ?? null;

        return is_scalar($number) && (string) $number !== '' ? (string) $number : null;
    }

    /**
     * Reads the registered address of the company from a buyer webhook, only the fields shown in the admin.
     *
     * @param array $params
     * @return array|null
     */
    private function getRegisteredAddress(array $params): ?array
    {
        $address = $params['buyer']['registered_address'] ?? null;
        if (!is_array($address)) {
            return null;
        }

        $fields = ['normalized_address', 'city', 'zip_code', 'country_code'];
        $result = [];
        foreach ($fields as $field) {
            if (isset($address[$field]) && is_scalar($address[$field]) && (string) $address[$field] !== '') {
                $result[$field] = (string) $address[$field];
            }
        }

        return $result ?: null;
    }

    /**
     * Handles buyer/limit_updated.
     *
     * @param array $params
     * @param int[] $websiteIds Websites whose secret signed the webhook
     * @return array
     */
    private function handleBuyerLimitUpdated(array $params, array $websiteIds): array
    {
        [$buyerUuid, $externalRefId] = $this->getBuyerReferences($params);

        $this->monduFileLogger->info('Processing buyer/limit_updated webhook', [
            'buyer_uuid' => $buyerUuid,
            'external_reference_id' => $externalRefId,
        ]);

        if (!$externalRefId && !$buyerUuid) {
            $this->monduFileLogger->warning('Buyer webhook has neither external_reference_id nor uuid');
            return [['message' => 'Missing required fields', 'error' => 1], 400];
        }

        // getBuyerReferences() found a reference, so "buyer" is an array here.
        $this->buyerStatusHelper->updateLimitFromWebhook(
            $externalRefId,
            $buyerUuid,
            (array) $params['buyer'],
            $websiteIds
        );

        return [['message' => 'ok', 'error' => 0], 200];
    }

    /**
     * Reads the buyer uuid and external reference id from the nested "buyer" object of a buyer webhook.
     *
     * @param array $params
     * @return array [string|null buyerUuid, string|null externalReferenceId]
     */
    private function getBuyerReferences(array $params): array
    {
        $buyer = is_array($params['buyer'] ?? null) ? $params['buyer'] : [];
        $buyerUuid = isset($buyer['uuid']) && is_scalar($buyer['uuid']) && $buyer['uuid'] !== ''
            ? (string) $buyer['uuid']
            : null;
        $externalRefId = isset($buyer['external_reference_id']) && is_scalar($buyer['external_reference_id'])
            && $buyer['external_reference_id'] !== ''
            ? (string) $buyer['external_reference_id']
            : null;

        return [$buyerUuid, $externalRefId];
    }

    /**
     * Resolves store ID from a matched webhook website, preferring the order's store.
     *
     * @param OrderInterface|null $order
     * @param mixed $website
     * @return int|null
     */
    private function resolveStoreIdForWebsite(?OrderInterface $order, $website): ?int
    {
        if ($order) {
            return (int) $order->getStoreId();
        }

        $defaultStore = $website->getDefaultStore();
        if ($defaultStore) {
            return (int) $defaultStore->getId();
        }

        $stores = $website->getStores();
        if (!empty($stores)) {
            $firstStore = reset($stores);
            return (int) $firstStore->getId();
        }

        return null;
    }

    /**
     * Gets the webhook secret of the given website or store view.
     *
     * @param string $scope ScopeInterface::SCOPE_WEBSITE or ScopeInterface::SCOPE_STORE
     * @param int $scopeId
     * @return string
     */
    private function getWebhookSecret(string $scope, int $scopeId): string
    {
        $isSandbox = $this->scopeConfig->isSetFlag(
            'payment/mondu/sandbox',
            $scope,
            $scopeId
        );
        $mode = $isSandbox ? 'sandbox' : 'live';
        
        $val = $this->scopeConfig->getValue(
            'payment/mondu/' . $mode . '_webhook_secret',
            $scope,
            $scopeId
        );

        if (empty($val)) {
            return '';
        }

        return $this->encryptor->decrypt($val);
    }

    /**
     * Returns true if the Mondu order was created via the async flow.
     *
     * @param string $orderUid
     * @return bool
     */
    private function isAsyncOrder(string $orderUid): bool
    {
        $transaction = $this->monduLogHelper->getTransactionByOrderUid($orderUid);
        return isset($transaction['order_flow']) && $transaction['order_flow'] === 'async';
    }

    /**
     * Skips CSRF validation for webhook endpoint.
     *
     * @param RequestInterface $request
     * @return bool
     */
    public function validateForCsrf(RequestInterface $request): bool
    {
        return true;
    }
}
