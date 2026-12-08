<?php

declare(strict_types=1);

namespace Mondu\Mondu\Service;

use Exception;
use Mondu\Mondu\Helpers\BuyerStatus;
use Mondu\Mondu\Helpers\Logger\Logger as MonduFileLogger;
use Mondu\Mondu\Model\Request\Factory as RequestFactory;

/**
 * The buyer/limit_updated webhook keeps the limit current. When the stored limit is older than five minutes,
 * the account page reads it from Mondu again, in case a webhook got lost.
 */
class BuyerLimitRefresher
{
    private const MAX_AGE_SECONDS = 300;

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
     * Reads the purchasing limit of an accepted buyer from Mondu when the stored one is stale.
     *
     * @param array|null $buyer
     * @param int $storeId
     * @param int $websiteId
     * @return bool true when the limit was updated
     */
    public function refreshIfStale(?array $buyer, int $storeId, int $websiteId): bool
    {
        if (!$buyer || $buyer['state'] !== BuyerStatus::STATE_ACCEPTED || empty($buyer['buyer_uuid'])) {
            return false;
        }

        $updatedAt = $buyer['purchasing_limit_updated_at'] ?? null;
        if ($updatedAt && strtotime((string) $updatedAt) >= time() - self::MAX_AGE_SECONDS) {
            return false;
        }

        try {
            $request = $this->requestFactory->create(RequestFactory::PURCHASING_LIMIT, $storeId, $websiteId);
            $result = $request->process(['buyer_uuid' => $buyer['buyer_uuid']]);
            if ($result) {
                $this->buyerStatus->updatePurchasingLimit($buyer['buyer_uuid'], $result, [$websiteId]);
                return true;
            }
        } catch (Exception $e) {
            $this->logger->warning('Failed to refresh purchasing limit', [
                'buyer_uuid' => $buyer['buyer_uuid'],
                'error' => $e->getMessage(),
            ]);
        }

        return false;
    }
}
