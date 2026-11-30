<?php

declare(strict_types=1);

namespace Mondu\Mondu\Helpers;

use Throwable;
use Mondu\Mondu\Helpers\Logger\Logger as MonduFileLogger;
use Mondu\Mondu\Model\Request\Factory as RequestFactory;

/**
 * Decides whether a customer may pay on account (Mondu "billing_statement").
 *
 * Only an approved Mondu buyer whose eligible terms include the method gets it. Eligible terms
 * older than five minutes are fetched again with a short timeout; when that fails, the stored
 * ones decide.
 */
class PayOnAccount
{
    public const MONDU_METHOD = 'billing_statement';
    public const METHOD_CODE = 'mondubillingstatement';

    private const LIMIT_MAX_AGE_SECONDS = 300;
    private const CHECKOUT_TIMEOUT_SECONDS = 3;

    /**
     * @var array<string, bool>
     */
    private array $decisions = [];

    /**
     * @param BuyerStatus $buyerStatus
     * @param RequestFactory $requestFactory
     * @param MonduFileLogger $logger
     */
    public function __construct(
        private readonly BuyerStatus $buyerStatus,
        private readonly RequestFactory $requestFactory,
        private readonly MonduFileLogger $logger,
    ) {
    }

    /**
     * Whether the customer may pay on account on this website.
     *
     * @param int $customerId 0 for a guest
     * @param int $websiteId
     * @param int $storeId
     * @return bool
     */
    public function isAllowed(int $customerId, int $websiteId, int $storeId): bool
    {
        if ($customerId <= 0) {
            return false;
        }

        $key = $customerId . '_' . $websiteId;
        if (!isset($this->decisions[$key])) {
            $this->decisions[$key] = $this->decide($customerId, $websiteId, $storeId);
        }

        return $this->decisions[$key];
    }

    /**
     * Reads the buyer record, refreshes stale eligible terms and checks them.
     *
     * @param int $customerId
     * @param int $websiteId
     * @param int $storeId
     * @return bool
     */
    private function decide(int $customerId, int $websiteId, int $storeId): bool
    {
        try {
            $buyer = $this->buyerStatus->getBuyerForCustomer($customerId, $websiteId);
            if (!$buyer || $buyer['state'] !== BuyerStatus::STATE_ACCEPTED || empty($buyer['buyer_uuid'])) {
                return false;
            }

            $updatedAt = $buyer['purchasing_limit_updated_at'] ?? null;
            if (empty($updatedAt) || strtotime((string) $updatedAt) < time() - self::LIMIT_MAX_AGE_SECONDS) {
                $this->refresh((string) $buyer['buyer_uuid'], $storeId, $websiteId);
                $buyer = $this->buyerStatus->getBuyerForCustomer($customerId, $websiteId) ?? $buyer;
            }
        } catch (Throwable $e) {
            $this->logger->warning('Could not check Pay on account for the customer', [
                'customer_id' => $customerId,
                'error' => $e->getMessage(),
            ]);
            return false;
        }

        $terms = json_decode((string) ($buyer['eligible_terms'] ?? ''), true);
        foreach (is_array($terms) ? $terms : [] as $term) {
            if (is_array($term) && ($term['payment_method'] ?? null) === self::MONDU_METHOD) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fetches the purchasing limit and eligible terms of the buyer; a failure keeps the stored ones.
     *
     * @param string $buyerUuid
     * @param int $storeId
     * @param int $websiteId
     * @return void
     */
    private function refresh(string $buyerUuid, int $storeId, int $websiteId): void
    {
        try {
            $result = $this->requestFactory
                ->create(RequestFactory::PURCHASING_LIMIT, $storeId, $websiteId)
                ->process(['buyer_uuid' => $buyerUuid, 'timeout' => self::CHECKOUT_TIMEOUT_SECONDS]);
            if ($result) {
                $this->buyerStatus->updatePurchasingLimit($buyerUuid, $result);
            }
        } catch (Throwable $e) {
            $this->logger->warning('Could not refresh the eligible terms, keeping the stored ones', [
                'buyer_uuid' => $buyerUuid,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
