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
        $buyer = $this->findBuyerForWebhook($externalReferenceId, $buyerUuid);
        if ($buyer === null) {
            return false;
        }

        if ($buyerUuid) {
            $buyer->setData('buyer_uuid', $buyerUuid);
        }
        $buyer->setData('state', $state);
        if ($companyName) {
            $buyer->setData('company_name', $companyName);
        }

        $this->buyerResource->save($buyer);

        $this->logger->info('Buyer record updated from webhook', [
            'external_reference_id' => $externalReferenceId,
            'buyer_uuid' => $buyerUuid,
            'state' => $state,
        ]);

        return true;
    }

    /**
     * Applies the limits from a buyer/limit_updated webhook.
     *
     * The webhook sends the amounts as strings and carries no eligible terms, so the stored terms stay.
     *
     * @param string|null $externalReferenceId
     * @param string|null $buyerUuid
     * @param array $limitData
     * @return bool False when no record matches the webhook
     */
    public function updateLimitFromWebhook(?string $externalReferenceId, ?string $buyerUuid, array $limitData): bool
    {
        $buyer = $this->findBuyerForWebhook($externalReferenceId, $buyerUuid);
        if ($buyer === null) {
            return false;
        }

        foreach (['purchasing_limit_cents', 'balance_cents', 'max_purchase_value_cents'] as $field) {
            if (isset($limitData[$field]) && is_numeric($limitData[$field])) {
                $buyer->setData($field, (int) $limitData[$field]);
            }
        }
        $buyer->setData('purchasing_limit_updated_at', date('Y-m-d H:i:s'));

        $this->buyerResource->save($buyer);

        $this->logger->info('Buyer limits updated from webhook', [
            'external_reference_id' => $externalReferenceId,
            'buyer_uuid' => $buyerUuid,
        ]);

        return true;
    }

    /**
     * Finds the record a buyer webhook refers to: by external reference id first, then by buyer uuid.
     *
     * @param string|null $externalReferenceId
     * @param string|null $buyerUuid
     * @return Buyer|null
     */
    private function findBuyerForWebhook(?string $externalReferenceId, ?string $buyerUuid): ?Buyer
    {
        $lookups = ['external_reference_id' => $externalReferenceId, 'buyer_uuid' => $buyerUuid];

        foreach ($lookups as $field => $value) {
            if (!$value) {
                continue;
            }

            $collection = $this->buyerCollectionFactory->create();
            $collection->addFieldToFilter($field, $value);
            $collection->setPageSize(1);

            $item = $collection->getFirstItem();
            if ($item->getId()) {
                $buyer = $this->buyerFactory->create();
                $this->buyerResource->load($buyer, $item->getId());
                return $buyer;
            }
        }

        $this->logger->warning('Buyer record not found for webhook', [
            'external_reference_id' => $externalReferenceId,
            'buyer_uuid' => $buyerUuid,
        ]);

        return null;
    }

    /**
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

        $collection = $this->buyerCollectionFactory->create();
        $collection->addFieldToFilter('buyer_uuid', $buyerUuid);
        $collection->setPageSize(1);

        $item = $collection->getFirstItem();
        if (!$item->getId()) {
            return;
        }

        $buyer = $this->buyerFactory->create();
        $this->buyerResource->load($buyer, $item->getId());

        $buyer->setData('purchasing_limit_cents', $purchasingLimit['purchasing_limit_cents'] ?? null);
        $buyer->setData('balance_cents', $purchasingLimit['balance_cents'] ?? null);
        $buyer->setData('max_purchase_value_cents', $purchasingLimit['max_purchase_value_cents'] ?? null);

        if (isset($purchasingLimit['eligible_terms'])) {
            $buyer->setData('eligible_terms', $this->serializer->serialize($purchasingLimit['eligible_terms']));
        }

        $buyer->setData('purchasing_limit_updated_at', date('Y-m-d H:i:s'));

        $this->buyerResource->save($buyer);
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
