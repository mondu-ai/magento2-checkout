<?php

declare(strict_types=1);

namespace Mondu\Mondu\Test\Unit\Plugin\Magento\Payment\Method;

use Magento\Quote\Model\Quote;
use Magento\Store\Model\Store;
use Mondu\Mondu\Helpers\PayOnAccount;
use Mondu\Mondu\Model\Payment\MonduBillingStatement;
use Mondu\Mondu\Plugin\Magento\Payment\Method\PayOnAccountAvailability;
use PHPUnit\Framework\TestCase;

class PayOnAccountAvailabilityTest extends TestCase
{
    /**
     * The method stays available only when the customer may pay on account.
     *
     * @return void
     */
    public function testFollowsTheBuyerDecision(): void
    {
        foreach ([true, false] as $allowed) {
            $payOnAccount = $this->createMock(PayOnAccount::class);
            $payOnAccount->expects($this->once())->method('isAllowed')->with(7, 2, 3)->willReturn($allowed);

            $plugin = new PayOnAccountAvailability($payOnAccount);
            $this->assertSame($allowed, $plugin->afterIsAvailable($this->method(), true, $this->quote()));
        }
    }

    /**
     * An unavailable method or a missing quote is never made available.
     *
     * @return void
     */
    public function testNeverEnablesTheMethod(): void
    {
        $payOnAccount = $this->createMock(PayOnAccount::class);
        $payOnAccount->expects($this->never())->method('isAllowed');
        $plugin = new PayOnAccountAvailability($payOnAccount);

        $this->assertFalse($plugin->afterIsAvailable($this->method(), false, $this->quote()));
        $this->assertFalse($plugin->afterIsAvailable($this->method(), true, null));
    }

    /**
     * Builds the payment method the plugin wraps.
     *
     * @return MonduBillingStatement
     */
    private function method(): MonduBillingStatement
    {
        return $this->createMock(MonduBillingStatement::class);
    }

    /**
     * Builds a quote of customer 7 in store 3 of website 2.
     *
     * @return Quote
     */
    private function quote(): Quote
    {
        $store = $this->createMock(Store::class);
        $store->method('getWebsiteId')->willReturn(2);
        $store->method('getId')->willReturn(3);

        // getCustomerId() is a magic data getter, so a plain mock cannot configure it.
        $quote = new class ($store) extends Quote {
            /**
             * @param Store $store
             */
            public function __construct(private readonly Store $testStore)
            {
            }

            /**
             * @inheritDoc
             */
            public function getCustomerId()
            {
                return 7;
            }

            /**
             * @inheritDoc
             */
            public function getStore()
            {
                return $this->testStore;
            }
        };

        return $quote;
    }
}
