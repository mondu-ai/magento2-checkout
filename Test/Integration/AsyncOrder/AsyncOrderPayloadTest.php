<?php

declare(strict_types=1);

namespace Mondu\Mondu\Test\Integration\AsyncOrder;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\State as AppState;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\Order\Payment;
use Mondu\Mondu\Helpers\BuyerStatus;
use Mondu\Mondu\Model\Payment\AsyncOrderFields as F;
use Mondu\Mondu\Model\Request\CreateAsyncOrder;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Covers the buyer/owners part of the POST /orders/create_async payload.
 *
 * Rules enforced by the API (verified against the sandbox):
 *  - buyer.registration_id is mandatory for `invoice`
 *  - buyer.legal_form_category is optional
 *  - `owners` (with birth_date) is mandatory only for `einzelunternehmen`,
 *    and an owner without birth_date is rejected — so we never send one.
 */
class AsyncOrderPayloadTest extends TestCase
{
    /**
     * Object manager used to build real services.
     *
     * @var \Magento\Framework\ObjectManagerInterface
     */
    private $om;

    /**
     * The private payload builder, opened up through reflection.
     *
     * @var ReflectionMethod
     */
    private ReflectionMethod $buildPayload;

    /**
     * Company on the billing address of the next order the test builds.
     *
     * @var string|null
     */
    private ?string $billingCompany = 'Mondu GmbH';

    protected function setUp(): void
    {
        $this->om = ObjectManager::getInstance();

        try {
            $this->om->get(AppState::class)->setAreaCode('adminhtml');
        } catch (\Throwable $e) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock
            // area code already set by another test
        }

        $this->buildPayload = new ReflectionMethod(CreateAsyncOrder::class, 'buildPayload');
    }

    public function testInvoicePayloadCarriesRegistrationIdAndNoOwners(): void
    {
        $payload = $this->buildPayloadFor([
            F::FIELD_REGISTRATION_ID => '86653938',
            F::FIELD_NET_TERM        => 30,
        ]);

        $this->assertSame('86653938', $payload['buyer']['registration_id']);
        $this->assertArrayNotHasKey('legal_form_category', $payload['buyer']);
        $this->assertArrayNotHasKey('owners', $payload, 'owners must be omitted without a sole trader category');
        $this->assertSame(30, $payload['net_term']);
    }

    public function testSoleTraderPayloadCarriesOwnersWithBirthDate(): void
    {
        $payload = $this->buildPayloadFor([
            F::FIELD_REGISTRATION_ID     => '86653938',
            F::FIELD_NET_TERM            => 30,
            F::FIELD_LEGAL_FORM_CATEGORY => F::LEGAL_FORM_CATEGORY_SOLE_TRADER,
            F::FIELD_OWNER_FIRST_NAME    => 'Erika',
            F::FIELD_OWNER_LAST_NAME     => 'Musterfrau',
            F::FIELD_OWNER_BIRTH_DATE    => '1980-05-14',
        ]);

        $this->assertSame('einzelunternehmen', $payload['buyer']['legal_form_category']);
        $this->assertSame(
            [['first_name' => 'Erika', 'last_name' => 'Musterfrau', 'birth_date' => '1980-05-14']],
            $payload['owners']
        );
    }

    public function testOtherCategoriesDoNotSendOwners(): void
    {
        $payload = $this->buildPayloadFor([
            F::FIELD_REGISTRATION_ID     => '86653938',
            F::FIELD_NET_TERM            => 30,
            F::FIELD_LEGAL_FORM_CATEGORY => 'kapital_und_personen_gesellschaft',
        ]);

        $this->assertSame('kapital_und_personen_gesellschaft', $payload['buyer']['legal_form_category']);
        $this->assertArrayNotHasKey('owners', $payload);
    }

    public function testSoleTraderWithoutBirthDateSendsNoOwners(): void
    {
        $payload = $this->buildPayloadFor([
            F::FIELD_REGISTRATION_ID     => '86653938',
            F::FIELD_NET_TERM            => 30,
            F::FIELD_LEGAL_FORM_CATEGORY => F::LEGAL_FORM_CATEGORY_SOLE_TRADER,
            F::FIELD_OWNER_FIRST_NAME    => 'Erika',
            F::FIELD_OWNER_LAST_NAME     => 'Musterfrau',
        ]);

        $this->assertArrayNotHasKey(
            'owners',
            $payload,
            'an owner without birth_date would be rejected by the API'
        );
    }

    public function testSoleTraderWithoutCompanySendsTheOwnerNameAsCompany(): void
    {
        $this->billingCompany = null;
        $payload = $this->buildPayloadFor([
            F::FIELD_REGISTRATION_ID     => '86653938',
            F::FIELD_NET_TERM            => 30,
            F::FIELD_LEGAL_FORM_CATEGORY => F::LEGAL_FORM_CATEGORY_SOLE_TRADER,
            F::FIELD_OWNER_FIRST_NAME    => 'Erika',
            F::FIELD_OWNER_LAST_NAME     => 'Musterfrau',
            F::FIELD_OWNER_BIRTH_DATE    => '1980-05-14',
        ]);

        $this->assertSame('Erika Musterfrau', $payload['buyer']['company_name']);
    }

    public function testSoleTraderWithoutOwnerNameFallsBackToTheBillingName(): void
    {
        $this->billingCompany = '  ';
        $payload = $this->buildPayloadFor([
            F::FIELD_REGISTRATION_ID     => '86653938',
            F::FIELD_NET_TERM            => 30,
            F::FIELD_LEGAL_FORM_CATEGORY => F::LEGAL_FORM_CATEGORY_SOLE_TRADER,
        ]);

        $this->assertSame('Max Mustermann', $payload['buyer']['company_name']);
    }

    public function testSoleTraderWithCompanyKeepsTheCompany(): void
    {
        $payload = $this->buildPayloadFor([
            F::FIELD_REGISTRATION_ID     => '86653938',
            F::FIELD_NET_TERM            => 30,
            F::FIELD_LEGAL_FORM_CATEGORY => F::LEGAL_FORM_CATEGORY_SOLE_TRADER,
            F::FIELD_OWNER_FIRST_NAME    => 'Erika',
            F::FIELD_OWNER_LAST_NAME     => 'Musterfrau',
            F::FIELD_OWNER_BIRTH_DATE    => '1980-05-14',
        ]);

        $this->assertSame('Mondu GmbH', $payload['buyer']['company_name']);
    }

    public function testOtherBuyerWithoutCompanySendsNull(): void
    {
        $this->billingCompany = '';
        $payload = $this->buildPayloadFor([
            F::FIELD_REGISTRATION_ID => '86653938',
            F::FIELD_NET_TERM        => 30,
        ]);

        $this->assertNull(
            $payload['buyer']['company_name'],
            'an empty string fails as an invalid legal form instead of a missing company'
        );
    }

    public function testLegalFormIsNoLongerSent(): void
    {
        $payload = $this->buildPayloadFor([
            F::FIELD_REGISTRATION_ID => '86653938',
            F::FIELD_NET_TERM        => 30,
        ]);

        $this->assertArrayNotHasKey('legal_form', $payload['buyer']);
    }

    public function testRegistrationIdFallsBackToBillingAddress(): void
    {
        $payload = $this->buildPayloadFor([F::FIELD_NET_TERM => 30], '12345678');

        $this->assertSame('12345678', $payload['buyer']['registration_id']);
    }

    public function testOrderGoesToMonduUnderItsOwnReferenceNotTheIncrementId(): void
    {
        $first = $this->buildPayloadFor([F::FIELD_REGISTRATION_ID => '86653938', F::FIELD_NET_TERM => 30]);
        $second = $this->buildPayloadFor([F::FIELD_REGISTRATION_ID => '86653938', F::FIELD_NET_TERM => 30]);

        // The reference has to be unique per order, and increment ids repeat across websites.
        $this->assertStringStartsWith(CreateAsyncOrder::TEMPORARY_REFERENCE_PREFIX, $first['external_reference_id']);
        $this->assertStringNotContainsString('TEST-', $first['external_reference_id']);
        $this->assertNotSame($first['external_reference_id'], $second['external_reference_id']);
    }

    public function testDiscountedOrderSendsTheDiscountSoLinesMatchTheGrossAmount(): void
    {
        $request = $this->om->create(CreateAsyncOrder::class);
        $order = $this->createOrder([F::FIELD_REGISTRATION_ID => '86653938', F::FIELD_NET_TERM => 30], null, 'mondu');
        // 10 off the 100 net item: 90 net + 17.10 tax = 107.10 gross.
        $order->setBaseDiscountAmount(-10.00)
            ->setBaseTaxAmount(17.10)
            ->setBaseGrandTotal(107.10);

        $payload = $this->buildPayload->invoke($request, $order);

        $this->assertSame(1000, $payload['total_discount_cents']);

        $lines = $payload['lines'][0];
        $netCents = 0;
        foreach ($lines['line_items'] as $lineItem) {
            $netCents += $lineItem['net_price_per_item_cents'] * $lineItem['quantity'];
        }
        $this->assertSame(
            $payload['gross_amount_cents'],
            $netCents + $lines['tax_cents'] + $lines['shipping_price_cents'] - $payload['total_discount_cents'],
            'lines minus the discount have to add up to the gross amount'
        );
    }

    public function testOrderWithoutDiscountSendsZero(): void
    {
        $payload = $this->buildPayloadFor([F::FIELD_REGISTRATION_ID => '86653938', F::FIELD_NET_TERM => 30]);

        $this->assertSame(0, $payload['total_discount_cents']);
    }

    public function testAnExistingOrderInTheAnswerIsRefused(): void
    {
        $assertNewOrder = new ReflectionMethod(CreateAsyncOrder::class, 'assertNewOrder');
        $request = $this->om->create(CreateAsyncOrder::class);
        $order = $this->createOrder([], null, 'mondu');

        // A new order: nothing happens.
        $assertNewOrder->invoke($request, $order, ['uuid' => 'new', 'state' => 'processing']);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Mondu answered with an existing order');
        $assertNewOrder->invoke(
            $request,
            $order,
            ['uuid' => 'old', 'state' => 'confirmed', 'external_reference_id' => '000000010']
        );
    }

    /**
     * @param array<string,mixed> $additionalInformation
     */
    public function testPayOnAccountOrderOfAnApprovedBuyerCarriesTheBuyerUuid(): void
    {
        $buyerStatus = $this->createMock(BuyerStatus::class);
        $buyerStatus->expects($this->once())
            ->method('getAcceptedBuyerUuidForCustomer')
            ->with(42, 1)
            ->willReturn('47fd6489-965b-409e-a7cd-c572c1b11104');

        $order = $this->createOrder([], null, 'mondubillingstatement');
        $order->setCustomerId(42)->setStoreId(1);

        $request = $this->om->create(CreateAsyncOrder::class, ['buyerStatus' => $buyerStatus]);
        $payload = $this->buildPayload->invoke($request, $order);

        $this->assertSame('billing_statement', $payload['payment_method']);
        $this->assertSame('47fd6489-965b-409e-a7cd-c572c1b11104', $payload['buyer']['uuid']);
    }

    public function testCustomerWithoutAnApprovedBuyerSendsNoBuyerUuid(): void
    {
        $buyerStatus = $this->createMock(BuyerStatus::class);
        $buyerStatus->method('getAcceptedBuyerUuidForCustomer')->willReturn(null);

        $order = $this->createOrder([F::FIELD_REGISTRATION_ID => '86653938'], null, 'mondu');
        $order->setCustomerId(42)->setStoreId(1);

        $request = $this->om->create(CreateAsyncOrder::class, ['buyerStatus' => $buyerStatus]);
        $payload = $this->buildPayload->invoke($request, $order);

        $this->assertArrayNotHasKey('uuid', $payload['buyer']);
    }

    public function testGuestOrderDoesNotLookUpABuyer(): void
    {
        $buyerStatus = $this->createMock(BuyerStatus::class);
        $buyerStatus->expects($this->never())->method('getAcceptedBuyerUuidForCustomer');

        $order = $this->createOrder([F::FIELD_REGISTRATION_ID => '86653938'], null, 'mondu');

        $request = $this->om->create(CreateAsyncOrder::class, ['buyerStatus' => $buyerStatus]);
        $payload = $this->buildPayload->invoke($request, $order);

        $this->assertArrayNotHasKey('uuid', $payload['buyer']);
    }

    private function buildPayloadFor(
        array $additionalInformation,
        ?string $addressRegistrationId = null,
        string $methodCode = 'mondu'
    ): array {
        $request = $this->om->create(CreateAsyncOrder::class);

        return $this->buildPayload->invoke(
            $request,
            $this->createOrder($additionalInformation, $addressRegistrationId, $methodCode)
        );
    }

    /**
     * @param array<string,mixed> $additionalInformation
     */
    private function createOrder(
        array $additionalInformation,
        ?string $addressRegistrationId,
        string $methodCode
    ): Order {
        /** @var Order $order */
        $order = $this->om->create(Order::class);
        $order->setIncrementId('TEST-' . bin2hex(random_bytes(4)))
            ->setBaseCurrencyCode('EUR')
            ->setBaseGrandTotal(119.00)
            ->setBaseTaxAmount(19.00)
            ->setBaseShippingAmount(0.00)
            ->setCustomerEmail('accepted.test@example.com')
            ->setCustomerFirstname('Max')
            ->setCustomerLastname('Mustermann');

        /** @var Payment $payment */
        $payment = $this->om->create(Payment::class);
        $payment->setMethod($methodCode);
        foreach ($additionalInformation as $field => $value) {
            $payment->setAdditionalInformation($field, $value);
        }
        $order->setPayment($payment);

        $order->setBillingAddress($this->createAddress(Address::TYPE_BILLING, $addressRegistrationId));
        $order->setShippingAddress($this->createAddress(Address::TYPE_SHIPPING, null));

        /** @var Item $item */
        $item = $this->om->create(Item::class);
        $item->setName('My Product')
            ->setBasePrice(100.00)
            ->setProductId(1)
            ->setItemId(1)
            ->setQtyOrdered(1)
            ->setSku('SKU-1')
            ->setProductType('simple');
        $order->setItems([$item]);

        return $order;
    }

    private function createAddress(string $type, ?string $registrationId): Address
    {
        /** @var Address $address */
        $address = $this->om->create(Address::class);
        $address->setAddressType($type)
            ->setFirstname('Max')
            ->setLastname('Mustermann')
            ->setCompany($this->billingCompany)
            ->setStreet(['Alexanderplatz 1'])
            ->setCity('Berlin')
            ->setPostcode('10115')
            ->setCountryId('DE')
            ->setTelephone('+49300000000')
            ->setEmail('accepted.test@example.com');

        if ($registrationId !== null) {
            $address->setData('registration_id', $registrationId);
        }

        return $address;
    }
}
