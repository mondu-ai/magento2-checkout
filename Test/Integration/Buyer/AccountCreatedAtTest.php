<?php

declare(strict_types=1);

namespace Mondu\Mondu\Test\Integration\Buyer;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address as QuoteAddress;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\Order\Payment;
use Mondu\Mondu\Model\Payment\AsyncOrderFields as F;
use Mondu\Mondu\Model\Request\BuyerAccount;
use Mondu\Mondu\Model\Request\CreateAsyncOrder;
use Mondu\Mondu\Model\Request\Transactions;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * buyer.account_created_at: when the registered buyer's Magento account was created,
 * sent with POST /orders and POST /orders/create_async. Guests send no such field.
 */
#[AllowMockObjectsWithoutExpectations]
class AccountCreatedAtTest extends TestCase
{
    private const CUSTOMER_ID = 42;
    private const CREATED_AT = '2016-09-22 17:05:25';
    private const EXPECTED = '2016-09-22T17:05:25.000000Z';

    public function testDateIsSentInUtcWithMicroseconds(): void
    {
        $account = $this->buyerAccount();

        $this->assertSame(self::EXPECTED, $account->getCreatedAt(self::CUSTOMER_ID));
        $this->assertSame(self::EXPECTED, $account->getCreatedAt((string) self::CUSTOMER_ID));
    }

    public function testGuestOrUnknownCustomerHasNoDate(): void
    {
        $account = $this->buyerAccount();

        $this->assertNull($account->getCreatedAt(null));
        $this->assertNull($account->getCreatedAt(0));
        $this->assertNull($account->getCreatedAt(999));
        $this->assertNull($account->format(null));
        $this->assertNull($account->format(''));
        $this->assertNull($account->format('not a date'));
    }

    public function testCreateOrderSendsItForARegisteredBuyer(): void
    {
        $buyer = $this->transactionsBuyer(self::CUSTOMER_ID);

        $this->assertSame(self::EXPECTED, $buyer['account_created_at']);
        $this->assertTrue($buyer['is_registered']);
    }

    public function testCreateOrderSendsNothingForAGuest(): void
    {
        $this->assertArrayNotHasKey('account_created_at', $this->transactionsBuyer(null));
    }

    public function testCreateAsyncSendsItForARegisteredBuyer(): void
    {
        $buyer = $this->asyncBuyer(self::CUSTOMER_ID);

        $this->assertSame(self::EXPECTED, $buyer['account_created_at']);
        $this->assertSame((string) self::CUSTOMER_ID, $buyer['external_reference_id']);
    }

    public function testCreateAsyncSendsNothingForAGuest(): void
    {
        $this->assertArrayNotHasKey('account_created_at', $this->asyncBuyer(null));
    }

    /**
     * BuyerAccount that knows one customer, created at self::CREATED_AT.
     *
     * @return BuyerAccount
     */
    private function buyerAccount(): BuyerAccount
    {
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getCreatedAt')->willReturn(self::CREATED_AT);

        $repository = $this->createMock(CustomerRepositoryInterface::class);
        $repository->method('getById')->willReturnCallback(
            function (int $id) use ($customer) {
                if ($id !== self::CUSTOMER_ID) {
                    throw NoSuchEntityException::singleField('customerId', $id);
                }
                return $customer;
            }
        );

        return new BuyerAccount($repository);
    }

    /**
     * @param int|null $customerId
     * @return array
     */
    private function transactionsBuyer(?int $customerId): array
    {
        $om = ObjectManager::getInstance();

        /** @var Quote $quote */
        $quote = $om->create(Quote::class);
        $quote->setCustomerId($customerId);

        /** @var QuoteAddress $billing */
        $billing = $om->create(QuoteAddress::class);
        $billing->setAddressType(QuoteAddress::TYPE_BILLING)
            ->setEmail('accepted.test@example.com')
            ->setCompany('Mondu GmbH')
            ->setFirstname('Max')
            ->setLastname('Mustermann')
            ->setTelephone('+493031196513');
        $quote->setBillingAddress($billing);

        $transactions = $om->create(Transactions::class, ['buyerAccount' => $this->buyerAccount()]);
        $method = new ReflectionMethod(Transactions::class, 'getBuyerParams');

        return $method->invoke($transactions, $quote);
    }

    /**
     * @param int|null $customerId
     * @return array
     */
    private function asyncBuyer(?int $customerId): array
    {
        $om = ObjectManager::getInstance();

        /** @var Order $order */
        $order = $om->create(Order::class);
        $order->setIncrementId('TEST-' . bin2hex(random_bytes(4)))
            ->setCustomerId($customerId)
            ->setBaseCurrencyCode('EUR')
            ->setBaseGrandTotal(119.00)
            ->setBaseTaxAmount(19.00)
            ->setBaseShippingAmount(0.00)
            ->setCustomerEmail('accepted.test@example.com')
            ->setCustomerFirstname('Max')
            ->setCustomerLastname('Mustermann');

        /** @var Payment $payment */
        $payment = $om->create(Payment::class);
        $payment->setMethod('mondu');
        $payment->setAdditionalInformation(F::FIELD_REGISTRATION_ID, 'HRB 12345');
        $order->setPayment($payment);

        foreach ([Address::TYPE_BILLING, Address::TYPE_SHIPPING] as $type) {
            /** @var Address $address */
            $address = $om->create(Address::class);
            $address->setAddressType($type)
                ->setCompany('Mondu GmbH')
                ->setFirstname('Max')
                ->setLastname('Mustermann')
                ->setStreet(['Strassmannstr. 45'])
                ->setPostcode('10122')
                ->setCity('Berlin')
                ->setCountryId('DE')
                ->setTelephone('+493031196513');
            if ($type === Address::TYPE_BILLING) {
                $order->setBillingAddress($address);
            } else {
                $order->setShippingAddress($address);
            }
        }

        /** @var Item $item */
        $item = $om->create(Item::class);
        $item->setName('My Product')
            ->setBasePrice(100.00)
            ->setProductId(1)
            ->setItemId(1)
            ->setQtyOrdered(1)
            ->setSku('SKU-1')
            ->setProductType('simple');
        $order->setItems([$item]);

        $request = $om->create(CreateAsyncOrder::class, ['buyerAccount' => $this->buyerAccount()]);
        $payload = (new ReflectionMethod(CreateAsyncOrder::class, 'buildPayload'))->invoke($request, $order);

        return $payload['buyer'];
    }
}
