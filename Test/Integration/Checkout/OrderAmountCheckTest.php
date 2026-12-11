<?php

declare(strict_types=1);

namespace Mondu\Mondu\Test\Integration\Checkout;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Area;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\State as AppState;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Mondu\Mondu\Helpers\AdminOrder;
use Mondu\Mondu\Helpers\ContextHelper;
use Mondu\Mondu\Helpers\Log as MonduLogHelper;
use Mondu\Mondu\Helpers\Logger\Logger as MonduFileLogger;
use Mondu\Mondu\Helpers\MonduTransactionItem;
use Mondu\Mondu\Helpers\OrderHelper;
use Mondu\Mondu\Helpers\PaymentMethod as PaymentMethodHelper;
use Mondu\Mondu\Model\Checkout\CartChangedException;
use Mondu\Mondu\Model\Checkout\MonduOrderAmount;
use Mondu\Mondu\Model\Checkout\OrderUuidContext;
use Mondu\Mondu\Model\Request\Confirm;
use Mondu\Mondu\Model\Request\Factory as RequestFactory;
use Mondu\Mondu\Model\Request\RequestInterface as MonduRequestInterface;
use Mondu\Mondu\Observer\CreateOrder;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Integration test: a Magento order is placed only for the amount Mondu approved.
 *
 * The cart stays editable while the buyer is on Mondu's checkout. An order whose
 * total or currency differs from the Mondu order must be refused before the Mondu
 * order is confirmed.
 */
#[AllowMockObjectsWithoutExpectations]
class OrderAmountCheckTest extends TestCase
{
    private const MONDU_ID = 'd2c3b4a5-2222-4b4b-9c9c-1d1d1d1d1d1d';

    /**
     * Mondu request types asked for, in order.
     *
     * @var string[]
     */
    private array $requestedTypes = [];

    /**
     * Params of the cancel request, if one was sent.
     *
     * @var array|null
     */
    private ?array $cancelParams = null;

    protected function setUp(): void
    {
        $this->requestedTypes = [];
        $this->cancelParams = null;
    }

    /**
     * @return array
     */
    public static function mismatches(): array
    {
        return [
            'cart grew after approval' => [731.00, 'EUR', ['real_price_cents' => 6500, 'currency' => 'EUR'], true],
            'cart shrank after approval' => [10.00, 'EUR', ['real_price_cents' => 6500, 'currency' => 'EUR'], true],
            'one cent more' => [65.01, 'EUR', ['real_price_cents' => 6500, 'currency' => 'EUR'], true],
            'other currency' => [65.00, 'GBP', ['real_price_cents' => 6500, 'currency' => 'EUR'], true],
            'no amount from Mondu' => [65.00, 'EUR', ['currency' => 'EUR'], false],
            'no currency from Mondu' => [65.00, 'EUR', ['real_price_cents' => 6500], false],
        ];
    }

    #[DataProvider('mismatches')]
    public function testOrderNotMatchingTheMonduOrderIsRefusedBeforeConfirming(
        float $grandTotal,
        string $currency,
        array $monduAmount,
        bool $monduOrderIsCanceled
    ): void {
        $order = $this->createOrder($grandTotal, $currency);

        try {
            $this->createOrderObserver($monduAmount)->execute($this->observerFor($order));
            $this->fail('the order was placed for an amount Mondu did not approve');
        } catch (LocalizedException $e) {
            $this->assertInstanceOf(CartChangedException::class, $e);
            $this->assertStringContainsString('The cart changed after the payment was approved', $e->getMessage());
        }

        // The Mondu order is never confirmed; it is canceled when it is known to cover another amount.
        $this->assertNotContains(RequestFactory::CONFIRM_ORDER, $this->requestedTypes);
        if (!$monduOrderIsCanceled) {
            $this->assertSame([RequestFactory::TRANSACTION_CONFIRM_METHOD], $this->requestedTypes);
            return;
        }
        $this->assertSame(
            [RequestFactory::TRANSACTION_CONFIRM_METHOD, RequestFactory::CANCEL],
            $this->requestedTypes
        );
        $this->assertSame(self::MONDU_ID, $this->cancelParams['orderUid']);
        $this->assertStringContainsString(
            sprintf('The shop order total was %s %s', number_format($grandTotal, 2, '.', ''), $currency),
            $this->cancelParams['cancelation_notes']
        );
        $this->assertStringContainsString('the approved amount 65.00 EUR', $this->cancelParams['cancelation_notes']);
    }

    public function testOrderIsRefusedWhenCancelingTheMonduOrderFails(): void
    {
        $order = $this->createOrder(731.00, 'EUR');

        $this->expectException(CartChangedException::class);
        $this->expectExceptionMessage('The cart changed after the payment was approved');

        $this->createOrderObserver(['real_price_cents' => 6500, 'currency' => 'EUR'], true)
            ->execute($this->observerFor($order));
    }

    public function testOrderMatchingTheMonduOrderIsConfirmed(): void
    {
        $order = $this->createOrder(65.00, 'EUR');

        $this->createOrderObserver(['real_price_cents' => 6500, 'currency' => 'EUR'])
            ->execute($this->observerFor($order));

        $this->assertSame(
            [RequestFactory::TRANSACTION_CONFIRM_METHOD, RequestFactory::CONFIRM_ORDER],
            $this->requestedTypes
        );
        $this->assertSame(self::MONDU_ID, $order->getData('mondu_reference_id'));
    }

    public function testTotalWithFractionsOfACentRoundsToTheMonduAmount(): void
    {
        $amount = new MonduOrderAmount();

        $this->assertNull($amount->getMismatch(82.1099999, 'EUR', ['real_price_cents' => 8211, 'currency' => 'EUR']));
        $this->assertNull($amount->getMismatch(82.11, 'eur', ['real_price_cents' => '8211', 'currency' => 'EUR']));
    }

    /**
     * @param array $monduAmount
     * @param bool $cancelFails
     * @return CreateOrder
     */
    private function createOrderObserver(array $monduAmount, bool $cancelFails = false): CreateOrder
    {
        $logHelper = $this->createMock(MonduLogHelper::class);

        $orderUuidContext = new OrderUuidContext();
        $orderUuidContext->setOrderUuid(self::MONDU_ID);

        $appState = $this->createMock(AppState::class);
        $appState->method('getAreaCode')->willReturn(Area::AREA_FRONTEND);

        return new CreateOrder(
            $this->createMock(ContextHelper::class),
            $this->createMock(MonduFileLogger::class),
            ObjectManager::getInstance()->get(PaymentMethodHelper::class),
            $this->createMock(CheckoutSession::class),
            $logHelper,
            $this->createMock(MonduTransactionItem::class),
            $this->createMock(OrderHelper::class),
            $this->createRequestFactory($monduAmount, $cancelFails),
            $this->createMock(OrderRepositoryInterface::class),
            $orderUuidContext,
            new AdminOrder($appState),
            new MonduOrderAmount()
        );
    }

    /**
     * @param array $monduAmount
     * @param bool $cancelFails
     * @return RequestFactory
     */
    private function createRequestFactory(array $monduAmount, bool $cancelFails = false): RequestFactory
    {
        $factory = $this->createMock(RequestFactory::class);
        $factory->method('create')->willReturnCallback(
            function (string $type) use ($monduAmount, $cancelFails) {
                $this->requestedTypes[] = $type;

                if ($type === RequestFactory::CANCEL) {
                    $request = $this->createMock(MonduRequestInterface::class);
                    $request->method('process')->willReturnCallback(function (array $params) use ($cancelFails) {
                        $this->cancelParams = $params;
                        if ($cancelFails) {
                            throw new \Exception('Mondu is not reachable');
                        }
                        return ['order' => ['uuid' => self::MONDU_ID, 'state' => 'canceled']];
                    });

                    return $request;
                }

                if ($type === RequestFactory::TRANSACTION_CONFIRM_METHOD) {
                    $request = $this->createMock(Confirm::class);
                    $request->method('setValidate')->willReturnSelf();
                    $state = 'authorized';
                } else {
                    $request = $this->createMock(MonduRequestInterface::class);
                    $state = 'confirmed';
                }
                $request->method('process')->willReturn([
                    'order' => ['uuid' => self::MONDU_ID, 'state' => $state] + $monduAmount,
                ]);

                return $request;
            }
        );

        return $factory;
    }

    /**
     * @param float $grandTotal
     * @param string $currency
     * @return Order
     */
    private function createOrder(float $grandTotal, string $currency): Order
    {
        $om = ObjectManager::getInstance();

        /** @var Order $order */
        $order = $om->create(Order::class);
        $order->setData([
            'increment_id' => '000000100',
            'store_id' => 1,
            'base_grand_total' => $grandTotal,
            'base_currency_code' => $currency,
        ]);

        /** @var Payment $payment */
        $payment = $om->create(Payment::class);
        $payment->setMethod('mondu');
        $order->setPayment($payment);

        return $order;
    }

    /**
     * @param Order $order
     * @return Observer
     */
    private function observerFor(Order $order): Observer
    {
        $om = ObjectManager::getInstance();
        $event = $om->create(Event::class, ['data' => ['order' => $order]]);

        return $om->create(Observer::class, ['data' => ['event' => $event]]);
    }
}
