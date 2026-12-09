<?php

declare(strict_types=1);

namespace Mondu\Mondu\Model\Request;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * Account data of a registered buyer, sent to Mondu with the buyer.
 */
class BuyerAccount
{
    /**
     * Format of buyer.account_created_at, e.g. 2016-09-22T17:05:25.628701Z.
     */
    private const DATE_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    /**
     * @param CustomerRepositoryInterface $customerRepository
     */
    public function __construct(
        private readonly CustomerRepositoryInterface $customerRepository,
    ) {
    }

    /**
     * Returns when the customer's account was created, in UTC, or null for a guest.
     *
     * @param int|string|null $customerId
     * @return string|null
     */
    public function getCreatedAt(int|string|null $customerId): ?string
    {
        if (!$customerId) {
            return null;
        }

        try {
            $createdAt = $this->customerRepository->getById((int) $customerId)->getCreatedAt();
        } catch (NoSuchEntityException | LocalizedException $e) {
            return null;
        }

        return $this->format($createdAt);
    }

    /**
     * Formats a date Magento stored in UTC (Y-m-d H:i:s).
     *
     * @param string|null $createdAt
     * @return string|null
     */
    public function format(?string $createdAt): ?string
    {
        if ($createdAt === null || $createdAt === '') {
            return null;
        }

        try {
            $date = new DateTimeImmutable($createdAt, new DateTimeZone('UTC'));
        } catch (Exception $e) {
            return null;
        }

        return $date->setTimezone(new DateTimeZone('UTC'))->format(self::DATE_FORMAT);
    }
}
