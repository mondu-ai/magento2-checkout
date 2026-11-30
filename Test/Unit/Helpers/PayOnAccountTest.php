<?php

declare(strict_types=1);

namespace Mondu\Mondu\Test\Unit\Helpers;

use Mondu\Mondu\Helpers\BuyerStatus;
use Mondu\Mondu\Helpers\Logger\Logger as MonduFileLogger;
use Mondu\Mondu\Helpers\PayOnAccount;
use Mondu\Mondu\Model\Request\Factory as RequestFactory;
use Mondu\Mondu\Model\Request\RequestInterface;
use PHPUnit\Framework\TestCase;

class PayOnAccountTest extends TestCase
{
    private const TERMS = '[{"payment_method":"billing_statement","net_terms":[30]}]';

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
     * Only an accepted buyer with Pay on account in the eligible terms gets it.
     *
     * @return void
     */
    public function testDecidesByStateAndEligibleTerms(): void
    {
        $fresh = date('Y-m-d H:i:s');
        $cases = [
            [['state' => 'accepted', 'buyer_uuid' => 'u', 'eligible_terms' => self::TERMS], true],
            [['state' => 'pending', 'buyer_uuid' => 'u', 'eligible_terms' => self::TERMS], false],
            [['state' => 'accepted', 'buyer_uuid' => null, 'eligible_terms' => self::TERMS], false],
            [['state' => 'accepted', 'buyer_uuid' => 'u', 'eligible_terms' => '[{"payment_method":"invoice"}]'], false],
            [['state' => 'accepted', 'buyer_uuid' => 'u', 'eligible_terms' => null], false],
            [null, false],
        ];

        foreach ($cases as [$buyer, $expected]) {
            if ($buyer !== null) {
                $buyer['purchasing_limit_updated_at'] = $fresh;
            }
            $buyerStatus = $this->createMock(BuyerStatus::class);
            $buyerStatus->method('getBuyerForCustomer')->willReturn($buyer);

            $this->assertSame($expected, $this->helper($buyerStatus)->isAllowed(5, 1, 1), json_encode($buyer));
        }
    }

    /**
     * Stale eligible terms are fetched again before the decision.
     *
     * @return void
     */
    public function testStaleTermsAreRefreshed(): void
    {
        $stale = ['state' => 'accepted', 'buyer_uuid' => 'u', 'eligible_terms' => '[]',
            'purchasing_limit_updated_at' => '2020-01-01 00:00:00'];
        $fresh = ['eligible_terms' => self::TERMS] + $stale;

        $buyerStatus = $this->createMock(BuyerStatus::class);
        $buyerStatus->method('getBuyerForCustomer')->willReturnOnConsecutiveCalls($stale, $fresh);
        $buyerStatus->expects($this->once())->method('updatePurchasingLimit');

        $request = $this->createMock(RequestInterface::class);
        $request->expects($this->once())->method('process')
            ->with(['buyer_uuid' => 'u', 'timeout' => 3])
            ->willReturn(['purchasing_limit' => ['eligible_terms' => []]]);
        $factory = $this->createMock(RequestFactory::class);
        $factory->method('create')->willReturn($request);

        $this->assertTrue($this->helper($buyerStatus, $factory)->isAllowed(5, 1, 1));
    }

    /**
     * Builds the helper under test.
     *
     * @param BuyerStatus $buyerStatus
     * @param RequestFactory|null $factory
     * @return PayOnAccount
     */
    private function helper(BuyerStatus $buyerStatus, ?RequestFactory $factory = null): PayOnAccount
    {
        return new PayOnAccount(
            $buyerStatus,
            $factory ?? $this->createMock(RequestFactory::class),
            $this->createMock(MonduFileLogger::class)
        );
    }
}
