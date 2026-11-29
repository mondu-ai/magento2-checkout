<?php

declare(strict_types=1);

namespace Mondu\Mondu\Helpers;

use Magento\Framework\Serialize\SerializerInterface;
use Mondu\Mondu\Helpers\Logger\Logger as MonduFileLogger;
use Mondu\Mondu\Model\Buyer;
use Mondu\Mondu\Model\BuyerFactory;
use Mondu\Mondu\Model\ResourceModel\Buyer as BuyerResource;
use Mondu\Mondu\Model\ResourceModel\Buyer\CollectionFactory as BuyerCollectionFactory;

class BuyerStatus
{
    /**
     * Local state: the hosted page was created, but the buyer has not submitted the application yet.
     */
    public const STATE_INITIATED = 'initiated';
    public const STATE_PENDING = 'pending';
    public const STATE_ACCEPTED = 'accepted';
    public const STATE_DECLINED = 'declined';

    /**
     * States from which the customer may start a new application.
     */
    private const REAPPLY_STATES = [self::STATE_INITIATED, self::STATE_DECLINED];

    /**
     * @param BuyerFactory $buyerFactory
     * @param BuyerResource $buyerResource
     * @param BuyerCollectionFactory $buyerCollectionFactory
     * @param SerializerInterface $serializer
     * @param MonduFileLogger $logger
     */
    public function __construct(
        private readonly BuyerFactory $buyerFactory,
        private readonly BuyerResource $buyerResource,
        private readonly BuyerCollectionFactory $buyerCollectionFactory,
        private readonly SerializerInterface $serializer,
        private readonly MonduFileLogger $logger,
    ) {
    }

    /**
     * @param int $customerId
     * @param int $websiteId
     * @return array|null
     */
    public function getBuyerForCustomer(int $customerId, int $websiteId): ?array
    {
        $collection = $this->buyerCollectionFactory->create();
        $collection->addFieldToFilter('customer_id', $customerId);
        $collection->addFieldToFilter('website_id', $websiteId);
        $collection->setPageSize(1);

        $item = $collection->getFirstItem();
        if (!$item->getId()) {
            return null;
        }

        return $item->getData();
    }

    /**
     * @param int $customerId
     * @param int $websiteId
     * @param string $externalRefId
     * @param string $onboardingType
     * @return void
     */
    public function saveBuyerRecord(
        int $customerId,
        int $websiteId,
        string $externalRefId,
        string $onboardingType
    ): void {
        $existing = $this->getBuyerForCustomer($customerId, $websiteId);

        $buyer = $this->buyerFactory->create();
        if ($existing) {
            $this->buyerResource->load($buyer, $existing['entity_id']);
        }

        $buyer->setData('customer_id', $customerId);
        $buyer->setData('website_id', $websiteId);
        $buyer->setData('external_reference_id', $externalRefId);
        $buyer->setData('onboarding_type', $onboardingType);
        $buyer->setData('state', self::STATE_INITIATED);
        $buyer->setData('buyer_uuid', null);

        $this->buyerResource->save($buyer);

        $this->logger->info('Buyer record saved', [
            'customer_id' => $customerId,
            'website_id' => $websiteId,
            'external_reference_id' => $externalRefId,
            'onboarding_type' => $onboardingType,
        ]);
    }

    /**
     * Checks whether the customer may start a new onboarding application.
     *
     * @param array|null $buyer Record from getBuyerForCustomer()
     * @return bool
     */
    public function canApply(?array $buyer): bool
    {
        return $buyer === null || in_array($buyer['state'], self::REAPPLY_STATES, true);
    }

    /**
     * Marks the application as submitted after the buyer returned from the hosted page.
     *
     * Only a record still in "initiated" moves to "pending"; a state set by a webhook stays.
     *
     * @param int $customerId
     * @param int $websiteId
     * @return void
     */
    public function markSubmitted(int $customerId, int $websiteId): void
    {
        $existing = $this->getBuyerForCustomer($customerId, $websiteId);
        if (!$existing || $existing['state'] !== self::STATE_INITIATED) {
            return;
        }

        $buyer = $this->buyerFactory->create();
        $this->buyerResource->load($buyer, $existing['entity_id']);
        $buyer->setData('state', self::STATE_PENDING);
        $this->buyerResource->save($buyer);

        $this->logger->info('Buyer application submitted', [
            'customer_id' => $customerId,
            'website_id' => $websiteId,
        ]);
    }

    /**
     * Applies the state from a buyer/accepted, buyer/pending or buyer/declined webhook.
     *
     * @param string|null $externalReferenceId
     * @param string|null $buyerUuid
     * @param string $state
     * @param string|null $companyName
     * @return bool False when no record matches the webhook
     */
    public function updateBuyerFromWebhook(
        ?string $externalReferenceId,
        ?string $buyerUuid,
        string $state,
        ?string $companyName = null
    ): bool {
        $buyers = $this->findBuyersForWebhook($externalReferenceId, $buyerUuid);

        foreach ($buyers as $buyer) {
            if ($buyerUuid) {
                $buyer->setData('buyer_uuid', $buyerUuid);
            }
            $buyer->setData('state', $state);
            if ($companyName) {
                $buyer->setData('company_name', $companyName);
            }
            $this->buyerResource->save($buyer);
        }

        $this->logger->info('Buyer records updated from webhook', [
            'external_reference_id' => $externalReferenceId,
            'buyer_uuid' => $buyerUuid,
            'state' => $state,
            'records' => count($buyers),
        ]);

        return $buyers !== [];
    }

    /**
     * Applies the limits from a buyer/limit_updated webhook.
     *
     * The limits belong to the Mondu buyer, so every customer record of that buyer gets them.
     * The webhook sends the amounts as strings and carries no eligible terms, so the stored terms stay.
     *
     * @param string|null $externalReferenceId
     * @param string|null $buyerUuid
     * @param array $limitData
     * @return bool False when no record matches the webhook
     */
    public function updateLimitFromWebhook(?string $externalReferenceId, ?string $buyerUuid, array $limitData): bool
    {
        $buyers = $this->loadBuyersBy('buyer_uuid', $buyerUuid);
        foreach ($this->loadBuyersBy('external_reference_id', $externalReferenceId) as $id => $buyer) {
            $buyers[$id] = $buyer;
        }

        if ($buyers === []) {
            $this->logRecordNotFound($externalReferenceId, $buyerUuid);
            return false;
        }

        foreach ($buyers as $buyer) {
            foreach (['purchasing_limit_cents', 'balance_cents', 'max_purchase_value_cents'] as $field) {
                if (isset($limitData[$field]) && is_numeric($limitData[$field])) {
                    $buyer->setData($field, (int) $limitData[$field]);
                }
            }
            $buyer->setData('purchasing_limit_updated_at', date('Y-m-d H:i:s'));
            $this->buyerResource->save($buyer);
        }

        $this->logger->info('Buyer limits updated from webhook', [
            'external_reference_id' => $externalReferenceId,
            'buyer_uuid' => $buyerUuid,
            'records' => count($buyers),
        ]);

        return true;
    }

    /**
     * Stores a purchasing limit response for every customer record of the Mondu buyer.
     *
     * @param string $buyerUuid
     * @param array $limitData
     * @return void
     */
    public function updatePurchasingLimit(string $buyerUuid, array $limitData): void
    {
        $purchasingLimit = $limitData['purchasing_limit'] ?? null;
        if (!is_array($purchasingLimit)) {
            // An error response (e.g. {"errors": [...]}) must not wipe the stored limits.
            $this->logger->warning('Purchasing limit response has no purchasing_limit, keeping stored limits', [
                'buyer_uuid' => $buyerUuid,
                'response' => $limitData,
            ]);
            return;
        }

        foreach ($this->loadBuyersBy('buyer_uuid', $buyerUuid) as $buyer) {
            $buyer->setData('purchasing_limit_cents', $purchasingLimit['purchasing_limit_cents'] ?? null);
            $buyer->setData('balance_cents', $purchasingLimit['balance_cents'] ?? null);
            $buyer->setData('max_purchase_value_cents', $purchasingLimit['max_purchase_value_cents'] ?? null);

            if (isset($purchasingLimit['eligible_terms'])) {
                $buyer->setData('eligible_terms', $this->serializer->serialize($purchasingLimit['eligible_terms']));
            }

            $buyer->setData('purchasing_limit_updated_at', date('Y-m-d H:i:s'));
            $this->buyerResource->save($buyer);
        }
    }

    /**
     * Finds the records a buyer state webhook refers to.
     *
     * The record with the external reference id comes first. Mondu ties a buyer to the company, so
     * several customers can share one buyer uuid; without a matching reference all of them change.
     *
     * @param string|null $externalReferenceId
     * @param string|null $buyerUuid
     * @return Buyer[]
     */
    private function findBuyersForWebhook(?string $externalReferenceId, ?string $buyerUuid): array
    {
        $buyers = $this->loadBuyersBy('external_reference_id', $externalReferenceId);
        if ($buyers === []) {
            $buyers = $this->loadBuyersBy('buyer_uuid', $buyerUuid);
        }

        if ($buyers === []) {
            $this->logRecordNotFound($externalReferenceId, $buyerUuid);
        }

        return $buyers;
    }

    /**
     * Loads all buyer records with the given field value, keyed by entity id.
     *
     * @param string $field
     * @param string|null $value
     * @return Buyer[]
     */
    private function loadBuyersBy(string $field, ?string $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $collection = $this->buyerCollectionFactory->create();
        $collection->addFieldToFilter($field, $value);

        $buyers = [];
        foreach ($collection->getAllIds() as $id) {
            $buyer = $this->buyerFactory->create();
            $this->buyerResource->load($buyer, $id);
            $buyers[(int) $id] = $buyer;
        }

        return $buyers;
    }

    /**
     * Logs a buyer webhook that matches no record; Mondu still gets 200.
     *
     * @param string|null $externalReferenceId
     * @param string|null $buyerUuid
     * @return void
     */
    private function logRecordNotFound(?string $externalReferenceId, ?string $buyerUuid): void
    {
        $this->logger->warning('Buyer record not found for webhook', [
            'external_reference_id' => $externalReferenceId,
            'buyer_uuid' => $buyerUuid,
        ]);
    }

    /**
     * @param int $customerId
     * @param int $websiteId
     * @return string|null
     */
    public function getAcceptedBuyerUuidForCustomer(int $customerId, int $websiteId): ?string
    {
        $buyer = $this->getBuyerForCustomer($customerId, $websiteId);
        if ($buyer && $buyer['state'] === self::STATE_ACCEPTED && !empty($buyer['buyer_uuid'])) {
            return $buyer['buyer_uuid'];
        }

        return null;
    }
}
