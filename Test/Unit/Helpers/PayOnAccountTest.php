<?php

declare(strict_types=1);

namespace Mondu\Mondu\Test\Unit\Helpers;

use Mondu\Mondu\Helpers\BuyerStatus;
use Mondu\Mondu\Helpers\Logger\Logger as MonduFileLogger;
use Mondu\Mondu\Helpers\PayOnAccount;
use PHPUnit\Framework\TestCase;

class PayOnAccountTest extends TestCase
{
    /**
     * A guest never pays on account.
     *
     * @return void
     */
    public function testGuestIsRefused(): void
    {
        $buyerStatus = $this->createMock(BuyerStatus::class);
        $buyerStatus->expects($this->never())->method('getBuyerForCustomer');

        $this->assertFalse($this->helper($buyerStatus)->isAllowed(0, 1, 1));
    }

    /**
     * Only an accepted buyer onboarded through the Digital Trade Account gets it.
     *
     * @return void
     */
    public function testDecidesByStateAndOnboardingType(): void
    {
        $cases = [
            [['state' => 'accepted', 'buyer_uuid' => 'u', 'onboarding_type' => 'trade_account'], true],
            [['state' => 'accepted', 'buyer_uuid' => 'u', 'onboarding_type' => 'hosted_onboarding'], false],
            [['state' => 'pending', 'buyer_uuid' => 'u', 'onboarding_type' => 'trade_account'], false],
            [['state' => 'declined', 'buyer_uuid' => 'u', 'onboarding_type' => 'trade_account'], false],
            [['state' => 'accepted', 'buyer_uuid' => null, 'onboarding_type' => 'trade_account'], false],
            [null, false],
        ];

        foreach ($cases as [$buyer, $expected]) {
            $buyerStatus = $this->createMock(BuyerStatus::class);
            $buyerStatus->method('getBuyerForCustomer')->willReturn($buyer);

            $this->assertSame($expected, $this->helper($buyerStatus)->isAllowed(5, 1, 1), json_encode($buyer));
        }
    }

    /**
     * A failing lookup refuses the method instead of breaking the checkout.
     *
     * @return void
     */
    public function testLookupErrorRefuses(): void
    {
        $buyerStatus = $this->createMock(BuyerStatus::class);
        $buyerStatus->method('getBuyerForCustomer')->willThrowException(new \RuntimeException('db'));

        $this->assertFalse($this->helper($buyerStatus)->isAllowed(5, 1, 1));
    }

    /**
     * Builds the helper under test.
     *
     * @param BuyerStatus $buyerStatus
     * @return PayOnAccount
     */
    private function helper(BuyerStatus $buyerStatus): PayOnAccount
    {
        return new PayOnAccount($buyerStatus, $this->createMock(MonduFileLogger::class));
    }
}
