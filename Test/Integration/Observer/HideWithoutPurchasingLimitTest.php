<?php

declare(strict_types=1);

namespace Mondu\Mondu\Test\Integration\Observer;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Payment\Model\MethodInterface;
use Magento\Quote\Model\Quote;
use Mondu\Mondu\Helpers\BuyerStatus;
use Mondu\Mondu\Observer\Payment\HideWithoutPurchasingLimit;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An approved buyer without purchasing limit left does not see the Mondu methods,
 * except Pay Now, which is collected from the bank account right away.
 */
#[AllowMockObjectsWithoutExpectations]
class HideWithoutPurchasingLimitTest extends TestCase
{
    /**
     * @return array
     */
    public static function methods(): array
    {
        return [
            'invoice' => ['mondu', 0, false],
            'SEPA' => ['mondusepa', 0, false],
            'installments' => ['monduinstallment', 0, false],
            'Pay Now' => ['mondupaynow', 0, true],
            'invoice with limit left' => ['mondu', 10000, true],
            'other payment method' => ['checkmo', 0, true],
        ];
    }

    #[DataProvider('methods')]
    public function testAvailability(string $methodCode, int $limitCents, bool $expected): void
    {
        $result = new DataObject(['is_available' => true]);

        $this->observer($limitCents)->execute($this->eventFor($methodCode, $result));

        $this->assertSame($expected, $result->getData('is_available'));
    }

    /**
     * @param int $limitCents
     * @return HideWithoutPurchasingLimit
     */
    private function observer(int $limitCents): HideWithoutPurchasingLimit
    {
        $buyerStatus = $this->createMock(BuyerStatus::class);
        $buyerStatus->method('getBuyerForCustomer')->willReturn([
            'state' => BuyerStatus::STATE_ACCEPTED,
            'max_purchase_value_cents' => $limitCents,
        ]);

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('isSetFlag')->willReturn(true);

        return new HideWithoutPurchasingLimit($buyerStatus, $scopeConfig);
    }

    /**
     * @param string $methodCode
     * @param DataObject $result
     * @return Observer
     */
    private function eventFor(string $methodCode, DataObject $result): Observer
    {
        $om = ObjectManager::getInstance();

        /** @var Quote $quote */
        $quote = $om->create(Quote::class);
        $quote->setStoreId(1)->setCustomerId(7);

        $method = $this->createMock(MethodInterface::class);
        $method->method('getCode')->willReturn($methodCode);

        $event = $om->create(Event::class, ['data' => [
            'result' => $result,
            'method_instance' => $method,
            'quote' => $quote,
        ]]);

        return $om->create(Observer::class, ['data' => ['event' => $event]]);
    }
}
