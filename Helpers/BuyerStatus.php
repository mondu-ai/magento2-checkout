<?php

declare(strict_types=1);

namespace Mondu\Mondu\Helpers;

use Magento\Framework\Serialize\SerializerInterface;
use Mondu\Mondu\Helpers\Logger\Logger as MonduFileLogger;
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
     *
     * A declined application is final: Mondu reuses the onboarding for the same external reference id
     * and refuses a declined buyer, so applying again would only lead back to the decline.
     */
    private const REAPPLY_STATES = [self::STATE_INITIATED];

    /**
     * States a buyer/pending webhook does not overwrite. Mondu retries a failed delivery later,
     * so a retried buyer/pending can arrive after the decision.
     */
    private const DECIDED_STATES = [self::STATE_ACCEPTED, self::STATE_DECLINED];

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
     * Returns the buyer for customer.
     *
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
     * Saves the buyer record.
     *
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
     * The condition sits in the UPDATE itself, so a webhook arriving at the same time is not overwritten.
     *
     * @param int $customerId
     * @param int $websiteId
     * @return void
     */
    public function markSubmitted(int $customerId, int $websiteId): void
    {
        $connection = $this->buyerResource->getConnection();
        $changed = $connection->update(
            $this->buyerResource->getMainTable(),
            ['state' => self::STATE_PENDING],
            [
                'customer_id = ?' => $customerId,
                'website_id = ?' => $websiteId,
                'state = ?' => self::STATE_INITIATED,
            ]
        );

        if ($changed > 0) {
            $this->logger->info('Buyer application submitted', [
                'customer_id' => $customerId,
                'website_id' => $websiteId,
            ]);
        }
    }

    /**
     * Applies the state from a buyer/accepted, buyer/pending or buyer/declined webhook.
     *
     * A buyer/pending does not overwrite a decision (see DECIDED_STATES).
     *
     * @param string|null $externalReferenceId
     * @param string|null $buyerUuid
     * @param string $state
     * @param string|null $companyName
     * @param int[] $websiteIds Websites whose Mondu account sent the webhook
     * @param string|null $registrationNumber
     * @param array|null $registeredAddress
     * @return bool False when no record matches the webhook
     */
    public function updateBuyerFromWebhook(
        ?string $externalReferenceId,
        ?string $buyerUuid,
        string $state,
        ?string $companyName = null,
        array $websiteIds = [],
        ?string $registrationNumber = null,
        ?array $registeredAddress = null
    ): bool {
        $ids = $this->findBuyerIdsForWebhook($externalReferenceId, $buyerUuid, $websiteIds);
        if ($ids === []) {
            return false;
        }

        if ($state === self::STATE_PENDING) {
            $ids = $this->withoutDecidedRecords($ids);
            if ($ids === []) {
                $this->logger->info('Late buyer/pending webhook ignored, the application is decided', [
                    'external_reference_id' => $externalReferenceId,
                    'buyer_uuid' => $buyerUuid,
                ]);
                return true;
            }
        }

        $data = ['state' => $state];
        if ($buyerUuid) {
            $data['buyer_uuid'] = $buyerUuid;
        }
        if ($companyName) {
            $data['company_name'] = $companyName;
        }
        if ($registrationNumber) {
            $data['registration_number'] = $registrationNumber;
        }
        if ($registeredAddress) {
            $data['registered_address'] = $this->serializer->serialize($registeredAddress);
        }
        $this->updateColumns($ids, $data);

        $this->logger->info('Buyer records updated from webhook', [
            'external_reference_id' => $externalReferenceId,
            'buyer_uuid' => $buyerUuid,
            'state' => $state,
            'records' => count($ids),
        ]);

        return true;
    }

    /**
     * Applies the limits from a buyer/limit_updated webhook.
     *
     * The limits belong to the Mondu buyer, so every customer record of that buyer gets them.
     * The webhook sends the amounts as strings, the eligible terms are stored when it carries them.
     *
     * @param string|null $externalReferenceId
     * @param string|null $buyerUuid
     * @param array $limitData
     * @param int[] $websiteIds Websites whose Mondu account sent the webhook
     * @return bool False when no record matches the webhook
     */
    public function updateLimitFromWebhook(
        ?string $externalReferenceId,
        ?string $buyerUuid,
        array $limitData,
        array $websiteIds = []
    ): bool {
        $ids = array_values(array_unique(array_merge(
            $this->findBuyerIdsBy('buyer_uuid', $buyerUuid, $websiteIds),
            $this->findBuyerIdsBy('external_reference_id', $externalReferenceId, $websiteIds)
        )));

        if ($ids === []) {
            $this->logRecordNotFound($externalReferenceId, $buyerUuid);
            return false;
        }

        $data = [];
        foreach (['purchasing_limit_cents', 'balance_cents', 'max_purchase_value_cents'] as $field) {
            $cents = $this->toCents($limitData[$field] ?? null);
            if ($cents !== null) {
                $data[$field] = $cents;
            }
        }
        if (isset($limitData['eligible_terms']) && is_array($limitData['eligible_terms'])) {
            $data['eligible_terms'] = $this->serializer->serialize($limitData['eligible_terms']);
        }

        if ($data === []) {
            $this->logger->warning('buyer/limit_updated webhook has no valid amounts', [
                'external_reference_id' => $externalReferenceId,
                'buyer_uuid' => $buyerUuid,
            ]);
            return true;
        }

        $data['purchasing_limit_updated_at'] = date('Y-m-d H:i:s');
        $this->updateColumns($ids, $data);

        $this->logger->info('Buyer limits updated from webhook', [
            'external_reference_id' => $externalReferenceId,
            'buyer_uuid' => $buyerUuid,
            'records' => count($ids),
        ]);

        return true;
    }

    /**
     * Stores a purchasing limit response for every customer record of the Mondu buyer.
     *
     * @param string $buyerUuid
     * @param array $limitData
     * @param int[] $websiteIds Websites of the Mondu account that answered
     * @return void
     */
    public function updatePurchasingLimit(string $buyerUuid, array $limitData, array $websiteIds = []): void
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

        // A missing or invalid amount keeps the stored one.
        $data = ['purchasing_limit_updated_at' => date('Y-m-d H:i:s')];
        foreach (['purchasing_limit_cents', 'balance_cents', 'max_purchase_value_cents'] as $field) {
            $cents = $this->toCents($purchasingLimit[$field] ?? null);
            if ($cents !== null) {
                $data[$field] = $cents;
            }
        }
        if (isset($purchasingLimit['eligible_terms'])) {
            $data['eligible_terms'] = $this->serializer->serialize($purchasingLimit['eligible_terms']);
        }

        $this->updateColumns($this->findBuyerIdsBy('buyer_uuid', $buyerUuid, $websiteIds), $data);
    }

    /**
     * Finds the records a buyer state webhook refers to.
     *
     * The record with the external reference id comes first. Mondu ties a buyer to the company, so
     * several customers can share one buyer uuid; without a matching reference all of them change.
     *
     * @param string|null $externalReferenceId
     * @param string|null $buyerUuid
     * @param int[] $websiteIds
     * @return int[]
     */
    private function findBuyerIdsForWebhook(?string $externalReferenceId, ?string $buyerUuid, array $websiteIds): array
    {
        $ids = $this->findBuyerIdsBy('external_reference_id', $externalReferenceId, $websiteIds);
        if ($ids === []) {
            $ids = $this->findBuyerIdsBy('buyer_uuid', $buyerUuid, $websiteIds);
        }

        if ($ids === []) {
            $this->logRecordNotFound($externalReferenceId, $buyerUuid);
        }

        return $ids;
    }

    /**
     * Returns the ids of all buyer records with the given field value.
     *
     * A buyer uuid identifies the company for every Mondu merchant, so with different Mondu accounts per
     * website only the records of the websites whose account sent the data are used.
     *
     * @param string $field
     * @param string|null $value
     * @param int[] $websiteIds All websites when empty
     * @return int[]
     */
    private function findBuyerIdsBy(string $field, ?string $value, array $websiteIds = []): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $collection = $this->buyerCollectionFactory->create();
        $collection->addFieldToFilter($field, $value);
        if ($websiteIds !== []) {
            $collection->addFieldToFilter('website_id', ['in' => $websiteIds]);
        }

        return array_map('intval', $collection->getAllIds());
    }

    /**
     * Leaves out the records whose application is already accepted or declined.
     *
     * @param int[] $ids
     * @return int[]
     */
    private function withoutDecidedRecords(array $ids): array
    {
        $collection = $this->buyerCollectionFactory->create();
        $collection->addFieldToFilter('entity_id', ['in' => $ids]);
        $collection->addFieldToFilter('state', ['nin' => self::DECIDED_STATES]);

        return array_map('intval', $collection->getAllIds());
    }

    /**
     * Writes only the given columns, so concurrent webhooks for one record do not overwrite each other.
     *
     * @param int[] $ids
     * @param array $data
     * @return void
     */
    private function updateColumns(array $ids, array $data): void
    {
        if ($ids === []) {
            return;
        }

        $this->buyerResource->getConnection()->update(
            $this->buyerResource->getMainTable(),
            $data,
            ['entity_id IN (?)' => $ids]
        );
    }

    /**
     * Converts an amount from Mondu (int or numeric string) to cents that fit the unsigned int columns.
     *
     * A negative amount becomes 0: once the balance exceeds a lowered limit, Mondu sends a negative
     * max_purchase_value_cents, and nothing can be bought any more.
     *
     * @param mixed $value
     * @return int|null Null when the value is missing or out of range
     */
    private function toCents($value): ?int
    {
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', $value))) {
            return null;
        }

        $cents = max(0, (int) $value);
        return $cents <= 4294967295 ? $cents : null;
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
     * Returns the accepted buyer UUID for customer.
     *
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
