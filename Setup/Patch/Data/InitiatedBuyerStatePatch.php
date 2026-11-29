<?php

declare(strict_types=1);

namespace Mondu\Mondu\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Mondu\Mondu\Helpers\BuyerStatus;

class InitiatedBuyerStatePatch implements DataPatchInterface
{
    /**
     * @param ModuleDataSetupInterface $moduleDataSetup
     */
    public function __construct(private readonly ModuleDataSetupInterface $moduleDataSetup)
    {
    }

    /**
     * Moves onboarding records without a Mondu buyer from "pending" to "initiated".
     *
     * Earlier versions stored "pending" as soon as the hosted page was created, before the
     * customer submitted anything, which blocked a new application after a cancelled one.
     *
     * @return void
     */
    public function apply(): void
    {
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable('mondu_buyers');

        if (!$connection->isTableExists($table)) {
            return;
        }

        $connection->update(
            $table,
            ['state' => BuyerStatus::STATE_INITIATED],
            ['state = ?' => BuyerStatus::STATE_PENDING, 'buyer_uuid IS NULL']
        );
    }

    /**
     * This patch does not depend on any other patch.
     *
     * @return string[]
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * This patch was never known under another name.
     *
     * @return string[]
     */
    public function getAliases(): array
    {
        return [];
    }
}
