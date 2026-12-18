<?php

declare(strict_types=1);

namespace Mondu\Mondu\Helpers;

use Throwable;
use Mondu\Mondu\Helpers\Logger\Logger as MonduFileLogger;

/**
 * Decides whether a customer may pay on account (Mondu "billing_statement").
 *
 * Only an approved Mondu buyer onboarded through the Digital Trade Account gets it. A buyer
 * onboarded through hosted onboarding does not.
 */
class PayOnAccount
{
    public const MONDU_METHOD = 'billing_statement';
    public const METHOD_CODE = 'mondubillingstatement';
    public const ONBOARDING_TYPE = 'trade_account';

    /**
     * @var array<string, bool>
     */
    private array $decisions = [];

    /**
     * @param BuyerStatus $buyerStatus
     * @param MonduFileLogger $logger
     */
    public function __construct(
        private readonly BuyerStatus $buyerStatus,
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
            $this->decisions[$key] = $this->decide($customerId, $websiteId);
        }

        return $this->decisions[$key];
    }

    /**
     * Reads the buyer record and checks its state and onboarding type.
     *
     * @param int $customerId
     * @param int $websiteId
     * @return bool
     */
    private function decide(int $customerId, int $websiteId): bool
    {
        try {
            $buyer = $this->buyerStatus->getBuyerForCustomer($customerId, $websiteId);
        } catch (Throwable $e) {
            $this->logger->warning('Could not check Pay on account for the customer', [
                'customer_id' => $customerId,
                'error' => $e->getMessage(),
            ]);
            return false;
        }

        return $buyer !== null
            && ($buyer['state'] ?? null) === BuyerStatus::STATE_ACCEPTED
            && !empty($buyer['buyer_uuid'])
            && ($buyer['onboarding_type'] ?? null) === self::ONBOARDING_TYPE;
    }
}
